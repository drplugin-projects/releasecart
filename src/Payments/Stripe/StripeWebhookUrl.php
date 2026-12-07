<?php
/**
 * The URL Stripe sends webhooks to, and whether Stripe can reach it.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Payments\Stripe;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

/**
 * Builds the webhook URL and names the reason Stripe cannot reach it.
 *
 * The check reads the host only. It never resolves DNS.
 *
 * @since 1.1.0
 */
final class StripeWebhookUrl {

	/**
	 * Live mode needs an https URL.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const HTTPS_REQUIRED = 'https_required';

	/**
	 * The host is a local or reserved name.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const LOCAL_HOST = 'local_host';

	/**
	 * The host is a private or reserved IP address.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const PRIVATE_IP = 'private_ip';

	/**
	 * The REST route Stripe calls.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	private const ROUTE = 'releasecart/v1/webhooks/stripe';

	/**
	 * Host endings that never resolve on the public internet.
	 *
	 * @since 1.1.0
	 *
	 * @var string[]
	 */
	private const LOCAL_SUFFIXES = array( '.localhost', '.test', '.local', '.example', '.invalid', '.internal', '.lan', '.home.arpa' );

	/**
	 * The URL Stripe should call.
	 *
	 * @since 1.1.0
	 *
	 * @return string
	 */
	public function url(): string {
		$default = rest_url( self::ROUTE );

		/**
		 * Filters the URL Stripe sends webhooks to.
		 *
		 * A site behind a proxy can give the public URL here. A value that is
		 * not an http or https URL is ignored.
		 *
		 * @since 1.1.0
		 *
		 * @param string $url The REST route URL.
		 */
		$url = apply_filters( 'releasecart_stripe_webhook_url', $default );

		return is_string( $url ) && null !== self::parts( $url ) ? $url : $default;
	}

	/**
	 * Why Stripe cannot reach the URL in a mode, or null.
	 *
	 * @since 1.1.0
	 *
	 * @param string $mode Either 'test' or 'live'.
	 * @return string|null One of the class constants, or null.
	 */
	public function problem( string $mode ): ?string {
		$parts = self::parts( $this->url() );

		if ( null === $parts ) {
			return self::LOCAL_HOST;
		}

		$ip = trim( $parts['host'], '[]' );

		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return self::PRIVATE_IP;
			}
		} elseif ( self::isLocalHost( $parts['host'] ) ) {
			return self::LOCAL_HOST;
		}

		if ( 'live' === $mode && 'https' !== $parts['scheme'] ) {
			return self::HTTPS_REQUIRED;
		}

		return null;
	}

	/**
	 * Whether a URL is this site's webhook URL.
	 *
	 * Case, a default port and a trailing slash do not count. The query does.
	 *
	 * @since 1.1.0
	 *
	 * @param string $url A stored or listed endpoint URL.
	 * @return bool
	 */
	public function matches( string $url ): bool {
		$other = self::normalize( $url );

		return null !== $other && self::normalize( $this->url() ) === $other;
	}

	/**
	 * The parsed URL with a lowercase scheme and host, or null when it is not http(s).
	 *
	 * @since 1.1.0
	 *
	 * @param string $url The URL.
	 * @return array{scheme: string, host: string, port?: int, path?: string, query?: string}|null
	 */
	private static function parts( string $url ): ?array {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return null;
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		$host   = rtrim( strtolower( (string) $parts['host'] ), '.' );

		if ( ( 'http' !== $scheme && 'https' !== $scheme ) || '' === $host ) {
			return null;
		}

		$parts['scheme'] = $scheme;
		$parts['host']   = $host;

		return $parts;
	}

	/**
	 * The URL in a form two equal URLs share, or null.
	 *
	 * @since 1.1.0
	 *
	 * @param string $url The URL.
	 * @return string|null
	 */
	private static function normalize( string $url ): ?string {
		$parts = self::parts( $url );

		if ( null === $parts ) {
			return null;
		}

		$port = isset( $parts['port'] ) ? (int) $parts['port'] : null;

		if ( ( 'https' === $parts['scheme'] && 443 === $port ) || ( 'http' === $parts['scheme'] && 80 === $port ) ) {
			$port = null;
		}

		// Decoded, since a URL can come back from Stripe with its query encoded.
		return $parts['scheme'] . '://' . $parts['host']
			. ( null === $port ? '' : ':' . $port )
			. rtrim( $parts['path'] ?? '', '/' )
			. ( isset( $parts['query'] ) ? '?' . rawurldecode( $parts['query'] ) : '' );
	}

	/**
	 * Whether a host name never resolves on the public internet.
	 *
	 * @since 1.1.0
	 *
	 * @param string $host A lowercase host name.
	 * @return bool
	 */
	private static function isLocalHost( string $host ): bool {
		if ( 'localhost' === $host || ! str_contains( $host, '.' ) ) {
			return true;
		}

		foreach ( self::LOCAL_SUFFIXES as $suffix ) {
			if ( str_ends_with( $host, $suffix ) ) {
				return true;
			}
		}

		return false;
	}
}
