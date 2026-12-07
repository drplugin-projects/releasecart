<?php
/**
 * The "Setup" entry in the ReleaseCart admin menu.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Onboarding;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Core\Capabilities;
use DrPlugin\WP\ReleaseCart\Core\Hookable;

/**
 * Adds a "Setup" item after the Dashboard while setup is open, as EDD keeps one
 * until setup is finished.
 *
 * It reads only the stored state, so no admin page pays for the checklist queries.
 *
 * @since 1.1.0
 */
final class SetupMenuItem implements Hookable {

	/**
	 * The menu item id.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const ITEM_ID = 'setup';

	/**
	 * The screen hash the item opens.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const HASH = '#/setup';

	/**
	 * The onboarding state.
	 *
	 * @var OnboardingState
	 */
	private OnboardingState $state;

	/**
	 * Wire the menu item.
	 *
	 * @since 1.1.0
	 *
	 * @param OnboardingState $state The onboarding state.
	 */
	public function __construct( OnboardingState $state ) {
		$this->state = $state;
	}

	/**
	 * Filter the admin menu registry.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_filter( 'releasecart_admin_menu_items', array( $this, 'addMenuItem' ) );
	}

	/**
	 * Insert the item after the Dashboard, or first when there is none, while setup is open.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $items The registry items built so far.
	 * @return mixed The items, with the Setup entry while setup is open.
	 */
	public function addMenuItem( $items ) {
		if ( ! is_array( $items ) || ! $this->state->isOpen() ) {
			return $items;
		}

		$items    = array_values( $items );
		$position = 0;

		foreach ( $items as $index => $item ) {
			if ( is_array( $item ) && 'dashboard' === ( $item['id'] ?? null ) ) {
				$position = $index + 1;
				break;
			}
		}

		array_splice(
			$items,
			$position,
			0,
			array(
				array(
					'id'    => self::ITEM_ID,
					'title' => __( 'Setup', 'releasecart' ),
					'hash'  => self::HASH,
					'cap'   => Capabilities::MANAGE_SETTINGS,
				),
			)
		);

		return $items;
	}
}
