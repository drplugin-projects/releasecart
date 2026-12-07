<?php
/**
 * The stored onboarding state.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Onboarding;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use InvalidArgumentException;

/**
 * Reads and writes the setup status, the completed wizard steps and the card
 * dismissal. A missing or broken option reads as a fresh, open setup.
 *
 * @since 1.1.0
 */
final class OnboardingState {

	/**
	 * The option that holds the state. Autoloaded, as the menu reads it on every admin page.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const OPTION = 'releasecart_onboarding';

	/**
	 * Setup has not been finished.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const PENDING = 'pending';

	/**
	 * The wizard was skipped. The card and the Setup item stay.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const SKIPPED = 'skipped';

	/**
	 * Setup is finished.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const COMPLETED = 'completed';

	/**
	 * The statuses the option can hold.
	 *
	 * @since 1.1.0
	 *
	 * @var array<int, string>
	 */
	public const STATUSES = array( self::PENDING, self::SKIPPED, self::COMPLETED );

	/**
	 * The longest step id kept.
	 *
	 * @since 1.1.0
	 *
	 * @var int
	 */
	private const MAX_STEP_LENGTH = 64;

	/**
	 * The most steps kept, so the option stays small.
	 *
	 * @since 1.1.0
	 *
	 * @var int
	 */
	private const MAX_STEPS = 32;

	/**
	 * Whether the option is stored as an array.
	 *
	 * @since 1.1.0
	 *
	 * @return bool
	 */
	public function exists(): bool {
		return is_array( get_option( self::OPTION ) );
	}

	/**
	 * The setup status.
	 *
	 * @since 1.1.0
	 *
	 * @return string One of the STATUSES.
	 */
	public function status(): string {
		return $this->read()['status'];
	}

	/**
	 * The completed wizard steps, in the order they were completed.
	 *
	 * @since 1.1.0
	 *
	 * @return array<int, string>
	 */
	public function steps(): array {
		return $this->read()['steps'];
	}

	/**
	 * Whether the Dashboard card was dismissed.
	 *
	 * @since 1.1.0
	 *
	 * @return bool
	 */
	public function isDismissed(): bool {
		return $this->read()['dismissed'];
	}

	/**
	 * Whether setup is open: not completed and the card not dismissed.
	 *
	 * @since 1.1.0
	 *
	 * @return bool
	 */
	public function isOpen(): bool {
		$state = $this->read();

		return self::COMPLETED !== $state['status'] && ! $state['dismissed'];
	}

	/**
	 * Store a fresh pending state.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function markPending(): void {
		$this->write( $this->defaults() );
	}

	/**
	 * Store the setup status. Pending re-opens setup, so it also clears the dismissal.
	 *
	 * @since 1.1.0
	 *
	 * @param string $status One of the STATUSES.
	 * @return void
	 * @throws InvalidArgumentException When the status is unknown.
	 */
	public function setStatus( string $status ): void {
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			throw new InvalidArgumentException( 'Unknown onboarding status.' );
		}

		$state           = $this->read();
		$state['status'] = $status;

		if ( self::PENDING === $status ) {
			$state['dismissed'] = false;
		}

		$this->write( $state );
	}

	/**
	 * Add a completed wizard step.
	 *
	 * @since 1.1.0
	 *
	 * @param string $step The step id.
	 * @return bool False when the id is not a valid key, or the list is full.
	 */
	public function completeStep( string $step ): bool {
		if ( ! self::isValidStep( $step ) ) {
			return false;
		}

		$state = $this->read();

		if ( in_array( $step, $state['steps'], true ) ) {
			return true;
		}

		if ( count( $state['steps'] ) >= self::MAX_STEPS ) {
			return false;
		}

		$state['steps'][] = $step;
		$this->write( $state );

		return true;
	}

	/**
	 * Store the card dismissal.
	 *
	 * @since 1.1.0
	 *
	 * @param bool $dismissed Whether the card is dismissed.
	 * @return void
	 */
	public function setDismissed( bool $dismissed ): void {
		$state              = $this->read();
		$state['dismissed'] = $dismissed;

		$this->write( $state );
	}

	/**
	 * The state with the open flag, as the REST payload starts it.
	 *
	 * @since 1.1.0
	 *
	 * @return array{status: string, steps: array<int, string>, dismissed: bool, open: bool}
	 */
	public function toArray(): array {
		$state = $this->read();

		$state['open'] = self::COMPLETED !== $state['status'] && ! $state['dismissed'];

		return $state;
	}

	/**
	 * Whether a step id is a key of at most 64 characters.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $step The step id.
	 * @return bool
	 */
	public static function isValidStep( $step ): bool {
		return is_string( $step )
			&& '' !== $step
			&& strlen( $step ) <= self::MAX_STEP_LENGTH
			&& sanitize_key( $step ) === $step;
	}

	/**
	 * Read the stored state, each field falling back on its own.
	 *
	 * @since 1.1.0
	 *
	 * @return array{status: string, steps: array<int, string>, dismissed: bool}
	 */
	private function read(): array {
		$stored = get_option( self::OPTION );

		if ( ! is_array( $stored ) ) {
			return $this->defaults();
		}

		$status = $stored['status'] ?? null;
		$steps  = isset( $stored['steps'] ) && is_array( $stored['steps'] ) ? $stored['steps'] : array();

		return array(
			'status'    => is_string( $status ) && in_array( $status, self::STATUSES, true ) ? $status : self::PENDING,
			'steps'     => array_slice( array_values( array_unique( array_filter( $steps, array( self::class, 'isValidStep' ) ) ) ), 0, self::MAX_STEPS ),
			'dismissed' => true === ( $stored['dismissed'] ?? false ),
		);
	}

	/**
	 * Store the state, autoloaded.
	 *
	 * @since 1.1.0
	 *
	 * @param array{status: string, steps: array<int, string>, dismissed: bool} $state The state.
	 * @return void
	 */
	private function write( array $state ): void {
		update_option( self::OPTION, $state, true );
	}

	/**
	 * A fresh state.
	 *
	 * @since 1.1.0
	 *
	 * @return array{status: string, steps: array<int, string>, dismissed: bool}
	 */
	private function defaults(): array {
		return array(
			'status'    => self::PENDING,
			'steps'     => array(),
			'dismissed' => false,
		);
	}
}
