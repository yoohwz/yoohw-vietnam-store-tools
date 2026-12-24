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
	public function prepare_woo_refund( WC_Order $order, string $vnd_amount ): string {
		$operation = $this->operation( $order );
		$history   = $order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::REFUNDS_META );
		$history   = is_array( $history ) ? $history : array();
		$recorded  = (int) array_sum( array_column( $history, 'vnd_amount' ) );
		$confirmed = 0;
		$pending   = array();
		foreach ( $order->get_refunds() as $refund ) {
			if ( 'VND' !== $refund->get_currency() ) {
				throw new RuntimeException( 'WooCommerce refund currency does not match the converted order.' );
			}
			$amount = wc_format_decimal( $refund->get_amount(), 2 );
			if ( $refund->get_refunded_payment() ) {
				$confirmed += (int) $amount;
			} else {
				$pending[] = $amount;
			}
		}
		if ( array( wc_format_decimal( $vnd_amount, 2 ) ) !== $pending ) {
			throw new RuntimeException( 'Converted automatic refunds require exactly one matching provisional WooCommerce refund.' );
		}

		$known_id = $operation['refund_id'] ?? '';
		if ( '' !== $known_id && in_array( $known_id, array_column( $history, 'refund_id' ), true ) ) {
			if ( $confirmed === $recorded ) {
				$this->clear( $order );
			} elseif ( $confirmed === $recorded - (int) $operation['vnd_amount'] && $vnd_amount === $operation['vnd_amount'] ) {
				// PayPal completed, but WooCommerce did not confirm its local row.
				// The same retry completes the provisional row without another POST.
				return $known_id;
			} else {
				throw new RuntimeException( 'A completed PayPal refund requires WooCommerce reconciliation.' );
			}
		} elseif ( $confirmed !== $recorded ) {
			throw new RuntimeException( 'WooCommerce and PayPal refund records require reconciliation.' );
		}
		return '';
	}

	public function complete( WC_Order $order, Order $paypal_order, RefundCapture $refund, string $vnd_amount, int $usd_cents, array $history ): string {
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
			'body_hash'       => hash( 'sha256', wp_json_encode( $refund->to_array() ) ),
		);

		if ( ! $operation ) {
			$known_refunds = array_column( $history, 'refund_id' );
			foreach ( $paypal_order->purchase_units()[0]->payments()->refunds() as $existing ) {
				if ( ! $existing->status()->is( 'CANCELLED' ) && ! $existing->status()->is( 'FAILED' )
					&& ! in_array( $existing->id(), $known_refunds, true ) ) {
					throw new RuntimeException( 'Resolve the existing PayPal refund before sending another.' );
				}
			}
			$operation = $identity + array(
				'request_id' => wp_generate_uuid4(),
				'started_at' => time(),
				'refund_id'  => '',
			);
			$this->save( $order, $operation );
		} elseif ( array_intersect_key( $operation, $identity ) !== $identity ) {
			throw new RuntimeException( 'Retry the original converted refund with the same amount, reason and PayPal connection.' );
		}

		if ( '' === $operation['refund_id'] ) {
			$age = time() - $operation['started_at'];
			if ( $age < 0 || $age >= self::RETRY_WINDOW ) {
				throw new RuntimeException( 'The PayPal refund retry window has expired. Reconcile the original request before refunding again.' );
			}
			$operation['refund_id'] = $this->send( $refund, $operation );
			$this->save( $order, $operation );
		}

		$verified = $this->orders->order( $paypal_order->id() );
		$snapshot = $order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::SNAPSHOT_META );
		if ( $capture_id !== $this->verified_capture( $order, $verified, $snapshot )->id() ) {
			throw new RuntimeException( 'The PayPal refund could not be bound to the original capture.' );
		}
		foreach ( $verified->purchase_units()[0]->payments()->refunds() as $candidate ) {
			if ( $operation['refund_id'] !== $candidate->id() ) {
				continue;
			}
			$amount = $candidate->amount();
			if ( 'USD' !== $amount->currency_code() || number_format( $usd_cents / 100, 2, '.', '' ) !== $amount->value_str() ) {
				throw new RuntimeException( 'The PayPal refund amount does not match the locked USD amount.' );
			}
			if ( $candidate->status()->is( 'FAILED' ) || $candidate->status()->is( 'CANCELLED' ) ) {
				$this->clear( $order );
				throw new RuntimeException( 'PayPal reports that the refund did not complete.' );
			}
			if ( $candidate->status()->is( 'COMPLETED' ) ) {
				return $candidate->id();
			}
			break;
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

	private function operation( WC_Order $order ): array {
		$operation = $order->get_meta( self::META );
		if ( '' === $operation ) {
			return array();
		}
		if ( ! is_array( $operation ) || ! wp_is_uuid( $operation['request_id'] ?? '', 4 )
			|| ! is_int( $operation['started_at'] ?? null ) || ! is_string( $operation['refund_id'] ?? null )
			|| ! is_string( $operation['vnd_amount'] ?? null ) || $this->connection !== ( $operation['connection'] ?? '' ) ) {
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
