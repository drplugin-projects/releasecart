<?php
/**
 * What ReleaseCart shows about a connected Stripe account.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Payments\Stripe;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

/**
 * The account's id, name, country, currency and charge state.
 *
 * A part Stripe did not send, or sent in another shape, is null.
 *
 * @since 1.1.0
 */
final class StripeAccountSummary {

	/**
	 * Hold the parts.
	 *
	 * @since 1.1.0
	 *
	 * @param string|null $id             The account id.
	 * @param string|null $name           The Dashboard display name, else the business name.
	 * @param string|null $country        An uppercase ISO 3166-1 alpha-2 code.
	 * @param string|null $currency       A lowercase ISO 4217 code.
	 * @param bool        $chargesEnabled Whether the account can take charges.
	 */
	public function __construct(
		private readonly ?string $id,
		private readonly ?string $name,
		private readonly ?string $country,
		private readonly ?string $currency,
		private readonly bool $chargesEnabled
	) {}

	/**
	 * Read a `GET /v1/account` answer.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, mixed> $account The decoded account.
	 * @return self
	 */
	public static function fromAccount( array $account ): self {
		$country  = $account['country'] ?? null;
		$currency = $account['default_currency'] ?? null;

		return new self(
			self::text( $account['id'] ?? null ),
			self::text( self::dig( $account, 'settings', 'dashboard', 'display_name' ) ) ?? self::text( self::dig( $account, 'business_profile', 'name' ) ),
			is_string( $country ) && 1 === preg_match( '/\A[A-Za-z]{2}\z/', $country ) ? strtoupper( $country ) : null,
			is_string( $currency ) && 1 === preg_match( '/\A[A-Za-z]{3}\z/', $currency ) ? strtolower( $currency ) : null,
			true === ( $account['charges_enabled'] ?? null )
		);
	}

	/**
	 * The account id.
	 *
	 * @since 1.1.0
	 *
	 * @return string|null
	 */
	public function id(): ?string {
		return $this->id;
	}

	/**
	 * The account name.
	 *
	 * @since 1.1.0
	 *
	 * @return string|null
	 */
	public function name(): ?string {
		return $this->name;
	}

	/**
	 * The account country.
	 *
	 * @since 1.1.0
	 *
	 * @return string|null
	 */
	public function country(): ?string {
		return $this->country;
	}

	/**
	 * The account's default currency.
	 *
	 * @since 1.1.0
	 *
	 * @return string|null
	 */
	public function currency(): ?string {
		return $this->currency;
	}

	/**
	 * Whether the account can take charges.
	 *
	 * @since 1.1.0
	 *
	 * @return bool
	 */
	public function chargesEnabled(): bool {
		return $this->chargesEnabled;
	}

	/**
	 * The parts as stored and sent to the admin.
	 *
	 * @since 1.1.0
	 *
	 * @return array{id: string|null, name: string|null, country: string|null, currency: string|null, charges_enabled: bool}
	 */
	public function toArray(): array {
		return array(
			'id'              => $this->id,
			'name'            => $this->name,
			'country'         => $this->country,
			'currency'        => $this->currency,
			'charges_enabled' => $this->chargesEnabled,
		);
	}

	/**
	 * A trimmed non-empty string, or null.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $value The value.
	 * @return string|null
	 */
	private static function text( $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$value = trim( $value );

		return '' === $value ? null : $value;
	}

	/**
	 * A nested value, or null when a level is not an array.
	 *
	 * @since 1.1.0
	 *
	 * @param array<string, mixed> $data   The data.
	 * @param string               ...$keys The path.
	 * @return mixed
	 */
	private static function dig( array $data, string ...$keys ) {
		foreach ( $keys as $key ) {
			if ( ! is_array( $data ) || ! array_key_exists( $key, $data ) ) {
				return null;
			}

			$data = $data[ $key ];
		}

		return $data;
	}
}
