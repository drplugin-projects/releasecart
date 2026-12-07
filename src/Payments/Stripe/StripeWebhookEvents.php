<?php
/**
 * The Stripe events a managed webhook endpoint needs.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Payments\Stripe;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Payments\WebhookProcessor;

/**
 * Lists the Stripe event types that have a handler.
 *
 * It reads the same handler map as the webhook processor, so an add-on's
 * handler also adds its event to the endpoint.
 *
 * @since 1.1.0
 */
final class StripeWebhookEvents {

	/**
	 * Wire the list.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, array<string, callable>> $coreHandlers Core's handler map, the one the processor gets.
	 */
	public function __construct( private readonly array $coreHandlers ) {}

	/**
	 * The event types with a Stripe handler, sorted.
	 *
	 * A name not shaped like a Stripe event is left out.
	 *
	 * @since 1.1.0
	 *
	 * @return string[]
	 */
	public function required(): array {
		$map    = WebhookProcessor::filteredHandlerMap( $this->coreHandlers );
		$events = array();

		foreach ( array_keys( $map['stripe'] ?? array() ) as $event ) {
			if ( is_string( $event ) && 1 === preg_match( '/\A[a-z0-9_]+(?:\.[a-z0-9_]+)+\z/', $event ) ) {
				$events[] = $event;
			}
		}

		sort( $events, SORT_STRING );

		return $events;
	}
}
