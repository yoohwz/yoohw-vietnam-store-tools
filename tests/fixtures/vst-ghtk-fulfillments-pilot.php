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
	private static $lock_held  = false;

	public static function register() {
		add_filter( 'pre_http_request', [ __CLASS__, 'block_ghtk_http' ], PHP_INT_MAX - 1, 3 );
		foreach ( [ 'create', 'update', 'delete' ] as $action ) {
			add_filter( 'woocommerce_fulfillment_before_' . $action, [ __CLASS__, 'guard_native_write' ] );
		}
		foreach ( [ 'create_shipment', 'sync_shipment', 'cancel_shipment', 'save_manual_shipment' ] as $action ) {
			add_action( 'admin_post_yoohw_vietnam_store_tools_' . $action, [ __CLASS__, 'guard_carrier_admin_write' ], 0 );
		}
	}

	public static function block_ghtk_http( $preempt, $request, $url ) {
		if ( 'staging' === wp_get_environment_type() && defined( 'VST_115_CUTOFF' )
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
	 * The synthetic carrier driver and projection share one lock on this staging host.
	 */
	public static function run_serially( callable $operation ) {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'VST_115_LOCAL_LOCK_FILE' )
			|| 'staging' !== wp_get_environment_type() || ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL
			|| ! class_exists( 'Yoohw_Vietnam_Store_Tools_Internal' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			throw new RuntimeException( 'Run the GHTK pilot only from an authorized, network-isolated staging CLI.' );
		}

		if ( ! defined( 'VST_115_CUTOFF' ) || ! is_int( VST_115_CUTOFF ) || VST_115_CUTOFF <= 0 || VST_115_CUTOFF >= time()
			|| ! defined( 'WC_VERSION' ) || '11.4.1' !== WC_VERSION || ! FeaturesUtil::feature_is_enabled( 'fulfillments' ) ) {
			throw new RuntimeException( 'Set the staging cutoff and enable the verified WooCommerce Fulfillments version first.' );
		}

		$settings = Yoohw_Vietnam_Store_Tools_Internal::get_ghtk_connection_settings();
		if ( 'staging' !== $settings['environment'] || 'vst115-synthetic-only' !== $settings['api_token']
			|| 'https://services-staging.ghtklab.com' !== $settings['base_url'] ) {
			throw new RuntimeException( 'The GHTK pilot requires synthetic staging configuration.' );
		}
		if ( self::$lock_held ) {
			return $operation();
		}

		$lock = fopen( VST_115_LOCAL_LOCK_FILE, 'c' );
		if ( false === $lock ) {
			throw new RuntimeException( 'Could not open the local staging lock.' );
		}

		try {
			if ( ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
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
				if ( ! self::is_pilot_order( wc_get_order( $order_id ) ) || ! current_user_can( 'edit_shop_order', $order_id ) ) {
					throw new RuntimeException( 'The GHTK projection requires an authorized CLI operator and a new VST-115 staging order.' );
				}

				try {
					return self::project_current( $order_id, $expected_shipment_id );
				} finally {
					self::$projecting = false;
				}
			}
		);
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
				|| 'sync' !== ( $raw['action'] ?? '' ) || $label !== ( $raw['response']['order']['label_id'] ?? '' )
				|| ! in_array( $raw['response']['order']['status'] ?? null, [ -1, '-1' ], true ) ) {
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
