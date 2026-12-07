<?php
/**
 * The setup checklist on the Dashboard.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Onboarding;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Core\PageProvisioner;
use DrPlugin\WP\ReleaseCart\Frontend\PageResolver;
use DrPlugin\WP\ReleaseCart\Orders\OrderRepository;
use DrPlugin\WP\ReleaseCart\Orders\OrderStatus;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeSettings;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeWebhookManager;
use DrPlugin\WP\ReleaseCart\Products\ProductRepository;
use DrPlugin\WP\ReleaseCart\Products\ProductStatus;

/**
 * Builds the setup tasks from the store when they are read, as WooCommerce's
 * task list does. Extensions add tasks through `releasecart_setup_checklist`.
 *
 * @since 1.1.0
 */
final class SetupChecklist {

	/**
	 * The onboarding state.
	 *
	 * @var OnboardingState
	 */
	private OnboardingState $state;

	/**
	 * The Stripe settings.
	 *
	 * @var StripeSettings
	 */
	private StripeSettings $stripe;

	/**
	 * The store page provisioner.
	 *
	 * @var PageProvisioner
	 */
	private PageProvisioner $pages;

	/**
	 * The product store.
	 *
	 * @var ProductRepository
	 */
	private ProductRepository $products;

	/**
	 * The order store.
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $orders;

	/**
	 * The storefront page resolver.
	 *
	 * @var PageResolver
	 */
	private PageResolver $resolver;

	/**
	 * The Stripe webhook manager, read for the webhook task.
	 *
	 * @var StripeWebhookManager
	 */
	private StripeWebhookManager $webhooks;

	/**
	 * Wire the checklist.
	 *
	 * @since 1.1.0
	 *
	 * @param OnboardingState      $state    The onboarding state.
	 * @param StripeSettings       $stripe   The Stripe settings.
	 * @param PageProvisioner      $pages    The store page provisioner.
	 * @param ProductRepository    $products The product store.
	 * @param OrderRepository      $orders   The order store.
	 * @param PageResolver         $resolver The storefront page resolver.
	 * @param StripeWebhookManager $webhooks The Stripe webhook manager.
	 */
	public function __construct( OnboardingState $state, StripeSettings $stripe, PageProvisioner $pages, ProductRepository $products, OrderRepository $orders, PageResolver $resolver, StripeWebhookManager $webhooks ) {
		$this->state    = $state;
		$this->stripe   = $stripe;
		$this->pages    = $pages;
		$this->products = $products;
		$this->orders   = $orders;
		$this->resolver = $resolver;
		$this->webhooks = $webhooks;
	}

	/**
	 * The tasks, sorted by order.
	 *
	 * @since 1.1.0
	 *
	 * @return array<int, array{id: string, title: string, done: bool, order: int, action: array<string, string>}>
	 */
	public function tasks(): array {
		$tasks = $this->coreTasks();

		/**
		 * Filters the setup checklist on the ReleaseCart Dashboard.
		 *
		 * Add a task as `{ id, title, done, order, action }`, where `action` is
		 * `{ path: '#/...' }` for an admin screen or `{ url: 'https://...' }`.
		 * Core's tasks cannot be replaced. A malformed task is dropped.
		 *
		 * @since 1.1.0
		 *
		 * @param array<int, array<string, mixed>> $tasks The tasks, core's first.
		 */
		$filtered = apply_filters( 'releasecart_setup_checklist', $tasks );

		if ( is_array( $filtered ) ) {
			$taken = array_flip( array_column( $tasks, 'id' ) );

			foreach ( $filtered as $entry ) {
				$task = $this->clean( $entry );

				if ( null === $task || isset( $taken[ $task['id'] ] ) ) {
					continue;
				}

				$taken[ $task['id'] ] = true;
				$tasks[]              = $task;
			}
		}

		// Stable, so a tie keeps core's task first.
		usort( $tasks, static fn ( array $a, array $b ): int => $a['order'] <=> $b['order'] );

		return $tasks;
	}

	/**
	 * Core's tasks, each computed from the store now.
	 *
	 * @since 1.1.0
	 *
	 * @return array<int, array{id: string, title: string, done: bool, order: int, action: array<string, string>}>
	 */
	private function coreTasks(): array {
		$settings = get_option( 'releasecart_settings' );
		$settings = is_array( $settings ) ? $settings : array();

		return array(
			array(
				'id'     => 'store',
				'title'  => __( 'Set the store currency and email sender', 'releasecart' ),
				'done'   => in_array( 'store', $this->state->steps(), true ) || array_key_exists( 'currency', $settings ),
				'order'  => 10,
				'action' => array( 'path' => '#/setup/store' ),
			),
			array(
				'id'     => 'stripe',
				'title'  => __( 'Connect Stripe', 'releasecart' ),
				'done'   => $this->stripe->isConfigured(),
				'order'  => 20,
				'action' => array( 'path' => '#/settings/payments' ),
			),
			array(
				'id'     => 'webhook',
				'title'  => __( 'Set up the Stripe webhook', 'releasecart' ),
				'done'   => $this->webhooks->looksReady( $this->stripe->mode() ),
				'order'  => 30,
				'action' => array( 'path' => '#/settings/payments' ),
			),
			array(
				'id'     => 'pages',
				'title'  => __( 'Create the store pages', 'releasecart' ),
				'done'   => array() === $this->pages->missingPages(),
				'order'  => 40,
				'action' => array( 'path' => '#/setup/checkout' ),
			),
			array(
				'id'     => 'product',
				'title'  => __( 'Publish your first product', 'releasecart' ),
				'done'   => $this->products->countQuery( array( 'status' => ProductStatus::Published->value ) ) > 0,
				'order'  => 50,
				'action' => array( 'path' => '#/products/new' ),
			),
			array(
				'id'     => 'test_order',
				'title'  => __( 'Place a test order', 'releasecart' ),
				'done'   => $this->orders->countQuery( array( 'status' => OrderStatus::Completed->value ) ) > 0,
				'order'  => 60,
				'action' => array( 'url' => $this->resolver->url( PageResolver::STORE ) ?? home_url( '/' ) ),
			),
		);
	}

	/**
	 * An extension task in its stored shape, or null when it is malformed.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $entry The task.
	 * @return array{id: string, title: string, done: bool, order: int, action: array<string, string>}|null
	 */
	private function clean( $entry ): ?array {
		if ( ! is_array( $entry ) ) {
			return null;
		}

		$id     = $entry['id'] ?? null;
		$title  = $entry['title'] ?? null;
		$done   = $entry['done'] ?? null;
		$order  = $entry['order'] ?? null;
		$action = $this->cleanAction( $entry['action'] ?? null );

		if ( ! is_string( $id ) || '' === $id || sanitize_key( $id ) !== $id ) {
			return null;
		}

		if ( ! is_string( $title ) || '' === trim( $title ) || ! is_bool( $done ) || ! is_int( $order ) || null === $action ) {
			return null;
		}

		return array(
			'id'     => $id,
			'title'  => $title,
			'done'   => $done,
			'order'  => $order,
			'action' => $action,
		);
	}

	/**
	 * A task action: an admin route path or an http(s) URL.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $action The action.
	 * @return array<string, string>|null
	 */
	private function cleanAction( $action ): ?array {
		if ( ! is_array( $action ) ) {
			return null;
		}

		$path = $action['path'] ?? null;

		if ( is_string( $path ) && str_starts_with( $path, '#/' ) ) {
			return array( 'path' => $path );
		}

		$url   = $action['url'] ?? null;
		$parts = is_string( $url ) ? wp_parse_url( $url ) : false;

		if ( is_array( $parts ) && in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) && '' !== (string) ( $parts['host'] ?? '' ) ) {
			return array( 'url' => esc_url_raw( (string) $url ) );
		}

		return null;
	}
}
