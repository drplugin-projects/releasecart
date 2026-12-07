<?php
/**
 * REST controller for the Orders management resource.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\REST;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Catalog\Countries;
use DrPlugin\WP\ReleaseCart\Customers\Customer;
use DrPlugin\WP\ReleaseCart\Orders\Order;
use DrPlugin\WP\ReleaseCart\Orders\OrderBuyers;
use DrPlugin\WP\ReleaseCart\Orders\OrderException;
use DrPlugin\WP\ReleaseCart\Orders\OrderItem;
use DrPlugin\WP\ReleaseCart\Orders\OrderNotFoundException;
use DrPlugin\WP\ReleaseCart\Orders\OrderPersistenceException;
use DrPlugin\WP\ReleaseCart\Orders\OrderService;
use DrPlugin\WP\ReleaseCart\Orders\OrderStatus;
use DrPlugin\WP\ReleaseCart\Orders\OrderValidationException;
use DrPlugin\WP\ReleaseCart\Payments\GatewayConfigurationException;
use DrPlugin\WP\ReleaseCart\Payments\PaymentException;
use DrPlugin\WP\ReleaseCart\Payments\RefundCoordinator;
use DrPlugin\WP\ReleaseCart\Payments\RefundLockException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * REST routes for order lists, details and refunds.
 *
 * Services own business rules. Manual orders and receipt emails have no route yet.
 *
 * @since 1.0.0
 */
final class OrdersController extends AbstractRestController {

	/**
	 * The order domain service this controller reads through.
	 *
	 * @var OrderService
	 */
	private OrderService $orders;

	/**
	 * The refund coordinator this controller issues refunds through.
	 *
	 * @var RefundCoordinator
	 */
	private RefundCoordinator $refunds;

	/**
	 * The buyer resolver the collection names its buyers through.
	 *
	 * @var OrderBuyers
	 */
	private OrderBuyers $buyers;

	/**
	 * Set the order services.
	 *
	 * @since 1.0.0
	 *
	 * @param OrderService      $orders  The orders domain service.
	 * @param RefundCoordinator $refunds The gateway/ledger refund coordinator.
	 * @param OrderBuyers       $buyers  The batched buyer resolver.
	 */
	public function __construct( OrderService $orders, RefundCoordinator $refunds, OrderBuyers $buyers ) {
		$this->orders  = $orders;
		$this->refunds = $refunds;
		$this->buyers  = $buyers;
	}

	/**
	 * Register the Orders collection, single-item, and refund routes.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		register_rest_route(
			self::API_NAMESPACE,
			'/orders',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'managePermission' ),
					'args'                => $this->collectionArgs(),
				),
			)
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/orders/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'managePermission' ),
					'args'                => $this->idArgs(),
				),
			)
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/orders/(?P<id>\d+)/refund',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'refund' ),
					'permission_callback' => array( $this, 'managePermission' ),
					'args'                => array_merge( $this->idArgs(), $this->refundArgs() ),
				),
			)
		);
	}

	/**
	 * List orders with filters and pagination headers.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return WP_REST_Response The collection response.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$perPage = (int) $request->get_param( 'per_page' );

		$args = array(
			'page'        => (int) $request->get_param( 'page' ),
			'per_page'    => $perPage,
			'search'      => $request->get_param( 'search' ),
			'status'      => $request->get_param( 'status' ),
			'customer_id' => $request->get_param( 'customer_id' ),
			'product_id'  => $request->get_param( 'product_id' ),
			'orderby'     => $request->get_param( 'orderby' ),
			'order'       => $request->get_param( 'order' ),
		);

		$orders = $this->orders->list( $args );
		$total  = $this->orders->count( $args );

		// Prime metadata once for the page, with the parents and their parents
		// whose names a row shows: a refund of a renewal names the first sale.
		$grandparents = array();

		if ( array() !== $orders ) {
			$ids     = array();
			$parents = array();

			foreach ( $orders as $order ) {
				$ids[] = (int) $order->id();

				if ( null !== $order->parentId() ) {
					$parents[] = $order->parentId();
				}
			}

			$grandparents = $this->orders->parentIdsOf( $parents );
			update_meta_cache( 'releasecart_order', array_values( array_unique( array_merge( $ids, $parents, array_values( $grandparents ) ) ) ) );
		}

		$response = new WP_REST_Response( $this->presentCollection( $orders, $grandparents ), 200 );

		return $this->withPagination( $response, $total, $perPage );
	}

	/**
	 * Shape a page of orders with buyer details.
	 *
	 * Deleted buyers keep null details. The order email remains available.
	 *
	 * @since 1.0.0
	 * @since 1.1.0 Adds the names typed at checkout, a refund's from its sale.
	 *
	 * @param array<int, Order> $orders  The orders on this page.
	 * @param array<int, int>   $parents The parent id of each parent order that has one.
	 * @return array<int, array<string, mixed>> The response representations.
	 */
	private function presentCollection( array $orders, array $parents = array() ): array {
		$buyers = $this->buyers->forOrders( $orders );

		return array_map(
			function ( Order $order ) use ( $buyers, $parents ): array {
				$buyer = $buyers[ (int) $order->customerId() ] ?? null;
				$data  = $this->presentOrder( $order );

				$data['customer_name']    = $buyer instanceof Customer ? $buyer->name() : null;
				$data['customer_user_id'] = $buyer instanceof Customer ? $buyer->userId() : null;

				$names              = $this->typedNames( $order, $parents );
				$data['first_name'] = $names['first_name'];
				$data['last_name']  = $names['last_name'];

				return $data;
			},
			$orders
		);
	}

	/**
	 * The names typed at checkout for a list row, from the primed meta.
	 *
	 * A row with none of its own shows the nearest parent's: a refund its sale,
	 * a Pro renewal its first sale, a refund of a renewal that first sale.
	 *
	 * @since 1.1.0
	 *
	 * @param Order           $order   The order on the page.
	 * @param array<int, int> $parents The parent id of each parent order that has one.
	 * @return array{first_name: mixed, last_name: mixed}
	 */
	private function typedNames( Order $order, array $parents ): array {
		$parentId = $order->parentId();
		$chain    = array( (int) $order->id() );

		if ( null !== $parentId ) {
			$chain[] = $parentId;

			if ( isset( $parents[ $parentId ] ) ) {
				$chain[] = $parents[ $parentId ];
			}
		}

		foreach ( $chain as $id ) {
			$first = get_metadata( 'releasecart_order', $id, CheckoutController::FIRST_NAME_META, true );
			$last  = get_metadata( 'releasecart_order', $id, CheckoutController::LAST_NAME_META, true );

			if ( '' !== $first || '' !== $last ) {
				return array(
					'first_name' => '' === $first ? null : $first,
					'last_name'  => '' === $last ? null : $last,
				);
			}
		}

		return array(
			'first_name' => null,
			'last_name'  => null,
		);
	}

	/**
	 * Get one order and its items.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return WP_REST_Response|WP_Error The order, or an error envelope.
	 */
	public function show( WP_REST_Request $request ) {
		$order = $this->orders->get( (int) $request->get_param( 'id' ) );

		if ( null === $order ) {
			return $this->notFound();
		}

		return new WP_REST_Response( $this->presentDetail( $order ), 200 );
	}

	/**
	 * Refund a completed order.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return WP_REST_Response|WP_Error The refunded order, or an error envelope.
	 */
	public function refund( WP_REST_Request $request ) {
		$context = array();

		$idempotencyKey = trim( (string) $request->get_param( 'idempotency_key' ) );
		if ( '' !== $idempotencyKey ) {
			// A supplied key keeps identical partial refunds separate.
			$context['idempotency_key'] = $idempotencyKey;
		}

		try {
			$order = $this->refunds->refund(
				(int) $request->get_param( 'id' ),
				(int) $request->get_param( 'amount' ),
				$context
			);
		} catch ( OrderNotFoundException $e ) {
			return $this->notFound();
		} catch ( OrderValidationException $e ) {
			return $this->invalidParams( $e->getErrors() );
		} catch ( OrderPersistenceException $e ) {
			// Do not expose database details.
			return $this->serverError( __( 'The refund could not be completed. Please try again.', 'releasecart' ) );
		} catch ( OrderException $e ) {
			// Other domain errors are invalid input.
			return $this->invalidParams( array( $e->getMessage() ) );
		} catch ( RefundLockException $e ) {
			// A concurrent refund holds the order lock.
			return $this->error(
				'releasecart_refund_in_progress',
				__( 'Another refund for this order is currently being processed. Please try again in a moment.', 'releasecart' ),
				409
			);
		} catch ( GatewayConfigurationException $e ) {
			// The gateway rejected its configuration before the request.
			return $this->error(
				'releasecart_gateway_not_configured',
				__( 'The payment gateway is not configured, so the refund was not attempted. Nothing was charged or refunded.', 'releasecart' ),
				502
			);
		} catch ( PaymentException $e ) {
			// The gateway result is uncertain. The webhook reconciles a completed refund.
			return $this->error(
				'releasecart_gateway_error',
				__( 'The payment gateway did not confirm the refund. The money may or may not have moved; check the order and your gateway dashboard before trying again.', 'releasecart' ),
				502
			);
		}

		return new WP_REST_Response( $this->presentDetail( $order ), 200 );
	}

	/**
	 * The `args` schema for the collection query.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>> The parameter schema.
	 */
	private function collectionArgs(): array {
		return array(
			'page'        => array(
				'description'       => __( 'Current page of the collection.', 'releasecart' ),
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'per_page'    => array(
				'description'       => __( 'Maximum number of items to return per page.', 'releasecart' ),
				'type'              => 'integer',
				'default'           => 10,
				'minimum'           => 1,
				'maximum'           => 100,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'search'      => array(
				'description'       => __( 'Limit results to those matching an email or order id.', 'releasecart' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'status'      => array(
				'description'       => __( 'Limit results to a single order status.', 'releasecart' ),
				'type'              => 'string',
				'enum'              => $this->statusValues(),
				'sanitize_callback' => 'sanitize_key',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'customer_id' => array(
				'description'       => __( 'Limit results to a single customer.', 'releasecart' ),
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'product_id'  => array(
				'description'       => __( 'Limit results to orders holding a line item for a product.', 'releasecart' ),
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'orderby'     => array(
				'description'       => __( 'Sort collection by order attribute.', 'releasecart' ),
				'type'              => 'string',
				'enum'              => array( 'id', 'created_at', 'total' ),
				'default'           => 'created_at',
				'sanitize_callback' => 'sanitize_key',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'order'       => array(
				'description'       => __( 'Order sort attribute ascending or descending.', 'releasecart' ),
				'type'              => 'string',
				'enum'              => array( 'asc', 'desc' ),
				'default'           => 'desc',
				'sanitize_callback' => 'sanitize_key',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * Return the refund-body schema.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>> The parameter schema.
	 */
	private function refundArgs(): array {
		return array(
			'amount'          => array(
				'description'       => __( 'Amount to refund, in the minor units of the order currency.', 'releasecart' ),
				'type'              => 'integer',
				'required'          => true,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'idempotency_key' => array(
				'description'       => __( 'Optional per-refund key so two deliberate identical refunds are distinct at the gateway. Omit to use the server default (which replays an identical amount).', 'releasecart' ),
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * The `args` schema for the `{id}` path parameter.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>> The parameter schema.
	 */
	private function idArgs(): array {
		return array(
			'id' => array(
				'description'       => __( 'Unique order identifier.', 'releasecart' ),
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * Return valid order statuses.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, string> The status values.
	 */
	private function statusValues(): array {
		return array_map( static fn ( OrderStatus $s ): string => $s->value, OrderStatus::cases() );
	}

	/**
	 * Shape one order for the detail and refund responses.
	 *
	 * The refund response replaces the screen's cached detail, so both carry the same fields.
	 *
	 * @since 1.0.1
	 *
	 * @param Order $order The order to present.
	 * @return array<string, mixed> The response representation.
	 */
	private function presentDetail( Order $order ): array {
		$data                        = $this->presentOrder( $order );
		$data['auto_discount_total'] = $this->autoDiscountTotal( $order );

		// The names typed at this checkout. The customer record can hold a later one.
		$data['first_name'] = $this->orderMeta( $order, CheckoutController::FIRST_NAME_META );
		$data['last_name']  = $this->orderMeta( $order, CheckoutController::LAST_NAME_META );

		return $data;
	}

	/**
	 * Shape an order and its line items for JSON.
	 *
	 * The collection adds buyer fields, the detail the automatic discount and checkout names.
	 *
	 * @since 1.0.0
	 *
	 * @param Order $order The order to present.
	 * @return array<string, mixed> The response representation.
	 */
	private function presentOrder( Order $order ): array {
		return array(
			'id'                => (int) $order->id(),
			'uuid'              => $order->uuid(),
			'status'            => $order->status()->value,
			'type'              => $order->type()->value,
			'customer_id'       => $order->customerId(),
			'email'             => $order->email(),
			'currency'          => $order->currency(),
			'subtotal'          => $order->subtotal(),
			'discount_total'    => $order->discountTotal(),
			'tax_total'         => $order->taxTotal(),
			'total'             => $order->total(),
			'gateway'           => $order->gateway(),
			'gateway_txn_id'    => $order->gatewayTxnId(),
			'discount_code'     => $order->discountCode(),
			'parent_id'         => $order->parentId(),
			'created_at'        => $order->createdAt(),
			'completed_at'      => $order->completedAt(),
			'updated_at'        => $order->updatedAt(),
			// Compliance fields stay null when checkout did not collect them.
			'country'           => $order->country(),
			'terms_accepted_at' => $this->orderMeta( $order, CheckoutController::TERMS_META ),
			'billing_address'   => $this->billingAddress( $order ),
			'company_name'      => $this->orderMeta( $order, CheckoutController::COMPANY_META ),
			'tax_id'            => $this->orderMeta( $order, CheckoutController::TAX_ID_META ),
			'ip_address'        => $order->ipAddress(),
			'items'             => array_map( array( $this, 'presentItem' ), $order->items() ),
		);
	}

	/**
	 * The stored billing address, with `state_name` added when the state is on the country's list.
	 *
	 * @since 1.1.0
	 *
	 * @param Order $order The order.
	 * @return mixed The address array, or the stored value (null when none).
	 */
	private function billingAddress( Order $order ) {
		$address = $this->orderMeta( $order, CheckoutController::ADDRESS_META );

		if ( ! is_array( $address ) || ! isset( $address['state'] ) || ! is_string( $address['state'] ) ) {
			return $address;
		}

		$name = Countries::regionName( (string) $order->country(), $address['state'] );

		if ( null !== $name ) {
			$address['state_name'] = $name;
		}

		return $address;
	}

	/**
	 * The automatic discount's share of a stacked discount, or null.
	 *
	 * Checkout stores it only when a code and an automatic discount both applied.
	 *
	 * @since 1.0.1
	 *
	 * @param Order $order The order.
	 * @return int|null The amount in minor units, or null.
	 */
	private function autoDiscountTotal( Order $order ): ?int {
		$value = $this->orderMeta( $order, OrderService::AUTO_DISCOUNT_META );

		return is_numeric( $value ) ? (int) $value : null;
	}

	/**
	 * Read a single order-meta value, or null when it is absent.
	 *
	 * @since 1.0.0
	 *
	 * @param Order  $order The order.
	 * @param string $key   The order-meta key.
	 * @return mixed The stored value, or null.
	 */
	private function orderMeta( Order $order, string $key ) {
		$id = $order->id();

		if ( null === $id ) {
			return null;
		}

		$value = get_metadata( 'releasecart_order', $id, $key, true );

		return '' === $value ? null : $value;
	}

	/**
	 * Shape one order line item for the JSON response.
	 *
	 * @since 1.0.0
	 *
	 * @param OrderItem $item The line item to present.
	 * @return array<string, mixed> The response representation.
	 */
	private function presentItem( OrderItem $item ): array {
		return array(
			'id'           => (int) $item->id(),
			'product_id'   => $item->productId(),
			'price_id'     => $item->priceId(),
			'product_name' => $item->productName(),
			'price_name'   => $item->priceName(),
			'quantity'     => $item->quantity(),
			'subtotal'     => $item->subtotal(),
			'discount'     => $item->discount(),
			'tax'          => $item->tax(),
			'total'        => $item->total(),
		);
	}
}
