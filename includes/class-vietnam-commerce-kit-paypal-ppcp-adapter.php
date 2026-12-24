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
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\WcGateway\Helper\RefundFeesUpdater;
use WooCommerce\PayPalCommerce\WcGateway\Processor\RefundProcessor;

final class Yoohw_Vietnam_Store_Tools_PayPal_PPCP_Module implements ExtendingModule {

	private $reconcile_webhooks;
	private $woo_refunds = array();

	public function __construct( bool $reconcile_webhooks ) {
		$this->reconcile_webhooks = $reconcile_webhooks;
	}

	public function id(): string {
		return 'yoohw-vietnam-store-tools-paypal-usd';
	}

	public function extensions(): array {
		if ( $this->reconcile_webhooks ) {
			add_action( 'woocommerce_create_refund', function ( WC_Order_Refund $refund, array $args ): void {
				if ( ! empty( $args['refund_payment'] ) && empty( $args['refund_id'] ) ) {
					$this->woo_refunds[ $refund->get_parent_id() ] = $refund;
				}
			}, PHP_INT_MAX, 2 );
		}
		$extensions = array(
			'wcgateway.processor.refunds' => function ( $service, ContainerInterface $container ) {
				unset( $service );
				$outbound = null;
				if ( $this->reconcile_webhooks ) {
					require_once __DIR__ . '/class-vietnam-commerce-kit-paypal-outbound-refund.php';
					$outbound = new Yoohw_Vietnam_Store_Tools_PayPal_Outbound_Refund(
						$container->get( 'api.endpoint.order' ),
						$container->get( 'api.endpoint.payments' ),
						$container->get( 'api.host' ),
						$container->get( 'api.key' ),
						$container->get( 'api.merchant_id' )
					);
				}
				return new Yoohw_Vietnam_Store_Tools_PayPal_USD_Refund_Processor(
					$container->get( 'api.endpoint.order' ),
					$container->get( 'api.endpoint.payments' ),
					$container->get( 'wcgateway.helper.refund-fees-updater' ),
					$container->get( 'api.prefix' ),
					$container->get( 'woocommerce.logger.woocommerce' ),
					$this->reconcile_webhooks ? $container->get( 'api.helper.paypal-order-lock' ) : null,
					$outbound,
					function ( int $id ): ?WC_Order_Refund {
						$refund = $this->woo_refunds[ $id ] ?? null;
						unset( $this->woo_refunds[ $id ] );
						return $refund;
					}
				);
			},
		);
		if ( $this->reconcile_webhooks ) {
			$extensions['webhook.endpoint.handler'] = static function ( array $handlers, ContainerInterface $container ): array {
				require_once __DIR__ . '/class-vietnam-commerce-kit-paypal-webhook.php';
				array_unshift( $handlers, new Yoohw_Vietnam_Store_Tools_PayPal_Webhook(
					$container->get( 'api.endpoint.order' ),
					$container->get( 'api.helper.paypal-order-lock' ),
					$container->get( 'woocommerce.logger.woocommerce' ),
					new Yoohw_Vietnam_Store_Tools_PayPal_Outbound_Refund(
						$container->get( 'api.endpoint.order' ),
						$container->get( 'api.endpoint.payments' ),
						$container->get( 'api.host' ),
						$container->get( 'api.key' ),
						$container->get( 'api.merchant_id' )
					)
				) );
				return $handlers;
			};
		}
		return $extensions;
	}
}

final class Yoohw_Vietnam_Store_Tools_PayPal_USD_Refund_Processor extends RefundProcessor {

	private $orders;
	private $refund_fees;
	private $logger;
	private $outbound;
	private $woo_refund_lookup;
	private $woo_refund;
	private $finished_refunds = array();
	private $locked_order_id = '';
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
	 * @param Yoohw_Vietnam_Store_Tools_PayPal_Outbound_Refund|null $outbound Verified refund operation handler.
	 */
	public function __construct( OrderEndpoint $order_endpoint, PaymentsEndpoint $payments_endpoint, RefundFeesUpdater $refund_fees_updater, $prefix, LoggerInterface $logger, ?PayPalOrderLock $order_lock = null, ?Yoohw_Vietnam_Store_Tools_PayPal_Outbound_Refund $outbound = null, ?callable $woo_refund_lookup = null ) {
		parent::__construct( $order_endpoint, $payments_endpoint, $refund_fees_updater, $prefix, $logger );
		$this->orders      = $order_endpoint;
		$this->refund_fees = $refund_fees_updater;
		$this->logger      = $logger;
		$this->prefix      = $prefix;
		$this->order_lock  = $order_lock;
		$this->outbound    = $outbound;
		$this->woo_refund_lookup = $woo_refund_lookup;
	}

	public function process( \WC_Order $wc_order, ?float $amount = null, string $reason = '' ): bool {
		if ( ! $wc_order->meta_exists( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::SNAPSHOT_META ) ) {
			return parent::process( $wc_order, $amount, $reason );
		}
		$woo_refund = $this->woo_refund_lookup ? ( $this->woo_refund_lookup )( $wc_order->get_id() ) : null;
		$snapshot = $wc_order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::SNAPSHOT_META );
		if ( ! $this->outbound || ! $this->order_lock || ! $woo_refund || ! $woo_refund->get_id()
			|| null === $amount || ! is_finite( $amount )
			|| $amount < 1 || $amount !== round( $amount )
			|| ! Yoohw_Vietnam_Store_Tools_PayPal_Conversion::validate_snapshot( $snapshot ) ) {
			return false;
		}
		$paypal_id = $snapshot['paypal_order_id'];
		// A later refund in the same PHP request can proceed once the previous
		// WooCommerce call and all of its success callbacks have returned.
		if ( isset( $this->finished_refunds[ $paypal_id ] ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Only inspects function names to prevent a nested refund from releasing the lock.
			$stack = array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ), 'function' );
			if ( 1 === count( array_keys( $stack, 'wc_create_refund', true ) ) ) {
				( $this->finished_refunds[ $paypal_id ] )();
			}
		}
		if ( ! $this->order_lock->acquire( $paypal_id ) ) {
			return false;
		}
		$this->locked_order_id = $paypal_id;
		$this->woo_refund      = $woo_refund;
		$woo_refund_id        = $woo_refund->get_id();
		$finished             = function ( int $order_id, int $finished_id ) use ( $paypal_id, $woo_refund_id, &$release ): void {
			if ( $woo_refund_id === $finished_id ) {
				$this->finished_refunds[ $paypal_id ] = $release;
			}
		};
		$release              = function ( int $finished_id = 0 ) use ( $paypal_id, $woo_refund_id, $finished, &$release ): void {
			if ( $finished_id && $woo_refund_id !== $finished_id ) {
				return;
			}
			remove_action( 'woocommerce_delete_order_refund', $release, PHP_INT_MAX );
			remove_action( 'woocommerce_order_refunded', $finished, PHP_INT_MAX );
			remove_action( 'shutdown', $release, PHP_INT_MAX );
			unset( $this->finished_refunds[ $paypal_id ] );
			$this->order_lock->release( $paypal_id );
		};
		// WooCommerce may still roll back the refund after its success callbacks.
		add_action( 'woocommerce_delete_order_refund', $release, PHP_INT_MAX );
		add_action( 'woocommerce_order_refunded', $finished, PHP_INT_MAX, 2 );
		add_action( 'shutdown', $release, PHP_INT_MAX, 0 );
		try {
			$wc_order->get_data_store()->read( $wc_order );
			if ( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::GATEWAY_ID !== $wc_order->get_payment_method()
				|| 'VND' !== $wc_order->get_currency()
				|| $this->locked_order_id !== $wc_order->get_meta( PayPalGateway::ORDER_ID_META_KEY )
				|| $snapshot !== $wc_order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::SNAPSHOT_META )
				|| wc_format_decimal( $snapshot['vnd_total'], 2 ) !== wc_format_decimal( $wc_order->get_total(), 2 ) ) {
				return false;
			}
			$id = $this->outbound->prepare_woo_refund( $wc_order, $woo_refund, number_format( $amount, 0, '.', '' ), $reason );
			if ( '' === $id ) {
				$id = $this->refund( $this->orders->order( $this->locked_order_id ), $wc_order, $amount, $reason );
			}
			try {
				$ids = $wc_order->get_meta( PayPalGateway::REFUNDS_META_KEY );
				$ids = is_array( $ids ) ? $ids : array();
				if ( ! in_array( $id, $ids, true ) ) {
					$ids[] = $id;
					$wc_order->update_meta_data( PayPalGateway::REFUNDS_META_KEY, $ids );
					$wc_order->save_meta_data();
				}
				$this->refund_fees->update( $wc_order );
			} catch ( Throwable $error ) {
				$this->logger->warning( 'VST confirmed the converted refund but could not update supplemental PayPal refund details.' );
			}
			return true;
		} catch ( RuntimeException $error ) {
			$this->logger->warning( $error->getMessage() );
			return false;
		} catch ( Throwable $error ) {
			$this->logger->warning( 'VST could not confirm the PayPal refund. Retry the same WooCommerce refund.' );
			return false;
		} finally {
			$this->locked_order_id = '';
			$this->woo_refund      = null;
		}
	}

	public function refund( Order $order, \WC_Order $wc_order, float $amount, string $reason = '' ): string {
		$snapshot = $wc_order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::SNAPSHOT_META, true );
		if ( ! $wc_order->meta_exists( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::SNAPSHOT_META ) ) {
			return parent::refund( $order, $wc_order, $amount, $reason );
		}
		if ( ! $this->outbound || '' === $this->locked_order_id || $order->id() !== $this->locked_order_id || 'CAPTURE' !== $order->intent()
			|| $wc_order->get_payment_method() !== Yoohw_Vietnam_Store_Tools_PayPal_Conversion::GATEWAY_ID
			|| ! Yoohw_Vietnam_Store_Tools_PayPal_Conversion::validate_snapshot( $snapshot )
			|| $order->id() !== $snapshot['paypal_order_id'] ) {
			throw new RuntimeException( 'Invalid PayPal USD conversion snapshot.' );
		}

		$capture  = $this->outbound->verified_capture( $wc_order, $order, $snapshot );
		$captured = (int) round( $capture->amount()->value() * 100 );

		$refunds = $wc_order->get_meta( Yoohw_Vietnam_Store_Tools_PayPal_Conversion::REFUNDS_META, true );
		$refunds = '' === $refunds ? array() : $refunds;
		if ( ! is_array( $refunds ) ) {
			throw new RuntimeException( 'Invalid converted refund history.' );
		}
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
		return $this->outbound->complete( $wc_order, $order, $refund, $this->woo_refund, $vnd_amount, $usd_cents, $refunds );
	}
}
