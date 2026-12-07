<?php
/**
 * Migration 0009: add the settings column to the discounts table.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Database\Migrations;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Database\Migration;
use DrPlugin\WP\ReleaseCart\Database\Schema;

/**
 * Adds `settings` to the discounts table, for field values an add-on registers.
 *
 * Existing discounts get NULL, which reads as no settings. The ALTER is explicit
 * SQL that matches the column in `Schema`, not a dbDelta diff.
 *
 * @since 1.1.0
 */
final class Migration_0009_AddDiscountSettings implements Migration {

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.1.0
	 *
	 * @return int Always 9. Numbers 5 to 8 are retired.
	 */
	public function version(): int {
		return 9;
	}

	/**
	 * Add the column when it is missing.
	 *
	 * @since 1.1.0
	 *
	 * @param \wpdb $wpdb The WordPress database abstraction.
	 * @return void
	 *
	 * @throws \RuntimeException When the ALTER fails, so the runner keeps the version and retries.
	 */
	public function up( \wpdb $wpdb ): void {
		$table = Schema::tableName( $wpdb, 'discounts' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off migration probe; nothing to cache.
		if ( null !== $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'settings' ) ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Migration DDL; the table name is bound with %i.
		if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN settings longtext AFTER category_ids', $table ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Log-only message, never printed as HTML.
			throw new \RuntimeException( 'Could not add the discount settings column: ' . $wpdb->last_error );
		}
	}
}
