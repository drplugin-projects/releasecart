<?php
/**
 * Service provider for store setup.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Onboarding;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Core\Container;
use DrPlugin\WP\ReleaseCart\Core\PageProvisioner;
use DrPlugin\WP\ReleaseCart\Core\ServiceProvider;
use DrPlugin\WP\ReleaseCart\Frontend\PageResolver;
use DrPlugin\WP\ReleaseCart\Orders\OrderRepository;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeSettings;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeWebhookManager;
use DrPlugin\WP\ReleaseCart\Products\ProductRepository;

/**
 * Binds and wires the setup checklist, the Setup menu item, the wizard redirect
 * and the Plugins row upgrade notice.
 *
 * The onboarding state and the redirect are bound by the core provider, since
 * activation needs them.
 *
 * @since 1.1.0
 */
final class OnboardingServiceProvider implements ServiceProvider {

	/**
	 * Bind the setup services.
	 *
	 * @since 1.1.0
	 *
	 * @param Container $container The shared plugin container.
	 * @return void
	 */
	public function register( Container $container ): void {
		$container->singleton(
			SetupChecklist::class,
			static fn ( Container $c ): SetupChecklist => new SetupChecklist(
				$c->get( OnboardingState::class ),
				$c->get( StripeSettings::class ),
				$c->get( PageProvisioner::class ),
				$c->get( ProductRepository::class ),
				$c->get( OrderRepository::class ),
				$c->get( PageResolver::class ),
				$c->get( StripeWebhookManager::class )
			)
		);
		$container->singleton(
			SetupMenuItem::class,
			static fn ( Container $c ): SetupMenuItem => new SetupMenuItem( $c->get( OnboardingState::class ) )
		);
		$container->singleton(
			UpgradeNotice::class,
			static fn (): UpgradeNotice => new UpgradeNotice( RELEASECART_FILE )
		);
	}

	/**
	 * Wire the setup hooks.
	 *
	 * @since 1.1.0
	 *
	 * @param Container $container The shared plugin container.
	 * @return void
	 */
	public function boot( Container $container ): void {
		$container->get( ActivationRedirect::class )->hooks();
		$container->get( SetupMenuItem::class )->hooks();
		$container->get( UpgradeNotice::class )->hooks();
	}
}
