<?php
/**
 * Reads the Stripe account behind a saved secret key.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Payments\Stripe;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Payments\GatewayRequestException;
use Throwable;

/**
 * Asks Stripe for the account of one mode and stores its country and summary.
 *
 * Runs when a secret key is saved. When Stripe refuses the key, the country becomes
 * `unknown` and the summary goes. Any other failure keeps both, or stores `unknown`
 * when no country is stored yet.
 *
 * @since 1.0.0
 */
class StripeAccountLookup {

	/**
	 * Holds a mark of the key whose account read failed, per mode.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const READ_WAIT_TRANSIENT = 'releasecart_stripe_account_read_';

	/**
	 * Wire the lookup.
	 *
	 * @since 1.0.0
	 *
	 * @param StripeApiClient $client   Stripe transport.
	 * @param StripeSettings  $settings Stripe credentials and the stored account.
	 */
	public function __construct(
		private readonly StripeApiClient $client,
		private readonly StripeSettings $settings
	) {}

	/**
	 * Read the account for a mode and store its country and summary. Never throws.
	 *
	 * @since 1.0.0
	 * @since 1.1.0 Stores the account summary too. A failure that is not a refusal keeps the stored country.
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return void
	 */
	public function refresh( string $mode ): void {
		if ( 'test' !== $mode && 'live' !== $mode ) {
			return;
		}

		try {
			$secretKey = $this->settings->secretKeyFor( $mode );

			if ( null === $secretKey ) {
				$this->settings->clearAccountCountry( $mode );
				$this->settings->clearAccount( $mode );

				return;
			}

			try {
				$summary = $this->summary( $secretKey );
			} catch ( Throwable $e ) {
				// A restricted key needs Accounts read access for this call.
				if ( self::refusedKey( $e ) ) {
					$this->settings->setAccountCountry( $mode, StripeSettings::ACCOUNT_COUNTRY_UNKNOWN );
					$this->settings->clearAccount( $mode );
				} elseif ( null === $this->settings->accountCountry( $mode ) ) {
					// An outage keeps a stored country and summary. Connect reads the summary's id to find an old account's endpoint.
					$this->settings->setAccountCountry( $mode, StripeSettings::ACCOUNT_COUNTRY_UNKNOWN );
				}

				$this->rememberFailedRead( $mode, $secretKey, $e );

				return;
			}

			$this->settings->setAccountCountry( $mode, $summary->country() ?? StripeSettings::ACCOUNT_COUNTRY_UNKNOWN );
			$this->settings->setAccount( $mode, $summary->toArray() + array( 'checked_at' => time() ) );
			$this->forgetFailedRead( $mode );
		} catch ( Throwable $e ) {
			// A settings save must not fail because of this lookup.
			return;
		}
	}

	/**
	 * Read the account behind a secret key.
	 *
	 * @since 1.1.0
	 *
	 * @param string $secretKey A secret or restricted key.
	 * @return StripeAccountSummary
	 * @throws GatewayRequestException When the call fails, so the caller can tell a bad key from a network fault.
	 */
	public function summary( string $secretKey ): StripeAccountSummary {
		return StripeAccountSummary::fromAccount( $this->client->get( $secretKey, '/v1/account' ) );
	}

	/**
	 * Whether a read for this key failed lately, so asking again would only repeat it.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode      Either 'test' or 'live'.
	 * @param string $secretKey The key to read with.
	 * @return bool
	 */
	public function readWaits( string $mode, string $secretKey ): bool {
		return self::keyMark( $secretKey ) === get_transient( self::READ_WAIT_TRANSIENT . $mode );
	}

	/**
	 * Remember a failed read for this key: for 30 days when Stripe refused the
	 * key, else for two hours.
	 *
	 * @since 1.1.0
	 *
	 * @param string    $mode      Either 'test' or 'live'.
	 * @param string    $secretKey The key that was read with.
	 * @param Throwable $e         The failure.
	 * @return void
	 */
	public function rememberFailedRead( string $mode, string $secretKey, Throwable $e ): void {
		set_transient( self::READ_WAIT_TRANSIENT . $mode, self::keyMark( $secretKey ), self::refusedKey( $e ) ? 30 * DAY_IN_SECONDS : 2 * HOUR_IN_SECONDS );
	}

	/**
	 * Forget a failed read for a mode.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return void
	 */
	public function forgetFailedRead( string $mode ): void {
		delete_transient( self::READ_WAIT_TRANSIENT . $mode );
	}

	/**
	 * A short mark of a key, so the stored value never holds the key.
	 *
	 * @since 1.1.0
	 *
	 * @param string $secretKey The key.
	 * @return string
	 */
	private static function keyMark( string $secretKey ): string {
		return substr( hash( 'sha256', 'releasecart-stripe-account-read|' . $secretKey ), 0, 16 );
	}

	/**
	 * Whether Stripe answered about the key, rather than failing to answer.
	 *
	 * @since 1.1.0
	 *
	 * @param Throwable $e The failure.
	 * @return bool False for a network fault, a rate limit, a Stripe error, or
	 *              an answer with no Stripe error in it, such as a proxy page.
	 */
	private static function refusedKey( Throwable $e ): bool {
		if ( ! $e instanceof GatewayRequestException || null === $e->errorCode() ) {
			return false;
		}

		$status = $e->httpStatus();

		return null !== $status && 429 !== $status && $status < 500;
	}
}
