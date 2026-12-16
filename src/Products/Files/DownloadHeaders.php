<?php
/**
 * Response headers of a file download.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Products\Files;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

/**
 * Builds the headers sent before a stored file streams. Pure, so a unit test can read them.
 *
 * @since 1.2.0
 */
final class DownloadHeaders {

	/**
	 * The headers for a download under the given name.
	 *
	 * The file is always an attachment of an opaque type, never cached or indexed.
	 *
	 * @since 1.2.0
	 *
	 * @param string $name The file name the browser saves.
	 * @return array<string, string> Header values keyed by name.
	 */
	public static function forName( string $name ): array {
		return array(
			'Content-Type'           => 'application/octet-stream',
			'Content-Disposition'    => self::disposition( $name ),
			'X-Content-Type-Options' => 'nosniff',
			'Cache-Control'          => 'no-store',
			'X-Robots-Tag'           => 'noindex, nofollow',
		);
	}

	/**
	 * The same headers as `Name: value` lines.
	 *
	 * @since 1.2.0
	 *
	 * @param string $name The file name the browser saves.
	 * @return array<int, string>
	 */
	public static function lines( string $name ): array {
		$lines = array();

		foreach ( self::forName( $name ) as $header => $value ) {
			$lines[] = $header . ': ' . $value;
		}

		return $lines;
	}

	/**
	 * The Content-Disposition value: an ASCII name, plus `filename*` (RFC 6266) for other names.
	 *
	 * @param string $name The file name.
	 * @return string
	 */
	private static function disposition( string $name ): string {
		if ( '' === $name ) {
			$name = 'download';
		}

		// Quotes, backslashes and control characters would end the quoted name.
		$ascii = preg_replace( '/[^\x20-\x21\x23-\x5B\x5D-\x7E]/u', '_', $name );

		if ( null === $ascii ) {
			// Not valid UTF-8: replace byte by byte.
			$ascii = (string) preg_replace( '/[^\x20-\x21\x23-\x5B\x5D-\x7E]/', '_', $name );
		}

		$value = 'attachment; filename="' . $ascii . '"';

		if ( 1 === preg_match( '/[^\x00-\x7F]/', $name ) ) {
			$value .= "; filename*=UTF-8''" . rawurlencode( $name );
		}

		return $value;
	}
}
