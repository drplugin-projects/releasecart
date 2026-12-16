<?php
/**
 * Per-order advisory lock that serializes refund recording.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Payments;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Database\OptionLock;

/**
 * Serializes refund writes for one order across requests.
 *
 * The lock and protected writes share the `$wpdb` connection. DB splitting must
 * keep them on the write connection. On SQLite, where GET_LOCK does not work, it
 * holds an option row instead.
 *
 * @since 1.0.0
 */
class RefundLock {

	/**
	 * Lock wait time in seconds.
	 *
	 * @var int
	 */
	private const TIMEOUT_SECONDS = 10;

	/**
	 * Tells whether WordPress runs on SQLite.
	 *
	 * @var callable(): bool
	 */
	private $usesSqlite;

	/**
	 * The option-row lock for SQLite, built when first needed.
	 *
	 * @var OptionLock|null
	 */
	private ?OptionLock $optionLock;

	/**
	 * Wire the lock with its database handle.
	 *
	 * @since 1.0.0
	 * @since 1.2.0 Added the $usesSqlite and $optionLock parameters.
	 *
	 * @param \wpdb           $wpdb       The WordPress database abstraction.
	 * @param callable|null   $usesSqlite Tells whether WordPress runs on SQLite. Tests inject it.
	 * @param OptionLock|null $optionLock The lock to use on SQLite. Tests inject it.
	 */
	public function __construct(
		private readonly \wpdb $wpdb,
		?callable $usesSqlite = null,
		?OptionLock $optionLock = null
	) {
		$this->usesSqlite = $usesSqlite ?? array( OptionLock::class, 'databaseIsSqlite' );
		$this->optionLock = $optionLock;
	}

	/**
	 * Run a callback under the order lock.
	 *
	 * @since 1.0.0
	 *
	 * @template T
	 * @param int              $orderId  The order to serialize refund writes for.
	 * @param callable():mixed $callback The work to run under the lock.
	 * @return mixed The callback's return value.
	 *
	 * @throws RefundLockException When the lock cannot be acquired within the timeout.
	 */
	public function withOrderLock( int $orderId, callable $callback ) {
		$name = $this->lockName( $orderId );
		$wpdb = $this->wpdb;

		if ( ( $this->usesSqlite )() ) {
			return $this->withOptionLock( $name, $callback );
		}

		// Only a successful claim may write a refund.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named lock, nothing to cache.
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::TIMEOUT_SECONDS ) );

		if ( '1' !== (string) $acquired ) {
			throw new RefundLockException( 'Could not acquire the per-order refund lock; another refund is in progress.' );
		}

		try {
			return $callback();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named lock, nothing to cache.
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/**
	 * Run a callback while holding an option-row lock.
	 *
	 * @since 1.2.0
	 *
	 * @param string           $name     The lock name.
	 * @param callable():mixed $callback The work to run under the lock.
	 * @return mixed The callback's return value.
	 *
	 * @throws RefundLockException When the lock cannot be acquired within the timeout.
	 */
	private function withOptionLock( string $name, callable $callback ) {
		$this->optionLock ??= new OptionLock( $this->wpdb, self::TIMEOUT_SECONDS );

		if ( ! $this->optionLock->acquire( $name ) ) {
			throw new RefundLockException( 'Could not acquire the per-order refund lock; another refund is in progress.' );
		}

		try {
			return $callback();
		} finally {
			$this->optionLock->release( $name );
		}
	}

	/**
	 * Build a server-wide lock name for this site and order.
	 *
	 * @since 1.0.0
	 *
	 * @param int $orderId The order id.
	 * @return string The lock name.
	 */
	private function lockName( int $orderId ): string {
		$scope = md5( (string) $this->wpdb->dbname . '|' . (string) $this->wpdb->prefix );

		return substr( 'releasecart_refund_' . $orderId . '_' . $scope, 0, 64 );
	}
}
