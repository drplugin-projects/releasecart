<?php
/**
 * Refusal of a guided Stripe setup action.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Payments\Stripe;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Payments\PaymentException;

/**
 * Raised when connect, manage or disconnect cannot go ahead.
 *
 * The messages are translated and shown to the store admin.
 *
 * @since 1.1.0
 */
final class StripeSetupException extends PaymentException {

	/**
	 * Hold the refusal.
	 *
	 * @since 1.1.0
	 *
	 * @param string                $message The summary.
	 * @param array<string, string> $fields  A message per refused field.
	 * @param bool                  $busy    Whether another change holds the lock.
	 */
	public function __construct( string $message, private readonly array $fields = array(), private readonly bool $busy = false ) {
		parent::__construct( $message );
	}

	/**
	 * A refusal because another change to the Stripe webhook is running.
	 *
	 * @since 1.1.0
	 *
	 * @param string $message The summary.
	 * @return self
	 */
	public static function busy( string $message ): self {
		return new self( $message, array(), true );
	}

	/**
	 * Whether another change to the Stripe webhook is running.
	 *
	 * @since 1.1.0
	 *
	 * @return bool
	 */
	public function isBusy(): bool {
		return $this->busy;
	}

	/**
	 * A message per refused field.
	 *
	 * @since 1.1.0
	 *
	 * @return array<string, string>
	 */
	public function fields(): array {
		return $this->fields;
	}
}
