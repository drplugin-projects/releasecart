/**
 * How a buyer's name is written out on the admin screens.
 */

/**
 * External dependencies
 */
import { _x, sprintf } from '@wordpress/i18n';

/**
 * Join a first and a last name in the site's language.
 *
 * @since 1.1.0
 *
 * @param {?string} first The first name.
 * @param {?string} last  The last name.
 * @return {string} The full name, one part alone, or an empty string.
 */
export function formatFullName( first, last ) {
	const given = 'string' === typeof first ? first.trim() : '';
	const family = 'string' === typeof last ? last.trim() : '';

	if ( ! given || ! family ) {
		return given || family;
	}

	return sprintf(
		/* translators: 1: first name, 2: last name. */
		_x( '%1$s %2$s', 'full name', 'releasecart' ),
		given,
		family
	);
}

/**
 * The buyer of an order list row: the names typed on the order, else the
 * customer record's name, else the email the order was placed with.
 *
 * @since 1.1.0
 *
 * @param {Object} order An order from the list endpoint.
 * @return {string} The name to show.
 */
export function buyerName( order ) {
	return (
		formatFullName( order.first_name, order.last_name ) ||
		order.customer_name ||
		order.email
	);
}
