<?php
/**
 * The address of an order's receipt.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Frontend;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Orders\Order;

/**
 * Builds the link the emails give for "View your order".
 *
 * The receipt block on that page signs fresh download links each time it opens. The account
 * page comes first: the checkout page also shows its payment message beside the receipt.
 *
 * @since 1.2.0
 */
class OrderReceiptUrl {

	/**
	 * Sets the page resolver.
	 *
	 * @since 1.2.0
	 *
	 * @param PageResolver $pages Store page lookups.
	 */
	public function __construct(
		private readonly PageResolver $pages
	) {
	}

	/**
	 * The receipt address on the account page, else the checkout page.
	 *
	 * @since 1.2.0
	 *
	 * @param Order $order The order.
	 * @return string|null The address, or null when neither page is published.
	 */
	public function forOrder( Order $order ): ?string {
		foreach ( array( PageResolver::ACCOUNT, PageResolver::CHECKOUT ) as $key ) {
			$url = $this->pages->url( $key );

			if ( null !== $url ) {
				return add_query_arg( 'releasecart_order', $order->uuid(), $url );
			}
		}

		return null;
	}
}
