<?php
/**
 * A lock held in an option row, for databases without GET_LOCK.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Database;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

/**
 * A named lock held in an option row, as WP_Upgrader::create_lock() does it, for SQLite.
 *
 * A take inserts the row or swaps out a stale one. Like GET_LOCK on one connection,
 * a request can take a name it already holds, and only its outer release frees the row.
 *
 * @since 1.2.0
 */
final class OptionLock {

	/**
	 * The prefix of each lock's option name.
	 *
	 * @since 1.2.0
	 *
	 * @var string
	 */
	public const PREFIX = 'releasecart_lock_';

	/**
	 * Age in seconds after which a lock counts as abandoned.
	 *
	 * Well above any locked work, such as copying a large upload, and short enough
	 * that a request that died without its shutdown functions blocks only for minutes.
	 *
	 * @since 1.2.0
	 *
	 * @var int
	 */
	public const STALE_SECONDS = 300;

	/**
	 * Wait between tries, in microseconds.
	 *
	 * @var int
	 */
	private const RETRY_MICROSECONDS = 100000;

	/**
	 * The locks this request holds, by table and option name.
	 *
	 * Shared by every instance, so a nested take through another instance counts up.
	 *
	 * @var array<string, array{wpdb: \wpdb, table: string, option: string, value: string, depth: int}>
	 */
	private static array $held = array();

	/**
	 * Whether the shutdown release is registered.
	 *
	 * @var bool
	 */
	private static bool $releaseRegistered = false;

	/**
	 * Gives the time in seconds, with a fraction.
	 *
	 * @var callable(): (int|float)
	 */
	private $clock;

	/**
	 * Waits the given microseconds.
	 *
	 * @var callable(int): void
	 */
	private $sleeper;

	/**
	 * Registers a shutdown callback.
	 *
	 * @var callable(callable): void
	 */
	private $registrar;

	/**
	 * Wire the lock.
	 *
	 * @since 1.2.0
	 *
	 * @param \wpdb         $wpdb           The WordPress database abstraction.
	 * @param int           $timeoutSeconds How long a take waits for a held lock.
	 * @param int           $staleSeconds   Age after which a held lock is taken over.
	 * @param callable|null $clock          Gives the time in seconds, with a fraction. Tests inject it.
	 * @param callable|null $sleeper        Waits the given microseconds. Tests inject it.
	 * @param callable|null $registrar      Registers the shutdown release. Tests inject it.
	 */
	public function __construct(
		private readonly \wpdb $wpdb,
		private readonly int $timeoutSeconds,
		private readonly int $staleSeconds = self::STALE_SECONDS,
		?callable $clock = null,
		?callable $sleeper = null,
		?callable $registrar = null
	) {
		// A whole-second clock would cut the wait by up to a second.
		$this->clock     = $clock ?? static fn (): float => microtime( true );
		$this->sleeper   = $sleeper ?? 'usleep';
		$this->registrar = $registrar ?? 'register_shutdown_function';
	}

	/**
	 * Whether WordPress runs on SQLite, as the SQLite Database Integration drop-in says.
	 *
	 * @since 1.2.0
	 *
	 * @return bool
	 */
	public static function databaseIsSqlite(): bool {
		return defined( 'DB_ENGINE' ) && 'sqlite' === strtolower( (string) constant( 'DB_ENGINE' ) );
	}

	/**
	 * Take the lock, waiting up to the timeout while another request holds it.
	 *
	 * @since 1.2.0
	 *
	 * @param string $name The lock name.
	 * @return bool Whether the lock was taken.
	 */
	public function acquire( string $name ): bool {
		$option = self::PREFIX . $name;
		$key    = $this->wpdb->options . '|' . $option;

		if ( isset( self::$held[ $key ] ) ) {
			++self::$held[ $key ]['depth'];

			return true;
		}

		$token    = bin2hex( random_bytes( 16 ) );
		$deadline = ( $this->clock )() + $this->timeoutSeconds;
		$value    = $this->take( $option, $token );

		while ( null === $value ) {
			if ( ( $this->clock )() >= $deadline ) {
				return false;
			}

			( $this->sleeper )( self::RETRY_MICROSECONDS );
			$value = $this->take( $option, $token );
		}

		self::$held[ $key ] = array(
			'wpdb'   => $this->wpdb,
			'table'  => $this->wpdb->options,
			'option' => $option,
			'value'  => $value,
			'depth'  => 1,
		);

		if ( ! self::$releaseRegistered ) {
			self::$releaseRegistered = true;
			( $this->registrar )( array( self::class, 'releaseHeld' ) );
		}

		return true;
	}

	/**
	 * Release the lock. The row goes only on the outer release, and only while it is ours.
	 *
	 * @since 1.2.0
	 *
	 * @param string $name The lock name.
	 * @return void
	 */
	public function release( string $name ): void {
		$key = $this->wpdb->options . '|' . self::PREFIX . $name;

		if ( ! isset( self::$held[ $key ] ) ) {
			return;
		}

		--self::$held[ $key ]['depth'];

		if ( self::$held[ $key ]['depth'] > 0 ) {
			return;
		}

		$entry = self::$held[ $key ];
		unset( self::$held[ $key ] );
		self::delete( $entry );
	}

	/**
	 * Free the locks a request still holds as it ends.
	 *
	 * A fatal error or an exit inside a locked callback skips its release, so this
	 * frees the row, as MySQL frees a GET_LOCK when the connection closes.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public static function releaseHeld(): void {
		$held       = self::$held;
		self::$held = array();

		foreach ( $held as $entry ) {
			self::delete( $entry );
		}
	}

	/**
	 * Forget the held locks without touching the table. For tests.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public static function forget(): void {
		self::$held              = array();
		self::$releaseRegistered = false;
	}

	/**
	 * Try once: insert the row, or swap out a stale one.
	 *
	 * @since 1.2.0
	 *
	 * @param string $option The option name.
	 * @param string $token  This take's random token.
	 * @return string|null The value written, or null when the lock is held.
	 */
	private function take( string $option, string $token ): ?string {
		$wpdb  = $this->wpdb;
		$now   = (int) ( $this->clock )();
		$value = $now . ':' . $token;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock row, never read through the options cache.
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, $option, $value ) );

		if ( 1 === (int) $wpdb->rows_affected ) {
			return $value;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock row, never read through the options cache.
		$current = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option ) );

		if ( null === $current || ! $this->isStale( (string) $current, $now ) ) {
			return null;
		}

		// The swap matches the stale value, so of two takers only one wins.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock row, never read through the options cache.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $value, $option, (string) $current ) );

		return 1 === (int) $wpdb->rows_affected ? $value : null;
	}

	/**
	 * Whether a held value is old enough to take over.
	 *
	 * @since 1.2.0
	 *
	 * @param string $value The row's value, `<time>:<token>`.
	 * @param int    $now   The time now.
	 * @return bool
	 */
	private function isStale( string $value, int $now ): bool {
		$taken = strstr( $value, ':', true );

		// A value with no time was not written by a live take.
		if ( false === $taken || ! ctype_digit( $taken ) ) {
			return true;
		}

		return $now - (int) $taken >= $this->staleSeconds;
	}

	/**
	 * Delete a held row while it still holds our value.
	 *
	 * @since 1.2.0
	 *
	 * @param array{wpdb: \wpdb, table: string, option: string, value: string, depth: int} $entry The held lock.
	 * @return void
	 */
	private static function delete( array $entry ): void {
		$wpdb = $entry['wpdb'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock row, never read through the options cache.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $entry['table'], $entry['option'], $entry['value'] ) );
	}
}
