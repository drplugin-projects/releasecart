<?php
/**
 * Plugin activation handler.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Core;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Database\Migrator;
use DrPlugin\WP\ReleaseCart\Frontend\ProductRewrites;
use DrPlugin\WP\ReleaseCart\Onboarding\ActivationRedirect;
use DrPlugin\WP\ReleaseCart\Onboarding\OnboardingState;

/**
 * Runs pending migrations and seeds missing defaults on activation.
 *
 * The migration check also handles upgrades that skip activation.
 *
 * @since 1.0.0
 */
final class Activator {

	/**
	 * The schema migrations runner.
	 *
	 * @var Migrator
	 */
	private Migrator $migrator;

	/**
	 * The plugin version check.
	 *
	 * @var VersionUpgrade
	 */
	private VersionUpgrade $versionUpgrade;

	/**
	 * The onboarding state.
	 *
	 * @var OnboardingState
	 */
	private OnboardingState $onboarding;

	/**
	 * The redirect to the setup wizard.
	 *
	 * @var ActivationRedirect
	 */
	private ActivationRedirect $redirect;

	/**
	 * Wire the activator with its dependencies.
	 *
	 * @since 1.0.0
	 * @since 1.0.1 Takes the version check.
	 * @since 1.1.0 Takes the onboarding state and the wizard redirect.
	 *
	 * @param Migrator           $migrator       The schema migrations runner.
	 * @param VersionUpgrade     $versionUpgrade The plugin version check.
	 * @param OnboardingState    $onboarding     The onboarding state.
	 * @param ActivationRedirect $redirect       The redirect to the setup wizard.
	 */
	public function __construct( Migrator $migrator, VersionUpgrade $versionUpgrade, OnboardingState $onboarding, ActivationRedirect $redirect ) {
		$this->migrator       = $migrator;
		$this->versionUpgrade = $versionUpgrade;
		$this->onboarding     = $onboarding;
		$this->redirect       = $redirect;
	}

	/**
	 * Perform activation side effects.
	 *
	 * @since 1.0.0
	 * @since 1.1.0 Takes the network-wide flag. A fresh install opens setup.
	 *
	 * @param bool $networkWide Whether the plugin was activated for the whole network.
	 * @return void
	 */
	public function activate( bool $networkWide = false ): void {
		// Migrate first so later steps can use the tables.
		$this->migrator->migrate();

		// Always run, so a reinstall over kept data also gets the update steps.
		$this->versionUpgrade->upgrade();

		// Grant the custom management capabilities to administrators.
		Capabilities::ensure();

		// Never replace existing settings on reactivation. No settings means a fresh install.
		if ( get_option( 'releasecart_settings' ) === false ) {
			add_option( 'releasecart_settings', $this->defaultSettings() );

			$this->onboarding->markPending();
			$this->redirect->schedule( $networkWide );
		}

		// Provision pages on init, after post types and blocks load.
		update_option( PageProvisioner::PROVISION_FLAG, true );

		// Flush rewrites after page provisioning.
		update_option( ProductRewrites::FLUSH_FLAG, true );
	}

	/**
	 * The default settings seeded on first activation.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> Default ReleaseCart settings.
	 */
	private function defaultSettings(): array {
		return array(
			// Keep purchased licences unless uninstall is explicitly enabled.
			'delete_data_on_uninstall' => false,
		);
	}
}
