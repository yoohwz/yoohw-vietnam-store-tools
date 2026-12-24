<?php
/**
 * Run with wp eval-file on the isolated VST-115 staging site as a shop administrator.
 * Pass an optional pre-pilot order ID for a read-only rejection check.
 */

use Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment;
use Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentUtils;

require_once __DIR__ . '/support/assertions.php';

if ( ! class_exists( 'VST_GHTK_Fulfillments_Pilot' ) ) {
	throw new RuntimeException( 'Load the VST-115 staging fixture before running the smoke test.' );
}

function vst115_require_success( $result ) {
	if ( is_wp_error( $result ) ) {
		throw new RuntimeException( $result->get_error_code() . ': ' . $result->get_error_message() );
	}
	return $result;
}

function vst115_expect_rejection( callable $operation, $reason ) {
	try {
		$operation();
	} catch ( RuntimeException $error ) {
		vst_assert_same( true, false !== strpos( $error->getMessage(), $reason ), $reason );
		return;
	}
	throw new RuntimeException( 'Expected staging rejection: ' . $reason );
}

function vst115_rest( $method, $route, $payload = [] ) {
	$request = new WP_REST_Request( $method, $route );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( $payload ) );
	return rest_do_request( $request );
}

function vst115_new_order( $product, $province, $ward ) {
	$order = wc_create_order();
	$order->set_status( 'on-hold' );
	$order->set_address(
		[
			'first_name' => 'VST staging',
			'last_name'  => 'Recipient',
			'country'    => 'VN',
			'state'      => $province,
			'city'       => $ward,
			'address_1'  => 'Synthetic street 115',
			'email'      => 'ghtk-pilot@example.invalid',
			'phone'      => '0901234567',
		],
		'billing'
	);
	$order->add_product( $product, 2 );
	$order->update_meta_data( VST_GHTK_Fulfillments_Pilot::ORDER_MARKER, 'yes' );
	$order->save();
	return $order;
}

$order_id = VST_GHTK_Fulfillments_Pilot::run_serially(
	static function () use ( $args ) {
		add_filter( 'pre_wp_mail', '__return_true' );
		$province = '01';
		$wards    = Yoohw_Vietnam_Store_Tools_Vietnam_Address_Data::get_wards_for_province( $province );
		$ward     = (string) array_key_first( $wards );
		$pickup   = [
			'id'                 => 'vst115',
			'pick_name'          => 'VST staging warehouse',
			'pick_tel'           => '0901234567',
			'pick_address'       => 'Synthetic pickup 115',
			'pick_province_code' => $province,
			'pick_ward_code'     => $ward,
		];
		add_filter( 'pre_option_vck_internal_ghtk_pickup_addresses', static function () use ( $pickup ) {
			return wp_json_encode( [ $pickup ] );
		} );

		$product = new WC_Product_Simple();
		$product->set_name( 'VST-115 synthetic physical product' );
		$product->set_regular_price( '100000' );
		$product->set_weight( '1' );
		$product->save();

		$reply = 'create';
		$calls = [];
		$label = 'S115.VST.PILOT.90115';
		add_filter( 'pre_http_request', static function ( $preempt, $args, $url ) use ( &$reply, &$calls, &$label ) {
			if ( 0 !== strpos( $url, 'https://services-staging.ghtklab.com/' ) ) {
				return new WP_Error( 'vst115_external_request_blocked', 'External HTTP is blocked for VST-115.' );
			}

			$path = wp_parse_url( $url, PHP_URL_PATH );
			$calls[] = [ $args['method'], $path ];
			$payload = null;
			if ( '/services/shipment/order' === $path && 'POST' === $args['method'] && 'create' === $reply ) {
				$request = json_decode( $args['body'], true );
				vst_assert_same( true, ! empty( $request['order']['id'] ) && ! empty( $request['products'] ), 'Connector sends its normal GHTK create payload' );
				$payload = [ 'success' => true, 'order' => [ 'label' => $label, 'status_id' => 1 ] ];
			} elseif ( '/services/shipment/v2/' . $label === $path && 'GET' === $args['method'] ) {
				$payload = [
					'success' => true,
					'order'   => [ 'label_id' => 'wrong_label' === $reply ? $label . '.wrong' : $label, 'status' => 'wrong_label' === $reply ? 3 : (int) $reply ],
				];
			} elseif ( '/services/shipment/cancel/' . $label === $path && 'POST' === $args['method'] ) {
				if ( 'timeout' === $reply ) {
					return new WP_Error( 'vst115_timeout', 'Synthetic GHTK timeout.' );
				}
				$payload = [ 'success' => 'cancel' === $reply, 'message' => 'Synthetic GHTK cancellation response.' ];
			}
			if ( null === $payload ) {
				throw new RuntimeException( 'Unexpected synthetic GHTK request: ' . $args['method'] . ' ' . $path );
			}

			return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( $payload ) ];
		}, PHP_INT_MAX, 3 );

		$provider = Yoohw_Vietnam_Store_Tools_Shipping::get_provider( 'ghtk' );
		$create_context = [ 'request' => [ 'ghtk_pickup_address_id' => 'vst115' ] ];
		$order = vst115_new_order( $product, $province, $ward );
		$order_id = $order->get_id();
		$route = '/wc/v3/orders/' . $order_id . '/fulfillments';
		$initial = vst115_require_success( $provider['create_shipment']( $order, $create_context ) );
		vst115_require_success( Yoohw_Vietnam_Store_Tools_Shipping::update_order_shipping_data( $order, $provider, $initial ) );
		$id = vst115_require_success( Yoohw_Vietnam_Store_Tools_Shipment_Identity::ensure_current_id( $order ) );

		$row_id = VST_GHTK_Fulfillments_Pilot::project( $order_id, $id );
		$row = new Fulfillment( $row_id );
		vst_assert_same( 'unfulfilled', $row->get_status(), 'Creating a label leaves the native fulfillment unfulfilled' );
		vst_assert_same( $label, $row->get_tracking_number(), 'Native fulfillment carries the full GHTK label' );
		vst_assert_same( true, $row->is_locked(), 'Native drawer shows a locked fulfillment' );
		vst_assert_same( $row_id, VST_GHTK_Fulfillments_Pilot::project( $order_id, $id ), 'Replaying create reuses the native fulfillment' );
		vst_assert_same( 200, vst115_rest( 'GET', $route )->get_status(), 'Native reads remain available' );

		$items = $row->get_items();
		$meta_payload = [ 'status' => 'fulfilled', 'meta_data' => [ [ 'key' => '_items', 'value' => $items ] ] ];
		foreach (
			[
				[ 'POST', $route, $meta_payload ],
				[ 'PUT', $route . '/' . $row_id, $meta_payload ],
				[ 'PUT', $route . '/' . $row_id . '/metadata', [ 'meta_data' => $meta_payload['meta_data'] ] ],
				[ 'DELETE', $route . '/' . $row_id, [] ],
			] as [ $method, $target, $payload ]
		) {
			$response = vst115_rest( $method, $target, $payload );
			vst_assert_same( 400, $response->get_status(), 'Native mutation is rejected: ' . $method . ' ' . $target );
			vst_assert_same( true, false !== strpos( wp_json_encode( $response->get_data() ), 'managed by the GHTK projection' ), 'The staging ownership guard rejects the mutation' );
		}

		foreach ( [ 2 => 'unfulfilled', 3 => 'fulfilled', 12 => 'fulfilled' ] as $reply => $expected_status ) {
			$sync = vst115_require_success( $provider['sync_shipment']( $order ) );
			vst115_require_success( Yoohw_Vietnam_Store_Tools_Shipping::update_order_shipping_data_for_shipment( $order, $provider, $sync, $id ) );
			vst_assert_same( $row_id, VST_GHTK_Fulfillments_Pilot::project( $order_id, $id ), 'Updates target the same native fulfillment' );
			vst_assert_same( $expected_status, ( new Fulfillment( $row_id ) )->get_status(), 'Native fulfillment after GHTK status ' . $reply );
		}
		vst_assert_same( 'fulfilled', FulfillmentUtils::get_order_fulfillment_status( wc_get_order( $order_id ) ), 'WooCommerce recognizes full fulfillment' );

		$reply = 'wrong_label';
		$wrong = vst115_require_success( $provider['sync_shipment']( $order ) );
		vst_assert_true(
			is_wp_error( Yoohw_Vietnam_Store_Tools_Shipping::update_order_shipping_data_for_shipment( $order, $provider, $wrong, $id ) ),
			'A different carrier label is rejected before overwriting the order or fulfillment'
		);
		vst_assert_same( $label, ( new Fulfillment( $row_id ) )->get_tracking_number(), 'The native fulfillment retains the original label' );
		$order = wc_get_order( $order_id );

		foreach ( [ 'timeout', 'reject' ] as $reply ) {
			vst_assert_same( true, is_wp_error( $provider['cancel_shipment']( $order ) ), 'Unconfirmed GHTK cancellation does not produce a result' );
			VST_GHTK_Fulfillments_Pilot::project( $order_id, $id );
			vst_assert_same( null, ( new Fulfillment( $row_id ) )->get_date_deleted(), 'Unconfirmed cancellation preserves the native fulfillment' );
		}
		$reply = 'cancel';
		$cancel = vst115_require_success( $provider['cancel_shipment']( $order ) );
		vst_assert_true(
			is_wp_error( Yoohw_Vietnam_Store_Tools_Shipping::update_order_shipping_data_for_shipment( $order, $provider, $cancel, $id ) ),
			'GHTK POST acknowledgement is insufficient to close a shipment'
		);
		$reply = 2;
		$pending = vst115_require_success( $provider['sync_shipment']( $order ) );
		vst115_require_success( Yoohw_Vietnam_Store_Tools_Shipping::update_order_shipping_data_for_shipment( $order, $provider, $pending, $id ) );
		VST_GHTK_Fulfillments_Pilot::project( $order_id, $id );
		vst_assert_same( null, ( new Fulfillment( $row_id ) )->get_date_deleted(), 'GHTK status 2 preserves the native fulfillment' );

		$reply = -1;
		$verified = vst115_require_success( $provider['sync_shipment']( $order ) );
		vst115_require_success( Yoohw_Vietnam_Store_Tools_Shipping::update_order_shipping_data_for_shipment( $order, $provider, $verified, $id ) );
		vst_assert_same( $row_id, VST_GHTK_Fulfillments_Pilot::project( $order_id, $id ), 'Confirmed GHTK cancellation removes the native fulfillment' );
		vst_assert_same( 0, VST_GHTK_Fulfillments_Pilot::project( $order_id, $id ), 'Replaying cancellation makes no additional native record' );
		vst_assert_same( [], vst115_rest( 'GET', $route )->get_data(), 'WooCommerce no longer displays the cancelled fulfillment' );

		// Replacement is still the same new synthetic order and uses a new shipment identity.
		$reply = 'create';
		$label = 'S115.VST.PILOT.90116';
		$replacement = vst115_require_success( $provider['create_shipment']( $order, $create_context ) );
		$second = vst115_require_success( Yoohw_Vietnam_Store_Tools_Shipment_Identity::replace_shipment( $order, $provider, $replacement, [ 'expected_shipment_id' => $id ] ) );
		vst115_expect_rejection( static function () use ( $order_id, $id ) {
			VST_GHTK_Fulfillments_Pilot::project( $order_id, $id );
		}, 'does not match the requested identity' );
		$reply = 3;
		$order = wc_get_order( $order_id );
		$sync = vst115_require_success( $provider['sync_shipment']( $order ) );
		vst115_require_success( Yoohw_Vietnam_Store_Tools_Shipping::update_order_shipping_data_for_shipment( $order, $provider, $sync, $second['id'] ) );
		$new_row = VST_GHTK_Fulfillments_Pilot::project( $order_id, $second['id'] );
		vst_assert_same( $label, ( new Fulfillment( $new_row ) )->get_tracking_number(), 'Only the successor shipment is active' );
		vst_assert_same( 1, count( vst115_rest( 'GET', $route )->get_data() ), 'Exactly one native fulfillment remains active' );
		vst_assert_same( 'on-hold', wc_get_order( $order_id )->get_status(), 'The order status remains independent' );
		vst_assert_same( 12, count( $calls ), 'Projection and replay make no additional carrier requests' );

		if ( ! empty( $args[0] ) ) {
			vst115_expect_rejection( static function () use ( $args, $second ) {
				VST_GHTK_Fulfillments_Pilot::project( absint( $args[0] ), $second['id'] );
			}, 'requires an authorized CLI operator and a new VST-115 staging order' );
		}

		return $order_id;
	}
);

vst_finish_contract_suite( 'GHTK native fulfillment pilot' );
echo 'PASS VST-115 synthetic GHTK staging lifecycle, test order #' . $order_id . PHP_EOL;
