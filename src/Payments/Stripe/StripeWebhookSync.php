<?php
/**
 * Adds missing events to the managed Stripe webhook endpoint in the background.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Payments\Stripe;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Core\Capabilities;
use DrPlugin\WP\ReleaseCart\Core\Hookable;
use DrPlugin\WP\ReleaseCart\Database\Logger;

/**
 * Queues a sync when an add-on needs an event the endpoint lacks.
 *
 * A typical case: Pro is activated after Stripe was connected.
 *
 * @since 1.1.0
 */
final class StripeWebhookSync implements Hookable {

	/**
	 * The job hook. Its one argument is the mode.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	public const HOOK = 'releasecart_job_stripe_webhook_sync';

	/**
	 * The Action Scheduler group.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	private const GROUP = 'releasecart';

	/**
	 * Wire the sync.
	 *
	 * @since 1.1.0
	 *
	 * @param StripeWebhookManager $manager  The endpoint manager.
	 * @param StripeSettings       $settings The keys.
	 * @param Logger               $logger   Records a failed sync.
	 */
	public function __construct(
		private readonly StripeWebhookManager $manager,
		private readonly StripeSettings $settings,
		private readonly Logger $logger
	) {}

	/**
	 * Register the admin check and the job.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_action( 'admin_init', array( $this, 'maybeSchedule' ) );
		add_action( self::HOOK, array( $this, 'run' ) );
	}

	/**
	 * Queue one job per mode whose endpoint misses an event.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function maybeSchedule(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}

		foreach ( array( 'test', 'live' ) as $mode ) {
			if ( ! $this->manager->needsSync( $mode ) || as_has_scheduled_action( self::HOOK, array( $mode ), self::GROUP ) ) {
				continue;
			}

			as_enqueue_async_action( self::HOOK, array( $mode ), self::GROUP );
		}
	}

	/**
	 * Check again, then add the missing events.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $mode The mode the job was queued for.
	 * @return void
	 */
	public function run( $mode ): void {
		if ( ! is_string( $mode ) ) {
			return;
		}

		if ( ! $this->manager->needsSync( $mode ) ) {
			// Events still missing means the admin check and this job disagree
			// (an https admin on an http home URL builds another URL): pause
			// before it queues again. Nothing missing needs no pause.
			if ( $this->manager->storedEventsMissOne( $mode ) ) {
				$this->manager->pauseSync( $mode );
			}

			return;
		}

		$secretKey = $this->settings->secretKeyFor( $mode );

		if ( null === $secretKey ) {
			return;
		}

		$result = $this->manager->sync( $mode, $secretKey );

		if ( StripeWebhookResult::MANAGED !== $result->state() ) {
			$this->logger->log(
				'warning',
				sprintf( 'Stripe webhook events sync for %1$s mode ended in %2$s: %3$s', $mode, $result->state(), (string) $result->message() ),
				array( 'mode' => $mode )
			);
		}
	}
}
