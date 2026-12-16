<?php
/**
 * The post-checkout purchase-confirmation (receipt) front-end component.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Frontend\Components;

use DrPlugin\WP\ReleaseCart\Frontend\AbstractComponent;
use DrPlugin\WP\ReleaseCart\Frontend\PageResolver;
use DrPlugin\WP\ReleaseCart\Frontend\RenderContext;
use DrPlugin\WP\ReleaseCart\Customers\CustomerService;
use DrPlugin\WP\ReleaseCart\Licensing\License;
use DrPlugin\WP\ReleaseCart\Licensing\LicenseService;
use DrPlugin\WP\ReleaseCart\Orders\Order;
use DrPlugin\WP\ReleaseCart\Orders\OrderService;
use DrPlugin\WP\ReleaseCart\Orders\OrderStatus;
use DrPlugin\WP\ReleaseCart\Orders\OrderType;
use DrPlugin\WP\ReleaseCart\Updates\CustomerDownloads;
use DrPlugin\WP\ReleaseCart\Util\Money;
use DrPlugin\WP\ReleaseCart\Util\RequestUrl;

defined( 'ABSPATH' ) || exit;

/**
 * Receipt for a returned checkout order.
 *
 * The UUID is the capability for a guest receipt. Linked accounts need a login.
 *
 * @since 1.0.0
 */
final class PurchaseConfirmation extends AbstractComponent {

	/**
	 * Order reads (uuid resolution).
	 *
	 * @var OrderService
	 */
	private OrderService $orders;

	/**
	 * License reads (the order's minted keys).
	 *
	 * @var LicenseService
	 */
	private LicenseService $licenses;

	/**
	 * The shared purchased-files assembler (the order's download links).
	 *
	 * @var CustomerDownloads
	 */
	private CustomerDownloads $downloads;

	/**
	 * Reads the order customer for the linked-account guard.
	 *
	 * @var CustomerService
	 */
	private CustomerService $customers;

	/**
	 * Money formatting for line totals and the order total.
	 *
	 * @var Money
	 */
	private Money $money;

	/**
	 * Finds the checkout page, where a failed payment can be paid again.
	 *
	 * @since 1.1.0
	 *
	 * @var PageResolver
	 */
	private PageResolver $pages;

	/**
	 * The parameters Stripe adds to a return URL, passed on to the checkout's retry.
	 *
	 * @since 1.1.0
	 *
	 * @var string[]
	 */
	private const STRIPE_RETURN_PARAMS = array( 'payment_intent', 'payment_intent_client_secret', 'setup_intent', 'setup_intent_client_secret', 'redirect_status' );

	/**
	 * Wire the component with its read collaborators.
	 *
	 * @since 1.0.0
	 * @since 1.1.0 Takes the page resolver for the retry link.
	 *
	 * @param OrderService      $orders    Order reads (uuid resolution).
	 * @param LicenseService    $licenses  License reads (the order's keys).
	 * @param CustomerDownloads $downloads The purchased-files/download assembler.
	 * @param CustomerService   $customers Customer reads (the order's buyer, for the guard).
	 * @param Money             $money     Money formatting.
	 * @param PageResolver|null $pages     Finds the checkout page.
	 */
	public function __construct(
		OrderService $orders,
		LicenseService $licenses,
		CustomerDownloads $downloads,
		CustomerService $customers,
		Money $money,
		?PageResolver $pages = null
	) {
		$this->orders    = $orders;
		$this->licenses  = $licenses;
		$this->downloads = $downloads;
		$this->customers = $customers;
		$this->money     = $money;
		$this->pages     = $pages ?? new PageResolver();
	}

	/**
	 * Get the component slug.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'purchase-confirmation';
	}

	/**
	 * The attribute schema adapters map their controls onto.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function schema(): array {
		return array(
			'title'          => array(
				'type'        => 'string',
				'default'     => __( 'Thank you for your purchase', 'releasecart' ),
				'control'     => 'text',
				'label'       => __( 'Heading', 'releasecart' ),
				'description' => __( 'The heading shown above the receipt. Leave empty to hide it.', 'releasecart' ),
			),
			'show_licenses'  => array(
				'type'        => 'boolean',
				'default'     => true,
				'control'     => 'toggle',
				'label'       => __( 'Show license keys', 'releasecart' ),
				'description' => __( 'List the license keys this order generated.', 'releasecart' ),
			),
			'show_downloads' => array(
				'type'        => 'boolean',
				'default'     => true,
				'control'     => 'toggle',
				'label'       => __( 'Show download links', 'releasecart' ),
				'description' => __( 'List the download links for the files this order includes.', 'releasecart' ),
			),
		);
	}

	/**
	 * Render the confirmation for the current request state.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $attrs Resolved attribute values.
	 * @param RenderContext        $ctx   Per-request customer state.
	 * @return string Escaped HTML.
	 */
	public function render( array $attrs, RenderContext $ctx ): string {
		$uuid = $this->returnedOrderUuid();

		// Keep the front end blank but show a receipt in the editor.
		if ( null === $uuid ) {
			if ( $ctx->isEditorPreview() ) {
				return $this->renderSample( $this->sampleReceiptData( $attrs ) );
			}

			return '';
		}

		$order = $this->orders->getByUuid( $uuid );

		// Never expose unknown UUIDs or refund-ledger rows. On the checkout page the Checkout block says so.
		if ( null === $order || OrderType::Refund === $order->type() ) {
			return $this->onCheckoutPage() ? '' : $this->renderTemplate( $this->stateData( 'not_found', $attrs ) );
		}

		// A linked-account order also needs the matching login.
		$signIn = $this->linkedAccountGuard( $attrs, $order, $ctx );

		if ( null !== $signIn ) {
			return $this->renderTemplate( $signIn );
		}

		switch ( $order->status() ) {
			case OrderStatus::Pending:
			case OrderStatus::Failed:
				$processing = $this->processingData( $attrs, $order );

				return null === $processing ? '' : $this->renderTemplate( $processing );

			case OrderStatus::Completed:
			case OrderStatus::PartiallyRefunded:
				return $this->renderTemplate( $this->receiptData( $attrs, $order ) );

			case OrderStatus::Refunded:
				return $this->onCheckoutPage() ? '' : $this->renderTemplate( $this->refundedData( $attrs, $order ) );

			default:
				// Never show detail for unsupported order states.
				return $this->onCheckoutPage() ? '' : $this->renderTemplate( $this->stateData( 'not_found', $attrs ) );
		}
	}

	/**
	 * Get a valid payment-return UUID, if present.
	 *
	 * @since 1.0.0
	 *
	 * @return string|null The 36-character uuid, or null.
	 */
	private function returnedOrderUuid(): ?string {
		if ( ! isset( $_GET['releasecart_order'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display of the payment-return marker; no state change.
			return null;
		}

		$raw = sanitize_text_field( wp_unslash( $_GET['releasecart_order'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display of the payment-return marker; no state change.

		if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $raw ) ) {
			return null;
		}

		return $raw;
	}

	/**
	 * Build a sign-in prompt for another customer's linked account.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $attrs Resolved attribute values.
	 * @param Order                $order The resolved order.
	 * @param RenderContext        $ctx   Per-request customer state (the visitor).
	 * @return array<string, mixed>|null The sign-in view data, or null to proceed.
	 */
	private function linkedAccountGuard( array $attrs, Order $order, RenderContext $ctx ): ?array {
		$customerId = $order->customerId();

		if ( null === $customerId ) {
			return null;
		}

		$customer = $this->customers->get( $customerId );

		if ( null === $customer || ! $customer->isLinked() ) {
			return null;
		}

		// A UUID alone cannot show a linked-account order.
		$visitor = $ctx->customer();

		if ( null !== $visitor && (int) $visitor->id() === (int) $customerId ) {
			return null;
		}

		return array(
			'state'     => 'sign_in',
			'title'     => (string) $attrs['title'],
			'login_url' => wp_login_url( $this->currentUrl() ),
		);
	}

	/**
	 * Build the pending-payment view data.
	 *
	 * @since 1.0.0
	 * @since 1.1.0 Returns null for a failed payment on a page that holds the checkout.
	 *
	 * @param array<string, mixed> $attrs Resolved attribute values.
	 * @param Order                $order The unpaid order.
	 * @return array<string, mixed>|null Null when the Checkout block on this page shows the state.
	 */
	private function processingData( array $attrs, Order $order ): ?array {
		$hint = $this->returnValue( 'redirect_status' );

		// A retry that went through before its webhook leaves the order failed.
		$failed = 'failed' === $hint || ( OrderStatus::Failed === $order->status() && '' === $hint );

		if ( ! $failed ) {
			return array(
				'state'      => 'processing',
				'title'      => (string) $attrs['title'],
				'order_uuid' => $order->uuid(),
				'message'    => __( 'We are processing your payment. This page will update automatically once it is confirmed.', 'releasecart' ),
			);
		}

		// The Checkout block on this page says so and holds the retry form.
		if ( $this->onCheckoutPage() ) {
			return null;
		}

		return array(
			'state'      => 'processing',
			'title'      => __( 'Your payment was not completed', 'releasecart' ),
			'order_uuid' => $order->uuid(),
			'message'    => __( 'Your payment has not completed. If you retried the payment or your bank is still confirming it, this page will update automatically.', 'releasecart' ),
			'retry_url'  => $this->retryUrl( $order ),
		);
	}

	/**
	 * The checkout's return page for this order, where the retry form lives.
	 *
	 * @since 1.1.0
	 *
	 * @param Order $order The unpaid order.
	 * @return string The URL, or an empty string without a checkout page.
	 */
	private function retryUrl( Order $order ): string {
		$checkout = $this->pages->url( PageResolver::CHECKOUT );
		$created  = null !== $order->createdAt() ? strtotime( $order->createdAt() . ' UTC' ) : false;

		// The checkout offers the form for a day after the order, like its own return page.
		if ( null === $checkout || false === $created || time() - $created > Checkout::RETRY_SECONDS ) {
			return '';
		}

		$args = array( 'releasecart_order' => $order->uuid() );

		foreach ( self::STRIPE_RETURN_PARAMS as $name ) {
			$value = $this->returnValue( $name );

			if ( '' !== $value ) {
				$args[ $name ] = $value;
			}
		}

		// Without Stripe's intent and secret the checkout cannot show the form, so offer no link.
		$paired = static fn ( string $id ): bool => isset( $args[ $id ], $args[ $id . '_client_secret' ] )
			&& str_starts_with( $args[ $id . '_client_secret' ], $args[ $id ] . '_secret_' );

		return $paired( 'payment_intent' ) || $paired( 'setup_intent' ) ? add_query_arg( $args, $checkout ) : '';
	}

	/**
	 * Whether this page holds the checkout: the store's checkout page, or a page
	 * with the Checkout block or shortcode.
	 *
	 * @since 1.1.0
	 *
	 * @return bool
	 */
	private function onCheckoutPage(): bool {
		// An archive's queried id is a term or a user, not a page.
		if ( ! is_singular() ) {
			return false;
		}

		$postId = (int) get_queried_object_id();

		if ( $this->pages->isPage( PageResolver::CHECKOUT, $postId ) ) {
			return true;
		}

		$post    = $postId > 0 ? get_post( $postId ) : null;
		$content = is_object( $post ) && isset( $post->post_content ) ? (string) $post->post_content : '';

		return '' !== $content && ( has_block( 'releasecart/checkout', $content ) || has_shortcode( $content, 'releasecart_checkout' ) );
	}

	/**
	 * A Stripe return value from the query string: letters, digits and underscores only.
	 *
	 * @since 1.1.0
	 *
	 * @param string $name The query parameter.
	 * @return string The value, or an empty string.
	 */
	private function returnValue( string $name ): string {
		if ( ! isset( $_GET[ $name ] ) || ! is_string( $_GET[ $name ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display of Stripe's return parameters; no state change.
			return '';
		}

		$value = sanitize_text_field( wp_unslash( $_GET[ $name ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display of Stripe's return parameters; no state change.

		return 1 === preg_match( '/\A[A-Za-z0-9_]{1,255}\z/', $value ) ? $value : '';
	}

	/**
	 * Build complete receipt view data.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $attrs Resolved attribute values.
	 * @param Order                $order The delivering order.
	 * @return array<string, mixed>
	 */
	private function receiptData( array $attrs, Order $order ): array {
		$currency = $order->currency();

		$items = array();

		foreach ( $order->items() as $item ) {
			$items[] = array(
				'name'       => $item->productName(),
				'quantity'   => $item->quantity(),
				'line_total' => $this->money->format( $item->total(), $currency ),
			);
		}

		$showLicenses  = (bool) $attrs['show_licenses'];
		$showDownloads = (bool) $attrs['show_downloads'];

		// Endpoints check ownership again when the buyer clicks a link.
		$downloads = CustomerDownloads::forTemplates(
			$showDownloads ? $this->downloads->entriesForOrder( $order, 6 * HOUR_IN_SECONDS ) : array()
		);

		return array(
			'state'                 => 'receipt',
			'title'                 => (string) $attrs['title'],
			'order_ref'             => (int) $order->id(),
			'date'                  => $this->orderDate( $order ),
			'items'                 => $items,
			'total'                 => $this->money->format( $order->total(), $currency ),
			'show_licenses'         => $showLicenses,
			'show_downloads'        => $showDownloads,
			'licenses'              => $showLicenses ? $this->licenseRows( $order ) : array(),
			'downloads'             => $downloads['downloads'],
			'unavailable_downloads' => $downloads['unavailable_downloads'],
		);
	}

	/**
	 * The view data for a fully refunded order: a bare notice with the order
	 * reference and no keys or download links.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $attrs Resolved attribute values.
	 * @param Order                $order The fully refunded order.
	 * @return array<string, mixed>
	 */
	private function refundedData( array $attrs, Order $order ): array {
		return array(
			'state'     => 'refunded',
			'title'     => (string) $attrs['title'],
			'order_ref' => (int) $order->id(),
		);
	}

	/**
	 * Build receipt rows for licenses created by this order.
	 *
	 * @since 1.0.0
	 *
	 * @param Order $order The delivering order.
	 * @return array<int, array<string, string>>
	 */
	private function licenseRows( Order $order ): array {
		$itemNames = array();

		foreach ( $order->items() as $item ) {
			if ( null !== $item->id() ) {
				$itemNames[ (int) $item->id() ] = $item->productName();
			}
		}

		$rows = array();

		foreach ( $this->licenses->listByOrder( (int) $order->id() ) as $license ) {
			$rows[] = array(
				'product_name' => $this->licenseProductName( $license, $itemNames ),
				'license_key'  => $license->licenseKey(),
			);
		}

		return $rows;
	}

	/**
	 * The display name for a license: the purchased order line's product name
	 * when the line is known, otherwise a neutral fallback.
	 *
	 * @since 1.0.0
	 *
	 * @param License            $license   The minted license.
	 * @param array<int, string> $itemNames Order item id to product-name map.
	 * @return string
	 */
	private function licenseProductName( License $license, array $itemNames ): string {
		$itemId = $license->orderItemId();

		if ( null !== $itemId && isset( $itemNames[ $itemId ] ) ) {
			return $itemNames[ $itemId ];
		}

		return __( 'Your purchase', 'releasecart' );
	}

	/**
	 * Format the completed or created order time.
	 *
	 * @since 1.0.0
	 *
	 * @param Order $order The order.
	 * @return string The formatted date, or '' when no timestamp is stored.
	 */
	private function orderDate( Order $order ): string {
		$stamp = $order->completedAt() ?? $order->createdAt();

		if ( null === $stamp ) {
			return '';
		}

		$timestamp = strtotime( $stamp . ' UTC' );

		if ( false === $timestamp ) {
			return '';
		}

		return (string) date_i18n( (string) get_option( 'date_format' ), $timestamp );
	}

	/**
	 * The current page URL, used as the sign-in return target (mirrors
	 * LicenseManager and DownloadsList).
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	private function currentUrl(): string {
		return RequestUrl::current();
	}

	/**
	 * The minimal view data for a detail-free state (the generic not-found notice).
	 *
	 * @since 1.0.0
	 *
	 * @param string               $state The state key the template branches on.
	 * @param array<string, mixed> $attrs Resolved attribute values.
	 * @return array<string, mixed>
	 */
	private function stateData( string $state, array $attrs ): array {
		return array(
			'state' => $state,
			'title' => (string) $attrs['title'],
		);
	}

	/**
	 * Build fixed receipt data for an editor preview.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $attrs Resolved attribute values.
	 * @return array<string, mixed>
	 */
	private function sampleReceiptData( array $attrs ): array {
		$showLicenses  = (bool) $attrs['show_licenses'];
		$showDownloads = (bool) $attrs['show_downloads'];

		return array(
			'state'                 => 'receipt',
			'title'                 => (string) $attrs['title'],
			'order_ref'             => 1042,
			'date'                  => (string) date_i18n( (string) get_option( 'date_format' ), 1_722_506_400 ),
			'items'                 => array(
				array(
					'name'       => __( 'Sample product', 'releasecart' ),
					'quantity'   => 1,
					'line_total' => $this->money->format( 4900 ),
				),
			),
			'total'                 => $this->money->format( 4900 ),
			'show_licenses'         => $showLicenses,
			'show_downloads'        => $showDownloads,
			'licenses'              => $showLicenses ? array(
				array(
					'product_name' => __( 'Sample product', 'releasecart' ),
					'license_key'  => 'RELEASECART-XXXX-XXXX-XXXX-XXXX',
				),
			) : array(),
			'downloads'             => $showDownloads ? array(
				array(
					'product_name' => __( 'Sample product', 'releasecart' ),
					'files'        => array(
						array(
							'label'           => __( 'Download (.zip)', 'releasecart' ),
							'download_url'    => '#',
							'downloads_left'  => 3,
							'available_until' => null,
						),
					),
					'unavailable'  => array(),
				),
			) : array(),
			'unavailable_downloads' => array(),
		);
	}
}
