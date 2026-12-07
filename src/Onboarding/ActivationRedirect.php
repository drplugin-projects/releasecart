<?php
/**
 * The redirect to the setup wizard after a fresh activation.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Onboarding;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Admin\SpaController;
use DrPlugin\WP\ReleaseCart\Core\Capabilities;
use DrPlugin\WP\ReleaseCart\Core\Hookable;

/**
 * Sends a store admin to the setup wizard once after a fresh single activation.
 *
 * The conditions follow WooCommerce's setup wizard redirect.
 *
 * @since 1.1.0
 */
final class ActivationRedirect implements Hookable {

	/**
	 * The transient that marks a pending redirect.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const TRANSIENT = 'releasecart_activation_redirect';

	/**
	 * How long the flag waits for an admin page, in seconds.
	 *
	 * @since 1.1.0
	 *
	 * @var int
	 */
	private const LIFETIME = 30;

	/**
	 * The onboarding state.
	 *
	 * @var OnboardingState
	 */
	private OnboardingState $state;

	/**
	 * Tells whether the request runs in WP-CLI.
	 *
	 * @var callable(): bool
	 */
	private $isCli;

	/**
	 * Ends the request after the redirect.
	 *
	 * @var callable(): void
	 */
	private $terminator;

	/**
	 * Wire the redirect.
	 *
	 * @since 1.1.0
	 *
	 * @param OnboardingState $state      The onboarding state.
	 * @param callable|null   $isCli      Tells whether the request runs in WP-CLI. Tests inject it, so no test defines WP_CLI.
	 * @param callable|null   $terminator Replaces exit in tests.
	 */
	public function __construct( OnboardingState $state, ?callable $isCli = null, ?callable $terminator = null ) {
		$this->state      = $state;
		$this->isCli      = $isCli ?? static fn (): bool => defined( 'WP_CLI' ) && (bool) constant( 'WP_CLI' );
		$this->terminator = $terminator ?? static function (): void {
			exit;
		};
	}

	/**
	 * Register the redirect check.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_action( 'admin_init', array( $this, 'maybeRedirect' ) );
	}

	/**
	 * Flag the redirect after an activation. Not for a network-wide activation or WP-CLI.
	 *
	 * @since 1.1.0
	 *
	 * @param bool $networkWide Whether the plugin was activated for the whole network.
	 * @return void
	 */
	public function schedule( bool $networkWide = false ): void {
		if ( $networkWide || ( $this->isCli )() ) {
			return;
		}

		set_transient( self::TRANSIENT, 1, self::LIFETIME );
	}

	/**
	 * Redirect to the wizard when the flag is set and this request may take it.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function maybeRedirect(): void {
		// Keep the flag for the next admin page a store admin opens. AJAX goes first,
		// so a heartbeat never reads the flag, and a form post is never lost.
		if ( wp_doing_ajax() || 'GET' !== $this->requestMethod() ) {
			return;
		}

		// The status is autoloaded and the flag is not, so most admin pages stop
		// here with no query. A fresh activation stores pending before the flag.
		if ( OnboardingState::PENDING !== $this->state->status() ) {
			return;
		}

		if ( ! get_transient( self::TRANSIENT ) ) {
			return;
		}

		if ( is_network_admin() || ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}

		// Past this point the flag is used up, redirect or not.
		delete_transient( self::TRANSIENT );

		if ( isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check of the bulk activation marker WordPress adds; no state change.
			return;
		}

		/**
		 * Filters whether to skip the redirect to the setup wizard after activation.
		 *
		 * @since 1.1.0
		 *
		 * @param bool $prevent True to skip the redirect.
		 */
		if ( (bool) apply_filters( 'releasecart_prevent_activation_redirect', false ) ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . SpaController::PAGE_SLUG . '#/setup' ) );
		( $this->terminator )();
	}

	/**
	 * The request method, GET when the server does not say.
	 *
	 * @since 1.1.0
	 *
	 * @return string The method in upper case.
	 */
	private function requestMethod(): string {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) ) {
			return 'GET';
		}

		return strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) );
	}
}
