<?php
/**
 * The upgrade notice in ReleaseCart's row on the Plugins screen.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Onboarding;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Core\Hookable;

/**
 * Prints the readme's upgrade notice under ReleaseCart's update line on the
 * Plugins screen, as WooCommerce does, in the shape Dashboard > Updates uses.
 *
 * WordPress prints the notice only on Dashboard > Updates. This prints the value
 * WordPress already received from the update API, so it makes no request.
 *
 * @since 1.1.0
 */
final class UpgradeNotice implements Hookable {

	/**
	 * The main plugin file.
	 *
	 * @var string
	 */
	private string $pluginFile;

	/**
	 * Wire the notice.
	 *
	 * @since 1.1.0
	 *
	 * @param string $pluginFile The main plugin file, for the row's hook name.
	 */
	public function __construct( string $pluginFile ) {
		$this->pluginFile = $pluginFile;
	}

	/**
	 * Hook ReleaseCart's own Plugins row.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_action( 'in_plugin_update_message-' . plugin_basename( $this->pluginFile ), array( $this, 'render' ), 10, 2 );
	}

	/**
	 * Print the notice of the offered update, if it has one.
	 *
	 * It goes on a new line inside WordPress's paragraph, as Dashboard > Updates
	 * prints it. A paragraph of its own would get a second update icon from core's
	 * CSS, and the update script writes its status into every paragraph.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $pluginData The plugin's header data. Unused.
	 * @param mixed $response   The update WordPress offers.
	 * @return void
	 */
	public function render( $pluginData, $response ): void {
		unset( $pluginData );

		$notice = null;

		if ( is_object( $response ) && isset( $response->upgrade_notice ) ) {
			$notice = $response->upgrade_notice;
		} elseif ( is_array( $response ) && isset( $response['upgrade_notice'] ) ) {
			$notice = $response['upgrade_notice'];
		}

		if ( ! is_string( $notice ) ) {
			return;
		}

		// Dashboard > Updates strips the tags too.
		$notice = wp_strip_all_tags( $notice );

		if ( '' === $notice ) {
			return;
		}

		echo wp_kses(
			'<br><span class="releasecart-upgrade-notice">' . $notice . '</span>',
			array(
				'br'   => array(),
				'span' => array( 'class' => true ),
			)
		);
	}
}
