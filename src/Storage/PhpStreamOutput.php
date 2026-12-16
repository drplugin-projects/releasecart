<?php
/**
 * The default output handling around a streamed file.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Storage;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

/**
 * Clears output buffers so a large file is not held in memory, lifts the time limit,
 * turns off zlib compression, and flushes after each chunk. WooCommerce's download
 * handler does the same.
 *
 * @since 1.2.0
 */
final class PhpStreamOutput implements StreamOutput {

	/**
	 * Tells whether headers have been sent.
	 *
	 * @var callable(): bool
	 */
	private $headersSent;

	/**
	 * Sets an ini value.
	 *
	 * @var callable(string, string): mixed
	 */
	private $iniSet;

	/**
	 * Set the buffer level to stop at.
	 *
	 * @since 1.2.0
	 *
	 * @param int           $level       Buffers above this level are removed. 0 removes every one it can.
	 * @param callable|null $headersSent Tells whether headers have been sent; headers_sent() by default.
	 * @param callable|null $iniSet      Sets an ini value; ini_set() by default.
	 */
	public function __construct(
		private readonly int $level = 0,
		?callable $headersSent = null,
		?callable $iniSet = null
	) {
		$this->headersSent = $headersSent ?? static fn (): bool => headers_sent();
		$this->iniSet      = $iniSet ?? static function ( string $name, string $value ) {
			// phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- zlib must be off while Content-Length is sent; WooCommerce's download handler does the same.
			return ini_set( $name, $value );
		};
	}

	/**
	 * Remove the buffers above the level, lift the time limit, and turn off zlib while no header is out.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function prepare(): void {
		while ( ob_get_level() > $this->level ) {
			$status = ob_get_status();

			// A buffer opened without the removable flag stays; so do the ones under it.
			if ( 0 === ( (int) ( $status['flags'] ?? 0 ) & PHP_OUTPUT_HANDLER_REMOVABLE ) || ! ob_end_clean() ) {
				break;
			}
		}

		if ( function_exists( 'set_time_limit' ) && ! str_contains( (string) ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- A large file can take longer than the default limit to send.
			set_time_limit( 0 );
		}

		if ( ! ( $this->headersSent )() ) {
			( $this->iniSet )( 'zlib.output_compression', 'Off' );
		}
	}

	/**
	 * Flush the current buffer when it allows it, then the server's.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function flush(): void {
		if ( ob_get_level() > 0 ) {
			$status = ob_get_status();

			if ( 0 !== ( (int) ( $status['flags'] ?? 0 ) & PHP_OUTPUT_HANDLER_FLUSHABLE ) ) {
				ob_flush();
			}
		}

		flush();
	}
}
