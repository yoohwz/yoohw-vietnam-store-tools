<?php
/**
 * Explicit, single-host staging projection for the VST-115 GHTK pilot.
 * Load only from a staging MU plugin. Run the projection through WP-CLI.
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

	private static $projecting = false;

	public static function register() {
		foreach ( [ 'create', 'update', 'delete' ] as $action ) {
			add_filter( 'woocommerce_fulfillment_before_' . $action, [ __CLASS__, 'guard_native_write' ] );
		}
	}

	public static function guard_native_write( Fulfillment $fulfillment ) {
		if ( ! self::$projecting && self::is_pilot_order( $fulfillment->get_order() ) ) {
			throw new FulfillmentException( 'The VST-115 staging order is managed by the GHTK projection.' );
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

	/**
	 * Re-read confirmed state. The command never calls GHTK or mutates an order's carrier data.
	 */
	public static function project( $order_id, $expected_shipment_id ) {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'VST_115_LOCAL_LOCK_FILE' )
			|| ! self::is_pilot_order( wc_get_order( $order_id ) )
			|| ! FeaturesUtil::feature_is_enabled( 'fulfillments' )
			|| ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_shop_order', $order_id ) ) {
			throw new RuntimeException( 'The GHTK projection requires an authorized CLI operator and a new VST-115 staging order.' );
		}

		$lock = fopen( VST_115_LOCAL_LOCK_FILE, 'c' );
		if ( false === $lock ) {
			throw new RuntimeException( 'Could not open the local staging lock.' );
		}

		try {
			if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
				throw new RuntimeException( 'A GHTK pilot projection is already running.' );
			}
			return self::project_current( $order_id, $expected_shipment_id );
		} finally {
			self::$projecting = false;
			fclose( $lock );
		}
	}

	private static function project_current( $order_id, $expected_shipment_id ) {
		$order = wc_get_order( $order_id );
		if ( ! self::is_pilot_order( $order ) ) {
			throw new RuntimeException( 'The staging order is no longer eligible.' );
		}

		$order->read_meta_data( true );
		$current = Yoohw_Vietnam_Store_Tools_Shipment_Identity::get_current_shipment( $order );
		$data    = $current['data'];
		$label   = (string) $order->get_meta( Yoohw_Vietnam_Store_Tools_Shipping::META_LABEL_ID, true );
		$raw     = json_decode( (string) $order->get_meta( Yoohw_Vietnam_Store_Tools_Shipping::META_RAW_RESPONSE, true ), true );

		if ( ! wp_is_uuid( $expected_shipment_id, 4 ) || $expected_shipment_id !== $current['id']
			|| 'ghtk' !== $data['provider'] || '' === $label || $label !== $data['tracking_code']
			|| true !== ( $raw['response']['success'] ?? false ) ) {
			throw new RuntimeException( 'The current GHTK shipment does not match the requested identity.' );
		}

		$store = WC_Data_Store::load( 'order-fulfillment' );
		$rows  = $store->read_fulfillments( WC_Order::class, (string) $order_id );
		$row   = $rows[0] ?? null;
		if ( count( $rows ) > 1 || ( $row && ( $expected_shipment_id !== $row->get_meta( self::SHIPMENT_KEY, true )
			|| $label !== $row->get_tracking_number() || 'ghtk' !== $row->get_shipment_provider() ) ) ) {
			throw new RuntimeException( 'The order has a different WooCommerce fulfillment.' );
		}

		self::$projecting = true;
		if ( $current['closed'] ) {
			if ( $expected_shipment_id !== $order->get_meta( Yoohw_Vietnam_Store_Tools_Shipment_Identity::META_CLOSED_ID, true )
				|| 'cancel' !== ( $raw['action'] ?? '' ) ) {
				throw new RuntimeException( 'The current GHTK cancellation has not been confirmed.' );
			}

			if ( $row ) {
				$id = $row->get_id();
				$row->delete();
				if ( ! ( new Fulfillment( $id ) )->get_date_deleted() ) {
					throw new RuntimeException( 'WooCommerce did not remove the GHTK fulfillment.' );
				}
				return $id;
			}
			return 0;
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
			$row->update_meta_data( self::SHIPMENT_KEY, $expected_shipment_id );
			$row->set_locked( true, 'Manage this staging shipment through VST GHTK.' );
		}

		$row->set_status( $status );
		$id    = $row->save();
		$saved = new Fulfillment( $id );
		if ( $status !== $saved->get_status() || $expected_shipment_id !== $saved->get_meta( self::SHIPMENT_KEY, true )
			|| $label !== $saved->get_tracking_number() || $items !== $saved->get_items() || ! $saved->is_locked() ) {
			throw new RuntimeException( 'WooCommerce did not persist the complete GHTK fulfillment.' );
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
