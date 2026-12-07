<?php
/**
 * Migration 0010: widen the license key column to 64 characters.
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
 * Changes `license_key` from char(35) to varchar(64), so keys imported from other stores fit.
 *
 * A type change makes MySQL copy the table, so writes to licenses wait for it once. The
 * ALTER matches the column in `Schema`.
 *
 * @since 1.1.0
 */
final class Migration_0010_WidenLicenseKey implements Migration {

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.1.0
	 *
	 * @return int Always 10.
	 */
	public function version(): int {
		return 10;
	}

	/**
	 * Widen the column unless it is a varchar of 64 or more already.
	 *
	 * @since 1.1.0
	 *
	 * @param \wpdb $wpdb The WordPress database abstraction.
	 * @return void
	 *
	 * @throws \RuntimeException When the ALTER fails, so the runner keeps the version and retries.
	 */
	public function up( \wpdb $wpdb ): void {
		$table = Schema::tableName( $wpdb, 'licenses' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off migration probe; nothing to cache.
		$column = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'license_key' ) );
		$type   = is_object( $column ) ? (string) ( $column->Type ?? '' ) : ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL's own column name.

		// A column widened by hand stays as it is: narrowing it would cut longer keys.
		if ( 1 === preg_match( '/^varchar\((\d+)\)$/i', $type, $width ) && (int) $width[1] >= 64 ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Migration DDL; the table name is bound with %i.
		if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i MODIFY license_key varchar(64) NOT NULL', $table ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Log-only message, never printed as HTML.
			throw new \RuntimeException( 'Could not widen the license key column: ' . $wpdb->last_error );
		}
	}
}
