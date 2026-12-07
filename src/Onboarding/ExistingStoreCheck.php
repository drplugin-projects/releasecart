<?php
/**
 * The onboarding state of a store that updates from 1.0.x.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Onboarding;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeSettings;
use DrPlugin\WP\ReleaseCart\Products\ProductRepository;

/**
 * Writes the onboarding state for a store that has settings but no state yet.
 *
 * A store with a product or a saved Stripe secret key counts as set up, as
 * WooCommerce treats a store with products as not new. Any other store gets
 * pending, which shows the card but never redirects.
 *
 * @since 1.1.0
 */
final class ExistingStoreCheck {

	/**
	 * The onboarding state.
	 *
	 * @var OnboardingState
	 */
	private OnboardingState $state;

	/**
	 * The product store.
	 *
	 * @var ProductRepository
	 */
	private ProductRepository $products;

	/**
	 * The Stripe settings.
	 *
	 * @var StripeSettings
	 */
	private StripeSettings $stripe;

	/**
	 * Wire the check.
	 *
	 * @since 1.1.0
	 *
	 * @param OnboardingState   $state    The onboarding state.
	 * @param ProductRepository $products The product store.
	 * @param StripeSettings    $stripe   The Stripe settings.
	 */
	public function __construct( OnboardingState $state, ProductRepository $products, StripeSettings $stripe ) {
		$this->state    = $state;
		$this->products = $products;
		$this->stripe   = $stripe;
	}

	/**
	 * Write the state when the store has settings and no state.
	 *
	 * On a fresh activation the settings do not exist yet, so this writes nothing.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function run(): void {
		if ( $this->state->exists() || false === get_option( 'releasecart_settings' ) ) {
			return;
		}

		if ( $this->isSetUp() ) {
			$this->state->setStatus( OnboardingState::COMPLETED );
			return;
		}

		$this->state->markPending();
	}

	/**
	 * Whether the store has a product in any status or a Stripe secret key in either mode.
	 *
	 * @since 1.1.0
	 *
	 * @return bool
	 */
	private function isSetUp(): bool {
		if ( $this->products->countQuery( array() ) > 0 ) {
			return true;
		}

		foreach ( array( 'test', 'live' ) as $mode ) {
			if ( null !== $this->stripe->secretKeyFor( $mode ) ) {
				return true;
			}
		}

		return false;
	}
}
