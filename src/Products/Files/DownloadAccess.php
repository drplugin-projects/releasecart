<?php
/**
 * Download limits and expiry for product files.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Products\Files;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use DrPlugin\WP\ReleaseCart\Orders\Order;
use DrPlugin\WP\ReleaseCart\Orders\OrderItem;
use DrPlugin\WP\ReleaseCart\Orders\OrderPersistenceException;
use DrPlugin\WP\ReleaseCart\Products\Product;
use DrPlugin\WP\ReleaseCart\Products\ProductService;
use Exception;

/**
 * Judges whether one file of one order line can still be downloaded, and counts downloads.
 *
 * The product's current limit and expiry decide, so a change reaches orders already placed.
 * The count lives in order meta, one row per line and file.
 *
 * @since 1.2.0
 */
final class DownloadAccess {

	/**
	 * The file's download limit is used up.
	 *
	 * @since 1.2.0
	 *
	 * @var string
	 */
	public const REASON_LIMIT = 'limit';

	/**
	 * The file's download period has ended.
	 *
	 * @since 1.2.0
	 *
	 * @var string
	 */
	public const REASON_EXPIRED = 'expired';

	/**
	 * Order meta type of the counts.
	 *
	 * @var string
	 */
	private const META_TYPE = 'releasecart_order';

	/**
	 * Start of each count's meta key.
	 *
	 * @var string
	 */
	private const META_PREFIX = '_releasecart_file_downloads_';

	/**
	 * Sets the database handle for the count increment.
	 *
	 * @since 1.2.0
	 *
	 * @param \wpdb $wpdb The database handle.
	 */
	public function __construct(
		private readonly \wpdb $wpdb
	) {
	}

	/**
	 * The count's meta key for one line and file.
	 *
	 * @since 1.2.0
	 *
	 * @param int    $itemId The order line id.
	 * @param string $fileId The file's id.
	 * @return string
	 */
	public static function metaKey( int $itemId, string $fileId ): string {
		return self::META_PREFIX . $itemId . '_' . $fileId;
	}

	/**
	 * Judge one file of one order line.
	 *
	 * A limit counts per line, times the line's quantity. Expiry counts days from the
	 * order's completion, or its creation when it has none. A bundle line passes the
	 * product that owns the file.
	 *
	 * @since 1.2.0
	 *
	 * @param Order             $order   The order.
	 * @param OrderItem         $item    The order line.
	 * @param Product           $product The product that owns the file.
	 * @param ProductFile       $file    The file.
	 * @param DateTimeImmutable $now     The instant to judge at.
	 * @return array{available: bool, downloads_left: int|null, available_until: string|null, reason: string|null}
	 *         `downloads_left` is null with no limit; `available_until` is UTC ISO 8601, or null with no expiry.
	 */
	public function verdict( Order $order, OrderItem $item, Product $product, ProductFile $file, DateTimeImmutable $now ): array {
		$settings = $product->settings();
		$limit    = self::positiveInt( $settings[ ProductService::SETTING_DOWNLOAD_LIMIT ] ?? null, ProductService::MAX_DOWNLOAD_LIMIT );
		$days     = self::positiveInt( $settings[ ProductService::SETTING_DOWNLOAD_EXPIRY_DAYS ] ?? null, ProductService::MAX_DOWNLOAD_EXPIRY_DAYS );

		$left = null;

		if ( null !== $limit ) {
			$left = max( 0, $limit * $item->quantity() - $this->count( $order, $item, $file ) );
		}

		$until = null !== $days ? $this->expiresAt( $order, $days ) : null;

		$reason = null;

		if ( 0 === $left ) {
			$reason = self::REASON_LIMIT;
		} elseif ( null !== $until && $now >= $until ) {
			$reason = self::REASON_EXPIRED;
		}

		return array(
			'available'       => null === $reason,
			'downloads_left'  => $left,
			'available_until' => null !== $until ? $until->format( DATE_ATOM ) : null,
			'reason'          => $reason,
		);
	}

	/**
	 * Count one download of a file on an order line.
	 *
	 * The first download makes the meta row; the count then goes up in one SQL update,
	 * so downloads in quick succession are not lost. Two first downloads at once can leave
	 * a second row; the oldest row holds the count and is the one read.
	 *
	 * @since 1.2.0
	 *
	 * @param Order       $order The order.
	 * @param OrderItem   $item  The order line.
	 * @param ProductFile $file  The file.
	 * @return void
	 *
	 * @throws OrderPersistenceException When the count could not be written.
	 */
	public function record( Order $order, OrderItem $item, ProductFile $file ): void {
		$orderId = (int) $order->id();
		$key     = self::metaKey( (int) $item->id(), $file->id() );

		add_metadata( self::META_TYPE, $orderId, $key, '0', true );

		$wpdb = $this->wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic increment; the meta cache is cleared below.
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_value = meta_value + 1 WHERE releasecart_order_id = %d AND meta_key = %s', $wpdb->releasecart_ordermeta, $orderId, $key ) );

		wp_cache_delete( $orderId, self::META_TYPE . '_meta' );

		// wpdb answers a failed write with false, or with 0 rows when the row was never made.
		if ( false === $updated || 0 === (int) $updated ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Log-only message, never printed.
			throw new OrderPersistenceException( sprintf( 'The download count of order %d could not be written.', $orderId ) );
		}
	}

	/**
	 * Downloads counted so far for a line and file.
	 *
	 * @param Order       $order The order.
	 * @param OrderItem   $item  The order line.
	 * @param ProductFile $file  The file.
	 * @return int
	 */
	private function count( Order $order, OrderItem $item, ProductFile $file ): int {
		$value = get_metadata( self::META_TYPE, (int) $order->id(), self::metaKey( (int) $item->id(), $file->id() ), true );

		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}

	/**
	 * The end of the download period.
	 *
	 * @param Order $order The order.
	 * @param int   $days  The period in days.
	 * @return DateTimeImmutable|null Null when the order has no time to count from.
	 */
	private function expiresAt( Order $order, int $days ): ?DateTimeImmutable {
		$start = $order->completedAt() ?? $order->createdAt();

		if ( null === $start || '' === $start ) {
			return null;
		}

		try {
			return ( new DateTimeImmutable( $start, new DateTimeZone( 'UTC' ) ) )->add( new DateInterval( 'P' . $days . 'D' ) );
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * Read a stored limit or expiry.
	 *
	 * @param mixed $value The stored value.
	 * @param int   $max   The highest value a save takes.
	 * @return int|null The number, or null when it is not a whole number from 1 to the cap.
	 */
	private static function positiveInt( $value, int $max ): ?int {
		$number = null;

		if ( is_int( $value ) ) {
			$number = $value;
		} elseif ( is_string( $value ) && 1 === preg_match( '/^\d{1,9}\z/', $value ) ) {
			$number = (int) $value;
		}

		return null !== $number && $number >= 1 && $number <= $max ? $number : null;
	}
}
