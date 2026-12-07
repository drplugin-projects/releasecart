<?php
/**
 * Guided Stripe setup: connect the keys, manage the webhook, disconnect.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Payments\Stripe;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Payments\GatewayEventRepository;
use DrPlugin\WP\ReleaseCart\Payments\GatewayRequestException;
use DrPlugin\WP\ReleaseCart\Util\CryptoException;

/**
 * Connects a mode's keys and reports each mode's account and webhook.
 *
 * The webhook is set up last, so a webhook failure never undoes the keys.
 *
 * @since 1.1.0
 */
class StripeConnectService {

	/**
	 * Wire the service.
	 *
	 * @since 1.1.0
	 *
	 * @param StripeSettings         $settings The keys and the stored state.
	 * @param StripeAccountLookup    $lookup   Reads the account behind a key.
	 * @param StripeWebhookManager   $manager  The webhook endpoint manager.
	 * @param StripeWebhookUrl       $url      This site's webhook URL.
	 * @param StripeWebhookEvents    $events   The events the endpoint needs.
	 * @param GatewayEventRepository $ledger   The webhook ledger, for the last verified event.
	 */
	public function __construct(
		private readonly StripeSettings $settings,
		private readonly StripeAccountLookup $lookup,
		private readonly StripeWebhookManager $manager,
		private readonly StripeWebhookUrl $url,
		private readonly StripeWebhookEvents $events,
		private readonly GatewayEventRepository $ledger
	) {}

	/**
	 * Check and store a mode's keys, read the account, then set up the webhook.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode           Either 'test' or 'live'.
	 * @param string $publishableKey The publishable key.
	 * @param string $secretKey      The secret or restricted key.
	 * @return array{mode: string, account: array<string, mixed>|null, webhook: array<string, mixed>, warnings: string[], status: array<string, mixed>}
	 * @throws StripeSetupException When a key has the wrong shape, Stripe refuses the key, or Stripe cannot be reached.
	 * @throws CryptoException      When the secret key cannot be encrypted.
	 */
	public function connect( string $mode, string $publishableKey, string $secretKey ): array {
		$publishableKey = trim( $publishableKey );
		$secretKey      = trim( $secretKey );

		$this->assertKeys( $mode, $publishableKey, $secretKey );

		$summary  = null;
		$warnings = array();

		try {
			$summary = $this->lookup->summary( $secretKey );
		} catch ( GatewayRequestException $e ) {
			if ( 'more_permissions_required' !== $e->errorCode() ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
				throw $this->refusal( $e );
			}

			$warnings[] = __( 'This key cannot read the Stripe account, so ReleaseCart does not know its name or country.', 'releasecart' );
			$this->lookup->rememberFailedRead( $mode, $secretKey, $e );
		}

		$this->forgetOldAccount( $mode, $summary, $warnings );

		// The secret first: it is the write that can throw.
		$this->settings->setSecretKey( $mode, $secretKey );
		$this->settings->setPublishableKey( $mode, $publishableKey );

		if ( null === $summary ) {
			$this->settings->clearAccount( $mode );
		} else {
			$this->settings->setAccount( $mode, $summary->toArray() + array( 'checked_at' => time() ) );
		}

		$this->settings->setAccountCountry( $mode, $summary?->country() ?? StripeSettings::ACCOUNT_COUNTRY_UNKNOWN );

		$webhook = $this->setUpWebhook( $mode, $secretKey );

		return array(
			'mode'     => $mode,
			'account'  => $summary?->toArray(),
			'webhook'  => $webhook->toArray(),
			'warnings' => $warnings,
			'status'   => $this->modeStatus( $mode ),
		);
	}

	/**
	 * Create, repair or take over the mode's webhook endpoint.
	 *
	 * @since 1.1.0
	 *
	 * @param string   $mode       Either 'test' or 'live'.
	 * @param string[] $replaceIds Endpoints on the URL the merchant agreed to replace.
	 * @return StripeWebhookResult
	 * @throws StripeSetupException When the mode is unknown or has no secret key.
	 */
	public function manageWebhook( string $mode, array $replaceIds = array() ): StripeWebhookResult {
		$this->assertMode( $mode );

		$secretKey = $this->settings->secretKeyFor( $mode );

		if ( null === $secretKey ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new StripeSetupException( __( 'Connect Stripe in this mode first.', 'releasecart' ) );
		}

		return $this->manager->ensure( $mode, $secretKey, $replaceIds );
	}

	/**
	 * Delete this site's endpoint, then clear the mode's keys, account and webhook.
	 *
	 * While another change holds the lock, nothing is cleared.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return StripeWebhookResult REMOVED with any warnings, or BUSY.
	 * @throws StripeSetupException When the mode is unknown.
	 */
	public function disconnect( string $mode ): StripeWebhookResult {
		$this->assertMode( $mode );

		$result = $this->manager->disconnect( $mode, $this->settings->secretKeyFor( $mode ) );

		if ( StripeWebhookResult::REMOVED !== $result->state() ) {
			return $result;
		}

		$this->settings->setSecretKey( $mode, '' );
		$this->settings->setPublishableKey( $mode, '' );
		$this->settings->clearAccount( $mode );
		$this->settings->clearAccountCountry( $mode );

		return $result;
	}

	/**
	 * Both modes' account and webhook state, and the last verified event.
	 *
	 * @since 1.1.0
	 *
	 * @param bool $refresh Skip the two-hour endpoint check cache.
	 * @return array<string, mixed>
	 */
	public function status( bool $refresh = false ): array {
		return array(
			'mode'        => $this->settings->mode(),
			'webhook_url' => $this->url->url(),
			'url_problem' => array(
				'test' => $this->url->problem( 'test' ),
				'live' => $this->url->problem( 'live' ),
			),
			'last_event'  => $this->lastEvent(),
			'modes'       => array(
				'test' => $this->modeStatus( 'test', $refresh ),
				'live' => $this->modeStatus( 'live', $refresh ),
			),
		);
	}

	/**
	 * One mode's account and webhook state.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode    Either 'test' or 'live'.
	 * @param bool   $refresh Skip the two-hour endpoint check cache.
	 * @return array{configured: bool, account: array<string, mixed>|null, webhook: array<string, mixed>}
	 */
	public function modeStatus( string $mode, bool $refresh = false ): array {
		$secretKey  = $this->settings->secretKeyFor( $mode );
		$configured = null !== $secretKey && null !== $this->settings->publishableKeyFor( $mode );
		$account    = $configured ? $this->settings->account( $mode ) : null;

		if ( $configured && null === $account ) {
			$account = $this->readMissingAccount( $mode, (string) $secretKey, $refresh );
		}

		return array(
			'configured' => $configured,
			'account'    => null === $account ? null : array(
				'id'              => $account['id'] ?? null,
				'name'            => $account['name'] ?? null,
				'country'         => $account['country'] ?? null,
				'currency'        => $account['currency'] ?? null,
				'charges_enabled' => true === ( $account['charges_enabled'] ?? null ),
				'checked_at'      => self::time( $account['checked_at'] ?? null ),
			),
			'webhook'    => $this->webhookStatus( $mode, $secretKey, $refresh ),
		);
	}

	/**
	 * Read and store the account for keys that have none stored.
	 *
	 * Keys saved by hand in 1.0.x stored only the country. Without the summary
	 * the panel cannot name the account, and Connect cannot tell that new keys
	 * belong to another account. A failed read keeps what is stored, and is not
	 * repeated for the same key for a while (StripeAccountLookup::readWaits()).
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode      Either 'test' or 'live'.
	 * @param string $secretKey The mode's secret key.
	 * @param bool   $refresh   Read even after a recent failed read.
	 * @return array<string, mixed>|null The stored account, or null.
	 */
	private function readMissingAccount( string $mode, string $secretKey, bool $refresh ): ?array {
		if ( ! $refresh && $this->lookup->readWaits( $mode, $secretKey ) ) {
			return null;
		}

		try {
			$summary = $this->lookup->summary( $secretKey );
		} catch ( GatewayRequestException $e ) {
			$this->lookup->rememberFailedRead( $mode, $secretKey, $e );

			return null;
		}

		// Another request may have saved other keys, or an account, meanwhile.
		$this->settings->forgetCachedReads();

		if ( $this->settings->secretKeyFor( $mode ) !== $secretKey || null !== $this->settings->account( $mode ) ) {
			return $this->settings->account( $mode );
		}

		$this->lookup->forgetFailedRead( $mode );
		$this->settings->setAccount( $mode, $summary->toArray() + array( 'checked_at' => time() ) );

		if ( null !== $summary->country() ) {
			$this->settings->setAccountCountry( $mode, $summary->country() );
		}

		return $this->settings->account( $mode );
	}

	/**
	 * Set up the webhook after a connect.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode      Either 'test' or 'live'.
	 * @param string $secretKey The mode's secret key.
	 * @return StripeWebhookResult
	 */
	private function setUpWebhook( string $mode, string $secretKey ): StripeWebhookResult {
		$problem = $this->url->problem( $mode );

		if ( null !== $problem ) {
			return StripeWebhookResult::unreachable( $problem );
		}

		// A signing secret entered by hand, alone or over a managed endpoint, keeps working.
		if ( null !== $this->settings->webhookSecretFor( $mode ) && ( null === $this->settings->webhookEndpoint( $mode ) || ! $this->manager->secretMatches( $mode ) ) ) {
			return StripeWebhookResult::manual();
		}

		return $this->manager->ensure( $mode, $secretKey );
	}

	/**
	 * Before keys for another account replace the old ones, remove the old account's endpoint.
	 *
	 * Only the old key can delete it, and only while it is still stored.
	 *
	 * @since 1.1.0
	 *
	 * @param string                    $mode     Either 'test' or 'live'.
	 * @param StripeAccountSummary|null $summary  The new key's account.
	 * @param string[]                  $warnings Gains the failed deletes.
	 * @return void
	 * @throws StripeSetupException When another change holds the lock, so nothing is stored.
	 */
	private function forgetOldAccount( string $mode, ?StripeAccountSummary $summary, array &$warnings ): void {
		$old    = $this->settings->account( $mode );
		$oldKey = $this->settings->secretKeyFor( $mode );

		if ( null === $summary?->id() || null === $oldKey || ! is_string( $old['id'] ?? null ) || $old['id'] === $summary->id() ) {
			return;
		}

		$removed = $this->manager->disconnect( $mode, $oldKey, true );

		if ( StripeWebhookResult::BUSY === $removed->state() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw StripeSetupException::busy( (string) $removed->message() );
		}

		array_push( $warnings, ...$removed->warnings() );
	}

	/**
	 * The webhook part of a mode's status.
	 *
	 * @since 1.1.0
	 *
	 * @param string      $mode      Either 'test' or 'live'.
	 * @param string|null $secretKey The mode's secret key.
	 * @param bool        $refresh   Skip the check cache.
	 * @return array{state: string, endpoint_id: string|null, endpoint_status: string|null, missing_events: string[], checked_at: string|null, error: string|null, has_secret: bool}
	 */
	private function webhookStatus( string $mode, ?string $secretKey, bool $refresh ): array {
		$hasSecret = null !== $this->settings->webhookSecretFor( $mode );
		$stored    = $this->settings->webhookEndpoint( $mode );
		$status    = array(
			'state'           => StripeWebhookResult::MISSING,
			'endpoint_id'     => null,
			'endpoint_status' => null,
			'missing_events'  => array(),
			'checked_at'      => null,
			'error'           => null,
			'has_secret'      => $hasSecret,
		);

		if ( null !== $this->url->problem( $mode ) ) {
			$status['state'] = StripeWebhookResult::UNREACHABLE;

			return $status;
		}

		if ( null === $stored ) {
			$status['state'] = $hasSecret ? StripeWebhookResult::MANUAL : StripeWebhookResult::MISSING;

			return $status;
		}

		// Another URL's endpoint, a staging copy's for example, does not deliver here.
		if ( ! $hasSecret || ! $this->url->matches( $stored['url'] ) ) {
			return $status;
		}

		// A secret pasted by hand over the managed endpoint belongs to another endpoint.
		if ( ! $this->manager->secretMatches( $mode ) ) {
			$status['state'] = StripeWebhookResult::MANUAL;

			return $status;
		}

		$check      = $this->manager->check( $mode, $secretKey, $refresh );
		$events     = $stored['events'];
		$duplicates = $stored['duplicates'];

		if ( null !== $check ) {
			$status['checked_at'] = self::time( $check['checked_at'] );

			// Gone at Stripe, or Stripe sends its events to another URL.
			if ( $check['gone'] || ( $check['moved'] ?? false ) ) {
				return $status;
			}

			$status['endpoint_status'] = $check['status'];
			$status['error']           = $check['error'];
			$events                    = $check['events'] ?? $events;

			// A refresh's list of the URL is what Stripe has, so a failed delete
			// the merchant removed by hand since then drops out.
			$duplicates = true === ( $check['listed'] ?? null )
				? $check['duplicates']
				: array_merge( $duplicates, $check['duplicates'] ?? array() );
		}

		// Failed deletes are stored; what a refresh found stays with the check.
		$status['state']          = array() === $duplicates ? StripeWebhookResult::MANAGED : StripeWebhookResult::DUPLICATE;
		$status['endpoint_id']    = $stored['id'];
		$status['missing_events'] = in_array( '*', $events, true ) ? array() : array_values( array_diff( $this->events->required(), $events ) );

		return $status;
	}

	/**
	 * The newest verified Stripe event, or null.
	 *
	 * @since 1.1.0
	 *
	 * `livemode` comes from the body, which the signer sets, so it proves
	 * nothing. `for_other_mode` is true when the event was verified with the
	 * other mode's signing secret and ignored.
	 *
	 * @return array{at: string|null, type: string, livemode: bool|null, for_other_mode: bool}|null
	 */
	private function lastEvent(): ?array {
		$row = $this->ledger->latest( 'stripe' );

		if ( null === $row ) {
			return null;
		}

		// The privacy eraser can replace the payload, so livemode may be gone.
		$payload = json_decode( (string) $row->payload, true );
		$at      = strtotime( (string) $row->created_at . ' UTC' );

		return array(
			'at'             => self::time( false === $at ? null : $at ),
			'type'           => (string) $row->event_type,
			'livemode'       => is_array( $payload ) && is_bool( $payload['livemode'] ?? null ) ? $payload['livemode'] : null,
			'for_other_mode' => 'ignored' === ( $row->status ?? null ) && GatewayEventRepository::IGNORED_OTHER_MODE === ( $row->error ?? null ),
		);
	}

	/**
	 * Refuse keys of the wrong shape or mode, before any call.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode           The mode.
	 * @param string $publishableKey The publishable key.
	 * @param string $secretKey      The secret key.
	 * @return void
	 * @throws StripeSetupException With a message per refused field.
	 */
	private function assertKeys( string $mode, string $publishableKey, string $secretKey ): void {
		$this->assertMode( $mode );

		$fields = array();

		if ( 1 !== preg_match( '/\Apk_' . $mode . '_[A-Za-z0-9]+\z/', $publishableKey ) ) {
			/* translators: %s: the start of a Stripe publishable key, such as pk_test_. */
			$fields['publishable_key'] = sprintf( __( 'Enter a publishable key that starts with %s.', 'releasecart' ), 'pk_' . $mode . '_' );
		}

		if ( 1 !== preg_match( '/\A[sr]k_' . $mode . '_[A-Za-z0-9]+\z/', $secretKey ) ) {
			/* translators: 1: the start of a Stripe secret key, such as sk_test_. 2: the start of a restricted key, such as rk_test_. */
			$fields['secret_key'] = sprintf( __( 'Enter a secret key that starts with %1$s or %2$s.', 'releasecart' ), 'sk_' . $mode . '_', 'rk_' . $mode . '_' );
		}

		if ( array() !== $fields ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new StripeSetupException( __( 'Check the Stripe keys.', 'releasecart' ), $fields );
		}
	}

	/**
	 * Refuse a mode other than test or live.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode The mode.
	 * @return void
	 * @throws StripeSetupException When the mode is unknown.
	 */
	private function assertMode( string $mode ): void {
		if ( 'test' !== $mode && 'live' !== $mode ) {
			$message = __( 'Choose test mode or live mode.', 'releasecart' );

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new StripeSetupException( $message, array( 'mode' => $message ) );
		}
	}

	/**
	 * The refusal for a failed account read.
	 *
	 * @since 1.1.0
	 *
	 * @param GatewayRequestException $e The failure.
	 * @return StripeSetupException
	 */
	private function refusal( GatewayRequestException $e ): StripeSetupException {
		$status = $e->httpStatus();

		if ( null === $status || 429 === $status || $status >= 500 ) {
			return new StripeSetupException( __( 'ReleaseCart could not reach Stripe. Try again, or enter the keys by hand.', 'releasecart' ) );
		}

		$message = __( 'Stripe did not accept this secret key.', 'releasecart' );

		return new StripeSetupException( $message, array( 'secret_key' => $message ) );
	}

	/**
	 * A Unix time as an ISO 8601 UTC string, or null.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $time The time.
	 * @return string|null
	 */
	private static function time( $time ): ?string {
		return is_int( $time ) ? gmdate( 'Y-m-d\TH:i:s\Z', $time ) : null;
	}
}
