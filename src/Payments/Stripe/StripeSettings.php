<?php
/**
 * Typed accessor for the Stripe gateway's stored configuration.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Payments\Stripe;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Payments\PaymentException;
use DrPlugin\WP\ReleaseCart\Util\Crypto;
use DrPlugin\WP\ReleaseCart\Util\CryptoException;

/**
 * Stores public settings and encrypted per-mode secrets.
 *
 * @since 1.0.0
 */
class StripeSettings {

	/**
	 * Option name of the shared, autoloaded settings array.
	 *
	 * @var string
	 */
	private const SETTINGS_OPTION = 'releasecart_settings';

	/**
	 * Option name prefix for the per-mode encrypted secret API keys; the mode
	 * ('test'/'live') is appended.
	 *
	 * @var string
	 */
	private const SECRET_KEY_OPTION_PREFIX = 'releasecart_secret_stripe_sk_';

	/**
	 * Option name prefix for the per-mode encrypted webhook signing secrets;
	 * the mode ('test'/'live') is appended.
	 *
	 * @var string
	 */
	private const WEBHOOK_SECRET_OPTION_PREFIX = 'releasecart_secret_stripe_whsec_';

	/**
	 * The stored account country when the account lookup failed.
	 *
	 * @var string
	 */
	public const ACCOUNT_COUNTRY_UNKNOWN = 'unknown';

	/**
	 * Store the crypto collaborator used for secrets at rest.
	 *
	 * @since 1.0.0
	 *
	 * @param Crypto $crypto Encrypts/decrypts the secret options.
	 */
	public function __construct( private readonly Crypto $crypto ) {}

	/**
	 * Get the active Stripe mode. Invalid values use test mode.
	 *
	 * @since 1.0.0
	 *
	 * @return string Either 'test' or 'live'.
	 */
	public function mode(): string {
		$mode = $this->stripeSettings()['mode'] ?? 'test';

		return 'live' === $mode ? 'live' : 'test';
	}

	/**
	 * Whether the gateway is in test mode.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function isTestMode(): bool {
		return 'test' === $this->mode();
	}

	/**
	 * Get the trimmed publishable key for the active mode.
	 *
	 * @since 1.0.0
	 *
	 * @return string|null
	 */
	public function publishableKey(): ?string {
		$key = $this->stripeSettings()[ 'publishable_key_' . $this->mode() ] ?? null;

		if ( ! is_string( $key ) ) {
			return null;
		}

		$key = trim( $key );

		return '' === $key ? null : $key;
	}

	/**
	 * Get the decrypted secret API key for the active mode.
	 *
	 * @since 1.0.0
	 *
	 * @return string|null The plaintext key, or null when absent, blank, or undecryptable.
	 */
	public function secretKey(): ?string {
		return $this->readSecret( self::SECRET_KEY_OPTION_PREFIX . $this->mode() );
	}

	/**
	 * Get the decrypted webhook signing secret for the active mode.
	 *
	 * @since 1.0.0
	 *
	 * @return string|null
	 */
	public function webhookSecret(): ?string {
		return $this->readSecret( self::WEBHOOK_SECRET_OPTION_PREFIX . $this->mode() );
	}

	/**
	 * Get the decrypted secret API key for a mode.
	 *
	 * @since 1.0.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return string|null The plaintext key, or null when absent, blank, or undecryptable.
	 * @throws PaymentException When $mode is anything else.
	 */
	public function secretKeyFor( string $mode ): ?string {
		$this->assertValidMode( $mode );

		return $this->readSecret( self::SECRET_KEY_OPTION_PREFIX . $mode );
	}

	/**
	 * Get the decrypted webhook signing secret for a mode.
	 *
	 * @since 1.0.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return string|null The plaintext secret, or null when absent, blank, or undecryptable.
	 * @throws PaymentException When $mode is anything else.
	 */
	public function webhookSecretFor( string $mode ): ?string {
		$this->assertValidMode( $mode );

		return $this->readSecret( self::WEBHOOK_SECRET_OPTION_PREFIX . $mode );
	}

	/**
	 * Check whether the active mode has payment keys.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function isConfigured(): bool {
		return null !== $this->secretKey() && null !== $this->publishableKey();
	}

	/**
	 * Persist the active mode.
	 *
	 * @since 1.0.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return void
	 * @throws PaymentException When $mode is anything else; the translated message surfaces through the settings UI.
	 */
	public function setMode( string $mode ): void {
		$this->assertValidMode( $mode );
		$this->writeStripeSetting( 'mode', $mode );
	}

	/**
	 * Store the publishable key for a mode.
	 *
	 * @since 1.0.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @param string $key  The publishable key to store, as entered.
	 * @return void
	 * @throws PaymentException When $mode is invalid.
	 */
	public function setPublishableKey( string $mode, string $key ): void {
		$this->assertValidMode( $mode );
		$this->writeStripeSetting( 'publishable_key_' . $mode, $key );
	}

	/**
	 * Store an encrypted secret API key, or delete an empty value.
	 *
	 * @since 1.0.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @param string $key  The plaintext secret key; empty/whitespace clears it.
	 * @return void
	 * @throws PaymentException When $mode is invalid.
	 * @throws CryptoException  When encryption is impossible (SECURE_AUTH_KEY missing).
	 */
	public function setSecretKey( string $mode, string $key ): void {
		$this->assertValidMode( $mode );
		$this->writeSecret( self::SECRET_KEY_OPTION_PREFIX . $mode, $key );
	}

	/**
	 * Store an encrypted webhook secret, or delete an empty value.
	 *
	 * @since 1.0.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @param string $key  The plaintext webhook secret; empty/whitespace clears it.
	 * @return void
	 * @throws PaymentException When $mode is invalid.
	 * @throws CryptoException  When encryption is impossible (SECURE_AUTH_KEY missing).
	 */
	public function setWebhookSecret( string $mode, string $key ): void {
		$this->assertValidMode( $mode );
		$this->writeSecret( self::WEBHOOK_SECRET_OPTION_PREFIX . $mode, $key );
	}

	/**
	 * Get the Stripe account country stored for a mode.
	 *
	 * @since 1.0.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return string|null An ISO 3166-1 alpha-2 code, `unknown` when the lookup failed, or null when it never ran.
	 * @throws PaymentException When $mode is invalid.
	 */
	public function accountCountry( string $mode ): ?string {
		$this->assertValidMode( $mode );

		$countries = $this->stripeSettings()['account_country'] ?? array();

		if ( ! is_array( $countries ) || ! array_key_exists( $mode, $countries ) ) {
			return null;
		}

		$country = $countries[ $mode ];

		return is_string( $country ) && 1 === preg_match( '/\A[A-Z]{2}\z/', $country )
			? $country
			: self::ACCOUNT_COUNTRY_UNKNOWN;
	}

	/**
	 * Store the Stripe account country for a mode.
	 *
	 * @since 1.0.0
	 *
	 * @param string $mode  Either 'test' or 'live'.
	 * @param string $value An uppercase ISO 3166-1 alpha-2 code, or `unknown`.
	 * @return void
	 * @throws PaymentException When $mode is invalid.
	 */
	public function setAccountCountry( string $mode, string $value ): void {
		$this->assertValidMode( $mode );

		$countries = $this->freshStripeSettings()['account_country'] ?? array();
		$countries = is_array( $countries ) ? $countries : array();

		$countries[ $mode ] = $value;

		$this->putStripeSetting( 'account_country', $countries );
	}

	/**
	 * Forget the Stripe account country for a mode.
	 *
	 * @since 1.0.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return void
	 * @throws PaymentException When $mode is invalid.
	 */
	public function clearAccountCountry( string $mode ): void {
		$this->assertValidMode( $mode );

		$countries = $this->freshStripeSettings()['account_country'] ?? array();

		if ( ! is_array( $countries ) || ! array_key_exists( $mode, $countries ) ) {
			return;
		}

		unset( $countries[ $mode ] );

		$this->putStripeSetting( 'account_country', $countries );
	}

	/**
	 * Get the trimmed publishable key for a mode.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return string|null
	 * @throws PaymentException When $mode is invalid.
	 */
	public function publishableKeyFor( string $mode ): ?string {
		$this->assertValidMode( $mode );

		$key = $this->stripeSettings()[ 'publishable_key_' . $mode ] ?? null;
		$key = is_string( $key ) ? trim( $key ) : '';

		return '' === $key ? null : $key;
	}

	/**
	 * Get the stored account summary for a mode.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return array<string, mixed>|null The summary with its `checked_at` time, or null.
	 * @throws PaymentException When $mode is invalid.
	 */
	public function account( string $mode ): ?array {
		$this->assertValidMode( $mode );

		$account = $this->modeEntry( 'account', $mode );

		return array() === $account ? null : $account;
	}

	/**
	 * Store the account summary for a mode.
	 *
	 * @since 1.1.0
	 *
	 * @param string               $mode    Either 'test' or 'live'.
	 * @param array<string, mixed> $account The summary with its `checked_at` time.
	 * @return void
	 * @throws PaymentException When $mode is invalid.
	 */
	public function setAccount( string $mode, array $account ): void {
		$this->assertValidMode( $mode );
		$this->writeModeEntry( 'account', $mode, $account );
	}

	/**
	 * Forget the account summary for a mode.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return void
	 * @throws PaymentException When $mode is invalid.
	 */
	public function clearAccount( string $mode ): void {
		$this->assertValidMode( $mode );
		$this->writeModeEntry( 'account', $mode, null );
	}

	/**
	 * Get the webhook endpoint ReleaseCart manages in a mode.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return array{id: string, url: string, events: string[], api_version: string|null, created_at: int|null, duplicates: string[], secret_check: string|null}|null
	 * @throws PaymentException When $mode is invalid.
	 */
	public function webhookEndpoint( string $mode ): ?array {
		$this->assertValidMode( $mode );

		$stored = $this->modeEntry( 'webhook', $mode );
		$id     = $stored['id'] ?? null;
		$url    = $stored['url'] ?? null;

		if ( ! is_string( $id ) || '' === $id || ! is_string( $url ) || '' === $url ) {
			return null;
		}

		return array(
			'id'           => $id,
			'url'          => $url,
			'events'       => self::stringList( $stored['events'] ?? null ),
			'api_version'  => is_string( $stored['api_version'] ?? null ) ? $stored['api_version'] : null,
			'created_at'   => is_int( $stored['created_at'] ?? null ) ? $stored['created_at'] : null,
			'duplicates'   => self::stringList( $stored['duplicates'] ?? null ),
			'secret_check' => is_string( $stored['secret_check'] ?? null ) ? $stored['secret_check'] : null,
		);
	}

	/**
	 * Store the webhook endpoint ReleaseCart manages in a mode.
	 *
	 * @since 1.1.0
	 *
	 * @param string               $mode     Either 'test' or 'live'.
	 * @param array<string, mixed> $endpoint The endpoint state.
	 * @return void
	 * @throws PaymentException When $mode is invalid.
	 */
	public function setWebhookEndpoint( string $mode, array $endpoint ): void {
		$this->assertValidMode( $mode );
		$this->writeModeEntry( 'webhook', $mode, $endpoint );
	}

	/**
	 * Forget the webhook endpoint for a mode.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return void
	 * @throws PaymentException When $mode is invalid.
	 */
	public function clearWebhookEndpoint( string $mode ): void {
		$this->assertValidMode( $mode );
		$this->writeModeEntry( 'webhook', $mode, null );
	}

	/**
	 * Drop this request's cached copies of the settings and the secrets.
	 *
	 * The autoloaded settings are read once per request, so a request that
	 * waited for a lock would otherwise work from what it read before.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function forgetCachedReads(): void {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( self::SETTINGS_OPTION, 'options' );

		foreach ( array( 'test', 'live' ) as $mode ) {
			wp_cache_delete( self::SECRET_KEY_OPTION_PREFIX . $mode, 'options' );
			wp_cache_delete( self::WEBHOOK_SECRET_OPTION_PREFIX . $mode, 'options' );
		}
	}

	/**
	 * Read one mode's entry of a per-mode Stripe setting.
	 *
	 * @since 1.1.0
	 *
	 * @param string $key  The key inside ['payments']['stripe'].
	 * @param string $mode Either 'test' or 'live'.
	 * @return array<string, mixed> The entry, or an empty array.
	 */
	private function modeEntry( string $key, string $mode ): array {
		$entries = $this->stripeSettings()[ $key ] ?? array();
		$entry   = is_array( $entries ) ? ( $entries[ $mode ] ?? array() ) : array();

		return is_array( $entry ) ? $entry : array();
	}

	/**
	 * Write or remove one mode's entry of a per-mode Stripe setting.
	 *
	 * @since 1.1.0
	 *
	 * @param string                    $key   The key inside ['payments']['stripe'].
	 * @param string                    $mode  Either 'test' or 'live'.
	 * @param array<string, mixed>|null $value The entry, or null to remove it.
	 * @return void
	 */
	private function writeModeEntry( string $key, string $mode, ?array $value ): void {
		$entries = $this->freshStripeSettings()[ $key ] ?? array();
		$entries = is_array( $entries ) ? $entries : array();

		if ( null === $value ) {
			if ( ! array_key_exists( $mode, $entries ) ) {
				return;
			}

			unset( $entries[ $mode ] );
		} else {
			$entries[ $mode ] = $value;
		}

		$this->putStripeSetting( $key, $entries );
	}

	/**
	 * The strings of a stored list.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $value The stored value.
	 * @return string[]
	 */
	private static function stringList( $value ): array {
		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
	}

	/**
	 * Read the Stripe subarray out of the shared settings option.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> The stored Stripe settings, or an empty array.
	 */
	private function stripeSettings(): array {
		$settings = get_option( self::SETTINGS_OPTION, array() );

		if ( ! is_array( $settings ) ) {
			return array();
		}

		$stripe = $settings['payments']['stripe'] ?? array();

		return is_array( $stripe ) ? $stripe : array();
	}

	/**
	 * Update one Stripe setting without replacing other settings.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key   The key inside ['payments']['stripe'].
	 * @param mixed  $value The value to store.
	 * @return void
	 */
	private function writeStripeSetting( string $key, mixed $value ): void {
		// Start from what the database holds now: a guided setup action spends
		// seconds at Stripe, and another request may have saved meanwhile.
		$this->forgetCachedReads();
		$this->putStripeSetting( $key, $value );
	}

	/**
	 * The Stripe settings as the database holds them now.
	 *
	 * Read this way before a write that changes one entry of a per-mode map.
	 *
	 * @since 1.1.0
	 *
	 * @return array<string, mixed>
	 */
	private function freshStripeSettings(): array {
		$this->forgetCachedReads();

		return $this->stripeSettings();
	}

	/**
	 * Write one Stripe setting onto the settings as last read.
	 *
	 * @since 1.1.0
	 *
	 * @param string $key   The key inside ['payments']['stripe'].
	 * @param mixed  $value The value to store.
	 * @return void
	 */
	private function putStripeSetting( string $key, mixed $value ): void {
		$settings = get_option( self::SETTINGS_OPTION, array() );

		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$settings['payments']['stripe'][ $key ] = $value;

		update_option( self::SETTINGS_OPTION, $settings );
	}

	/**
	 * Read a secret option. Invalid values read as null.
	 *
	 * @since 1.0.0
	 *
	 * @param string $option The full option name to read.
	 * @return string|null The trimmed plaintext, or null.
	 */
	private function readSecret( string $option ): ?string {
		$stored = get_option( $option, '' );

		if ( ! is_string( $stored ) || '' === $stored ) {
			return null;
		}

		try {
			$plaintext = $this->crypto->decrypt( $stored );
		} catch ( CryptoException $e ) {
			// An unreadable secret leaves the gateway unconfigured.
			return null;
		}

		$plaintext = trim( $plaintext );

		return '' === $plaintext ? null : $plaintext;
	}

	/**
	 * Store a non-autoloaded secret, or delete an empty value.
	 *
	 * @since 1.0.0
	 *
	 * @param string $option The full option name to write.
	 * @param string $key    The plaintext secret; empty/whitespace deletes.
	 * @return void
	 * @throws CryptoException When encryption is impossible (SECURE_AUTH_KEY missing).
	 */
	private function writeSecret( string $option, string $key ): void {
		if ( '' === trim( $key ) ) {
			delete_option( $option );

			return;
		}

		// Secrets must not enter the alloptions cache.
		update_option( $option, $this->crypto->encrypt( $key ), false );
	}

	/**
	 * Reject any mode value other than 'test' or 'live'.
	 *
	 * @since 1.0.0
	 *
	 * @param string $mode The candidate mode value.
	 * @return void
	 * @throws PaymentException When the mode is invalid; the message is translated because it surfaces through the settings UI.
	 */
	private function assertValidMode( string $mode ): void {
		if ( 'test' !== $mode && 'live' !== $mode ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new PaymentException( __( 'Stripe mode must be "test" or "live".', 'releasecart' ) );
		}
	}
}
