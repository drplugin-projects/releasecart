<?php
/**
 * What a checkout line charges today.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Orders;

use DrPlugin\WP\ReleaseCart\Products\ProductPrice;

defined( 'ABSPATH' ) || exit;

/**
 * Prices a cart line for the order, the quote and both summaries, so they agree.
 *
 * @since 1.1.0
 */
final class LineCharge {

	/**
	 * Get what a line charges today.
	 *
	 * @since 1.1.0
	 *
	 * @param int          $subtotal  The caller's base subtotal for the line, in minor units.
	 * @param ProductPrice $price     The line's tier.
	 * @param int          $quantity  The line's quantity.
	 * @param int          $productId The line's product id.
	 * @return int The charge, from 0 to the subtotal.
	 */
	public static function forLine( int $subtotal, ProductPrice $price, int $quantity, int $productId ): int {
		/**
		 * Filters what a checkout line charges today.
		 *
		 * An add-on can lower it, for example to 0 for a free trial. A value
		 * that is not an int from 0 to the subtotal is ignored.
		 *
		 * @since 1.1.0
		 *
		 * @param int          $subtotal  The line's base subtotal in minor units.
		 * @param ProductPrice $price     The line's tier.
		 * @param int          $quantity  The line's quantity.
		 * @param int          $productId The line's product id.
		 */
		$charge = apply_filters( 'releasecart_checkout_line_charge', $subtotal, $price, $quantity, $productId );

		return is_int( $charge ) && $charge >= 0 && $charge <= $subtotal ? $charge : $subtotal;
	}
}
