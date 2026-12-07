<?php
/**
 * Service provider for the Payments layer.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Payments;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Core\Container;
use DrPlugin\WP\ReleaseCart\Core\ServiceProvider;
use DrPlugin\WP\ReleaseCart\Customers\CustomerRepository;
use DrPlugin\WP\ReleaseCart\Database\AdvisoryLock;
use DrPlugin\WP\ReleaseCart\Database\Logger;
use DrPlugin\WP\ReleaseCart\Orders\OrderRepository;
use DrPlugin\WP\ReleaseCart\Orders\OrderService;
use DrPlugin\WP\ReleaseCart\Orders\RefundService;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeAccountLookup;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeApiClient;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeConnectService;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeCustomers;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeEventHandlers;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeExportRequirement;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeGateway;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeRefunds;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeSettings;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeWebhookEvents;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeWebhookManager;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeWebhookSync;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeWebhookUrl;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeWebhookVerifier;
use DrPlugin\WP\ReleaseCart\Util\Crypto;
use DrPlugin\WP\ReleaseCart\Util\RateLimiter;

/**
 * Registers the payment services before REST controllers resolve them.
 *
 * @since 1.0.0
 */
final class PaymentsServiceProvider implements ServiceProvider {

	/**
	 * Container id of core's webhook handler map, before the filter.
	 *
	 * The processor and the Stripe event list both read it.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const CORE_WEBHOOK_HANDLERS = 'releasecart.payments.core_webhook_handlers';

	/**
	 * Bind the payments services as lazy singletons.
	 *
	 * @since 1.0.0
	 *
	 * @param Container $container The shared plugin container.
	 * @return void
	 */
	public function register( Container $container ): void {
		$container->singleton( Crypto::class, static fn (): Crypto => new Crypto() );

		$container->singleton( RateLimiter::class, static fn (): RateLimiter => new RateLimiter() );

		$container->singleton(
			StripeSettings::class,
			static fn ( Container $c ): StripeSettings => new StripeSettings( $c->get( Crypto::class ) )
		);

		$container->singleton( StripeApiClient::class, static fn (): StripeApiClient => new StripeApiClient() );

		$container->singleton(
			StripeWebhookVerifier::class,
			static fn (): StripeWebhookVerifier => new StripeWebhookVerifier()
		);

		$container->singleton(
			StripeCustomers::class,
			static fn ( Container $c ): StripeCustomers => new StripeCustomers(
				$c->get( StripeApiClient::class ),
				$c->get( StripeSettings::class ),
				$c->get( OrderRepository::class ),
				$c->get( CustomerRepository::class )
			)
		);

		$container->singleton(
			StripeAccountLookup::class,
			static fn ( Container $c ): StripeAccountLookup => new StripeAccountLookup(
				$c->get( StripeApiClient::class ),
				$c->get( StripeSettings::class )
			)
		);

		$container->singleton(
			StripeRefunds::class,
			static fn ( Container $c ): StripeRefunds => new StripeRefunds(
				$c->get( StripeApiClient::class ),
				$c->get( StripeSettings::class )
			)
		);

		$container->singleton(
			StripeExportRequirement::class,
			static fn ( Container $c ): StripeExportRequirement => new StripeExportRequirement( $c->get( StripeSettings::class ) )
		);

		$container->singleton(
			StripeGateway::class,
			static fn ( Container $c ): StripeGateway => new StripeGateway(
				$c->get( StripeApiClient::class ),
				$c->get( StripeSettings::class ),
				$c->get( StripeWebhookVerifier::class ),
				$c->get( StripeCustomers::class )
			)
		);

		$container->singleton(
			GatewayRegistry::class,
			static fn ( Container $c ): GatewayRegistry => new GatewayRegistry(
				array( 'stripe' => $c->get( StripeGateway::class ) )
			)
		);

		$container->singleton(
			GatewayEventRepository::class,
			static function (): GatewayEventRepository {
				global $wpdb;

				return new GatewayEventRepository( $wpdb );
			}
		);

		$container->singleton(
			RefundLock::class,
			static function (): RefundLock {
				global $wpdb;

				return new RefundLock( $wpdb );
			}
		);

		$container->singleton(
			RefundCoordinator::class,
			static fn ( Container $c ): RefundCoordinator => new RefundCoordinator(
				$c->get( OrderRepository::class ),
				$c->get( RefundService::class ),
				$c->get( GatewayRegistry::class ),
				$c->get( RefundLock::class )
			)
		);

		$container->singleton(
			StripeEventHandlers::class,
			static fn ( Container $c ): StripeEventHandlers => new StripeEventHandlers(
				$c->get( OrderService::class ),
				$c->get( RefundCoordinator::class ),
				$c->get( StripeRefunds::class ),
				$c->get( Logger::class ),
				$c->get( StripeSettings::class )
			)
		);

		$container->singleton(
			self::CORE_WEBHOOK_HANDLERS,
			static fn ( Container $c ): array => array( 'stripe' => $c->get( StripeEventHandlers::class )->handlers() )
		);

		$container->singleton(
			WebhookProcessor::class,
			static fn ( Container $c ): WebhookProcessor => new WebhookProcessor(
				$c->get( GatewayRegistry::class ),
				$c->get( GatewayEventRepository::class ),
				// Resolve extension handlers after all providers register.
				$c->get( self::CORE_WEBHOOK_HANDLERS )
			)
		);

		$container->singleton(
			StripeWebhookEvents::class,
			static fn ( Container $c ): StripeWebhookEvents => new StripeWebhookEvents( $c->get( self::CORE_WEBHOOK_HANDLERS ) )
		);

		$container->singleton( StripeWebhookUrl::class, static fn (): StripeWebhookUrl => new StripeWebhookUrl() );

		$container->singleton(
			StripeWebhookManager::class,
			static function ( Container $c ): StripeWebhookManager {
				global $wpdb;

				return new StripeWebhookManager(
					$c->get( StripeApiClient::class ),
					$c->get( StripeSettings::class ),
					$c->get( StripeWebhookUrl::class ),
					$c->get( StripeWebhookEvents::class ),
					new AdvisoryLock( $wpdb, 'stripe_webhook' )
				);
			}
		);

		$container->singleton(
			StripeConnectService::class,
			static fn ( Container $c ): StripeConnectService => new StripeConnectService(
				$c->get( StripeSettings::class ),
				$c->get( StripeAccountLookup::class ),
				$c->get( StripeWebhookManager::class ),
				$c->get( StripeWebhookUrl::class ),
				$c->get( StripeWebhookEvents::class ),
				$c->get( GatewayEventRepository::class )
			)
		);

		$container->singleton(
			StripeWebhookSync::class,
			static fn ( Container $c ): StripeWebhookSync => new StripeWebhookSync(
				$c->get( StripeWebhookManager::class ),
				$c->get( StripeSettings::class ),
				$c->get( Logger::class )
			)
		);

		$container->singleton(
			CheckoutService::class,
			static fn ( Container $c ): CheckoutService => new CheckoutService(
				$c->get( OrderService::class ),
				$c->get( GatewayRegistry::class )
			)
		);
	}

	/**
	 * Hook the Stripe checkout field rule and the webhook events sync.
	 *
	 * @since 1.0.0
	 *
	 * @param Container $container The shared plugin container.
	 * @return void
	 */
	public function boot( Container $container ): void {
		$container->get( StripeExportRequirement::class )->hooks();
		$container->get( StripeWebhookSync::class )->hooks();
	}
}
