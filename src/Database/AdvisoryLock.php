<?php
/**
 * Generic MySQL advisory lock for serializing cross-request critical sections.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Database;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

/**
 * MySQL advisory lock for cross-request critical sections.
 *
 * It assumes one write connection per request. On SQLite, where GET_LOCK does not
 * work, it holds an option row instead.
 *
 * @since 1.0.0
 */
class AdvisoryLock {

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
	 * Wire the lock with its database handle and namespace.
	 *
	 * @since 1.0.0
	 * @since 1.2.0 Added the $usesSqlite and $optionLock parameters.
	 *
	 * @param \wpdb           $wpdb       The WordPress database abstraction.
	 * @param string          $lockSpace  A short slug scoping this lock's keys (e.g. 'mint'),
	 *                                    so different critical sections never contend.
	 * @param callable|null   $usesSqlite Tells whether WordPress runs on SQLite. Tests inject it.
	 * @param OptionLock|null $optionLock The lock to use on SQLite. Tests inject it.
	 */
	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly string $lockSpace,
		?callable $usesSqlite = null,
		?OptionLock $optionLock = null
	) {
		$this->usesSqlite = $usesSqlite ?? array( OptionLock::class, 'databaseIsSqlite' );
		$this->optionLock = $optionLock;
	}

	/**
	 * Run a callback while holding a keyed lock.
	 *
	 * @since 1.0.0
	 *
	 * @param string|int       $key      The entity key to serialize on (e.g. an order id).
	 * @param callable():mixed $callback The work to run under the lock.
	 * @return mixed The callback's return value.
	 *
	 * @throws AdvisoryLockException When the lock cannot be acquired within the timeout.
	 */
	public function withLock( $key, callable $callback ) {
		$name = $this->lockName( (string) $key );
		$wpdb = $this->wpdb;

		if ( ( $this->usesSqlite )() ) {
			return $this->withOptionLock( $name, (string) $key, $callback );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named lock, nothing to cache.
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::TIMEOUT_SECONDS ) );

		if ( '1' !== (string) $acquired ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new AdvisoryLockException( sprintf( 'Could not acquire the %s advisory lock for key %s.', $this->lockSpace, (string) $key ) );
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
	 * @param string           $key      The entity key, for the message.
	 * @param callable():mixed $callback The work to run under the lock.
	 * @return mixed The callback's return value.
	 *
	 * @throws AdvisoryLockException When the lock cannot be acquired within the timeout.
	 */
	private function withOptionLock( string $name, string $key, callable $callback ) {
		$this->optionLock ??= new OptionLock( $this->wpdb, self::TIMEOUT_SECONDS );

		if ( ! $this->optionLock->acquire( $name ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new AdvisoryLockException( sprintf( 'Could not acquire the %s advisory lock for key %s.', $this->lockSpace, $key ) );
		}

		try {
			return $callback();
		} finally {
			$this->optionLock->release( $name );
		}
	}

	/**
	 * Build a tenant-specific lock name.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key The entity key.
	 * @return string The lock name.
	 */
	private function lockName( string $key ): string {
		$scope = md5( (string) $this->wpdb->dbname . '|' . (string) $this->wpdb->prefix );

		return substr( 'releasecart_' . $this->lockSpace . '_' . $key . '_' . $scope, 0, 64 );
	}
}
