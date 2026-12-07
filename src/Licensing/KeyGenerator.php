<?php
/**
 * License key generator.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Licensing;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

/**
 * Generates random license keys in four uppercase hexadecimal groups.
 *
 * A filter may change the format, but its result must fit the stored column.
 *
 * @since 1.0.0
 */
class KeyGenerator {

	/**
	 * Generate and validate one license key.
	 *
	 * @since 1.0.0
	 *
	 * @return string A license key of at most 64 characters.
	 *
	 * @throws LicenseValidationException When a filter empties the key or makes it longer than 64 characters.
	 */
	public function generate(): string {
		// Use 128 bits of random data.
		$hex = strtoupper( bin2hex( random_bytes( 16 ) ) );

		// Group the key for display and entry.
		$key = implode( '-', str_split( $hex, 8 ) );

		/**
		 * Filters a generated license key.
		 *
		 * The result must fit the `license_key` column: 64 characters at most.
		 *
		 * @since 1.0.0
		 * @since 1.1.0 Keys may be up to 64 characters.
		 *
		 * @param string $key The default grouped-hex key (35 characters).
		 */
		$key = apply_filters( 'releasecart_license_key', $key );

		$key = (string) $key;

		if ( '' === $key ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new LicenseValidationException( __( 'A license key cannot be empty.', 'releasecart' ) );
		}

		if ( strlen( $key ) > License::MAX_KEY_LENGTH ) {
			/* translators: %d: the longest license key allowed, in characters. */
			$message = sprintf( __( 'A license key cannot be longer than %d characters.', 'releasecart' ), License::MAX_KEY_LENGTH );

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new LicenseValidationException( $message );
		}

		return $key;
	}
}
