<?php
/**
 * Opt-in projection of verified GHTK shipments into WooCommerce Fulfillments.
 *
 * @package VietnamCommerceKit
 */

use Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment;
use Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentException;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Yoohw_Vietnam_Store_Tools_GHTK_Fulfillments {
	const ACTION = 'yoohw_vietnam_store_tools_project_ghtk_fulfillment';
	const GROUP = 'yoohw-vietnam-store-tools';
	const OWNER_KEY = '_yoohw_vst_ghtk_shipment';
	const PROOF_PREFIX = '_yoohw_vst_ghtk_closed_';
	const ALLOCATION_PREFIX = '_yoohw_vst_ghtk_items_';

	private $writing = null;
	private $native_locks = [];

	public function __construct() {
		add_action( self::ACTION, [ $this, 'reconcile' ], 10, 4 );
		add_filter( 'woocommerce_fulfillment_before_create', [ $this, 'guard_create' ] );
		add_filter( 'woocommerce_fulfillment_before_update', [ $this, 'guard_change' ] );
		add_filter( 'woocommerce_fulfillment_before_delete', [ $this, 'guard_change' ] );
		add_action( 'woocommerce_fulfillment_after_create', [ $this, 'release_native_create' ] );
	}

	public static function is_enabled() {
		return defined( 'YOOHW_VST_GHTK_FULFILLMENTS_START' ) && is_int( YOOHW_VST_GHTK_FULFILLMENTS_START )
			&& YOOHW_VST_GHTK_FULFILLMENTS_START > 0 && YOOHW_VST_GHTK_FULFILLMENTS_START <= time()
			&& defined( 'YOOHW_VST_GHTK_FULFILLMENTS_EXISTING_ORDER_MAX' ) && is_int( YOOHW_VST_GHTK_FULFILLMENTS_EXISTING_ORDER_MAX )
			&& YOOHW_VST_GHTK_FULFILLMENTS_EXISTING_ORDER_MAX >= 0
			&& defined( 'WC_VERSION' ) && '11.4.1' === WC_VERSION
			&& is_callable( [ FeaturesUtil::class, 'feature_is_enabled' ] ) && FeaturesUtil::feature_is_enabled( 'fulfillments' )
			&& class_exists( Fulfillment::class ) && function_exists( 'as_schedule_single_action' );
	}

	private static function eligible( $order ) {
		return self::is_enabled() && $order instanceof WC_Order
			&& $order->get_id() > YOOHW_VST_GHTK_FULFILLMENTS_EXISTING_ORDER_MAX
			&& $order->get_date_created() && $order->get_date_created()->getTimestamp() > YOOHW_VST_GHTK_FULFILLMENTS_START;
	}

	/**
	 * Stage durable evidence in the existing VST save after the GHTK lookup has been verified.
	 * Keeping it by owner and label allows a later job to remove a predecessor after replacement.
	 */
	public static function record_cancellation( WC_Order $order, $shipment_id, $label ) {
		if ( ! self::eligible( $order ) || ! wp_is_uuid( $shipment_id, 4 ) || '' === $label ) {
			return;
		}

		$snapshot = self::snapshot( $order );
		if ( $shipment_id !== $snapshot['id'] || $label !== $snapshot['label'] || ! self::confirmed_closed( $snapshot ) ) {
			return;
		}
		foreach ( self::cancellation_signatures( $order->get_id(), $snapshot ) as $owner => $proof ) {
			$order->update_meta_data( self::proof_key( $owner, $label ), $proof );
		}
	}

	public static function record_created_allocation( WC_Order $order ) {
		if ( ! self::eligible( $order ) ) {
			return;
		}

		$snapshot = self::snapshot( $order );
		$raw = $snapshot['raw'];
		if ( 'ghtk' !== $snapshot['provider'] || '' === $snapshot['label'] || $snapshot['label'] !== $snapshot['tracking']
			|| isset( $raw['action'] ) || empty( $raw['request']['order']['id'] ) || true !== ( $raw['response']['success'] ?? false )
			|| $snapshot['label'] !== ( $raw['response']['order']['label'] ?? '' ) ) {
			return;
		}

		$key = self::allocation_key( $snapshot['label'] );
		try {
			$allocation = self::physical_allocation( $order );
		} catch ( Throwable $exception ) {
			self::warn( $order->get_id(), 'Unable to read the GHTK shipment item allocation.' );
			return;
		}
		$products = $raw['request']['products'] ?? [];
		if ( '' === $order->get_meta( $key, true ) && $allocation && is_array( $products )
			&& array_column( $products, 'quantity' ) === array_column( $allocation, 'qty' ) ) {
			$order->update_meta_data( $key, self::sign_allocation( $order->get_id(), $snapshot['label'], $allocation ) );
		}
	}

	public static function queue_saved_shipment( WC_Order $order, $confirmed_cancellation = false ) {
		if ( ! self::eligible( $order ) || ( is_callable( [ $order, 'get_last_save_error' ] ) && $order->get_last_save_error() ) ) {
			return;
		}

		$snapshot = self::snapshot( $order );
		if ( 'ghtk' !== $snapshot['provider'] || ! ( self::confirmed_active( $snapshot ) || self::confirmed_closed( $snapshot ) ) ) {
			return;
		}

		$proof = [];
		if ( $confirmed_cancellation && self::confirmed_closed( $snapshot ) ) {
			// Woo can persist terminal status even if one order metadata insert fails.
			// Also queue a signed fallback only when the terminal snapshot can be re-read.
			try {
				$saved_order = new WC_Order( $order->get_id() );
				$saved_order->read_meta_data( true );
				$saved = self::snapshot( $saved_order );
				if ( self::fingerprint( $saved ) === self::fingerprint( $snapshot ) && self::confirmed_closed( $saved ) ) {
					$proof = self::cancellation_signatures( $order->get_id(), $saved );
				}
			} catch ( Throwable $exception ) {
				self::warn( $order->get_id(), 'Unable to re-read GHTK cancellation evidence for the fulfillment job.' );
			}
		}
		self::queue( $order->get_id(), self::fingerprint( $snapshot ), 0, $proof );
	}

	private static function queue( $order_id, $fingerprint, $attempt, $proof ) {
		try {
			$args = [ $order_id, $fingerprint, $attempt, $proof ];
			$when = time() + ( $attempt ? 10 * $attempt : 0 );
			if ( ! as_schedule_single_action( $when, self::ACTION, $args, self::GROUP, true )
				&& ! as_has_scheduled_action( self::ACTION, $args, self::GROUP ) ) {
				self::warn( $order_id, 'Unable to schedule the GHTK fulfillment projection.' );
			}
		} catch ( Throwable $exception ) {
			self::warn( $order_id, 'Unable to schedule the GHTK fulfillment projection.' );
		}
	}

	public function reconcile( $order_id, $fingerprint, $attempt, $proof = [] ) {
		if ( ! self::is_enabled() || ! self::eligible( wc_get_order( $order_id ) ) ) {
			return;
		}

		$locked = false;
		try {
			$locked = ! isset( $this->native_locks[ $order_id ] ) && self::acquire( $order_id );
			if ( ! $locked ) {
				throw new RuntimeException( 'Order fulfillment lock is busy.' );
			}

			$order = new WC_Order( $order_id );
			$order->read_meta_data( true );
			if ( self::eligible( $order ) ) {
				$this->project( $order, $fingerprint, $proof );
			}
		} catch ( Throwable $exception ) {
			self::warn( $order_id, 'GHTK fulfillment synchronization could not finish.' );
			if ( $attempt < 3 ) {
				self::queue( $order_id, $fingerprint, $attempt + 1, $proof );
			}
		} finally {
			$this->writing = null;
			if ( $locked ) {
				self::release( $order_id );
			}
		}
	}

	private function project( WC_Order $order, $fingerprint, $proof ) {
		$snapshot = self::snapshot( $order );
		$rows = self::rows( $order->get_id() );
		$cancelled = array_filter( $rows, function ( Fulfillment $row ) use ( $order, $snapshot, $proof ) {
			return $this->can_remove( $order, $row, $snapshot, $proof );
		} );
		if ( count( $cancelled ) > 1 ) {
			throw new RuntimeException( 'More than one native fulfillment matches verified cancellation evidence.' );
		}

		foreach ( $cancelled as $index => $row ) {
			$this->writing = $row;
			$id = $row->get_id();
			$row->delete();
			$this->writing = null;
			if ( ! ( new Fulfillment( $id ) )->get_date_deleted() ) {
				throw new RuntimeException( 'The confirmed GHTK fulfillment was not removed.' );
			}
			unset( $rows[ $index ] );
		}

		if ( ! hash_equals( self::fingerprint( $snapshot ), $fingerprint ) || ! self::confirmed_active( $snapshot ) ) {
			return;
		}

		$row = reset( $rows );
		$owned = $row && self::matches( $row, $snapshot );
		$allocation = self::physical_allocation( $order );
		$signature = $order->get_meta( self::allocation_key( $snapshot['label'] ), true );
		if ( ! $allocation || ! is_string( $signature ) || ! hash_equals( self::sign_allocation( $order->get_id(), $snapshot['label'], $allocation ), $signature )
			|| count( $rows ) > 1 || ( $row && ! $owned ) ) {
			return;
		}
		$items = array_map( static function ( $line ) {
			return [ 'item_id' => $line['item_id'], 'qty' => $line['qty'] ];
		}, $allocation );
		if ( $row && $row->get_items() !== $items ) {
			return;
		}

		$status = ( $row && $row->get_is_fulfilled() ) || in_array( $snapshot['status'], [ '3', '4', '5', '6' ], true ) ? 'fulfilled' : 'unfulfilled';
		if ( $row && $status === $row->get_status() && $row->is_locked() ) {
			return;
		}

		$creating = ! $row;
		if ( $creating ) {
			$row = new Fulfillment();
			$row->set_entity_type( WC_Order::class );
			$row->set_entity_id( (string) $order->get_id() );
			$row->set_items( $items );
			$row->set_shipment_provider( 'ghtk' );
			$row->set_tracking_number( $snapshot['label'] );
			$url = Yoohw_Vietnam_Store_Tools_Shipment_Tracking::build_tracking_url( 'ghtk', $snapshot['label'] );
			if ( '' !== $url ) {
				$row->set_tracking_url( $url );
			}
			$row->update_meta_data( self::OWNER_KEY, $snapshot['id'] );
		}

		$row->set_locked( true, __( 'Manage this fulfillment through VST GHTK.', 'yoohw-vietnam-store-tools' ) );
		$row->set_status( $status );
		$this->writing = $row;
		try {
			$saved = new Fulfillment( $row->save() );
			if ( ! self::complete_row( $saved, $snapshot, $items, $status ) ) {
				throw new RuntimeException( 'The GHTK fulfillment was not fully saved.' );
			}
		} catch ( Throwable $exception ) {
			// Woo inserts the native row before its metadata. Roll back only the new
			// incomplete row allocated by this call, while the order lock is held.
			if ( $creating && $row->get_id() ) {
				$partial = new Fulfillment( $row->get_id() );
				if ( WC_Order::class === $partial->get_entity_type() && (int) $partial->get_entity_id() === $order->get_id()
					&& ! $partial->get_date_deleted() && ! self::complete_row( $partial, $snapshot, $items, $status ) ) {
					$this->writing = $partial;
					$partial->delete();
				}
			}
			throw $exception;
		} finally {
			$this->writing = null;
		}
	}

	private static function complete_row( Fulfillment $row, $snapshot, $items, $status ) {
		return self::matches( $row, $snapshot ) && $row->get_items() === $items && $status === $row->get_status() && $row->is_locked();
	}

	private static function snapshot( WC_Order $order ) {
		$shipping = Yoohw_Vietnam_Store_Tools_Shipping::class;
		$identity = Yoohw_Vietnam_Store_Tools_Shipment_Identity::class;
		$provider = (string) $order->get_meta( $shipping::META_PROVIDER, true );
		$label = (string) $order->get_meta( $shipping::META_LABEL_ID, true );
		$id = (string) $order->get_meta( $identity::META_CURRENT_ID, true );
		$legacy = 'legacy:' . $order->get_id();
		$previous = (string) $order->get_meta( $identity::META_LEGACY_ID, true );
		$raw = json_decode( (string) $order->get_meta( $shipping::META_RAW_RESPONSE, true ), true );

		return [
			'id' => $id ?: $legacy,
			'legacy' => $id && $id === $previous ? $legacy : '',
			'closed' => (string) $order->get_meta( $identity::META_CLOSED_ID, true ),
			'provider' => $provider,
			'label' => $label,
			'status' => (string) $order->get_meta( $shipping::META_STATUS_ID, true ),
			'tracking' => (string) $order->get_meta( $shipping::META_TRACKING_CODE, true ),
			'raw' => $raw,
		];
	}

	private static function fingerprint( $snapshot ) {
		// The Internal tracking hook can materialize the UUID just after create.
		// The first waybill keeps the same fingerprint through that alias transition.
		$snapshot['id'] = $snapshot['legacy'] ?: $snapshot['id'];
		unset( $snapshot['legacy'] );
		return hash( 'sha256', wp_json_encode( $snapshot ) );
	}

	private static function confirmed_active( $snapshot ) {
		$raw = $snapshot['raw'];
		$source = $raw['action'] ?? '';
		$evidence = $raw['response']['order'] ?? [];
		$create = '' === $source && ! empty( $raw['request']['order']['id'] );
		$label = $create ? ( $evidence['label'] ?? '' ) : ( $evidence['label_id'] ?? '' );
		$status = $create ? ( $evidence['status_id'] ?? '' ) : ( $evidence['status'] ?? '' );

		return 'ghtk' === $snapshot['provider'] && '' !== $snapshot['label']
			&& $snapshot['tracking'] === $snapshot['label'] && $snapshot['id'] !== $snapshot['closed']
			&& ( $create || 'sync' === $source ) && true === ( $raw['response']['success'] ?? false )
			&& $label === $snapshot['label'] && preg_match( '/^[1-9][0-9]*$/D', $snapshot['status'] )
			&& (string) $status === $snapshot['status'];
	}

	private static function confirmed_closed( $snapshot ) {
		$raw = $snapshot['raw'];
		return 'ghtk' === $snapshot['provider'] && '-1' === $snapshot['status'] && wp_is_uuid( $snapshot['id'], 4 )
			&& $snapshot['id'] === $snapshot['closed'] && '' !== $snapshot['label'] && $snapshot['label'] === $snapshot['tracking']
			&& 'sync' === ( $raw['action'] ?? '' ) && true === ( $raw['response']['success'] ?? false )
			&& $snapshot['label'] === ( $raw['response']['order']['label_id'] ?? '' )
			&& in_array( $raw['response']['order']['status'] ?? null, [ -1, '-1' ], true );
	}

	private function can_remove( WC_Order $order, Fulfillment $row, $snapshot, $fallback ) {
		$owner = (string) $row->get_meta( self::OWNER_KEY, true );
		$label = $row->get_tracking_number();
		if ( '' === $owner || ! $label || 'ghtk' !== $row->get_shipment_provider() ) {
			return false;
		}

		$proof = $order->get_meta( self::proof_key( $owner, $label ), true );
		if ( ! self::valid_proof( $order->get_id(), $owner, $label, $proof ) ) {
			$proof = $fallback[ $owner ] ?? [];
		}
		if ( ! self::valid_proof( $order->get_id(), $owner, $label, $proof ) ) {
			return false;
		}

		if ( $label !== $snapshot['label'] ) {
			return true;
		}
		if ( $proof[0] === $snapshot['id'] ) {
			return self::confirmed_closed( $snapshot );
		}
		return wp_is_uuid( $snapshot['id'], 4 );
	}

	private static function cancellation_signatures( $order_id, $snapshot ) {
		$owners = array_filter( [ $snapshot['id'], $snapshot['legacy'] ] );
		$proof = [];
		foreach ( $owners as $owner ) {
			$proof[ $owner ] = [ $snapshot['id'], self::sign_cancellation( $order_id, $owner, $snapshot['label'], $snapshot['id'] ) ];
		}
		return $proof;
	}

	private static function valid_proof( $order_id, $owner, $label, $proof ) {
		return is_array( $proof ) && wp_is_uuid( $proof[0] ?? '', 4 ) && is_string( $proof[1] ?? null )
			&& hash_equals( self::sign_cancellation( $order_id, $owner, $label, $proof[0] ), $proof[1] );
	}

	private static function matches( Fulfillment $row, $snapshot ) {
		$owner = $row->get_meta( self::OWNER_KEY, true );
		return 'ghtk' === $row->get_shipment_provider() && $snapshot['label'] === $row->get_tracking_number()
			&& '' !== $owner && ( $snapshot['id'] === $owner || $snapshot['legacy'] === $owner );
	}

	private static function proof_key( $owner, $label ) {
		return self::PROOF_PREFIX . hash( 'sha256', wp_json_encode( [ $owner, $label ] ) );
	}

	private static function sign_cancellation( $order_id, $owner, $label, $shipment_id ) {
		return hash_hmac( 'sha256', wp_json_encode( [ self::PROOF_PREFIX, get_current_blog_id(), $order_id, $owner, $label, $shipment_id ] ), wp_salt( 'auth' ) );
	}

	private static function allocation_key( $label ) {
		return self::ALLOCATION_PREFIX . hash( 'sha256', $label );
	}

	private static function sign_allocation( $order_id, $label, $items ) {
		return hash_hmac( 'sha256', wp_json_encode( [ self::ALLOCATION_PREFIX, get_current_blog_id(), $order_id, $label, $items ] ), wp_salt( 'auth' ) );
	}

	private static function physical_allocation( WC_Order $order ) {
		$items = [];
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$quantity = $item->get_quantity();
			if ( ! $product || $product->is_virtual() || $quantity < 1 || (float) (int) $quantity !== (float) $quantity ) {
				return [];
			}
			$items[] = [
				'item_id' => $item->get_id(),
				'qty' => (int) $quantity,
				'product' => $item->get_product_id(),
				'variation' => $item->get_variation_id(),
				'sku' => $product->get_sku(),
			];
		}
		return $order->get_refunds() ? [] : $items;
	}

	public function guard_change( Fulfillment $row ) {
		if ( $row === $this->writing ) {
			return $row;
		}

		$saved = $row->get_id() ? new Fulfillment( $row->get_id() ) : null;
		if ( $row->get_meta( self::OWNER_KEY, true ) || ( $saved && $saved->get_meta( self::OWNER_KEY, true ) ) ) {
			throw new FulfillmentException( esc_html__( 'Manage this fulfillment through VST GHTK.', 'yoohw-vietnam-store-tools' ) );
		}
		return $row;
	}

	public function guard_create( Fulfillment $row ) {
		$this->guard_change( $row );
		if ( $row === $this->writing || ! self::is_enabled() || ! self::eligible( $row->get_order() ) ) {
			return $row;
		}

		$order_id = (int) $row->get_entity_id();
		if ( isset( $this->native_locks[ $order_id ] ) || ! self::acquire( $order_id ) ) {
			throw new FulfillmentException( esc_html__( 'Another fulfillment update is in progress. Try again.', 'yoohw-vietnam-store-tools' ) );
		}

		try {
			foreach ( self::rows( $order_id ) as $existing ) {
				if ( $existing->get_meta( self::OWNER_KEY, true ) ) {
					throw new FulfillmentException( esc_html__( 'Manage this fulfillment through VST GHTK.', 'yoohw-vietnam-store-tools' ) );
				}
			}
		} catch ( Throwable $exception ) {
			self::release( $order_id );
			throw $exception;
		}

		if ( ! $this->native_locks ) {
			add_action( 'shutdown', [ $this, 'release_native_locks' ] );
		}
		$this->native_locks[ $order_id ] = $row;
		return $row;
	}

	public function release_native_create( Fulfillment $row ) {
		$order_id = (int) $row->get_entity_id();
		if ( ( $this->native_locks[ $order_id ] ?? null ) === $row ) {
			unset( $this->native_locks[ $order_id ] );
			self::release( $order_id );
		}
	}

	public function release_native_locks() {
		foreach ( array_keys( $this->native_locks ) as $order_id ) {
			self::release( $order_id );
		}
		$this->native_locks = [];
	}

	private static function rows( $order_id ) {
		global $wpdb;
		$rows = WC_Data_Store::load( 'order-fulfillment' )->read_fulfillments( WC_Order::class, (string) $order_id );
		if ( $wpdb->last_error ) {
			throw new RuntimeException( 'Unable to read WooCommerce fulfillments.' );
		}
		return $rows;
	}

	private static function lock_name( $order_id ) {
		global $wpdb;
		return 'vst-ghtk-' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix . ':' . (int) $order_id ), 0, 50 );
	}

	private static function acquire( $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-scoped lock cannot use an object cache.
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name( $order_id ) ) );
	}

	private static function release( $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the same connection-scoped lock.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $order_id ) ) );
	}

	private static function warn( $order_id, $message ) {
		wc_get_logger()->warning( $message, [ 'source' => 'yoohw-vst-ghtk-fulfillments', 'order_id' => $order_id ] );
	}
}
