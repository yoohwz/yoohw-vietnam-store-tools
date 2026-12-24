<?php
/**
 * Real WooCommerce refund dispatch and installed PPCP with simulated PayPal transport.
 *
 * Run only in the disposable VST-104 local fixture.
 *
 * @package VietnamCommerceKit
 */

use WooCommerce\PayPalCommerce\PPCP;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;

if ( ! defined( 'VST_PPCP_LEGACY_LOCAL_TEST' ) || ! VST_PPCP_LEGACY_LOCAL_TEST
	|| 0 !== strpos( DB_NAME, 'vst104_' ) || ! function_exists( 'vst104_response' ) ) {
	throw new RuntimeException( 'Disposable VST-104 fixture required.' );
}

require __DIR__ . '/support/assertions.php';

$host = wp_parse_url( PPCP::container()->get( 'api.host' ), PHP_URL_HOST );
if ( ! in_array( $host, array( 'api-m.sandbox.paypal.com', 'api.sandbox.paypal.com' ), true ) ) {
	throw new RuntimeException( 'Disposable fixture must use a Sandbox-shaped PayPal endpoint.' );
}

foreach ( array( 'lost-response', 'pending' ) as $scenario ) {
	$order = wc_create_order();
	$order->set_payment_method( 'ppcp-gateway' );
	$order->set_currency( 'VND' );
	$order->set_total( '135005' );

	$wc_id      = $order->get_id();
	$pp_id      = 'VST104-' . ( 2000000 + $wc_id );
	$capture_id = 'CAPTURE-' . $pp_id;
	$refund_id  = 'REFUND-' . $pp_id;
	$amount     = array( 'currency_code' => 'USD', 'value' => '5.40' );
	$unit       = array( 'reference_id' => 'default', 'amount' => $amount );
	$snapshot   = array(
		'schema'          => 1,
		'gateway'         => 'ppcp-gateway',
		'source'          => 'manual',
		'rate'            => '25000',
		'locked_at'       => gmdate( 'c' ),
		'created_at'      => gmdate( 'c' ),
		'vnd_total'       => '135005',
		'usd_total'       => '5.40',
		'paypal_order_id' => $pp_id,
		'payload'         => array( 'intent' => 'CAPTURE', 'purchase_units' => array( $unit ) ),
	);
	$order->update_meta_data( PayPalGateway::ORDER_ID_META_KEY, $pp_id );
	$order->update_meta_data( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::SNAPSHOT_META, $snapshot );
	$order->save();
	$order->payment_complete( $capture_id );

	$capture = array(
		'id'            => $capture_id,
		'custom_id'     => (string) $wc_id,
		'status'        => 'COMPLETED',
		'final_capture' => true,
		'amount'        => $amount,
	);
	$unit['custom_id'] = (string) $wc_id;
	$unit['payments']  = array( 'captures' => array( $capture ), 'refunds' => array() );
	$remote            = array(
		'id'             => $pp_id,
		'intent'         => 'CAPTURE',
		'status'         => 'COMPLETED',
		'purchase_units' => array( $unit ),
	);
	$option            = 'vst104_order_' . $pp_id;
	$history_key       = Yoohw_Vietnam_Store_Tools_PayPal_Conversion::REFUNDS_META;
	$post_path         = '/v2/payments/captures/' . $capture_id . '/refund';
	$requests          = array();
	$effects           = array();
	$accepted_refund   = array();

	$simulate = static function ( $preempt, array $http_args, string $url ) use ( $post_path, $host, $scenario, $pp_id, $refund_id, $wc_id, $option, &$remote, &$requests, &$effects, &$accepted_refund ) {
		if ( $host === wp_parse_url( $url, PHP_URL_HOST ) && '/v2/checkout/orders/' . $pp_id === wp_parse_url( $url, PHP_URL_PATH )
			&& 'GET' === ( $http_args['method'] ?? '' ) ) {
			return vst104_response( $remote );
		}
		if ( $host !== wp_parse_url( $url, PHP_URL_HOST ) || $post_path !== wp_parse_url( $url, PHP_URL_PATH )
			|| 'POST' !== ( $http_args['method'] ?? '' ) ) {
			return $preempt;
		}

		$headers = array_change_key_case( (array) $http_args['headers'], CASE_LOWER );
		$key     = $headers['paypal-request-id'] ?? '';
		$body    = json_decode( $http_args['body'] ?? '', true );
		$requests[] = $key;
		if ( ! is_string( $key ) || '' === $key || ! is_array( $body ) ) {
			return new WP_Error( 'vst111_no_idempotency_key', 'Fixture refuses a non-idempotent refund request.' );
		}

		$saved_order = wc_get_order( $wc_id );
		$saved_order->read_meta_data( true );
		$saved_operation = (array) $saved_order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Outbound_Refund::META );
		vst_assert_same( $key, $saved_operation['request_id'] ?? null, $scenario . ' stores the request identity durably before transport' );

		$first = ! array_key_exists( $key, $effects );
		if ( $first ) {
			$effects[ $key ] = $body;
			$sequence        = count( $effects );
			$accepted_refund = array(
				'id'         => 1 === $sequence ? $refund_id : $refund_id . '-' . $sequence,
				'status'     => 'pending' === $scenario && 1 === $sequence ? 'PENDING' : 'COMPLETED',
				'custom_id'  => (string) $wc_id,
				'invoice_id' => $body['invoice_id'] ?? '',
				'amount'     => $body['amount'] ?? array(),
			);
		} elseif ( $effects[ $key ] !== $body ) {
			return vst104_response( array( 'name' => 'UNPROCESSABLE_ENTITY' ), 422 );
		}

		if ( $first && 1 === count( $effects ) && 'lost-response' === $scenario ) {
			// The remote refund has been accepted, but the caller has no ID and the order API still lags.
			return new WP_Error( 'http_request_failed', 'Simulated timeout after the refund reached PayPal.' );
		}

		$payments = &$remote['purchase_units'][0]['payments'];
		$match    = array_search( $accepted_refund['id'], array_column( $payments['refunds'], 'id' ), true );
		if ( false === $match ) {
			$payments['refunds'][] = $accepted_refund;
		} else {
			$payments['refunds'][ $match ] = $accepted_refund;
		}
		if ( 'COMPLETED' === $accepted_refund['status'] ) {
			$payments['captures'][0]['status'] = 1 === count( $payments['refunds'] ) ? 'PARTIALLY_REFUNDED' : 'REFUNDED';
		}
		update_option( $option, $remote, false );

		$response = vst104_response( $accepted_refund, $first ? 201 : 200 );
		// A preempted WP HTTP response bypasses its normal response filter.
		return apply_filters( 'http_response', $response, $http_args, $url );
	};

	$refund = static function ( int $vnd ) use ( $wc_id ) {
		WC_Cache_Helper::invalidate_cache_group( 'orders' );
		$result = wc_create_refund( array(
			'order_id'       => $wc_id,
			'amount'         => $vnd,
			'reason'         => 'Outbound refund fixture',
			'refund_payment' => true,
		) );
		do_action( 'shutdown' );
		return $result;
	};

	$reload = static function () use ( $wc_id ): WC_Order {
		WC_Cache_Helper::invalidate_cache_group( 'orders' );
		$order = wc_get_order( $wc_id );
		$order->get_data_store()->read( $order );
		return $order;
	};

	try {
		update_option( $option, $remote, false );
		add_filter( 'pre_http_request', $simulate, PHP_INT_MAX, 3 );

		$remote['purchase_units'][0]['custom_id'] = (string) ( $wc_id + 1 );
		vst_assert_true( is_wp_error( $refund( 25001 ) ), 'Capture for a different WooCommerce order is rejected' );
		vst_assert_same( array(), $requests, 'Foreign capture is rejected before any refund POST' );
		$remote['purchase_units'][0]['custom_id'] = (string) $wc_id;

		$first = $refund( 25001 );
		vst_assert_true( is_wp_error( $first ), $scenario . ' WooCommerce rejects the unconfirmed first result' );
		vst_assert_same( 1, count( $requests ), $scenario . ' sends one original PayPal request' );
		vst_assert_same( 1, count( $effects ), $scenario . ' original request has one PayPal effect' );
		vst_assert_same( '1.00', $accepted_refund['amount']['value'] ?? '', $scenario . ' uses captured USD and locked rate' );
		$persisted = (array) $reload()->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Outbound_Refund::META );
		vst_assert_same( $requests[0] ?? '', $persisted['request_id'] ?? null, $scenario . ' persists the original request identity for a later WooCommerce attempt' );
		vst_assert_same( 'pending' === $scenario ? $refund_id : '', $persisted['refund_id'] ?? null, $scenario . ' preserves whether the provider refund ID is known' );
		vst_assert_same( 0, count( $reload()->get_refunds() ), $scenario . ' does not leave a WooCommerce refund posted' );
		vst_assert_true( empty( $reload()->get_meta( $history_key ) ), $scenario . ' does not post to the conversion ledger' );

		$changed = $refund( 50000 );
		vst_assert_true( is_wp_error( $changed ), $scenario . ' rejects an attempt to change the amount while unresolved' );
		vst_assert_same( 1, count( $requests ), $scenario . ' refuses to send the changed amount to PayPal' );

		if ( 'lost-response' === $scenario ) {
			$stored_order = $reload();
			$expired = $persisted;
			$expired['started_at'] = time() - DAY_IN_SECONDS;
			$stored_order->update_meta_data( Yoohw_Vietnam_Store_Tools_PayPal_Outbound_Refund::META, $expired );
			$stored_order->save_meta_data();
			vst_assert_true( is_wp_error( $refund( 25001 ) ), 'Expired unknown refund outcome remains unresolved' );
			vst_assert_same( 1, count( $requests ), 'Expired operation never sends another PayPal request' );
			$stored_order = $reload();
			$stored_order->update_meta_data( Yoohw_Vietnam_Store_Tools_PayPal_Outbound_Refund::META, $persisted );
			$stored_order->save_meta_data();
		}

		if ( 'pending' === $scenario ) {
			$pending = $refund( 25001 );
			vst_assert_true( is_wp_error( $pending ), 'Known pending refund remains unposted on retry' );
			vst_assert_same( 1, count( $requests ), 'Known PayPal refund ID prevents another POST while pending' );
			vst_assert_same( 0, count( $reload()->get_refunds() ), 'Retry while pending does not leave a WooCommerce refund' );
			$accepted_refund['status'] = 'COMPLETED';
			$mismatched = $accepted_refund;
			$mismatched['amount']['currency_code'] = 'EUR';
			$remote['purchase_units'][0]['payments']['refunds'] = array( $mismatched );
			$remote['purchase_units'][0]['payments']['captures'][0]['status'] = 'PARTIALLY_REFUNDED';
			update_option( $option, $remote, false );
			vst_assert_true( is_wp_error( $refund( 25001 ) ), 'A completed provider refund in the wrong currency stays unposted' );
			vst_assert_same( 1, count( $requests ), 'Mismatched readback of a known refund does not send another POST' );
			vst_assert_true( empty( $reload()->get_meta( $history_key ) ), 'Mismatched readback does not post to the conversion ledger' );

			$mismatched = $accepted_refund;
			$mismatched['invoice_id'] = 'foreign-operation';
			$remote['purchase_units'][0]['payments']['refunds'] = array( $mismatched );
			vst_assert_true( is_wp_error( $refund( 25001 ) ), 'A completed provider refund with the wrong invoice remains unposted' );
			vst_assert_same( 1, count( $requests ), 'Wrong invoice readback does not issue another POST' );

			$remote['purchase_units'][0]['payments']['refunds'] = array( $accepted_refund );
			update_option( $option, $remote, false );
		}

		$complete = $refund( 25001 );
		vst_assert_true( $complete instanceof WC_Order_Refund, $scenario . ' verified provider completion posts the refund' );
		vst_assert_same( 'lost-response' === $scenario ? 2 : 1, count( $requests ), $scenario . ' retries transport only when the refund ID is unknown' );
		vst_assert_same( 1, count( array_unique( $requests ) ), $scenario . ' reuses exactly the original idempotency key' );
		vst_assert_same( 1, count( $effects ), $scenario . ' can move money only once at the provider' );
		$rows = $reload()->get_refunds();
		vst_assert_same( 1, count( $rows ), $scenario . ' posts one WooCommerce refund' );
		vst_assert_true( ! empty( $rows ) && $rows[0]->get_refunded_payment(), $scenario . ' WooCommerce marks the refund as paid' );
		vst_assert_same( '25001.00', wc_format_decimal( $reload()->get_total_refunded(), 2 ), $scenario . ' preserves exact requested VND despite USD rounding' );
		$ledger = (array) $reload()->get_meta( $history_key );
		vst_assert_same( array( $refund_id ), array_column( $ledger, 'refund_id' ), $scenario . ' posts the verified provider refund ID once' );
		vst_assert_same( array( 100 ), array_column( $ledger, 'usd_cents' ), $scenario . ' ledger agrees with the confirmed USD amount' );

		$before_duplicate = count( $requests );
		vst_assert_true( is_wp_error( $refund( 25001 ) ), $scenario . ' a duplicate after WooCommerce finished is declined' );
		vst_assert_same( $before_duplicate, count( $requests ), $scenario . ' a duplicate after WooCommerce finished makes no POST' );
		vst_assert_same( 1, count( $reload()->get_refunds() ), $scenario . ' decline leaves only the confirmed WooCommerce refund' );

		if ( 'lost-response' === $scenario ) {
			$interrupt = static function ( int $order_id ) use ( $wc_id, $pp_id ): void {
				if ( $wc_id === $order_id ) {
					$lock = PPCP::container()->get( 'api.helper.paypal-order-lock' );
					vst_assert_same( false, $lock->acquire( $pp_id ), 'PayPal order remains locked during late WooCommerce callbacks' );
					throw new RuntimeException( 'Simulated WooCommerce finalization failure.' );
				}
			};
			add_action( 'woocommerce_order_refunded', $interrupt, PHP_INT_MAX );
			try {
				vst_assert_true( is_wp_error( $refund( 110004 ) ), 'WooCommerce reports interrupted local finalization after PayPal completion' );
			} finally {
				remove_action( 'woocommerce_order_refunded', $interrupt, PHP_INT_MAX );
			}
			vst_assert_same( 1, count( $reload()->get_refunds() ), 'WooCommerce removed the interrupted local refund row' );
			vst_assert_same( 3, count( $requests ), 'The distinct second refund reached PayPal before local finalization failed' );
		}
		$remaining = $refund( 110004 );
		vst_assert_true( $remaining instanceof WC_Order_Refund, $scenario . ' confirmed first WooCommerce refund permits a distinct later refund' );
		vst_assert_same( 'lost-response' === $scenario ? 3 : 2, count( $requests ), $scenario . ' later refund makes exactly one additional POST' );
		vst_assert_same( 2, count( array_unique( $requests ) ), $scenario . ' distinct later refund uses a different request identity' );
		vst_assert_same( 2, count( $effects ), $scenario . ' the provider records two intentional refunds' );
		vst_assert_same( 2, count( $reload()->get_refunds() ), $scenario . ' both confirmed refunds are posted once in WooCommerce' );
		vst_assert_same( '135005.00', wc_format_decimal( $reload()->get_total_refunded(), 2 ), $scenario . ' final refund exhausts exact original VND total' );
		$history = (array) $reload()->get_meta( $history_key );
		vst_assert_same( array( $refund_id, $refund_id . '-2' ), array_column( $history, 'refund_id' ), $scenario . ' ledger stores two distinct provider refund IDs' );
		vst_assert_same( array( 100, 440 ), array_column( $history, 'usd_cents' ), $scenario . ' refunds exhaust all confirmed USD cents' );
	} finally {
		remove_filter( 'pre_http_request', $simulate, PHP_INT_MAX );
		$reloaded = $reload();
		foreach ( $reloaded->get_refunds() as $row ) {
			$row->delete( true );
		}
		$reloaded->delete( true );
		delete_option( $option );
	}
}

vst_finish_contract_suite( 'VST-111 outbound WooCommerce refund (installed PPCP, simulated transport)' );
