<?php
/**
 * Reconciles converted orders after PPCP has verified the PayPal webhook.
 *
 * @package VietnamCommerceKit
 */

use WooCommerce\PayPalCommerce\ApiClient\Endpoint\OrderEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Helper\PayPalOrderLock;
use WooCommerce\PayPalCommerce\Vendor\Psr\Log\LoggerInterface;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\WcGateway\Processor\AuthorizedPaymentsProcessor;
use WooCommerce\PayPalCommerce\Webhooks\Handler\RequestHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-vietnam-commerce-kit-paypal-outbound-refund.php';

final class Yoohw_Vietnam_Store_Tools_PayPal_Webhook implements RequestHandler {

	private const REFUND_RECORD = '_yoohw_vietnam_store_tools_paypal_refund_record';

	private $orders;
	private $lock;
	private $logger;
	private $outbound;

	public function __construct( OrderEndpoint $orders, PayPalOrderLock $lock, LoggerInterface $logger, Yoohw_Vietnam_Store_Tools_PayPal_Outbound_Refund $outbound ) {
		$this->orders = $orders;
		$this->lock   = $lock;
		$this->logger = $logger;
		$this->outbound = $outbound;
	}

	public function event_types(): array {
		return array( 'CHECKOUT.ORDER.COMPLETED', 'PAYMENT.CAPTURE.COMPLETED', 'PAYMENT.CAPTURE.REFUNDED' );
	}

	public function responsible_for_request( WP_REST_Request $request ): bool {
		return $this->converted_order( $request ) instanceof WC_Order;
	}

	public function handle_request( WP_REST_Request $request ): WP_REST_Response {
		try {
			$order = $this->converted_order( $request );
			if ( ! $order ) {
				return $this->response( 409 );
			}
			$paypal_id = (string) $order->get_meta( PayPalGateway::ORDER_ID_META_KEY );
			if ( '' === $paypal_id || ! $this->lock->acquire( $paypal_id ) ) {
				return $this->response( 503 );
			}
			try {
				$order->get_data_store()->read( $order );
				$this->reconcile( $request, $order, $paypal_id );
				return $this->response( 200 );
			} finally {
				$this->lock->release( $paypal_id );
			}
		} catch ( InvalidArgumentException | UnexpectedValueException $error ) {
			$this->logger->warning( 'VST declined an inconsistent converted PayPal webhook.' );
			return $this->response( 409 );
		} catch ( Throwable $error ) {
			$this->logger->warning( 'VST could not reconcile a converted PayPal webhook. PayPal may retry it.' );
			return $this->response( 503 );
		}
	}

	private function response( int $status ): WP_REST_Response {
		return new WP_REST_Response( array( 'success' => 200 === $status ), $status );
	}

	private function converted_order( WP_REST_Request $request ): ?WC_Order {
		if ( ! in_array( $request['event_type'], $this->event_types(), true ) || ! is_array( $request['resource'] ) ) {
			return null;
		}
		$resource = $request['resource'];
		$units    = 'CHECKOUT.ORDER.COMPLETED' === $request['event_type'] ? (array) ( $resource['purchase_units'] ?? array() ) : array( $resource );
		foreach ( $units as $unit ) {
			$id = $unit['custom_id'] ?? '';
			if ( is_scalar( $id ) && ctype_digit( (string) $id ) && (int) $id > 0 ) {
				$order = wc_get_order( (int) $id );
				if ( $order instanceof WC_Order && $order->meta_exists( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::SNAPSHOT_META ) ) {
					return $order;
				}
			}
		}
		if ( 'PAYMENT.CAPTURE.REFUNDED' === $request['event_type'] && empty( $resource['custom_id'] ) ) {
			$capture_id = $this->refund_capture_id( $resource );
			if ( '' !== $capture_id ) {
				$matches = wc_get_orders( array( 'transaction_id' => $capture_id, 'limit' => 2 ) );
				if ( 1 === count( $matches ) && $matches[0]->meta_exists( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::SNAPSHOT_META ) ) {
					return $matches[0];
				}
			}
		}
		return null;
	}

	/** Read an identifier only. PayPal readback always uses the configured API endpoint. */
	private function refund_capture_id( array $resource ): string {
		$id = (string) ( $resource['supplementary_data']['related_ids']['capture_id'] ?? '' );
		foreach ( (array) ( $resource['links'] ?? array() ) as $link ) {
			if ( 'up' === ( $link['rel'] ?? '' )
				&& preg_match( '#^/v2/payments/captures/([A-Za-z0-9-]+)$#', (string) wp_parse_url( $link['href'] ?? '', PHP_URL_PATH ), $match ) ) {
				if ( '' !== $id && $id !== $match[1] ) {
					return '';
				}
				$id = $match[1];
			}
		}
		return 1 === preg_match( '/^[A-Za-z0-9-]+$/D', $id ) ? $id : '';
	}

	private function reconcile( WP_REST_Request $request, WC_Order $order, string $paypal_id ): void {
		$snapshot = $order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::SNAPSHOT_META );
		if ( ! Yoohw_Vietnam_Store_Tools_PayPal_Conversion::validate_snapshot( $snapshot )
			|| $paypal_id !== $snapshot['paypal_order_id']
			|| $paypal_id !== $order->get_meta( PayPalGateway::ORDER_ID_META_KEY )
			|| Yoohw_Vietnam_Store_Tools_PayPal_Conversion::GATEWAY_ID !== $order->get_payment_method()
			|| 'VND' !== $order->get_currency()
			|| wc_format_decimal( $snapshot['vnd_total'], 2 ) !== wc_format_decimal( $order->get_total(), 2 ) ) {
			throw new UnexpectedValueException( 'Invalid converted WooCommerce order.' );
		}

		$remote   = $this->orders->order( $paypal_id );
		$units    = $remote->purchase_units();
		$unit     = $units[0] ?? null;
		$payment  = $unit ? $unit->payments() : null;
		$captures = $payment ? $payment->captures() : array();
		$capture  = $captures[0] ?? null;
		if ( $remote->id() !== $paypal_id || 'CAPTURE' !== $remote->intent() || 1 !== count( $units )
			|| $unit->custom_id() !== (string) $order->get_id()
			|| $unit->reference_id() !== $snapshot['payload']['purchase_units'][0]['reference_id']
			|| 1 !== count( $captures ) || ! $capture->final_capture()
			|| 'USD' !== $capture->amount()->currency_code() || $snapshot['usd_total'] !== $capture->amount()->value_str() ) {
			throw new UnexpectedValueException( 'PayPal capture does not match the converted order.' );
		}

		$resource = $request['resource'];
		if ( 'PAYMENT.CAPTURE.REFUNDED' === $request['event_type'] ) {
			$this->reconcile_refund( $order, $snapshot, $resource, $capture, $payment->refunds() );
			if ( ! $order->get_date_paid() && ! $order->is_paid() && $capture->status()->is( 'PARTIALLY_REFUNDED' )
				&& $this->all_refunds_reconciled( $order, $payment->refunds() ) ) {
				$this->complete_payment( $order, $capture->id() );
			}
			return;
		}
		if ( 'CHECKOUT.ORDER.COMPLETED' === $request['event_type'] ) {
			$event_units = $resource['purchase_units'] ?? array();
			if ( $paypal_id !== ( $resource['id'] ?? '' ) || ! is_array( $event_units ) || 1 !== count( $event_units )
				|| $capture->id() !== ( $event_units[0]['payments']['captures'][0]['id'] ?? '' ) ) {
				throw new UnexpectedValueException( 'Order completion event does not match the verified capture.' );
			}
		} elseif ( $capture->id() !== ( $resource['id'] ?? '' )
			|| 'USD' !== ( $resource['amount']['currency_code'] ?? '' )
			|| $snapshot['usd_total'] !== ( $resource['amount']['value'] ?? '' ) ) {
			throw new UnexpectedValueException( 'Capture event does not match the verified capture.' );
		}
		if ( $order->get_date_paid() || $order->is_paid() ) {
			return;
		}
		if ( $capture->status()->is( 'COMPLETED' ) ) {
			$this->complete_payment( $order, $capture->id() );
			return;
		}
		if ( ! ( $capture->status()->is( 'PARTIALLY_REFUNDED' ) || $capture->status()->is( 'REFUNDED' ) ) ) {
			throw new UnexpectedValueException( 'Converted payment cannot be completed.' );
		}
		// A Dashboard webhook may lack a Woo order hint before the capture was saved.
		// The signed capture event plus authenticated single-capture readback binds its refunds.
		$transaction_id = $order->get_transaction_id();
		if ( '' !== $transaction_id && $capture->id() !== $transaction_id ) {
			throw new UnexpectedValueException( 'WooCommerce is already linked to another transaction.' );
		}
		if ( '' === $transaction_id ) {
			$order->set_transaction_id( $capture->id() );
			$order->save();
		}
		$refunds = $payment->refunds();
		foreach ( $this->outstanding_refunds( $order, $refunds ) as $refund ) {
			$this->reconcile_refund(
				$order,
				$snapshot,
				array( 'id' => $refund->id(), 'amount' => $refund->amount()->to_array() ),
				$capture,
				$refunds
			);
			$order->get_data_store()->read( $order );
		}
		if ( ! $this->all_refunds_reconciled( $order, $refunds ) ) {
			throw new RuntimeException( 'PayPal refunded capture is not yet reconciled.' );
		}
		if ( $capture->status()->is( 'REFUNDED' ) ) {
			$this->verify_local_total( $order, (int) $snapshot['vnd_total'] );
		} else {
			$this->complete_payment( $order, $capture->id() );
		}
	}

	private function outstanding_refunds( WC_Order $order, array $provider_refunds ): array {
		$history   = $order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::REFUNDS_META );
		$recorded  = is_array( $history ) ? array_column( $history, 'refund_id' ) : array();
		$bound_ids = array();
		foreach ( $order->get_refunds() as $refund ) {
			$saved = $refund->get_meta( self::REFUND_RECORD );
			if ( is_array( $saved ) && isset( $saved['refund_id'] ) ) {
				$bound_ids[] = $saved['refund_id'];
			}
		}
		$recover = array();
		$new     = array();
		foreach ( $provider_refunds as $refund ) {
			if ( ! $refund->status()->is( 'COMPLETED' ) || in_array( $refund->id(), $recorded, true ) ) {
				continue;
			}
			if ( in_array( $refund->id(), $bound_ids, true ) ) {
				$recover[] = $refund;
			} else {
				$new[] = $refund;
			}
		}
		return array_merge( $recover, $new );
	}

	private function complete_payment( WC_Order $order, string $capture_id ): void {
		if ( ! $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			throw new UnexpectedValueException( 'WooCommerce order cannot be marked paid.' );
		}
		$order->update_meta_data( AuthorizedPaymentsProcessor::CAPTURED_META_KEY, 'true' );
		if ( ! $order->payment_complete( $capture_id ) ) {
			throw new RuntimeException( 'Could not complete the converted payment.' );
		}
	}

	private function reconcile_refund( WC_Order $order, array $snapshot, array $resource, $capture, array $provider_refunds ): void {
		$refund_id  = $resource['id'] ?? '';
		$usd        = $resource['amount']['value'] ?? '';
		$capture_id = $this->refund_capture_id( $resource );
		if ( ! is_string( $refund_id ) || '' === $refund_id || ! is_string( $usd ) || 'USD' !== ( $resource['amount']['currency_code'] ?? '' )
			|| ( '' !== $capture_id && $capture_id !== $capture->id() )
			|| ! ( $order->get_date_paid() || $order->is_paid() || $order->has_status( array( 'pending', 'on-hold', 'refunded' ) ) )
			|| ! ( $capture->status()->is( 'PARTIALLY_REFUNDED' ) || $capture->status()->is( 'REFUNDED' ) ) ) {
			throw new UnexpectedValueException( 'Invalid converted PayPal refund event.' );
		}
		$refund = null;
		foreach ( $provider_refunds as $candidate ) {
			if ( $candidate->id() === $refund_id ) {
				$refund = $candidate;
				break;
			}
		}
		if ( ! $refund || ! $refund->status()->is( 'COMPLETED' )
			|| 'USD' !== $refund->amount()->currency_code() || $usd !== $refund->amount()->value_str() ) {
			throw new RuntimeException( 'Completed PayPal refund is not available for reconciliation.' );
		}
		if ( $this->outbound->recover_completed( $order, $capture->id(), $refund, $provider_refunds ) ) {
			return;
		}
		$history = $order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::REFUNDS_META );
		$history = '' === $history ? array() : $history;
		if ( ! is_array( $history ) ) {
			throw new UnexpectedValueException( 'Invalid converted refund history.' );
		}
		$usd_cents    = (int) str_replace( '.', '', $usd );
		$expected_vnd = 0;
		$recorded     = false;
		foreach ( $history as $entry ) {
			if ( ( $entry['capture_id'] ?? '' ) !== $capture->id() || empty( $entry['refund_id'] ) || (int) ( $entry['usd_cents'] ?? 0 ) < 1 || (int) ( $entry['vnd_amount'] ?? 0 ) < 1 ) {
				throw new UnexpectedValueException( 'Converted refund history is inconsistent.' );
			}
			if ( $entry['refund_id'] === $refund_id ) {
				if ( (int) $entry['usd_cents'] !== $usd_cents ) {
					throw new UnexpectedValueException( 'Refund amount changed.' );
				}
				$recorded = true;
			}
			$expected_vnd += (int) $entry['vnd_amount'];
		}
		if ( $recorded ) {
			$this->verify_local_total( $order, $expected_vnd );
			return;
		}

		$operation = $order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Outbound_Refund::META );
		if ( '' !== $operation && ( ! is_array( $operation ) || ! in_array( $operation['refund_id'] ?? '', array_column( $history, 'refund_id' ), true ) ) ) {
			// An unresolved outgoing refund can still be the same provider refund.
			// Retry through the original WooCommerce operation so its VND assignment is preserved.
			throw new RuntimeException( 'An outbound PayPal refund is awaiting WooCommerce reconciliation.' );
		}

		$vnd   = Yoohw_Vietnam_Store_Tools_PayPal_Conversion::calculate_external_refund_vnd( $snapshot, $history, $usd );
		$entry = array(
			'vnd_amount' => $vnd,
			'usd_cents'  => $usd_cents,
			'capture_id' => $capture->id(),
			'refund_id'  => $refund_id,
		);
		$record = $this->find_wc_refund( $order, $entry );
		$this->verify_local_total( $order, $expected_vnd + ( $record ? (int) $vnd : 0 ) );
		if ( ! $record ) {
			$this->create_wc_refund( $order, $entry );
		} elseif ( wc_format_decimal( $expected_vnd + (int) $vnd, 2 ) === wc_format_decimal( $snapshot['vnd_total'], 2 )
			&& ! $order->has_status( 'refunded' ) ) {
			// The refund row may have survived before WooCommerce set the parent status.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Honor WooCommerce's existing full-refund status policy during recovery.
			$status = apply_filters( 'woocommerce_order_fully_refunded_status', 'refunded', $order->get_id(), $record->get_id() );
			if ( $status && ! $order->has_status( $status ) && ! $order->update_status( $status ) ) {
				throw new RuntimeException( 'Could not restore the fully refunded order status.' );
			}
		}
		$entry['created_at'] = gmdate( 'c' );
		$history[]          = $entry;
		$order->update_meta_data( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::REFUNDS_META, $history );
		$order->save_meta_data();
	}

	private function all_refunds_reconciled( WC_Order $order, array $provider_refunds ): bool {
		$history = $order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::REFUNDS_META );
		if ( ! is_array( $history ) || empty( $provider_refunds ) ) {
			return false;
		}
		$recorded = array_column( $history, 'usd_cents', 'refund_id' );
		$completed = 0;
		foreach ( $provider_refunds as $refund ) {
			if ( $refund->status()->is( 'FAILED' ) || $refund->status()->is( 'CANCELLED' ) ) {
				continue;
			}
			++$completed;
			if ( ! $refund->status()->is( 'COMPLETED' ) || 'USD' !== $refund->amount()->currency_code()
				|| ( $recorded[ $refund->id() ] ?? null ) !== (int) str_replace( '.', '', $refund->amount()->value_str() ) ) {
				return false;
			}
		}
		if ( 0 === $completed || $completed !== count( $recorded ) ) {
			return false;
		}
		$this->verify_local_total( $order, (int) array_sum( array_column( $history, 'vnd_amount' ) ) );
		return true;
	}

	private function verify_local_total( WC_Order $order, int $expected_vnd ): void {
		foreach ( $order->get_refunds() as $refund ) {
			if ( ! $refund->get_refunded_payment() || 'VND' !== $refund->get_currency() ) {
				throw new UnexpectedValueException( 'WooCommerce contains an unconfirmed refund.' );
			}
		}
		if ( wc_format_decimal( $expected_vnd, 2 ) !== wc_format_decimal( $order->get_total_refunded(), 2 ) ) {
			throw new UnexpectedValueException( 'WooCommerce contains an unreconciled refund.' );
		}
	}

	private function find_wc_refund( WC_Order $order, array $entry ): ?WC_Order_Refund {
		$matching = null;
		foreach ( $order->get_refunds() as $refund ) {
			$saved = $refund->get_meta( self::REFUND_RECORD );
			if ( ( $saved['refund_id'] ?? '' ) !== $entry['refund_id'] ) {
				continue;
			}
			if ( $matching || $saved !== $entry || ! $refund->get_refunded_payment()
				|| 'VND' !== $refund->get_currency()
				|| wc_format_decimal( $refund->get_amount(), 2 ) !== wc_format_decimal( $entry['vnd_amount'], 2 )
				|| wc_format_decimal( $refund->get_total(), 2 ) !== wc_format_decimal( '-' . $entry['vnd_amount'], 2 ) ) {
				throw new UnexpectedValueException( 'Existing WooCommerce refund does not match PayPal.' );
			}
			$matching = $refund;
		}
		return $matching;
	}

	private function create_wc_refund( WC_Order $order, array $entry ): void {
		$reason = sprintf( 'PayPal refund %s', $entry['refund_id'] );
		$bind   = static function ( WC_Order_Refund $refund ) use ( $order, $entry, $reason ) {
			if ( ! $refund->get_id() && $refund->get_parent_id() === $order->get_id() && $refund->get_reason() === $reason
				&& wc_format_decimal( $refund->get_amount(), 2 ) === wc_format_decimal( $entry['vnd_amount'], 2 ) ) {
				$refund->update_meta_data( self::REFUND_RECORD, $entry );
				$refund->set_total( '-' . $entry['vnd_amount'] );
				$refund->set_refunded_payment( true );
			}
		};
		add_action( 'woocommerce_before_order_refund_object_save', $bind );
		try {
			$refund = wc_create_refund(
				array(
					'order_id'       => $order->get_id(),
					'amount'         => $entry['vnd_amount'],
					'reason'         => $reason,
					'refund_payment' => false,
				)
			);
			if ( ! $refund instanceof WC_Order_Refund || $entry !== $refund->get_meta( self::REFUND_RECORD ) ) {
				throw new RuntimeException( 'Could not save the converted WooCommerce refund.' );
			}
		} finally {
			remove_action( 'woocommerce_before_order_refund_object_save', $bind );
		}
	}
}
