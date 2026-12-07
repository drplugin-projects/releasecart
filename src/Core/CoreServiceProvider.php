<?php
/**
 * Service provider for core, cross-cutting services.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Core;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Database\Migrator;
use DrPlugin\WP\ReleaseCart\Onboarding\ActivationRedirect;
use DrPlugin\WP\ReleaseCart\Onboarding\ExistingStoreCheck;
use DrPlugin\WP\ReleaseCart\Onboarding\OnboardingState;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeSettings;
use DrPlugin\WP\ReleaseCart\Products\ProductRepository;
use DrPlugin\WP\ReleaseCart\Storage\LocalStorage;

/**
 * Registers core lifecycle services.
 *
 * @since 1.0.0
 */
final class CoreServiceProvider implements ServiceProvider {

	/**
	 * Bind the activation lifecycle handlers.
	 *
	 * @since 1.0.0
	 *
	 * @param Container $container The shared plugin container.
	 * @return void
	 */
	public function register( Container $container ): void {
		$container->singleton(
			OnboardingState::class,
			static fn (): OnboardingState => new OnboardingState()
		);
		$container->singleton(
			ExistingStoreCheck::class,
			static fn ( Container $c ): ExistingStoreCheck => new ExistingStoreCheck(
				$c->get( OnboardingState::class ),
				$c->get( ProductRepository::class ),
				$c->get( StripeSettings::class )
			)
		);
		$container->singleton(
			VersionUpgrade::class,
			static fn ( Container $c ): VersionUpgrade => new VersionUpgrade(
				$c->get( LocalStorage::class ),
				RELEASECART_VERSION,
				$c->get( ExistingStoreCheck::class )
			)
		);
		$container->singleton(
			ActivationRedirect::class,
			static fn ( Container $c ): ActivationRedirect => new ActivationRedirect( $c->get( OnboardingState::class ) )
		);
		$container->singleton(
			Activator::class,
			static fn ( Container $c ): Activator => new Activator(
				$c->get( Migrator::class ),
				$c->get( VersionUpgrade::class ),
				$c->get( OnboardingState::class ),
				$c->get( ActivationRedirect::class )
			)
		);
		$container->singleton(
			Deactivator::class,
			static fn (): Deactivator => new Deactivator()
		);
		$container->singleton(
			PageProvisioner::class,
			static fn (): PageProvisioner => new PageProvisioner()
		);
	}

	/**
	 * Wire the core cross-cutting hooks.
	 *
	 * @since 1.0.0
	 *
	 * @param Container $container The shared plugin container.
	 * @return void
	 */
	public function boot( Container $container ): void {
		// Restore capabilities removed by a role editor or migration.
		add_action( 'init', array( Capabilities::class, 'ensure' ), 5 );

		// Provision pages on init, after post types and blocks load.
		$container->get( PageProvisioner::class )->hooks();
	}
}
