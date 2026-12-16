<?php
/**
 * A product file id the product does not have.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Products\Files;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Products\ProductException;

/**
 * Missing product file.
 *
 * @since 1.2.0
 */
final class ProductFileNotFoundException extends ProductException {

	/**
	 * Build the exception for a file id.
	 *
	 * @since 1.2.0
	 *
	 * @param int    $productId The product id.
	 * @param string $fileId    The file id.
	 * @return self
	 */
	public static function forId( int $productId, string $fileId ): self {
		return new self( sprintf( 'Product %d has no file %s.', $productId, $fileId ) );
	}
}
