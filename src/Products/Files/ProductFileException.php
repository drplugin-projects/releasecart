<?php
/**
 * A product file change the rules refuse.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Products\Files;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Products\ProductException;

/**
 * A refused upload or change. The message is translated and safe to show.
 *
 * @since 1.2.0
 */
final class ProductFileException extends ProductException {
}
