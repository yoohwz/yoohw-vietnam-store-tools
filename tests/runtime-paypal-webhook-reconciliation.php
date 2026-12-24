<?php
/**
 * Converted-order capture and refund reconciliation in real WooCommerce/PPCP.
 *
 * Run with the disposable VST-104 local fixture and simulated PayPal transport.
 * Positive events enter the installed dispatcher after the signature boundary.
 *
 * @package VietnamCommerceKit
 */

use WooCommerce\PayPalCommerce\PPCP;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;

if ( ! defined( 'VST_PPCP_LEGACY_LOCAL_TEST' ) || ! VST_PPCP_LEGACY_LOCAL_TEST || 0 !== strpos( DB_NAME, 'vst104_' ) ) {
	throw new RuntimeException( 'Disposable VST-104 fixture required.' );
}
require __DIR__ . '/support/assertions.php';

$container = PPCP::container();
$endpoint  = $container->get( 'webhook.endpoint.controller' );
$lock      = $container->get( 'api.helper.paypal-order-lock' );
$handlers  = $container->get( 'webhook.endpoint.handler' );
vst_assert_true( $handlers[0] instanceof Yoohw_Vietnam_Store_Tools_PayPal_Webhook, 'VST uses the installed PPCP dispatcher before native capture/refund handlers' );

$order = wc_create_order();
$order->set_payment_method( 'ppcp-gateway' );
$order->set_currency( 'VND' );
$order->set_total( '135005' );
$wc_id      = $order->get_id();
$pp_id      = 'VST104-' . ( 1000000 + $wc_id );
$capture_id = 'CAPTURE-' . $pp_id;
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

$request = static function ( string $event, array $resource ): WP_REST_Request {
	$request = new WP_REST_Request( 'POST', '/paypal/v1/incoming' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body(
		wp_json_encode(
			array(
				'id'         => 'VST-MOCK-' . $event,
				'event_type' => $event,
				'resource'   => $resource,
			)
		)
	);
	return $request;
};

$deliver = static function ( string $event, array $resource ) use ( $endpoint, $request ): WP_REST_Response {
	return $endpoint->handle_request( $request( $event, $resource ) );
};

$reload = static function () use ( $wc_id ): WC_Order {
	$order = wc_get_order( $wc_id );
	$order->get_data_store()->read( $order );
	return $order;
};

try {
	update_option( $option, $remote, false );
	update_option( 'vst104_http', array(), false );
	$unverified = rest_do_request( $request( 'PAYMENT.CAPTURE.COMPLETED', $capture ) );
	vst_assert_true( $unverified->get_status() >= 400, 'REST route rejects an unsigned fixture request before reconciliation' );
	vst_assert_same( false, $reload()->is_paid(), 'Unsigned request leaves order unpaid' );

	$wrong_capture           = $capture;
	$wrong_capture['amount'] = array( 'currency_code' => 'USD', 'value' => '5.39' );
	vst_assert_same( 409, $deliver( 'PAYMENT.CAPTURE.COMPLETED', $wrong_capture )->get_status(), 'Capture amount mismatch is rejected' );
	vst_assert_same( false, $reload()->is_paid(), 'Mismatched capture leaves order unpaid' );

	vst_assert_true( $lock->acquire( $pp_id ), 'Fixture owns shared gateway lock' );
	try {
		vst_assert_same( 503, $deliver( 'PAYMENT.CAPTURE.COMPLETED', $capture )->get_status(), 'Concurrent event asks PayPal to retry' );
		vst_assert_same( false, $reload()->is_paid(), 'Webhook does not change a locked order' );
	} finally {
		$lock->release( $pp_id );
	}

	$early_refund = $args[0] ?? '';
	if ( in_array( $early_refund, array( 'full-first', 'partial-first', 'capture-after-dashboard', 'capture-after-refund-batch' ), true ) ) {
		$full       = 'full-first' === $early_refund;
		$refund     = array(
			'id'        => 'VST-REFUND-BEFORE-CAPTURE-WEBHOOK',
			'status'    => 'COMPLETED',
			'custom_id' => (string) $wc_id,
			'amount'    => array( 'currency_code' => 'USD', 'value' => $full ? '5.40' : '1.00' ),
		);
		$remote['purchase_units'][0]['payments']['captures'][0]['status'] = $full ? 'REFUNDED' : 'PARTIALLY_REFUNDED';
		$remote['purchase_units'][0]['payments']['refunds'] = array( $refund );
		if ( ! $full ) {
			$failed           = $refund;
			$failed['status'] = 'FAILED';
			$failed['id']     = 'PREVIOUSLY-FAILED';
			$remote['purchase_units'][0]['payments']['refunds'][] = $failed;
		}
		update_option( $option, $remote, false );
		if ( 'capture-after-refund-batch' === $early_refund ) {
			$final                    = $refund;
			$final['id']              = 'VST-SECOND-REFUND';
			$final['amount']['value'] = '4.40';
			$remote['purchase_units'][0]['payments']['captures'][0]['status'] = 'REFUNDED';
			update_option( $option, $remote, false );
			vst_assert_same( 409, $deliver( 'PAYMENT.CAPTURE.COMPLETED', $capture )->get_status(), 'Fully refunded capture with lagging refund readback is retried' );
			vst_assert_same( '25000.00', wc_format_decimal( $reload()->get_total_refunded(), 2 ), 'Lagging readback books only the verified refund' );
			$remote['purchase_units'][0]['payments']['refunds'][] = $final;
			update_option( $option, $remote, false );
			$interrupt = static function ( WC_Order_Refund $record ) {
				if ( 'PayPal refund VST-SECOND-REFUND' === $record->get_reason() ) {
					throw new Error( 'Simulated interruption after the second refund write.' );
				}
			};
			add_action( 'woocommerce_after_order_refund_object_save', $interrupt );
			try {
				vst_assert_same( 503, $deliver( 'PAYMENT.CAPTURE.COMPLETED', $capture )->get_status(), 'Interrupted catch-up keeps the capture retryable' );
			} finally {
				remove_action( 'woocommerce_after_order_refund_object_save', $interrupt );
			}
			WC_Cache_Helper::invalidate_cache_group( 'orders' );
			vst_assert_same( 200, $deliver( 'PAYMENT.CAPTURE.COMPLETED', $capture )->get_status(), 'Capture replay recovers the bound second refund' );
			vst_assert_same( 2, count( $reload()->get_refunds() ), 'Capture replay does not add a third refund' );
			vst_assert_same( '135005.00', wc_format_decimal( $reload()->get_total_refunded(), 2 ), 'Catch-up exhausts the exact original VND amount' );
			vst_assert_true( $reload()->has_status( 'refunded' ), 'Catch-up restores the fully refunded order status' );
			vst_finish_contract_suite( 'VST-104 capture replay after interrupted refund batch' );
			return;
		}
		if ( 'capture-after-dashboard' === $early_refund ) {
			unset( $refund['custom_id'] );
			$refund['links'] = array( array( 'rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/' . $capture_id ) );
			vst_assert_same( false, $handlers[0]->responsible_for_request( $request( 'PAYMENT.CAPTURE.REFUNDED', $refund ) ), 'Refund cannot resolve its order before the local capture ID exists' );
			$stale = $reload();
			$stale->update_meta_data(
				$history_key,
				array( array( 'refund_id' => $refund['id'], 'capture_id' => $capture_id, 'vnd_amount' => '25000', 'usd_cents' => 100 ) )
			);
			$stale->save_meta_data();
			vst_assert_same( 409, $deliver( 'PAYMENT.CAPTURE.COMPLETED', $capture )->get_status(), 'Capture cannot complete while the ledger disagrees with WooCommerce refunds' );
			vst_assert_same( false, $reload()->is_paid(), 'A ledger-only refund leaves the order unpaid' );
			$stale = $reload();
			$stale->delete_meta_data( $history_key );
			$stale->save_meta_data();
			vst_assert_same( 200, $deliver( 'PAYMENT.CAPTURE.COMPLETED', $capture )->get_status(), 'Delayed capture reconciles an already refunded PayPal order' );
			vst_assert_true( $reload()->is_paid(), 'Remaining paid amount is recognized despite a previous failed refund' );
			vst_assert_same( '25000.00', wc_format_decimal( $reload()->get_total_refunded(), 2 ), 'Authenticated readback recovers the unbound completed Dashboard refund' );
			vst_finish_contract_suite( 'VST-104 late capture after unbound refund event' );
			return;
		}
		if ( $full ) {
			$interrupt = static function ( WC_Order_Refund $record ) use ( $wc_id ) {
				if ( $wc_id === $record->get_parent_id() ) {
					throw new Error( 'Simulated interruption immediately after first Woo refund write.' );
				}
			};
			add_action( 'woocommerce_after_order_refund_object_save', $interrupt );
			try {
				vst_assert_same( 503, $deliver( 'PAYMENT.CAPTURE.REFUNDED', $refund )->get_status(), 'Interrupted refund asks PayPal to retry' );
			} finally {
				remove_action( 'woocommerce_after_order_refund_object_save', $interrupt );
			}
			vst_assert_same( 1, count( $reload()->get_refunds() ), 'First Woo write survived the interruption' );
			vst_assert_same( false, $reload()->has_status( 'refunded' ), 'WooCommerce refund status was interrupted' );
			WC_Cache_Helper::invalidate_cache_group( 'orders' );
		}
		vst_assert_same( 200, $deliver( 'PAYMENT.CAPTURE.REFUNDED', $refund )->get_status(), 'Refund completes when its webhook arrives before capture completion' );
		vst_assert_same( 1, count( $reload()->get_refunds() ), 'Refund-first reconciliation leaves one Woo refund record' );
		vst_assert_same( $full ? '135005.00' : '25000.00', wc_format_decimal( $reload()->get_total_refunded(), 2 ), 'Earlier refund posts the verified VND amount' );
		vst_assert_same( ! $full, (bool) $reload()->get_date_paid(), 'Only a partially refunded order completes payment' );
		vst_assert_same( 200, $deliver( 'PAYMENT.CAPTURE.COMPLETED', $capture )->get_status(), 'Delayed capture event acknowledges the reconciled order' );
		vst_assert_same( $full, $reload()->has_status( 'refunded' ), 'Delayed capture cannot reactivate a fully refunded WooCommerce order' );
		vst_finish_contract_suite( 'VST-104 refund event before capture completion' );
		return;
	}

	$unrelated              = $capture;
	$unrelated['custom_id'] = '0';
	vst_assert_same( false, $handlers[0]->responsible_for_request( $request( 'PAYMENT.CAPTURE.COMPLETED', $unrelated ) ), 'Unrelated event remains in native PPCP routing' );
	$result = $deliver( 'PAYMENT.CAPTURE.COMPLETED', $capture );
	vst_assert_same( 200, $result->get_status(), 'Verified late PayPal capture is accounted for' );
	vst_assert_same( array( 'success' => true ), $result->get_data(), 'PPCP dispatcher reports successful reconciliation' );
	vst_assert_true( $reload()->is_paid(), 'Retried completion marks VND order paid' );
	vst_assert_same( $capture_id, $reload()->get_transaction_id(), 'Payment is linked to the verified PayPal capture' );
	vst_assert_same( 200, $deliver( 'CHECKOUT.ORDER.COMPLETED', $remote )->get_status(), 'A subsequent order completion is idempotent' );
	vst_assert_same( 'VND', $reload()->get_currency(), 'The WooCommerce order retains VND' );

	$partial_refund = array(
		'id'        => 'VST-DASHBOARD-REFUND-1',
		'status'    => 'COMPLETED',
		'custom_id' => (string) $wc_id,
		'amount'    => array( 'currency_code' => 'USD', 'value' => '1.00' ),
	);
	$pending_refund           = $partial_refund;
	$pending_refund['status'] = 'PENDING';
	$payments                 = &$remote['purchase_units'][0]['payments'];
	$payments['captures'][0]['status'] = 'PARTIALLY_REFUNDED';
	$payments['refunds']              = array( $pending_refund );
	update_option( $option, $remote, false );
	vst_assert_same( 503, $deliver( 'PAYMENT.CAPTURE.REFUNDED', $partial_refund )->get_status(), 'A pending provider refund is retried, not posted' );
	vst_assert_same( 0, count( $reload()->get_refunds() ), 'Pending refund does not create a WooCommerce refund' );

	$payments['refunds'] = array( $partial_refund );
	update_option( $option, $remote, false );
	vst_assert_same( 200, $deliver( 'PAYMENT.CAPTURE.REFUNDED', $partial_refund )->get_status(), 'Completed dashboard refund is posted in WooCommerce' );
	vst_assert_same( 1, count( $reload()->get_refunds() ), 'One WooCommerce refund is saved' );
	vst_assert_same( '25000.00', wc_format_decimal( $reload()->get_total_refunded(), 2 ), 'USD 1.00 posts exactly VND 25,000 at the locked rate' );
	vst_assert_same( 200, $deliver( 'PAYMENT.CAPTURE.REFUNDED', $partial_refund )->get_status(), 'Duplicate dashboard event is acknowledged' );
	vst_assert_same( 1, count( $reload()->get_refunds() ), 'Duplicate event does not create another WooCommerce refund' );

	// Simulate interruption after writing the WooCommerce refund and before saving the ledger.
	$reloaded = $reload();
	$reloaded->delete_meta_data( $history_key );
	$reloaded->save_meta_data();
	vst_assert_same( 200, $deliver( 'PAYMENT.CAPTURE.REFUNDED', $partial_refund )->get_status(), 'Replay recovers the ledger from the saved refund identity' );
	vst_assert_same( 1, count( $reload()->get_refunds() ), 'Ledger recovery reuses the saved WooCommerce refund' );

	$remaining_refund                    = $partial_refund;
	$remaining_refund['id']              = 'VST-DASHBOARD-REFUND-2';
	$remaining_refund['amount']['value'] = '4.40';
	$remaining_refund['links']           = array(
		array(
			'rel'  => 'up',
			'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/' . $capture_id,
		),
	);
	unset( $remaining_refund['custom_id'] );
	$payments['captures'][0]['status']   = 'REFUNDED';
	$payments['refunds'][]               = $remaining_refund;
	update_option( $option, $remote, false );
	vst_assert_true(
		$handlers[0]->responsible_for_request( $request( 'PAYMENT.CAPTURE.REFUNDED', $remaining_refund ) ),
		'Dashboard refund without custom_id is linked through the capture transaction ID'
	);
	$unreconciled = wc_create_refund( array( 'order_id' => $wc_id, 'amount' => '1', 'refund_payment' => false ) );
	if ( ! $unreconciled instanceof WC_Order_Refund ) {
		throw new RuntimeException( 'Could not create the unreconciled fixture refund.' );
	}
	try {
		vst_assert_same( 409, $deliver( 'PAYMENT.CAPTURE.REFUNDED', $remaining_refund )->get_status(), 'Unexplained WooCommerce refunds block further reconciliation' );
		vst_assert_same( 2, count( $reload()->get_refunds() ), 'Blocked reconciliation adds no refund' );
	} finally {
		$unreconciled->delete( true );
		// The next webhook arrives in a fresh request after the fixture edit.
		WC_Cache_Helper::invalidate_cache_group( 'orders' );
	}
	vst_assert_same( 200, $deliver( 'PAYMENT.CAPTURE.REFUNDED', $remaining_refund )->get_status(), 'Remaining completed refund closes the converted order' );
	vst_assert_same( '135005.00', wc_format_decimal( $reload()->get_total_refunded(), 2 ), 'Final refund exhausts the original VND total despite quote rounding' );
	vst_assert_same( array( 100, 440 ), array_column( $reload()->get_meta( $history_key ), 'usd_cents' ), 'Refund ledger accounts for all 540 USD cents once' );
	$refunds = $reload()->get_refunds();
	vst_assert_same( 2, count( $refunds ), 'Two completed Dashboard refunds yield exactly two WooCommerce records' );
	foreach ( $refunds as $refund ) {
		vst_assert_same( 'VND', $refund->get_currency(), 'WooCommerce refund record uses VND' );
		vst_assert_true( $refund->get_refunded_payment(), 'WooCommerce recognizes that PayPal already moved funds' );
	}
	$outbound_refunds = array_filter(
		get_option( 'vst104_http', array() ),
		static function ( array $call ): bool {
			return 'POST' === $call['method'] && '/refund' === substr( $call['path'], -7 );
		}
	);
	vst_assert_same( array(), $outbound_refunds, 'Dashboard reconciliation never sends another PayPal refund' );
} finally {
	$reloaded = $reload();
	foreach ( $reloaded->get_refunds() as $refund ) {
		$refund->delete( true );
	}
	$reloaded->delete( true );
	delete_option( $option );
}

vst_finish_contract_suite( 'VST-104 WooCommerce/PPCP converted webhook dispatcher (simulated PayPal transport)' );
