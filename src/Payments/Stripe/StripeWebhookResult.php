<?php
/**
 * The outcome of a webhook endpoint action at Stripe.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Payments\Stripe;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

/**
 * What a create, update, sync or delete of the endpoint ended in.
 *
 * Messages are for the store admin. They never hold a key or a secret.
 *
 * @since 1.1.0
 */
final class StripeWebhookResult {

	/**
	 * ReleaseCart's endpoint is in place.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const MANAGED = 'managed';

	/**
	 * Endpoints ReleaseCart did not make use the URL; the merchant must confirm their removal.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const CONFLICT = 'conflict';

	/**
	 * The key cannot read or write webhook endpoints.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const NO_PERMISSION = 'no_permission';

	/**
	 * Stripe refused the URL.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const REJECTED = 'rejected';

	/**
	 * Stripe refused the call, or could not be reached.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const FAILED = 'failed';

	/**
	 * Another request is changing the endpoint for this mode.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const BUSY = 'busy';

	/**
	 * Stripe cannot reach this site's URL, so nothing was called.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const UNREACHABLE = 'unreachable';

	/**
	 * The merchant entered a signing secret by hand, so ReleaseCart left the webhook alone.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const MANUAL = 'manual';

	/**
	 * The stored endpoint is gone at Stripe.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const MISSING = 'missing';

	/**
	 * There was nothing to do.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const SKIPPED = 'skipped';

	/**
	 * The endpoint and the stored webhook state are gone.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const REMOVED = 'removed';

	/**
	 * Only the status uses this one: another endpoint shares the URL.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const DUPLICATE = 'duplicate';

	/**
	 * Hold the outcome.
	 *
	 * @since 1.1.0
	 *
	 * @param string                           $state      One of the class constants.
	 * @param string|null                      $endpointId The endpoint the action left in place.
	 * @param bool                             $created    Whether the action created it.
	 * @param array<int, array<string, mixed>> $conflicts  The endpoints that need the merchant's confirmation.
	 * @param string[]                         $warnings   Things that went wrong without undoing the action.
	 * @param string|null                      $message    Why the action failed.
	 * @param string|null                      $problem    Why Stripe cannot reach the URL.
	 */
	private function __construct(
		private readonly string $state,
		private readonly ?string $endpointId = null,
		private readonly bool $created = false,
		private readonly array $conflicts = array(),
		private readonly array $warnings = array(),
		private readonly ?string $message = null,
		private readonly ?string $problem = null
	) {}

	/**
	 * ReleaseCart's endpoint is in place.
	 *
	 * @since 1.1.0
	 *
	 * @param string   $endpointId The endpoint id.
	 * @param bool     $created    Whether this action created it.
	 * @param string[] $warnings   Failed clean-ups.
	 * @return self
	 */
	public static function managed( string $endpointId, bool $created, array $warnings = array() ): self {
		return new self( self::MANAGED, $endpointId, $created, array(), $warnings );
	}

	/**
	 * Endpoints the merchant must confirm before ReleaseCart replaces them.
	 *
	 * @since 1.1.0
	 *
	 * @param array<int, array<string, mixed>> $conflicts Each endpoint's id, URL, events, API version, status and creation time.
	 * @param string[]                         $warnings  Endpoints left alone on another URL.
	 * @return self
	 */
	public static function conflict( array $conflicts, array $warnings = array() ): self {
		return new self( self::CONFLICT, null, false, $conflicts, $warnings );
	}

	/**
	 * The action did not go through.
	 *
	 * @since 1.1.0
	 *
	 * @param string      $state    NO_PERMISSION, REJECTED, FAILED, BUSY, MISSING or SKIPPED.
	 * @param string|null $message  Why, for the store admin.
	 * @param string[]    $warnings Endpoints left alone before the failure.
	 * @return self
	 */
	public static function failure( string $state, ?string $message = null, array $warnings = array() ): self {
		return new self( $state, null, false, array(), $warnings, $message );
	}

	/**
	 * Stripe cannot reach the URL.
	 *
	 * @since 1.1.0
	 *
	 * @param string $problem A StripeWebhookUrl problem code.
	 * @return self
	 */
	public static function unreachable( string $problem ): self {
		return new self( self::UNREACHABLE, null, false, array(), array(), null, $problem );
	}

	/**
	 * A hand-entered signing secret is in use.
	 *
	 * @since 1.1.0
	 *
	 * @return self
	 */
	public static function manual(): self {
		return new self( self::MANUAL );
	}

	/**
	 * The endpoint and the stored webhook state are gone.
	 *
	 * @since 1.1.0
	 *
	 * @param string[] $warnings Failed clean-ups.
	 * @return self
	 */
	public static function removed( array $warnings = array() ): self {
		return new self( self::REMOVED, null, false, array(), $warnings );
	}

	/**
	 * The outcome.
	 *
	 * @since 1.1.0
	 *
	 * @return string
	 */
	public function state(): string {
		return $this->state;
	}

	/**
	 * The endpoint the action left in place.
	 *
	 * @since 1.1.0
	 *
	 * @return string|null
	 */
	public function endpointId(): ?string {
		return $this->endpointId;
	}

	/**
	 * Whether the action created the endpoint.
	 *
	 * @since 1.1.0
	 *
	 * @return bool
	 */
	public function created(): bool {
		return $this->created;
	}

	/**
	 * The endpoints that need the merchant's confirmation.
	 *
	 * @since 1.1.0
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function conflicts(): array {
		return $this->conflicts;
	}

	/**
	 * Things that went wrong without undoing the action.
	 *
	 * @since 1.1.0
	 *
	 * @return string[]
	 */
	public function warnings(): array {
		return $this->warnings;
	}

	/**
	 * Why the action failed.
	 *
	 * @since 1.1.0
	 *
	 * @return string|null
	 */
	public function message(): ?string {
		return $this->message;
	}

	/**
	 * Why Stripe cannot reach the URL.
	 *
	 * @since 1.1.0
	 *
	 * @return string|null
	 */
	public function problem(): ?string {
		return $this->problem;
	}

	/**
	 * The outcome as sent to the admin.
	 *
	 * @since 1.1.0
	 *
	 * @return array{state: string, endpoint_id: string|null, created: bool, conflicts: array<int, array<string, mixed>>, warnings: string[], message: string|null, problem: string|null}
	 */
	public function toArray(): array {
		return array(
			'state'       => $this->state,
			'endpoint_id' => $this->endpointId,
			'created'     => $this->created,
			'conflicts'   => $this->conflicts,
			'warnings'    => $this->warnings,
			'message'     => $this->message,
			'problem'     => $this->problem,
		);
	}
}
