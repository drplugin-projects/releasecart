<?php
/**
 * Creates and keeps the Stripe webhook endpoint for this site.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Payments\Stripe;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Database\AdvisoryLock;
use DrPlugin\WP\ReleaseCart\Database\AdvisoryLockException;
use DrPlugin\WP\ReleaseCart\Payments\GatewayRequestException;
use Throwable;

/**
 * Manages one webhook endpoint per mode on this site's URL.
 *
 * It changes or deletes only what Stripe itself has on this site's URL, so a
 * staging copy of the database cannot touch production's webhook. An endpoint
 * on this URL that ReleaseCart did not make is replaced only after the
 * merchant confirms it.
 *
 * @since 1.1.0
 */
class StripeWebhookManager {

	/**
	 * Transient prefix for the cached endpoint check; the mode is appended.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const CHECK_TRANSIENT = 'releasecart_stripe_webhook_check_';

	/**
	 * Transient prefix that pauses the background sync after a failure; the mode is appended.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const SYNC_WAIT_TRANSIENT = 'releasecart_stripe_webhook_sync_wait_';

	/**
	 * The `metadata[created_by]` value that marks ReleaseCart's endpoints.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const CREATED_BY = 'releasecart';

	/**
	 * How long an endpoint check is reused, in seconds.
	 *
	 * @since 1.1.0
	 *
	 * @var int
	 */
	private const CHECK_SECONDS = 7200;

	/**
	 * How long the background sync waits after a failure, in seconds.
	 *
	 * @since 1.1.0
	 *
	 * @var int
	 */
	private const SYNC_WAIT_SECONDS = 86400;

	/**
	 * Stripe's endpoint collection.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	private const PATH = '/v1/webhook_endpoints';

	/**
	 * Error code for a signing secret this site could not store.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	private const SECRET_NOT_STORED = 'releasecart_secret_not_stored';

	/**
	 * Wire the manager.
	 *
	 * @since 1.1.0
	 *
	 * @param StripeApiClient     $client   Stripe transport.
	 * @param StripeSettings      $settings The keys, the signing secret and the endpoint state.
	 * @param StripeWebhookUrl    $url      This site's webhook URL.
	 * @param StripeWebhookEvents $events   The events the endpoint needs.
	 * @param AdvisoryLock        $lock     Serializes endpoint changes, both modes on one key.
	 */
	public function __construct(
		private readonly StripeApiClient $client,
		private readonly StripeSettings $settings,
		private readonly StripeWebhookUrl $url,
		private readonly StripeWebhookEvents $events,
		private readonly AdvisoryLock $lock
	) {}

	/**
	 * Make this site's endpoint match what ReleaseCart needs.
	 *
	 * Updates the stored endpoint, or creates one, then deletes ReleaseCart's
	 * other endpoints on the URL and the ones the merchant confirmed.
	 *
	 * @since 1.1.0
	 *
	 * @param string   $mode       Either 'test' or 'live'.
	 * @param string   $secretKey  The mode's secret key.
	 * @param string[] $replaceIds Endpoints on the URL that the merchant agreed to replace.
	 * @return StripeWebhookResult
	 */
	public function ensure( string $mode, string $secretKey, array $replaceIds = array() ): StripeWebhookResult {
		$problem = $this->url->problem( $mode );

		if ( null !== $problem ) {
			return StripeWebhookResult::unreachable( $problem );
		}

		$replaceIds = array_values( array_filter( $replaceIds, 'is_string' ) );

		return $this->locked( $mode, fn (): StripeWebhookResult => $this->ensureLocked( $mode, $secretKey, $replaceIds ) );
	}

	/**
	 * Add the missing events to the stored endpoint, and nothing else.
	 *
	 * It never creates, deletes, moves or turns on an endpoint. A failure
	 * pauses the background sync for a day.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode      Either 'test' or 'live'.
	 * @param string $secretKey The mode's secret key.
	 * @return StripeWebhookResult
	 */
	public function sync( string $mode, string $secretKey ): StripeWebhookResult {
		$result = $this->locked( $mode, fn (): StripeWebhookResult => $this->syncLocked( $mode, $secretKey ) );

		if ( StripeWebhookResult::MANAGED !== $result->state() && StripeWebhookResult::BUSY !== $result->state() ) {
			set_transient( self::SYNC_WAIT_TRANSIENT . $mode, 1, self::SYNC_WAIT_SECONDS );
		}

		return $result;
	}

	/**
	 * Pause the background sync for a mode for a day.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return void
	 */
	public function pauseSync( string $mode ): void {
		if ( self::isMode( $mode ) ) {
			set_transient( self::SYNC_WAIT_TRANSIENT . $mode, 1, self::SYNC_WAIT_SECONDS );
		}
	}

	/**
	 * Whether the stored endpoint's events, as last stored, miss one a handler needs.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return bool
	 */
	public function storedEventsMissOne( string $mode ): bool {
		$stored = self::isMode( $mode ) ? $this->settings->webhookEndpoint( $mode ) : null;

		return null !== $stored && ! in_array( '*', $stored['events'], true )
			&& array() !== array_diff( $this->events->required(), $stored['events'] );
	}

	/**
	 * Whether the stored endpoint misses an event and the background sync may add it.
	 *
	 * Reads the autoloaded settings first, so the common case costs no query.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return bool
	 */
	public function needsSync( string $mode ): bool {
		if ( ! self::isMode( $mode ) ) {
			return false;
		}

		$stored = $this->settings->webhookEndpoint( $mode );

		if ( null === $stored || in_array( '*', $stored['events'], true ) || ! $this->url->matches( $stored['url'] ) ) {
			return false;
		}

		if ( array() === array_diff( $this->events->required(), $stored['events'] ) ) {
			return false;
		}

		if ( false !== get_transient( self::SYNC_WAIT_TRANSIENT . $mode ) ) {
			return false;
		}

		if ( null === $this->settings->secretKeyFor( $mode ) || ! $this->secretMatches( $mode ) ) {
			// Nothing changes that until a merchant acts, so spare later pages the decrypts.
			$this->pauseSync( $mode );

			return false;
		}

		return true;
	}

	/**
	 * A short check of a signing secret, stored beside the endpoint it belongs to.
	 *
	 * It shows whether the stored secret is the one Stripe made for the stored
	 * endpoint, and says nothing usable about the secret itself.
	 *
	 * @since 1.1.0
	 *
	 * @param string $secret The signing secret.
	 * @return string 16 hex characters.
	 */
	public static function secretCheck( string $secret ): string {
		return substr( hash( 'sha256', 'releasecart-webhook-secret|' . $secret ), 0, 16 );
	}

	/**
	 * Whether the stored signing secret is the one Stripe made for the stored endpoint.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return bool
	 */
	public function secretMatches( string $mode ): bool {
		if ( ! self::isMode( $mode ) ) {
			return false;
		}

		$stored = $this->settings->webhookEndpoint( $mode );
		$secret = null === $stored || null === $stored['secret_check'] ? null : $this->settings->webhookSecretFor( $mode );

		return null !== $secret && hash_equals( (string) $stored['secret_check'], self::secretCheck( $secret ) );
	}

	/**
	 * Whether the mode's webhook looks ready, from what is stored. No Stripe call.
	 *
	 * A signing secret entered by hand counts. A managed endpoint counts unless
	 * it is stored for another URL, or the cached check found it disabled, gone
	 * or moved at Stripe.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return bool
	 */
	public function looksReady( string $mode ): bool {
		if ( ! self::isMode( $mode ) || null === $this->settings->webhookSecretFor( $mode ) ) {
			return false;
		}

		$stored = $this->settings->webhookEndpoint( $mode );

		if ( null === $stored ) {
			return true;
		}

		if ( ! $this->url->matches( $stored['url'] ) ) {
			return false;
		}

		// A secret pasted by hand over the managed endpoint is the merchant's own setup.
		if ( ! $this->secretMatches( $mode ) ) {
			return true;
		}

		$cached = get_transient( self::CHECK_TRANSIENT . $mode );

		if ( ! is_array( $cached ) || ( $cached['id'] ?? null ) !== $stored['id'] || ! is_string( $cached['url'] ?? null ) || ! $this->url->matches( $cached['url'] ) ) {
			return true;
		}

		return true !== ( $cached['gone'] ?? null ) && true !== ( $cached['moved'] ?? null ) && 'disabled' !== ( $cached['status'] ?? null );
	}

	/**
	 * Read the stored endpoint's status and events at Stripe, cached for two hours.
	 *
	 * A refresh skips the cache and also lists the URL for duplicates, which
	 * stay with the cached check: the status shows them, nothing deletes by them.
	 * A list that works also drops stored failed deletes Stripe no longer has.
	 *
	 * @since 1.1.0
	 *
	 * @param string      $mode      Either 'test' or 'live'.
	 * @param string|null $secretKey The mode's secret key.
	 * @param bool        $refresh   Skip the cache.
	 * @return array{id: string, url: string, status: string|null, events: string[]|null, gone: bool, moved: bool, error: string|null, duplicates: string[], listed: bool, checked_at: int}|null Null when there is no endpoint for this URL to check. `listed` is true when a refresh listed the URL, so `duplicates` is what Stripe has there.
	 */
	public function check( string $mode, ?string $secretKey, bool $refresh ): ?array {
		if ( ! self::isMode( $mode ) || null === $secretKey ) {
			return null;
		}

		$stored = $this->settings->webhookEndpoint( $mode );

		if ( null === $stored || ! $this->url->matches( $stored['url'] ) ) {
			return null;
		}

		$cached = get_transient( self::CHECK_TRANSIENT . $mode );

		// A copied database copies the cache too, so it counts only for this URL.
		$fresh = is_array( $cached ) && ( $cached['id'] ?? null ) === $stored['id']
			&& is_string( $cached['url'] ?? null ) && $this->url->matches( $cached['url'] );

		if ( $fresh && ! $refresh ) {
			return $cached;
		}

		$check = array(
			'id'         => $stored['id'],
			'url'        => $this->url->url(),
			'status'     => null,
			'events'     => null,
			'gone'       => false,
			'moved'      => false,
			'error'      => null,
			'duplicates' => $fresh && is_array( $cached['duplicates'] ?? null ) ? $cached['duplicates'] : array(),
			'listed'     => $fresh && true === ( $cached['listed'] ?? null ),
			'checked_at' => time(),
		);

		try {
			$remote = $this->client->get( $secretKey, $this->endpointPath( $stored['id'] ) );

			// A copied database can hold this site's URL beside another site's endpoint.
			if ( $this->isHere( $remote ) ) {
				$check['status'] = is_string( $remote['status'] ?? null ) ? $remote['status'] : null;
				$check['events'] = self::eventList( $remote );
			} else {
				$check['moved'] = true;
			}
		} catch ( GatewayRequestException $e ) {
			if ( 404 === $e->httpStatus() ) {
				$check['gone'] = true;
			} else {
				$check['error'] = 'more_permissions_required' === $e->errorCode() ? StripeWebhookResult::NO_PERMISSION : StripeWebhookResult::FAILED;
			}
		}

		if ( $refresh && null !== $check['status'] ) {
			$listed = $this->duplicatesOf( $secretKey, $stored['id'] );

			$check['duplicates'] = $listed ?? $check['duplicates'];
			$check['listed']     = null !== $listed;

			if ( null !== $listed ) {
				$this->pruneDuplicates( $mode, $stored, $listed );
			}
		}

		set_transient( self::CHECK_TRANSIENT . $mode, $check, self::CHECK_SECONDS );

		return $check;
	}

	/**
	 * Drop the stored failed deletes Stripe no longer lists on this site's URL.
	 *
	 * Under the lock, on what the database holds. It only removes ids, so it
	 * cannot bring back a state another request replaced. It waits for the lock
	 * as other endpoint work does, and prunes nothing when the lock does not come.
	 *
	 * @since 1.1.0
	 *
	 * @param string               $mode   Either 'test' or 'live'.
	 * @param array<string, mixed> $stored The endpoint state the check read.
	 * @param string[]             $listed The other endpoint ids Stripe lists on the URL.
	 * @return void
	 */
	private function pruneDuplicates( string $mode, array $stored, array $listed ): void {
		if ( array() === $stored['duplicates'] ) {
			return;
		}

		// The result is not used: a skipped or busy prune changes nothing.
		$this->locked(
			$mode,
			function () use ( $mode, $stored, $listed ): StripeWebhookResult {
				$fresh = $this->settings->webhookEndpoint( $mode );

				if ( null !== $fresh && $fresh['id'] === $stored['id'] ) {
					$kept = array_values( array_intersect( $fresh['duplicates'], $listed ) );

					if ( $kept !== $fresh['duplicates'] ) {
						$this->settings->setWebhookEndpoint( $mode, array( 'duplicates' => $kept ) + $fresh );
					}
				}

				return StripeWebhookResult::failure( StripeWebhookResult::SKIPPED );
			}
		);
	}

	/**
	 * The other endpoints on this site's URL, or null when the list fails.
	 *
	 * @since 1.1.0
	 *
	 * @param string $secretKey The mode's secret key.
	 * @param string $storedId  The stored endpoint id.
	 * @return string[]|null
	 */
	private function duplicatesOf( string $secretKey, string $storedId ): ?array {
		try {
			return array_values( array_column( $this->endpointsOnUrl( $secretKey, $storedId ), 'id' ) );
		} catch ( GatewayRequestException $e ) {
			return null;
		}
	}

	/**
	 * Delete this site's endpoints and forget the signing secret and the state.
	 *
	 * It deletes what Stripe lists on this site's URL: the stored endpoint and
	 * ReleaseCart's others. Another plugin's endpoint, and an endpoint Stripe
	 * has on another URL, stay; the second is only forgotten.
	 *
	 * @since 1.1.0
	 *
	 * @param string      $mode      Either 'test' or 'live'.
	 * @param string|null $secretKey The mode's secret key, if one is stored.
	 * @param bool        $leaving   Keys for another account replace this one, so
	 *                               the endpoints it keeps here are named.
	 * @return StripeWebhookResult
	 */
	public function disconnect( string $mode, ?string $secretKey, bool $leaving = false ): StripeWebhookResult {
		return $this->locked(
			$mode,
			function () use ( $mode, $secretKey, $leaving ): StripeWebhookResult {
				$stored     = $this->settings->webhookEndpoint( $mode );
				$warnings   = array();
				$handSecret = null === $stored && null !== $this->settings->webhookSecretFor( $mode );

				if ( null !== $stored && ! $this->url->matches( $stored['url'] ) ) {
					$warnings[] = self::leftAloneWarning( $stored['id'], $stored['url'] );
				} elseif ( null !== $stored ) {
					$warnings = null === $secretKey
						? array( self::deleteWarning( $stored['id'] ) )
						: $this->deleteOnUrl( $secretKey, $stored['id'], $leaving, false );
				} elseif ( null !== $secretKey ) {
					// A lost state can leave ReleaseCart's endpoint posting with a secret it no longer holds.
					$warnings = $this->deleteOnUrl( $secretKey, null, $leaving, $handSecret );
				}

				$this->settings->setWebhookSecret( $mode, '' );
				$this->settings->clearWebhookEndpoint( $mode );
				delete_transient( self::CHECK_TRANSIENT . $mode );
				delete_transient( self::SYNC_WAIT_TRANSIENT . $mode );

				return StripeWebhookResult::removed( $warnings );
			}
		);
	}

	/**
	 * Delete the stored endpoint and ReleaseCart's others, as Stripe lists them on this URL.
	 *
	 * @since 1.1.0
	 *
	 * @param string      $secretKey  The mode's secret key.
	 * @param string|null $storedId   The stored endpoint id, or null when no state is stored.
	 * @param bool        $leaving    The account is being replaced, so its other endpoints here are named.
	 * @param bool        $handSecret A signing secret entered by hand was stored.
	 * @return string[] Warnings for what could not be deleted, and what the old account keeps.
	 */
	private function deleteOnUrl( string $secretKey, ?string $storedId, bool $leaving, bool $handSecret ): array {
		try {
			$onUrl = $this->endpointsOnUrl( $secretKey, null );
		} catch ( GatewayRequestException $e ) {
			if ( null !== $storedId ) {
				return array( self::deleteWarning( $storedId ) );
			}

			if ( $leaving && $handSecret ) {
				return array( __( 'ReleaseCart could not list the old Stripe account\'s webhook endpoints. If you set one up for this site by hand, delete it in that account\'s Stripe Dashboard, as its events can no longer be verified.', 'releasecart' ) );
			}

			// A key that cannot list endpoints never made one, and the store likely set its secret by hand.
			if ( 'more_permissions_required' === $e->errorCode() ) {
				return array();
			}

			return array( __( 'ReleaseCart could not list the webhook endpoints in Stripe. If an endpoint ReleaseCart created for this site is left there, delete it in the Stripe Dashboard.', 'releasecart' ) );
		}

		$warnings = array();

		foreach ( $onUrl as $endpoint ) {
			$ours = $endpoint['id'] === $storedId || self::CREATED_BY === ( $endpoint['metadata']['created_by'] ?? null );

			if ( $ours && ! $this->deleteEndpoint( $secretKey, (string) $endpoint['id'] ) ) {
				$warnings[] = self::deleteWarning( (string) $endpoint['id'] );
			} elseif ( ! $ours && $leaving ) {
				$warnings[] = sprintf(
					/* translators: %s: a Stripe webhook endpoint id, such as we_123. */
					__( 'The old Stripe account still has the webhook endpoint %s for this site, which ReleaseCart did not create. Its events can no longer be verified, so delete it in that account\'s Stripe Dashboard.', 'releasecart' ),
					(string) $endpoint['id']
				);
			}
		}

		return $warnings;
	}

	/**
	 * The ensure() work, under the lock.
	 *
	 * @since 1.1.0
	 *
	 * @param string   $mode       Either 'test' or 'live'.
	 * @param string   $secretKey  The mode's secret key.
	 * @param string[] $replaceIds Endpoints the merchant agreed to replace.
	 * @return StripeWebhookResult
	 */
	private function ensureLocked( string $mode, string $secretKey, array $replaceIds ): StripeWebhookResult {
		$warnings = array();

		try {
			$remote = $this->storedRemote( $mode, $secretKey, $warnings );
			$onUrl  = $this->endpointsOnUrl( $secretKey, null === $remote ? null : (string) $remote['id'] );
		} catch ( GatewayRequestException $e ) {
			delete_transient( self::CHECK_TRANSIENT . $mode );

			return $this->failure( $e, $warnings );
		}

		$replace     = array();
		$unconfirmed = array();

		foreach ( $onUrl as $endpoint ) {
			if ( self::CREATED_BY === ( $endpoint['metadata']['created_by'] ?? null ) || in_array( $endpoint['id'], $replaceIds, true ) ) {
				$replace[] = $endpoint['id'];
			} else {
				$unconfirmed[] = self::describe( $endpoint );
			}
		}

		if ( array() !== $unconfirmed ) {
			return StripeWebhookResult::conflict( $unconfirmed, $warnings );
		}

		// Stripe shows a signing secret only at creation, so an endpoint whose
		// secret ReleaseCart no longer holds can only be replaced.
		if ( null !== $remote && ! $this->secretMatches( $mode ) ) {
			$replace[] = (string) $remote['id'];
			$remote    = null;
		}

		$created = null === $remote;
		$check   = $this->settings->webhookEndpoint( $mode )['secret_check'] ?? null;

		try {
			if ( null === $remote ) {
				list( $remote, $check ) = $this->create( $mode, $secretKey );
			} else {
				$remote = $this->bringUpToDate( $secretKey, $remote );
			}
		} catch ( GatewayRequestException $e ) {
			delete_transient( self::CHECK_TRANSIENT . $mode );

			return $this->failure( $e, $warnings );
		}

		$state = array(
			'id'           => (string) $remote['id'],
			'url'          => $this->url->url(),
			'events'       => self::eventList( $remote ),
			'api_version'  => is_string( $remote['api_version'] ?? null ) ? $remote['api_version'] : null,
			'created_at'   => is_int( $remote['created'] ?? null ) ? $remote['created'] : time(),
			'duplicates'   => array(),
			'secret_check' => $check,
		);

		// Stored before the deletes, so a request cut short there still leaves a working pair.
		$this->settings->setWebhookEndpoint( $mode, $state );
		$this->rememberCheck( $mode, $remote );
		delete_transient( self::SYNC_WAIT_TRANSIENT . $mode );

		$left = array();

		foreach ( $replace as $id ) {
			if ( ! $this->deleteEndpoint( $secretKey, $id ) ) {
				$warnings[] = self::deleteWarning( $id );
				$left[]     = $id;
			}
		}

		if ( array() !== $left ) {
			$this->settings->setWebhookEndpoint( $mode, array( 'duplicates' => $left ) + $state );
		}

		return StripeWebhookResult::managed( (string) $remote['id'], $created, $warnings );
	}

	/**
	 * The sync() work, under the lock.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode      Either 'test' or 'live'.
	 * @param string $secretKey The mode's secret key.
	 * @return StripeWebhookResult
	 */
	private function syncLocked( string $mode, string $secretKey ): StripeWebhookResult {
		$stored = $this->settings->webhookEndpoint( $mode );

		if ( null === $stored || ! $this->url->matches( $stored['url'] ) ) {
			return StripeWebhookResult::failure( StripeWebhookResult::SKIPPED );
		}

		try {
			$remote = $this->client->get( $secretKey, $this->endpointPath( $stored['id'] ) );

			if ( ! $this->isHere( $remote ) ) {
				// Moved by hand at Stripe; leave it.
				return StripeWebhookResult::failure( StripeWebhookResult::SKIPPED );
			}

			$union = $this->eventsWith( $remote );

			if ( null !== $union ) {
				$updated = $this->client->post( $secretKey, $this->endpointPath( $stored['id'] ), array( 'enabled_events' => $union ) );
				$remote  = is_string( $updated['id'] ?? null ) ? $updated : $remote;
			}
		} catch ( GatewayRequestException $e ) {
			return 404 === $e->httpStatus() ? StripeWebhookResult::failure( StripeWebhookResult::MISSING ) : $this->failure( $e );
		}

		$this->settings->setWebhookEndpoint( $mode, array( 'events' => self::eventList( $remote ) ) + $stored );
		$this->rememberCheck( $mode, $remote );

		// An answer that still lacks an event fails, so the sync pauses rather than repeats.
		if ( null !== $this->eventsWith( $remote ) ) {
			return StripeWebhookResult::failure( StripeWebhookResult::FAILED, __( 'Stripe did not add every event ReleaseCart needs to the webhook endpoint.', 'releasecart' ) );
		}

		return StripeWebhookResult::managed( $stored['id'], false );
	}

	/**
	 * The stored endpoint as Stripe has it, when it is still on this site's URL.
	 *
	 * An earlier endpoint for another URL, or one moved there at Stripe, is
	 * left alone and named in a warning.
	 *
	 * @since 1.1.0
	 *
	 * @param string   $mode      Either 'test' or 'live'.
	 * @param string   $secretKey The mode's secret key.
	 * @param string[] $warnings  Gains the endpoints left alone.
	 * @return array<string, mixed>|null Null when none is stored, it is for another URL, or Stripe no longer has it.
	 * @throws GatewayRequestException When Stripe refuses the read for another reason.
	 */
	private function storedRemote( string $mode, string $secretKey, array &$warnings ): ?array {
		$stored = $this->settings->webhookEndpoint( $mode );

		if ( null === $stored ) {
			return null;
		}

		if ( ! $this->url->matches( $stored['url'] ) ) {
			$warnings[] = self::leftAloneWarning( $stored['id'], $stored['url'] );

			return null;
		}

		try {
			$remote = $this->client->get( $secretKey, $this->endpointPath( $stored['id'] ) );
		} catch ( GatewayRequestException $e ) {
			if ( 404 === $e->httpStatus() ) {
				return null;
			}

			throw $e;
		}

		if ( ! is_string( $remote['id'] ?? null ) ) {
			return null;
		}

		if ( ! $this->isHere( $remote ) ) {
			$warnings[] = self::leftAloneWarning( $stored['id'], is_string( $remote['url'] ?? null ) ? $remote['url'] : '' );

			return null;
		}

		return $remote;
	}

	/**
	 * Whether Stripe has an endpoint on this site's URL.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, mixed> $remote The endpoint as Stripe has it.
	 * @return bool
	 */
	private function isHere( array $remote ): bool {
		return is_string( $remote['url'] ?? null ) && $this->url->matches( $remote['url'] );
	}

	/**
	 * Every endpoint on this site's URL except one.
	 *
	 * @since 1.1.0
	 *
	 * @param string      $secretKey The mode's secret key.
	 * @param string|null $exceptId  The endpoint to leave out.
	 * @return array<int, array<string, mixed>>
	 * @throws GatewayRequestException When the list fails.
	 */
	private function endpointsOnUrl( string $secretKey, ?string $exceptId ): array {
		$found = array();
		$after = null;

		// Stripe allows 16 endpoints per mode, so one page is the norm.
		for ( $page = 0; $page < 10; $page++ ) {
			$params = array( 'limit' => 100 );

			if ( null !== $after ) {
				$params['starting_after'] = $after;
			}

			$list = $this->client->get( $secretKey, self::PATH, $params );
			$data = is_array( $list['data'] ?? null ) ? $list['data'] : array();

			foreach ( $data as $endpoint ) {
				if ( ! is_array( $endpoint ) || ! is_string( $endpoint['id'] ?? null ) ) {
					continue;
				}

				$after = $endpoint['id'];

				if ( $endpoint['id'] !== $exceptId && is_string( $endpoint['url'] ?? null ) && $this->url->matches( $endpoint['url'] ) ) {
					$found[] = $endpoint;
				}
			}

			if ( true !== ( $list['has_more'] ?? false ) || array() === $data ) {
				break;
			}
		}

		return $found;
	}

	/**
	 * Create the endpoint and store its signing secret.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode      Either 'test' or 'live'.
	 * @param string $secretKey The mode's secret key.
	 * @return array{0: array<string, mixed>, 1: string} The endpoint without its secret, and the secret's check.
	 * @throws GatewayRequestException When Stripe refuses, the answer has no id or secret, or the secret cannot be stored.
	 */
	private function create( string $mode, string $secretKey ): array {
		$endpoint = $this->client->post(
			$secretKey,
			self::PATH,
			array(
				'url'            => $this->url->url(),
				'enabled_events' => $this->events->required(),
				'api_version'    => StripeApiClient::API_VERSION,
				'description'    => 'ReleaseCart',
				'metadata'       => array(
					'created_by' => self::CREATED_BY,
					'site_url'   => home_url(),
				),
			)
		);

		$id     = is_string( $endpoint['id'] ?? null ) ? $endpoint['id'] : '';
		$secret = $endpoint['secret'] ?? null;
		unset( $endpoint['secret'] );

		if ( '' === $id || ! is_string( $secret ) || ! str_starts_with( $secret, 'whsec_' ) ) {
			if ( '' !== $id ) {
				$this->deleteEndpoint( $secretKey, $id );
			}

			throw new GatewayRequestException( 'Stripe created a webhook endpoint without an id or a signing secret.' );
		}

		try {
			$this->settings->setWebhookSecret( $mode, $secret );
		} catch ( Throwable $e ) {
			// An endpoint whose secret is lost can never verify; remove it.
			$this->deleteEndpoint( $secretKey, $id );

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new GatewayRequestException( 'The webhook signing secret could not be stored: ' . get_class( $e ), self::SECRET_NOT_STORED );
		}

		return array( $endpoint, self::secretCheck( $secret ) );
	}

	/**
	 * Add missing events to the endpoint and turn it on.
	 *
	 * @since 1.1.0
	 *
	 * @param string               $secretKey The mode's secret key.
	 * @param array<string, mixed> $remote    The endpoint as Stripe has it.
	 * @return array<string, mixed> The endpoint after the update.
	 * @throws GatewayRequestException When Stripe refuses the update.
	 */
	private function bringUpToDate( string $secretKey, array $remote ): array {
		$params = array();
		$union  = $this->eventsWith( $remote );

		if ( null !== $union ) {
			$params['enabled_events'] = $union;
		}

		if ( 'disabled' === ( $remote['status'] ?? null ) ) {
			// A string: a bool false would be sent as "0".
			$params['disabled'] = 'false';
		}

		if ( array() === $params ) {
			return $remote;
		}

		$updated = $this->client->post( $secretKey, $this->endpointPath( (string) $remote['id'] ), $params );

		return is_string( $updated['id'] ?? null ) ? $updated : $remote;
	}

	/**
	 * The endpoint's events plus the required ones, sorted, or null when none is missing.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, mixed> $remote The endpoint as Stripe has it.
	 * @return string[]|null
	 */
	private function eventsWith( array $remote ): ?array {
		$current = self::eventList( $remote );

		if ( in_array( '*', $current, true ) ) {
			return null;
		}

		$required = $this->events->required();

		if ( array() === array_diff( $required, $current ) ) {
			return null;
		}

		$union = array_values( array_unique( array_merge( $current, $required ) ) );
		sort( $union, SORT_STRING );

		return $union;
	}

	/**
	 * Delete an endpoint. A 404 counts as deleted.
	 *
	 * @since 1.1.0
	 *
	 * @param string $secretKey The mode's secret key.
	 * @param string $id        The endpoint id.
	 * @return bool Whether it is gone.
	 */
	private function deleteEndpoint( string $secretKey, string $id ): bool {
		try {
			$this->client->delete( $secretKey, $this->endpointPath( $id ) );

			return true;
		} catch ( GatewayRequestException $e ) {
			return 404 === $e->httpStatus();
		}
	}

	/**
	 * Cache the endpoint as Stripe just answered it.
	 *
	 * @since 1.1.0
	 *
	 * @param string               $mode   Either 'test' or 'live'.
	 * @param array<string, mixed> $remote The endpoint.
	 * @return void
	 */
	private function rememberCheck( string $mode, array $remote ): void {
		set_transient(
			self::CHECK_TRANSIENT . $mode,
			array(
				'id'         => (string) $remote['id'],
				'url'        => $this->url->url(),
				'status'     => is_string( $remote['status'] ?? null ) ? $remote['status'] : null,
				'events'     => self::eventList( $remote ),
				'gone'       => false,
				'moved'      => false,
				'error'      => null,
				'duplicates' => array(),
				'listed'     => false,
				'checked_at' => time(),
			),
			self::CHECK_SECONDS
		);
	}

	/**
	 * Run endpoint work under the lock both modes share.
	 *
	 * @since 1.1.0
	 *
	 * @param string                         $mode Either 'test' or 'live'.
	 * @param callable():StripeWebhookResult $work The work.
	 * @return StripeWebhookResult
	 */
	private function locked( string $mode, callable $work ): StripeWebhookResult {
		if ( ! self::isMode( $mode ) ) {
			return StripeWebhookResult::failure( StripeWebhookResult::FAILED, __( 'Stripe mode must be "test" or "live".', 'releasecart' ) );
		}

		try {
			// One key for both modes: their state shares one option.
			return $this->lock->withLock(
				'all',
				function () use ( $work ): StripeWebhookResult {
					// Another request may have changed the state while this one waited.
					$this->settings->forgetCachedReads();

					return $work();
				}
			);
		} catch ( AdvisoryLockException $e ) {
			return StripeWebhookResult::failure( StripeWebhookResult::BUSY, __( 'Another change to the Stripe webhook is running. Try again in a moment.', 'releasecart' ) );
		}
	}

	/**
	 * Map a failed call to a result.
	 *
	 * @since 1.1.0
	 *
	 * @param GatewayRequestException $e        The failure.
	 * @param string[]                $warnings Endpoints left alone before the failure.
	 * @return StripeWebhookResult
	 */
	private function failure( GatewayRequestException $e, array $warnings = array() ): StripeWebhookResult {
		$status = $e->httpStatus();

		if ( self::SECRET_NOT_STORED === $e->errorCode() ) {
			return StripeWebhookResult::failure(
				StripeWebhookResult::FAILED,
				__( 'ReleaseCart could not store the webhook signing secret, so it deleted the new endpoint again. Check that SECURE_AUTH_KEY is set in wp-config.php, then try again.', 'releasecart' ),
				$warnings
			);
		}

		if ( 'more_permissions_required' === $e->errorCode() ) {
			return StripeWebhookResult::failure(
				StripeWebhookResult::NO_PERMISSION,
				__( 'This key cannot manage webhook endpoints. Give it the Webhook Endpoints write permission, or set up the webhook by hand.', 'releasecart' ),
				$warnings
			);
		}

		$stripeMessage = self::stripeMessage( $e );

		if ( 'url_invalid' === $e->errorCode() || ( 400 === $status && 'url' === $e->errorParam() ) ) {
			return StripeWebhookResult::failure( StripeWebhookResult::REJECTED, $stripeMessage ?? __( 'Stripe did not accept the webhook URL.', 'releasecart' ), $warnings );
		}

		if ( null !== $status && $status >= 400 && $status < 500 ) {
			return StripeWebhookResult::failure( StripeWebhookResult::FAILED, $stripeMessage ?? __( 'Stripe refused the request.', 'releasecart' ), $warnings );
		}

		return StripeWebhookResult::failure( StripeWebhookResult::FAILED, __( 'Stripe did not finish the request. Try again in a few minutes.', 'releasecart' ), $warnings );
	}

	/**
	 * Stripe's own message, as plain text without keys or secrets, or null.
	 *
	 * @since 1.1.0
	 *
	 * @param GatewayRequestException $e The failure.
	 * @return string|null At most 300 characters.
	 */
	private static function stripeMessage( GatewayRequestException $e ): ?string {
		$message = $e->getMessage();

		if ( ! str_starts_with( $message, StripeApiClient::ERROR_PREFIX ) ) {
			return null;
		}

		$message = wp_strip_all_tags( substr( $message, strlen( StripeApiClient::ERROR_PREFIX ) ) );
		$message = (string) preg_replace( '/\b(?:sk|rk|pk)_(?:test|live)_\S*|\bwhsec_\S*/', '[redacted]', $message );
		$message = trim( (string) preg_replace( '/\s+/', ' ', $message ) );

		return '' === $message ? null : mb_substr( $message, 0, 300 );
	}

	/**
	 * The warning for an endpoint that could not be deleted.
	 *
	 * @since 1.1.0
	 *
	 * @param string $id The endpoint id.
	 * @return string
	 */
	private static function deleteWarning( string $id ): string {
		/* translators: %s: a Stripe webhook endpoint id, such as we_123. */
		return sprintf( __( 'ReleaseCart could not delete the webhook endpoint %s in Stripe. Delete it in the Stripe Dashboard.', 'releasecart' ), $id );
	}

	/**
	 * The warning for an earlier endpoint ReleaseCart leaves alone because it serves another URL.
	 *
	 * @since 1.1.0
	 *
	 * @param string $id  The endpoint id.
	 * @param string $url The URL it sends events to.
	 * @return string
	 */
	private static function leftAloneWarning( string $id, string $url ): string {
		/* translators: 1: a Stripe webhook endpoint id, such as we_123. 2: the URL that endpoint sends events to. */
		return sprintf( __( 'ReleaseCart left the webhook endpoint %1$s in Stripe alone, because it sends events to %2$s. If no site uses that address now, delete the endpoint in the Stripe Dashboard.', 'releasecart' ), $id, $url );
	}

	/**
	 * What the merchant sees about an endpoint ReleaseCart did not make.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, mixed> $endpoint The endpoint.
	 * @return array{id: string, url: string, enabled_events: string[], api_version: string|null, status: string|null, created: int|null}
	 */
	private static function describe( array $endpoint ): array {
		return array(
			'id'             => (string) $endpoint['id'],
			'url'            => (string) $endpoint['url'],
			'enabled_events' => self::eventList( $endpoint ),
			'api_version'    => is_string( $endpoint['api_version'] ?? null ) ? $endpoint['api_version'] : null,
			'status'         => is_string( $endpoint['status'] ?? null ) ? $endpoint['status'] : null,
			'created'        => is_int( $endpoint['created'] ?? null ) ? $endpoint['created'] : null,
		);
	}

	/**
	 * The endpoint's events.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, mixed> $endpoint The endpoint.
	 * @return string[]
	 */
	private static function eventList( array $endpoint ): array {
		$events = $endpoint['enabled_events'] ?? array();

		return is_array( $events ) ? array_values( array_filter( $events, 'is_string' ) ) : array();
	}

	/**
	 * The path of one endpoint.
	 *
	 * @since 1.1.0
	 *
	 * @param string $id The endpoint id.
	 * @return string
	 */
	private function endpointPath( string $id ): string {
		return self::PATH . '/' . rawurlencode( $id );
	}

	/**
	 * Whether a mode is valid.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode The mode.
	 * @return bool
	 */
	private static function isMode( string $mode ): bool {
		return 'test' === $mode || 'live' === $mode;
	}
}
