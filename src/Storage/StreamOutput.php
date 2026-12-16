<?php
/**
 * Output handling around a streamed file.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Storage;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

/**
 * What a stream does to PHP's output before the first byte and after each chunk.
 *
 * Tests pass one that leaves their own capture buffer alone.
 *
 * @since 1.2.0
 */
interface StreamOutput {

	/**
	 * Get the response ready for the first byte.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function prepare(): void;

	/**
	 * Push a sent chunk out to the client.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function flush(): void;
}
