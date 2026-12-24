<?php
/**
 * Lazily loaded PPCP refund adapter; checkout uses public PPCP filters.
 *
 * This file is included only inside PPCP's module filter, after its autoloader
 * has registered the interfaces and classes referenced below.
 *
 * @package VietnamCommerceKit
 */

use WooCommerce\PayPalCommerce\ApiClient\Entity\Amount;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Money;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\RefundCapture;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\OrderEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\PaymentsEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Exception\RuntimeException;
use WooCommerce\PayPalCommerce\ApiClient\Helper\InvoicePrefixGetter;
use WooCommerce\PayPalCommerce\ApiClient\Helper\PayPalOrderLock;
use WooCommerce\PayPalCommerce\Vendor\Inpsyde\Modularity\Module\ExtendingModule;
use WooCommerce\PayPalCommerce\Vendor\Psr\Container\ContainerInterface;
use WooCommerce\PayPalCommerce\Vendor\Psr\Log\LoggerInterface;
use WooCommerce\PayPalCommerce\WcGateway\Helper\RefundFeesUpdater;
use WooCommerce\PayPalCommerce\WcGateway\Processor\RefundProcessor;

final class Yoohw_Vietnam_Store_Tools_PayPal_PPCP_Module implements ExtendingModule {

	private $reconcile_webhooks;

	public function __construct( bool $reconcile_webhooks ) {
		$this->reconcile_webhooks = $reconcile_webhooks;
	}

	public function id(): string {
		return 'yoohw-vietnam-store-tools-paypal-usd';
	}

	public function extensions(): array {
		$extensions = array(
			'wcgateway.processor.refunds' => function ( $service, ContainerInterface $container ) {
				unset( $service );
				return new Yoohw_Vietnam_Store_Tools_PayPal_USD_Refund_Processor(
					$container->get( 'api.endpoint.order' ),
					$container->get( 'api.endpoint.payments' ),
					$container->get( 'wcgateway.helper.refund-fees-updater' ),
					$container->get( 'api.prefix' ),
					$container->get( 'woocommerce.logger.woocommerce' ),
					$this->reconcile_webhooks ? $container->get( 'api.helper.paypal-order-lock' ) : null
				);
			},
		);
		if ( $this->reconcile_webhooks ) {
			$extensions['webhook.endpoint.handler'] = static function ( array $handlers, ContainerInterface $container ): array {
				require_once __DIR__ . '/class-vietnam-commerce-kit-paypal-webhook.php';
				array_unshift( $handlers, new Yoohw_Vietnam_Store_Tools_PayPal_Webhook(
					$container->get( 'api.endpoint.order' ),
					$container->get( 'api.helper.paypal-order-lock' ),
					$container->get( 'woocommerce.logger.woocommerce' )
				) );
				return $handlers;
			};
		}
		return $extensions;
	}
}

final class Yoohw_Vietnam_Store_Tools_PayPal_USD_Refund_Processor extends RefundProcessor {

	private $payments_endpoint;
	private $prefix;
	private $order_lock;

	/**
	 * Initializes the refund processor with the installed PPCP prefix contract.
	 *
	 * @param OrderEndpoint                   $order_endpoint Order endpoint.
	 * @param PaymentsEndpoint                $payments_endpoint Payments endpoint.
	 * @param RefundFeesUpdater               $refund_fees_updater Refund fees updater.
	 * @param string|InvoicePrefixGetter      $prefix Verified PPCP invoice prefix dependency.
	 * @param LoggerInterface                 $logger Logger.
	 * @param PayPalOrderLock|null             $order_lock Shared lock on PPCP versions that reconcile webhooks.
	 */
	public function __construct( OrderEndpoint $order_endpoint, PaymentsEndpoint $payments_endpoint, RefundFeesUpdater $refund_fees_updater, $prefix, LoggerInterface $logger, ?PayPalOrderLock $order_lock = null ) {
		parent::__construct( $order_endpoint, $payments_endpoint, $refund_fees_updater, $prefix, $logger );
		$this->payments_endpoint = $payments_endpoint;
		$this->prefix            = $prefix;
		$this->order_lock        = $order_lock;
	}

	public function process( \WC_Order $wc_order, ?float $amount = null, string $reason = '' ): bool {
		$snapshot = $wc_order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::SNAPSHOT_META, true );
		if ( ! $this->order_lock || '' === $snapshot ) {
			return parent::process( $wc_order, $amount, $reason );
		}
		if ( ! Yoohw_Vietnam_Store_Tools_PayPal_Conversion::validate_snapshot( $snapshot ) || ! $this->order_lock->acquire( $snapshot['paypal_order_id'] ) ) {
			return false;
		}
		try {
			$wc_order->get_data_store()->read( $wc_order );
			return parent::process( $wc_order, $amount, $reason );
		} finally {
			$this->order_lock->release( $snapshot['paypal_order_id'] );
		}
	}

	public function refund( Order $order, \WC_Order $wc_order, float $amount, string $reason = '' ): string {
		$snapshot = $wc_order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::SNAPSHOT_META, true );
		if ( ! is_array( $snapshot ) || empty( $snapshot ) ) {
			return parent::refund( $order, $wc_order, $amount, $reason );
		}
		if ( $wc_order->get_payment_method() !== Yoohw_Vietnam_Store_Tools_PayPal_Conversion::GATEWAY_ID
			|| ! Yoohw_Vietnam_Store_Tools_PayPal_Conversion::validate_snapshot( $snapshot )
			|| $order->id() !== $snapshot['paypal_order_id'] ) {
			throw new RuntimeException( 'Invalid PayPal USD conversion snapshot.' );
		}

		$payments = $this->get_payments( $order );
		$captures = $payments->captures();
		if ( 1 !== count( $captures ) ) {
			throw new RuntimeException( 'Converted order must have exactly one capture.' );
		}

		$capture = $captures[0];
		if ( ! is_callable( array( $capture, 'amount' ) ) || 'USD' !== $capture->amount()->currency_code() ) {
			throw new RuntimeException( 'Converted order capture currency is not USD.' );
		}
		$captured = (int) round( $capture->amount()->value() * 100 );
		if ( number_format( $captured / 100, 2, '.', '' ) !== $snapshot['usd_total'] ) {
			throw new RuntimeException( 'Converted order capture amount does not match the locked USD snapshot.' );
		}

		$refunds = $wc_order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::REFUNDS_META, true );
		$refunds = is_array( $refunds ) ? $refunds : array();
		foreach ( $refunds as $entry ) {
			if ( ! empty( $entry['capture_id'] ) && $entry['capture_id'] !== $capture->id() ) {
				throw new RuntimeException( 'Converted refund capture does not match the original capture.' );
			}
		}

		try {
			if ( abs( $amount - round( $amount ) ) > 0.000001 ) {
				throw new \InvalidArgumentException( 'VND refund amount must use zero decimal places.' );
			}
			$vnd_amount = number_format( $amount, 0, '.', '' );
			$usd_cents  = Yoohw_Vietnam_Store_Tools_PayPal_Conversion::calculate_refund_usd_cents( $snapshot, $refunds, $vnd_amount, $captured );
		} catch ( \InvalidArgumentException $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are not rendered output.
			throw new RuntimeException( $error->getMessage() );
		}

		$usd_amount = number_format( $usd_cents / 100, 2, '.', '' );
		$refund     = new RefundCapture(
			$capture,
			$capture->invoice_id() ?: ( is_string( $this->prefix ) ? $this->prefix : $this->prefix->get() ) . $wc_order->get_order_number(),
			$reason,
			new Amount( new Money( (float) $usd_amount, 'USD' ) )
		);
		$refund_id  = $this->payments_endpoint->refund( $refund );

		$refunds[] = array(
			'vnd_amount' => $vnd_amount,
			'usd_cents'  => $usd_cents,
			'capture_id' => $capture->id(),
			'refund_id'  => $refund_id,
			'created_at' => gmdate( 'c' ),
		);
		$wc_order->update_meta_data( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::REFUNDS_META, $refunds );
		$wc_order->save_meta_data();

		return $refund_id;
	}
}
