<?php
/**
 * Durable outbound refund state for converted WooCommerce orders.
 *
 * @package VietnamCommerceKit
 */

use WooCommerce\PayPalCommerce\ApiClient\Endpoint\OrderEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\PaymentsEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Capture;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Refund;
use WooCommerce\PayPalCommerce\ApiClient\Entity\RefundCapture;
use WooCommerce\PayPalCommerce\ApiClient\Exception\RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Yoohw_Vietnam_Store_Tools_PayPal_Outbound_Refund {

	public const META = '_yoohw_vietnam_store_tools_paypal_outbound_refund';

	// PayPal documents up to 45 days for the captured-payment refund request ID.
	// Use a smaller window. A known refund ID is always reconciled by reading it.
	private const RETRY_WINDOW = DAY_IN_SECONDS;

	private $orders;
	private $payments;
	private $host;
	private $connection;

	public function __construct( OrderEndpoint $orders, PaymentsEndpoint $payments, string $host, string $client_id, string $merchant_id ) {
		$this->orders     = $orders;
		$this->payments   = $payments;
		$this->host       = rtrim( $host, '/' );
		$this->connection = '' !== $client_id && '' !== $merchant_id
			? hash( 'sha256', wp_json_encode( array( $this->host, $client_id, $merchant_id ) ) )
			: '';
	}

	/**
	 * Read WooCommerce's confirmation separately from VST's provider history.
	 * The current wc_create_refund call has already saved its provisional refund.
	 */
	public function prepare_woo_refund( WC_Order $order, WC_Order_Refund $woo_refund, string $vnd_amount, string $reason ): string {
		$operation = $this->operation( $order, false );
		$history   = $this->history( $order );
		$balance   = $this->woo_balance( $order, $woo_refund );
		$recorded  = (int) array_sum( array_column( $history, 'vnd_amount' ) );
		if ( $woo_refund->get_reason() !== $reason
			|| ! $this->matches_woo_refund( $order, $woo_refund, $vnd_amount ) ) {
			throw new RuntimeException( 'The provisional WooCommerce refund does not match the requested refund.' );
		}

		$intent = $this->intent( $vnd_amount, $reason );
		$known  = $operation['refund_id'] ?? '';
		if ( '' !== $known && in_array( $known, array_column( $history, 'refund_id' ), true ) ) {
			if ( $balance === $recorded ) {
				$this->clear( $order );
			} elseif ( $balance === $recorded - (int) $operation['vnd_amount']
				&& $this->connection === $operation['connection']
				&& $intent === ( $operation['intent'] ?? '' ) && ! wc_get_order( $operation['woo_refund_id'] ?? 0 ) ) {
				// PayPal and the ledger completed. Only replace the deleted Woo row.
				$operation['woo_refund_id'] = $woo_refund->get_id();
				$this->save( $order, $operation );
				return $known;
			} else {
				throw new RuntimeException( 'A completed PayPal refund requires WooCommerce reconciliation.' );
			}
		} elseif ( $balance !== $recorded ) {
			throw new RuntimeException( 'WooCommerce and PayPal refund records require reconciliation.' );
		}

		if ( in_array( $intent, array_column( $history, 'outbound_intent' ), true ) ) {
			throw new RuntimeException( 'This refund amount and reason were already processed. Use a distinct reason for a separate refund.' );
		}
		return '';
	}

	public function complete( WC_Order $order, Order $paypal_order, RefundCapture $refund, WC_Order_Refund $woo_refund, string $vnd_amount, int $usd_cents, array $history ): string {
		$capture_id = $refund->for_capture()->id();
		if ( '' === $this->connection || ! preg_match( '#^https://api(?:-m)?(?:\.sandbox)?\.paypal\.com$#D', $this->host )
			|| ! preg_match( '/^[A-Za-z0-9-]+$/D', $capture_id ) ) {
			throw new RuntimeException( 'The PayPal connection cannot safely retry a converted refund.' );
		}
		$operation = $this->operation( $order );
		$identity  = array(
			'paypal_order_id' => $paypal_order->id(),
			'capture_id'      => $capture_id,
			'connection'      => $this->connection,
			'vnd_amount'      => $vnd_amount,
			'usd_cents'       => $usd_cents,
		);
		$intent = $this->intent( $vnd_amount, $refund->note_to_payer() );
		if ( ! $operation ) {
			$known_refunds = array_column( $history, 'refund_id' );
			foreach ( $paypal_order->purchase_units()[0]->payments()->refunds() as $existing ) {
				if ( ! $existing->status()->is( 'CANCELLED' ) && ! $existing->status()->is( 'FAILED' )
					&& ! in_array( $existing->id(), $known_refunds, true ) ) {
					throw new RuntimeException( 'Resolve the existing PayPal refund before sending another.' );
				}
			}
			$request_id = wp_generate_uuid4();
			$operation  = $identity + array(
				'request_id'    => $request_id,
				'invoice_id'    => 'VST-RF-' . $request_id,
				'intent'        => $intent,
				'woo_refund_id' => $woo_refund->get_id(),
				'started_at'    => time(),
				'refund_id'     => '',
			);
		} elseif ( array_intersect_key( $operation, $identity ) !== $identity
			|| $intent !== ( $operation['intent'] ?? $intent )
			|| ( ! empty( $operation['woo_refund_id'] ) && $woo_refund->get_id() !== $operation['woo_refund_id']
				&& wc_get_order( $operation['woo_refund_id'] ) ) ) {
			throw new RuntimeException( 'Retry the original converted refund with the same amount, reason and PayPal connection.' );
		}

		if ( ! empty( $operation['invoice_id'] ) ) {
			$refund = new RefundCapture( $refund->for_capture(), $operation['invoice_id'], $refund->note_to_payer(), $refund->amount() );
		}
		$body_hash = hash( 'sha256', wp_json_encode( $refund->to_array() ) );
		if ( $body_hash !== ( $operation['body_hash'] ?? $body_hash ) ) {
			throw new RuntimeException( 'The original PayPal refund request body has changed.' );
		}
		$operation['body_hash']     = $body_hash;
		$operation['intent']        = $intent;
		$operation['woo_refund_id'] = $woo_refund->get_id();
		$this->save( $order, $operation );

		if ( '' === $operation['refund_id'] ) {
			$age = time() - $operation['started_at'];
			if ( $age >= 0 && $age < self::RETRY_WINDOW ) {
				$operation['refund_id'] = $this->send( $refund, $operation );
				$this->save( $order, $operation );
			} elseif ( empty( $operation['invoice_id'] ) ) {
				throw new RuntimeException( 'The PayPal refund retry window has expired. Reconcile the original request before refunding again.' );
			}
		}

		$verified = $this->orders->order( $paypal_order->id() );
		$snapshot = $order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::SNAPSHOT_META );
		if ( $capture_id !== $this->verified_capture( $order, $verified, $snapshot )->id() ) {
			throw new RuntimeException( 'The PayPal refund could not be bound to the original capture.' );
		}
		$candidate = $this->find_provider_refund( $operation, $verified->purchase_units()[0]->payments()->refunds() );
		if ( $candidate ) {
			if ( $candidate->status()->is( 'FAILED' ) || $candidate->status()->is( 'CANCELLED' ) ) {
				$this->clear( $order );
				throw new RuntimeException( 'PayPal reports that the refund did not complete.' );
			}
			if ( $candidate->status()->is( 'COMPLETED' ) ) {
				$this->record_completed( $order, $operation, $candidate, $history );
				return $candidate->id();
			}
		}
		throw new RuntimeException( 'PayPal has not confirmed the refund. Retry the same WooCommerce refund to check its status.' );
	}

	public function verified_capture( WC_Order $order, Order $paypal_order, array $snapshot ): Capture {
		$units       = $paypal_order->purchase_units();
		$unit        = $units[0] ?? null;
		$payments    = $unit ? $unit->payments() : null;
		$captures    = $payments ? $payments->captures() : array();
		$capture     = $captures[0] ?? null;
		$transaction = $order->get_transaction_id();
		if ( $snapshot['paypal_order_id'] !== $paypal_order->id() || 'CAPTURE' !== $paypal_order->intent()
			|| 1 !== count( $units ) || (string) $order->get_id() !== $unit->custom_id()
			|| $snapshot['payload']['purchase_units'][0]['reference_id'] !== $unit->reference_id()
			|| 1 !== count( $captures ) || ! $capture->final_capture()
			|| ( '' !== $transaction && $capture->id() !== $transaction )
			|| 'USD' !== $capture->amount()->currency_code()
			|| $snapshot['usd_total'] !== $capture->amount()->value_str() ) {
			throw new RuntimeException( 'The PayPal capture does not match the converted WooCommerce order.' );
		}
		return $capture;
	}

	/**
	 * Called only by verified webhook reconciliation under the shared PayPal order lock.
	 * Return false for a refund unrelated to the current operation.
	 */
	public function recover_completed( WC_Order $order, string $capture_id, Refund $refund, array $provider_refunds ): bool {
		$operation = $this->operation( $order, false );
		if ( ! $operation || empty( $operation['woo_refund_id'] ) || empty( $operation['intent'] ) ) {
			return false;
		}
		$history  = $this->history( $order );
		$recorded = in_array( $operation['refund_id'], array_column( $history, 'refund_id' ), true );
		if ( $recorded && $operation['refund_id'] !== $refund->id() ) {
			return false;
		}
		$candidate = $this->find_provider_refund( $operation, $provider_refunds );
		if ( ! $candidate || $candidate->id() !== $refund->id() ) {
			return false;
		}
		if ( $capture_id !== $operation['capture_id'] || ! $candidate->status()->is( 'COMPLETED' ) ) {
			throw new RuntimeException( 'The provider refund does not match the original WooCommerce operation.' );
		}
		$row     = wc_get_order( $operation['woo_refund_id'] );
		if ( ! $row instanceof WC_Order_Refund || ! $this->matches_woo_refund( $order, $row, $operation['vnd_amount'] )
			|| $operation['intent'] !== $this->intent( $operation['vnd_amount'], $row->get_reason() ) ) {
			throw new RuntimeException( 'Retry the original WooCommerce refund to restore its local record.' );
		}
		if ( $this->connection !== $operation['connection'] ) {
			if ( $recorded && $row->get_refunded_payment() ) {
				return false;
			}
			throw new RuntimeException( 'The original PayPal connection is required to recover this refund.' );
		}
		$balance  = $this->woo_balance( $order, $row );
		$expected = (int) array_sum( array_column( $history, 'vnd_amount' ) );
		if ( $recorded && ! $row->get_refunded_payment() ) {
			$expected -= (int) $operation['vnd_amount'];
		}
		if ( $balance !== $expected || ( ! $recorded && $row->get_refunded_payment() ) ) {
			throw new RuntimeException( 'WooCommerce refund totals do not match the confirmed operation.' );
		}
		if ( ! $recorded ) {
			$this->record_completed( $order, $operation, $candidate, $history );
		}
		if ( ! $row->get_refunded_payment() ) {
			$row->set_refunded_payment( true );
			$row->save();
			$row->get_data_store()->read( $row );
			if ( ! $row->get_refunded_payment() ) {
				throw new RuntimeException( 'Could not confirm the original WooCommerce refund record.' );
			}
		}
		$partial = $order->get_remaining_refund_amount() > 0
			|| ( count( $row->get_items() ) > 0 && $order->has_free_item() && $order->get_remaining_refund_items() > 0 );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Honor WooCommerce's existing partial-refund policy during recovery.
		if ( ! apply_filters( 'woocommerce_order_is_partially_refunded', $partial, $order->get_id(), $row->get_id() ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Honor WooCommerce's existing full-refund status policy during recovery.
			$status = apply_filters( 'woocommerce_order_fully_refunded_status', 'refunded', $order->get_id(), $row->get_id() );
			if ( $status && ! $order->has_status( $status ) && ! $order->update_status( $status ) ) {
				throw new RuntimeException( 'Could not recover the fully refunded WooCommerce order status.' );
			}
		}
		return true;
	}

	private function matches_woo_refund( WC_Order $order, WC_Order_Refund $refund, string $vnd ): bool {
		return $refund->get_parent_id() === $order->get_id() && 'VND' === $refund->get_currency()
			&& wc_format_decimal( $vnd, 2 ) === wc_format_decimal( $refund->get_amount(), 2 )
			&& wc_format_decimal( '-' . $vnd, 2 ) === wc_format_decimal( $refund->get_total(), 2 );
	}

	private function history( WC_Order $order ): array {
		$history = $order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::REFUNDS_META );
		if ( '' === $history ) {
			return array();
		}
		if ( ! is_array( $history ) ) {
			throw new RuntimeException( 'Invalid converted refund history.' );
		}
		return $history;
	}

	private function woo_balance( WC_Order $order, WC_Order_Refund $current ): int {
		$balance = 0;
		$found   = false;
		foreach ( $order->get_refunds() as $refund ) {
			$found = $found || $current->get_id() === $refund->get_id();
			if ( 'VND' !== $refund->get_currency()
				|| ( ! $refund->get_refunded_payment() && $current->get_id() !== $refund->get_id() ) ) {
				throw new RuntimeException( 'WooCommerce contains an unrelated or unconfirmed refund.' );
			}
			if ( $refund->get_refunded_payment() ) {
				$balance += (int) $refund->get_amount();
			}
		}
		if ( ! $found ) {
			throw new RuntimeException( 'The exact WooCommerce refund record is missing.' );
		}
		return $balance;
	}

	private function intent( string $vnd, string $reason ): string {
		return hash( 'sha256', wp_json_encode( array( $vnd, trim( $reason ) ) ) );
	}

	private function find_provider_refund( array $operation, array $refunds ): ?Refund {
		$known   = $operation['refund_id'];
		$invoice = $operation['invoice_id'] ?? '';
		$match   = null;
		foreach ( $refunds as $refund ) {
			$id_matches      = '' !== $known && $known === $refund->id();
			$invoice_matches = '' !== $invoice && $invoice === $refund->invoice_id();
			if ( ! $id_matches && ! $invoice_matches ) {
				continue;
			}
			if ( $match || ( '' !== $known && ! $id_matches ) || ( '' !== $invoice && ! $invoice_matches )
				|| 'USD' !== $refund->amount()->currency_code()
				|| number_format( $operation['usd_cents'] / 100, 2, '.', '' ) !== $refund->amount()->value_str() ) {
				throw new RuntimeException( 'PayPal refund identity or amount does not match the original request.' );
			}
			$match = $refund;
		}
		return $match;
	}

	private function record_completed( WC_Order $order, array $operation, Refund $refund, array $history ): void {
		$operation['refund_id'] = $refund->id();
		$this->save( $order, $operation );
		$history[] = array(
			'vnd_amount'      => $operation['vnd_amount'],
			'usd_cents'       => $operation['usd_cents'],
			'capture_id'      => $operation['capture_id'],
			'refund_id'       => $refund->id(),
			'outbound_intent' => $operation['intent'],
			'created_at'      => gmdate( 'c' ),
		);
		$key = Yoohw_Vietnam_Store_Tools_PayPal_Conversion::REFUNDS_META;
		$order->update_meta_data( $key, $history );
		$order->save_meta_data();
		$order->read_meta_data( true );
		if ( $history !== $order->get_meta( $key ) ) {
			throw new RuntimeException( 'Could not persist the confirmed PayPal refund in the conversion ledger.' );
		}
	}

	private function operation( WC_Order $order, bool $require_connection = true ): array {
		$operation = $order->get_meta( self::META );
		if ( '' === $operation ) {
			return array();
		}
		if ( ! is_array( $operation ) || ! wp_is_uuid( $operation['request_id'] ?? '', 4 )
			|| ! is_int( $operation['started_at'] ?? null ) || ! is_string( $operation['refund_id'] ?? null )
			|| ! is_string( $operation['vnd_amount'] ?? null ) || ! is_string( $operation['connection'] ?? null )
			|| ( $require_connection && $this->connection !== $operation['connection'] ) ) {
			throw new RuntimeException( 'The stored PayPal refund operation cannot be resumed safely.' );
		}
		return $operation;
	}

	private function save( WC_Order $order, array $operation ): void {
		$order->update_meta_data( self::META, $operation );
		$order->save_meta_data();
		$order->read_meta_data( true );
		if ( $order->get_meta( self::META ) !== $operation ) {
			throw new RuntimeException( 'Could not persist the PayPal refund operation.' );
		}
	}

	private function clear( WC_Order $order ): void {
		$order->delete_meta_data( self::META );
		$order->save_meta_data();
		$order->read_meta_data( true );
		if ( '' !== $order->get_meta( self::META ) ) {
			throw new RuntimeException( 'Could not clear the resolved PayPal refund operation.' );
		}
	}

	private function send( RefundCapture $refund, array $operation ): string {
		$url        = $this->host . '/v2/payments/captures/' . $operation['capture_id'] . '/refund';
		$request_id = $operation['request_id'];
		$replay_id  = '';
		// WordPress applies these filters to both the initial PPCP HTTP request and its auth retry.
		$args_filter = static function ( array $args, string $request_url ) use ( $url, $request_id, $operation ): array {
			if ( $request_url === $url && 'POST' === ( $args['method'] ?? '' )
				&& hash( 'sha256', (string) ( $args['body'] ?? '' ) ) === $operation['body_hash'] ) {
				$args['headers']['PayPal-Request-Id'] = $request_id;
				$args['redirection']                 = 0;
			}
			return $args;
		};
		$guard = static function ( $previous, array $args, string $request_url ) use ( $url, $request_id, $operation ) {
			if ( 'POST' !== ( $args['method'] ?? '' ) ) {
				return $previous;
			}
			$oauth_url = substr( $url, 0, strpos( $url, '/v2/payments/' ) ) . '/v1/oauth2/token';
			if ( $oauth_url === $request_url ) {
				return $previous;
			}
			if ( $url !== $request_url || $request_id !== ( $args['headers']['PayPal-Request-Id'] ?? '' )
				|| 0 !== ( $args['redirection'] ?? null )
				|| hash( 'sha256', (string) ( $args['body'] ?? '' ) ) !== $operation['body_hash'] ) {
				return new WP_Error( 'vst_paypal_unsafe_refund_request', 'Refusing a PayPal refund request without the stored operation identity.' );
			}
			return $previous;
		};
		$response_filter = static function ( $response, array $args, string $request_url ) use ( $url, $request_id, &$replay_id ) {
			if ( is_array( $response ) && $request_url === $url && $request_id === ( $args['headers']['PayPal-Request-Id'] ?? '' )
				&& 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
				$body      = json_decode( wp_remote_retrieve_body( $response ), true );
				$replay_id = is_string( $body['id'] ?? null ) ? $body['id'] : '';
			}
			return $response;
		};

		add_filter( 'http_request_args', $args_filter, PHP_INT_MAX, 2 );
		add_filter( 'pre_http_request', $guard, PHP_INT_MAX, 3 );
		add_filter( 'http_response', $response_filter, PHP_INT_MAX, 3 );
		try {
			try {
				$id = $this->payments->refund( $refund );
			} catch ( Throwable $error ) {
				// Installed PPCP expects 201, while PayPal can return 200 for an idempotent replay.
				if ( 200 !== (int) $error->getCode() || '' === $replay_id ) {
					throw new RuntimeException( 'PayPal refund outcome is unknown. Retry the same WooCommerce refund.' );
				}
				$id = $replay_id;
			}
		} finally {
			remove_filter( 'http_request_args', $args_filter, PHP_INT_MAX );
			remove_filter( 'pre_http_request', $guard, PHP_INT_MAX );
			remove_filter( 'http_response', $response_filter, PHP_INT_MAX );
		}
		if ( ! preg_match( '/^[A-Za-z0-9-]+$/D', $id ) ) {
			throw new RuntimeException( 'PayPal did not return a valid refund ID.' );
		}
		return $id;
	}
}
