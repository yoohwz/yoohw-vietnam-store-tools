<?php
/**
 * Explicit, single-host staging projection for the VST-115 GHTK pilot.
 * Load only from a staging MU plugin using the synthetic GHTK connection.
 * To enable automatic mode, set VST_120_AUTO_START (UTC epoch) and
 * VST_120_EXISTING_ORDER_MAX (highest existing order ID) at cutover. Keep both
 * values fixed. Automatic reconciliation and the manual smoke share the local
 * VST_115_LOCAL_LOCK_FILE, but use different fulfillment ownership markers.
 */

use Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment;
use Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentException;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VST_GHTK_Fulfillments_Pilot {
	const ORDER_MARKER = '_vst_115_synthetic_order';
	const SHIPMENT_KEY = '_vst_115_shipment_id';
	const AUTO_SHIPMENT_KEY = '_vst_120_shipment_id';

	private static $projecting_order = 0;
	private static $lock_held = false;
	private static $pending_orders = [];

	public static function register() {
		add_filter( 'pre_http_request', [ __CLASS__, 'block_ghtk_http' ], PHP_INT_MAX - 1, 3 );
		foreach ( [ 'create', 'update', 'delete' ] as $action ) {
			add_filter( 'woocommerce_fulfillment_before_' . $action, [ __CLASS__, 'guard_native_write' ] );
		}
		foreach ( [ 'create_shipment', 'sync_shipment', 'cancel_shipment', 'save_manual_shipment' ] as $action ) {
			add_action( 'admin_post_yoohw_vietnam_store_tools_' . $action, [ __CLASS__, 'guard_carrier_admin_write' ], 0 );
		}
		if ( defined( 'VST_120_AUTO_START' ) ) {
			add_action( 'woocommerce_after_order_object_save', [ __CLASS__, 'queue_saved_order' ] );
			add_action( 'shutdown', [ __CLASS__, 'project_saved_orders' ], PHP_INT_MAX );
		}
	}

	public static function block_ghtk_http( $preempt, $request, $url ) {
		if ( 'staging' === wp_get_environment_type() && ( defined( 'VST_115_CUTOFF' ) || defined( 'VST_120_AUTO_START' ) )
			&& in_array( wp_parse_url( $url, PHP_URL_HOST ), [ 'services-staging.ghtklab.com', 'services.giaohangtietkiem.vn' ], true ) ) {
			return new WP_Error( 'vst115_ghtk_http_blocked', 'The VST-115 fixture only allows simulated GHTK responses.' );
		}

		return $preempt;
	}

	public static function guard_carrier_admin_write() {
		if ( ! function_exists( 'wc_get_order' ) || ! class_exists( 'Yoohw_Vietnam_Store_Tools_Request_Security' ) ) {
			return;
		}

		$order_id = absint( Yoohw_Vietnam_Store_Tools_Request_Security::get_post_text( 'order_id' ) );
		if ( self::is_pilot_order( wc_get_order( $order_id ) ) ) {
			wp_die( 'Run the serialized VST-115 smoke test for this synthetic order.', '', [ 'response' => 403 ] );
		}
	}

	public static function guard_native_write( Fulfillment $fulfillment ) {
		$order = $fulfillment->get_order();
		if ( $order && (int) $order->get_id() === self::$projecting_order ) {
			return $fulfillment;
		}
		if ( self::is_pilot_order( $order ) ) {
			throw new FulfillmentException( 'The VST-115 staging order is managed by the GHTK projection.' );
		}
		if ( 'staging' === wp_get_environment_type() && defined( 'VST_120_AUTO_START' ) ) {
			$saved = $fulfillment->get_id() ? new Fulfillment( $fulfillment->get_id() ) : null;
			if ( $fulfillment->get_meta( self::AUTO_SHIPMENT_KEY, true ) || ( $saved && $saved->get_meta( self::AUTO_SHIPMENT_KEY, true ) ) ) {
				throw new FulfillmentException( 'This staging fulfillment is managed by the GHTK projection.' );
			}
		}

		return $fulfillment;
	}

	private static function is_pilot_order( $order ) {
		if ( ! defined( 'VST_115_CUTOFF' ) || ! is_int( VST_115_CUTOFF ) || VST_115_CUTOFF <= 0
			|| 'staging' !== wp_get_environment_type() || ! defined( 'WC_VERSION' ) || '11.4.1' !== WC_VERSION
			|| ! $order instanceof WC_Order || 'yes' !== $order->get_meta( self::ORDER_MARKER, true ) ) {
			return false;
		}

		$created = $order->get_date_created();
		return $created && $created->getTimestamp() > VST_115_CUTOFF;
	}

	private static function is_automatic_order( $order ) {
		if ( ! defined( 'VST_120_AUTO_START' ) || ! is_int( VST_120_AUTO_START ) || VST_120_AUTO_START <= 0 || VST_120_AUTO_START >= time()
			|| ! defined( 'VST_120_EXISTING_ORDER_MAX' ) || ! is_int( VST_120_EXISTING_ORDER_MAX ) || VST_120_EXISTING_ORDER_MAX < 0
			|| ! $order instanceof WC_Order || $order->get_id() <= VST_120_EXISTING_ORDER_MAX
			|| 'yes' === $order->get_meta( self::ORDER_MARKER, true ) ) {
			return false;
		}

		$created = $order->get_date_created();
		return $created && $created->getTimestamp() > VST_120_AUTO_START;
	}

	public static function queue_saved_order( $order ) {
		if ( self::is_automatic_order( $order ) && 'staging' === wp_get_environment_type()
			&& class_exists( 'Yoohw_Vietnam_Store_Tools_Shipment_Identity' ) && class_exists( 'Yoohw_Vietnam_Store_Tools_Shipping' )
			&& (int) $order->get_id() !== self::$projecting_order
			&& 'ghtk' === $order->get_meta( Yoohw_Vietnam_Store_Tools_Shipping::META_PROVIDER, true ) ) {
			$order_id = $order->get_id();
			self::$pending_orders[ $order_id ] = self::$pending_orders[ $order_id ] ?? [];
			if ( '-1' === $order->get_meta( Yoohw_Vietnam_Store_Tools_Shipping::META_STATUS_ID, true ) ) {
				$current = Yoohw_Vietnam_Store_Tools_Shipment_Identity::get_current_shipment( $order );
				$proof = self::cancellation_proof( $order, $current );
				if ( $proof ) {
					self::$pending_orders[ $order_id ][ $current['id'] ] = $proof;
				}
			}
		}
	}

	public static function project_saved_orders() {
		// Replacement saves the carrier snapshot and the new identity separately.
		// Read the final snapshot at shutdown, with only one projection per order.
		$pending = self::$pending_orders;
		self::$pending_orders = [];
		foreach ( $pending as $order_id => $cancelled ) {
			try {
				self::require_staging();
				self::with_lock( static function () use ( $order_id, $cancelled ) {
					$order = new WC_Order( $order_id );
					$order->read_meta_data( true );
					if ( ! self::is_automatic_order( $order ) ) {
						return;
					}
					$current = Yoohw_Vietnam_Store_Tools_Shipment_Identity::get_current_shipment( $order );
					self::$projecting_order = (int) $order_id;
					try {
						// A successor may replace the saved carrier response before shutdown.
						// Use only the predecessor's already-verified cancellation for its own row.
						foreach ( $cancelled as $proof ) {
							$rows = WC_Data_Store::load( 'order-fulfillment' )->read_fulfillments( WC_Order::class, (string) $order_id );
							self::delete_owned_row( self::matching_rows( $rows, self::AUTO_SHIPMENT_KEY, $proof['ids'], $proof['label'] ) );
						}
						$current_cancel = $cancelled[ $current['id'] ] ?? [];
						if ( 'ghtk' === $order->get_meta( Yoohw_Vietnam_Store_Tools_Shipping::META_PROVIDER, true )
							&& ( $current_cancel['label'] ?? null ) !== $current['data']['label_id'] ) {
							self::project_current( $order, $current['id'], self::AUTO_SHIPMENT_KEY );
						}
					} finally {
						self::$projecting_order = 0;
					}
				}, LOCK_EX );
			} catch ( Throwable $exception ) {
				wc_get_logger()->warning( $exception->getMessage(), [ 'source' => 'vst-ghtk-fulfillments-pilot', 'order_id' => $order_id ] );
			}
		}
	}

	/**
	 * The synthetic carrier driver and projection share one lock on this staging host.
	 */
	public static function run_serially( callable $operation ) {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! current_user_can( 'manage_woocommerce' ) ) {
			throw new RuntimeException( 'Run the GHTK pilot only from an authorized, network-isolated staging CLI.' );
		}

		if ( ! defined( 'VST_115_CUTOFF' ) || ! is_int( VST_115_CUTOFF ) || VST_115_CUTOFF <= 0 || VST_115_CUTOFF >= time() ) {
			throw new RuntimeException( 'Set the staging cutoff and enable the verified WooCommerce Fulfillments version first.' );
		}
		self::require_staging();
		return self::with_lock( $operation );
	}

	private static function require_staging() {
		if ( ! defined( 'VST_115_LOCAL_LOCK_FILE' ) || 'staging' !== wp_get_environment_type()
			|| ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL
			|| ! class_exists( 'Yoohw_Vietnam_Store_Tools_Internal' ) || ! class_exists( 'Yoohw_Vietnam_Store_Tools_Shipment_Identity' )
			|| ! class_exists( 'Yoohw_Vietnam_Store_Tools_Shipping' )
			|| ! defined( 'WC_VERSION' ) || '11.4.1' !== WC_VERSION || ! FeaturesUtil::feature_is_enabled( 'fulfillments' ) ) {
			throw new RuntimeException( 'The GHTK projection requires the verified WooCommerce version and isolated staging configuration.' );
		}
		$settings = Yoohw_Vietnam_Store_Tools_Internal::get_ghtk_connection_settings();
		if ( 'staging' !== $settings['environment'] || 'vst115-synthetic-only' !== $settings['api_token']
			|| 'https://services-staging.ghtklab.com' !== $settings['base_url'] ) {
			throw new RuntimeException( 'The GHTK pilot requires synthetic staging configuration.' );
		}
	}

	private static function with_lock( callable $operation, $lock_mode = LOCK_EX | LOCK_NB ) {
		if ( self::$lock_held ) {
			return $operation();
		}

		$lock = fopen( VST_115_LOCAL_LOCK_FILE, 'c' );
		if ( false === $lock ) {
			throw new RuntimeException( 'Could not open the local staging lock.' );
		}

		try {
			if ( ! flock( $lock, $lock_mode ) ) {
				throw new RuntimeException( 'A GHTK pilot operation is already running.' );
			}
			self::$lock_held = true;
			return $operation();
		} finally {
			self::$lock_held = false;
			fclose( $lock );
		}
	}

	/**
	 * Re-read confirmed state. This method never calls GHTK.
	 */
	public static function project( $order_id, $expected_shipment_id ) {
		return self::run_serially(
			static function () use ( $order_id, $expected_shipment_id ) {
				$order = wc_get_order( $order_id );
				if ( ! self::is_pilot_order( $order ) || ! current_user_can( 'edit_shop_order', $order_id ) ) {
					throw new RuntimeException( 'The GHTK projection requires an authorized CLI operator and a new VST-115 staging order.' );
				}

				try {
					return self::project_current( $order, $expected_shipment_id, self::SHIPMENT_KEY );
				} finally {
					self::$projecting_order = 0;
				}
			}
		);
	}

	private static function project_current( WC_Order $order, $expected_shipment_id, $shipment_key ) {
		$order_id = $order->get_id();
		$order->read_meta_data( true );
		$current = Yoohw_Vietnam_Store_Tools_Shipment_Identity::get_current_shipment( $order );
		$data    = $current['data'];
		$label   = (string) $order->get_meta( Yoohw_Vietnam_Store_Tools_Shipping::META_LABEL_ID, true );
		$raw     = json_decode( (string) $order->get_meta( Yoohw_Vietnam_Store_Tools_Shipping::META_RAW_RESPONSE, true ), true );

		$legacy = 'legacy:' . $order_id;
		$is_automatic = self::AUTO_SHIPMENT_KEY === $shipment_key;
		$is_current_id = wp_is_uuid( $expected_shipment_id, 4 ) || ( $is_automatic && $legacy === $expected_shipment_id );
		$action = $raw['action'] ?? '';
		// The installed Internal connector stores the original request on create without an action key.
		$is_create = '' === $action && ! empty( $raw['request']['order']['id'] );
		if ( ! $is_current_id || $expected_shipment_id !== $current['id']
			|| 'ghtk' !== $data['provider'] || '' === $label || $label !== $data['tracking_code']
			|| true !== ( $raw['response']['success'] ?? false ) || ( ! $is_create && 'sync' !== $action ) ) {
			throw new RuntimeException( 'The current GHTK shipment does not match the requested identity.' );
		}

		$store = WC_Data_Store::load( 'order-fulfillment' );
		$rows  = $store->read_fulfillments( WC_Order::class, (string) $order_id );
		$ids   = $is_automatic ? self::shipment_ids( $order, $expected_shipment_id ) : [ $expected_shipment_id ];
		$owned = self::matching_rows( $rows, $shipment_key, $ids, $label );
		$row = $owned[0] ?? null;
		if ( count( $owned ) > 1 || ( count( $rows ) !== count( $owned ) && ( ! $is_automatic || ! $current['closed'] ) ) ) {
			throw new RuntimeException( 'The order has a different WooCommerce fulfillment.' );
		}

		self::$projecting_order = (int) $order_id;
		if ( $current['closed'] ) {
			if ( ! self::cancellation_proof( $order, $current ) ) {
				throw new RuntimeException( 'The current GHTK cancellation has not been confirmed.' );
			}
			return self::delete_owned_row( $owned );
		}

		$evidence         = $raw['response']['order'] ?? [];
		$confirmed_label  = $evidence['label_id'] ?? $evidence['label'] ?? '';
		$confirmed_status = (string) ( $evidence['status'] ?? $evidence['status_id'] ?? '' );
		if ( $label !== $confirmed_label || '' === $confirmed_status || $confirmed_status !== $data['status_id']
			|| in_array( $confirmed_status, [ '-1', 'cancelled' ], true ) ) {
			throw new RuntimeException( 'The saved GHTK response does not confirm the active label and status.' );
		}

		$items = self::physical_items( $order );
		// GHTK 1, 2 and 12 are pre-pickup. Keep an already dispatched parcel fulfilled.
		$status = ( $row && $row->get_is_fulfilled() ) || in_array( $confirmed_status, [ '3', '4', '5', '6' ], true )
			? 'fulfilled' : 'unfulfilled';

		if ( $row ) {
			if ( $row->get_items() !== $items ) {
				throw new RuntimeException( 'The staging order item allocation changed after the GHTK shipment was linked.' );
			}
			if ( $status === $row->get_status() ) {
				return $row->get_id();
			}
		} else {
			$row = new Fulfillment();
			$row->set_entity_type( WC_Order::class );
			$row->set_entity_id( (string) $order_id );
			$row->set_items( $items );
			$row->set_shipment_provider( 'ghtk' );
			$row->set_tracking_number( $label );
			$url = Yoohw_Vietnam_Store_Tools_Shipment_Tracking::build_tracking_url( 'ghtk', $label );
			if ( '' !== $url ) {
				$row->set_tracking_url( $url );
			}
			$row->update_meta_data( $shipment_key, $expected_shipment_id );
			$row->set_locked( true, 'Manage this staging shipment through VST GHTK.' );
		}

		$row->set_status( $status );
		$id    = $row->save();
		$saved = new Fulfillment( $id );
		if ( $status !== $saved->get_status() || ! in_array( $saved->get_meta( $shipment_key, true ), $ids, true )
			|| $label !== $saved->get_tracking_number() || $items !== $saved->get_items() || ! $saved->is_locked() ) {
			throw new RuntimeException( 'WooCommerce did not persist the complete GHTK fulfillment.' );
		}
		return $id;
	}

	private static function cancellation_proof( WC_Order $order, $current ) {
		$data  = $current['data'];
		$label = (string) $order->get_meta( Yoohw_Vietnam_Store_Tools_Shipping::META_LABEL_ID, true );
		$raw   = json_decode( (string) $order->get_meta( Yoohw_Vietnam_Store_Tools_Shipping::META_RAW_RESPONSE, true ), true );
		if ( ! $current['closed'] || ! wp_is_uuid( $current['id'], 4 ) || '-1' !== $data['status_id'] || 'ghtk' !== $data['provider']
			|| '' === $label || $label !== $data['tracking_code']
			|| $current['id'] !== $order->get_meta( Yoohw_Vietnam_Store_Tools_Shipment_Identity::META_CLOSED_ID, true )
			|| 'sync' !== ( $raw['action'] ?? '' ) || true !== ( $raw['response']['success'] ?? false )
			|| $label !== ( $raw['response']['order']['label_id'] ?? '' )
			|| ! in_array( $raw['response']['order']['status'] ?? null, [ -1, '-1' ], true ) ) {
			return null;
		}
		return [ 'ids' => self::shipment_ids( $order, $current['id'] ), 'label' => $label ];
	}

	private static function shipment_ids( WC_Order $order, $shipment_id ) {
		$ids = [ $shipment_id ];
		// Reuse a provisional row only when VST has bound its ID to the durable UUID.
		if ( $shipment_id === $order->get_meta( Yoohw_Vietnam_Store_Tools_Shipment_Identity::META_LEGACY_ID, true ) ) {
			$ids[] = 'legacy:' . $order->get_id();
		}
		return $ids;
	}

	private static function matching_rows( $rows, $shipment_key, $ids, $label ) {
		return array_values( array_filter( $rows, static function ( Fulfillment $row ) use ( $ids, $shipment_key, $label ) {
			return in_array( $row->get_meta( $shipment_key, true ), $ids, true )
				&& $label === $row->get_tracking_number() && 'ghtk' === $row->get_shipment_provider();
		} ) );
	}

	private static function delete_owned_row( $owned ) {
		if ( count( $owned ) > 1 ) {
			throw new RuntimeException( 'More than one native fulfillment matches the cancelled shipment.' );
		}
		if ( ! $owned ) {
			return 0;
		}
		$row = $owned[0];
		$id  = $row->get_id();
		$row->delete();
		if ( ! ( new Fulfillment( $id ) )->get_date_deleted() ) {
			throw new RuntimeException( 'WooCommerce did not remove the GHTK fulfillment.' );
		}
		return $id;
	}

	private static function physical_items( WC_Order $order ) {
		$items = [];
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			if ( ! $product || $product->is_virtual() || $item->get_quantity() < 1 ) {
				throw new RuntimeException( 'The GHTK pilot requires a full physical shipment.' );
			}
			$items[] = [ 'item_id' => $item->get_id(), 'qty' => $item->get_quantity() ];
		}

		if ( ! $items || $order->get_refunds() ) {
			throw new RuntimeException( 'The GHTK pilot requires a nonempty, unrefunded order.' );
		}

		return $items;
	}
}

VST_GHTK_Fulfillments_Pilot::register();
