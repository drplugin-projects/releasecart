<?php
/**
 * The Stripe implementation of the payment gateway port.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Payments\Stripe;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Orders\Order;
use DrPlugin\WP\ReleaseCart\Payments\GatewayConfigurationException;
use DrPlugin\WP\ReleaseCart\Payments\GatewayEvent;
use DrPlugin\WP\ReleaseCart\Payments\GatewayInterface;
use DrPlugin\WP\ReleaseCart\Payments\GatewayRequestException;
use DrPlugin\WP\ReleaseCart\Payments\PaymentSession;
use DrPlugin\WP\ReleaseCart\Payments\RefundResult;
use DrPlugin\WP\ReleaseCart\Payments\RequestData;
use DrPlugin\WP\ReleaseCart\Payments\WebhookVerificationException;

/**
 * Stripe gateway for payment intents, webhooks and refunds.
 *
 * @since 1.0.0
 */
final class StripeGateway implements GatewayInterface {

	/**
	 * Wire up the gateway's collaborators.
	 *
	 * @since 1.0.0
	 *
	 * @param StripeApiClient       $client    Transport to the Stripe REST API.
	 * @param StripeSettings        $settings  Stored keys and mode for the gateway.
	 * @param StripeWebhookVerifier $verifier  Signature verifier for inbound webhooks.
	 * @param StripeCustomers       $customers The buyer's Stripe Customer for each payment.
	 */
	public function __construct(
		private readonly StripeApiClient $client,
		private readonly StripeSettings $settings,
		private readonly StripeWebhookVerifier $verifier,
		private readonly StripeCustomers $customers
	) {
	}

	/**
	 * The stable machine id this gateway registers under.
	 *
	 * @since 1.0.0
	 *
	 * @return string Always 'stripe'.
	 */
	public function id(): string {
		return 'stripe';
	}

	/**
	 * The translated gateway name for admin and checkout UI.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Stripe', 'releasecart' );
	}

	/**
	 * Report supported optional gateway features.
	 *
	 * @since 1.0.0
	 *
	 * @param string $feature The feature id to probe.
	 * @return bool
	 */
	public function supports( string $feature ): bool {
		return 'refunds' === $feature;
	}

	/**
	 * Check whether the active mode can take payments.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function isConfigured(): bool {
		return $this->settings->isConfigured();
	}

	/**
	 * Create an idempotent Stripe payment intent for a pending order.
	 *
	 * The intent carries the buyer's Stripe Customer and a description, which an
	 * Indian Stripe account needs for cards issued abroad.
	 *
	 * @since 1.0.0
	 *
	 * @param Order $order The pending order to collect payment for.
	 * @return PaymentSession
	 * @throws GatewayConfigurationException When no secret key is configured for the active mode.
	 * @throws GatewayRequestException       When a Stripe call fails or the response lacks an intent id or client secret.
	 */
	public function createPayment( Order $order ): PaymentSession {
		$secretKey = $this->settings->secretKey();

		if ( null === $secretKey ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new GatewayConfigurationException( __( 'Stripe is not configured for the current mode. Enter your Stripe keys in the payment settings.', 'releasecart' ) );
		}

		$customer = $this->customers->forOrder( $order, $secretKey );

		$response = $this->client->post(
			$secretKey,
			'/v1/payment_intents',
			array(
				'amount'                    => $order->total(),
				'currency'                  => strtolower( $order->currency() ),
				'customer'                  => $customer,
				'description'               => StripeDescription::forOrder( $order ),
				'automatic_payment_methods' => array( 'enabled' => 'true' ),
				'metadata'                  => array(
					'releasecart_order_id'   => (string) $order->id(),
					'releasecart_order_uuid' => $order->uuid(),
				),
			),
			'releasecart-intent-' . $order->uuid()
		);

		$id           = $response['id'] ?? null;
		$clientSecret = $response['client_secret'] ?? null;

		if ( ! is_string( $id ) || '' === $id || ! is_string( $clientSecret ) || '' === $clientSecret ) {
			throw new GatewayRequestException( 'Stripe PaymentIntent response is missing its id or client secret.' );
		}

		return new PaymentSession( 'stripe', $id, $clientSecret, $this->settings->publishableKey() );
	}

	/**
	 * Verify a Stripe webhook before decoding it.
	 *
	 * Since 1.1.0 the other mode's signing secret also verifies: guided setup
	 * makes an endpoint per mode on the same URL, and each one's events must
	 * not fail while the store sits in the other mode.
	 *
	 * @since 1.0.0
	 *
	 * @param RequestData $request The raw inbound request.
	 * @return GatewayEvent
	 * @throws WebhookVerificationException When no signing secret is configured, the signature
	 *                                      fails verification, or the verified body is not a
	 *                                      Stripe event shape.
	 */
	public function parseWebhook( RequestData $request ): GatewayEvent {
		$active  = $this->settings->mode();
		$other   = 'live' === $active ? 'test' : 'live';
		$secrets = array_filter(
			array(
				$active => $this->settings->webhookSecretFor( $active ),
				$other  => $this->settings->webhookSecretFor( $other ),
			)
		);

		if ( array() === $secrets ) {
			throw new WebhookVerificationException( 'Stripe webhook signing secret is not configured.' );
		}

		// The secret that matched decides the mode; the body's livemode is the signer's to set.
		$matched = $this->verifyWithAny( $request, $secrets );

		$decoded = json_decode( $request->body(), true );

		$id   = is_array( $decoded ) ? ( $decoded['id'] ?? null ) : null;
		$type = is_array( $decoded ) ? ( $decoded['type'] ?? null ) : null;

		if ( ! is_string( $id ) || '' === $id || ! is_string( $type ) || '' === $type ) {
			throw new WebhookVerificationException( 'Stripe webhook carried an unparseable event payload.' );
		}

		$data = ( isset( $decoded['data'] ) && is_array( $decoded['data'] ) ) ? $decoded['data'] : array();

		// A live store runs no handler for a test event; a test store still takes live ones.
		return new GatewayEvent( 'stripe', $id, $type, $data, $request->body(), 'live' === $active && 'test' === $matched );
	}

	/**
	 * Verify the signature with the first secret that matches.
	 *
	 * @since 1.1.0
	 *
	 * @param RequestData           $request The raw inbound request.
	 * @param array<string, string> $secrets The signing secrets by mode, the active mode's first.
	 * @return string The mode whose secret matched.
	 * @throws WebhookVerificationException When none matches.
	 */
	private function verifyWithAny( RequestData $request, array $secrets ): string {
		$failure = null;

		foreach ( $secrets as $mode => $secret ) {
			try {
				$this->verifier->verify( $request->body(), $request->header( 'Stripe-Signature' ), $secret );

				return (string) $mode;
			} catch ( WebhookVerificationException $e ) {
				$failure = $e;
			}
		}

		// $secrets is never empty here, so a failure was caught.
		throw $failure;
	}

	/**
	 * Push a refund to Stripe against the order's PaymentIntent.
	 *
	 * @since 1.0.0
	 *
	 * @param Order       $order          The Stripe-paid order to refund against.
	 * @param int         $amount         The amount to refund in minor currency units.
	 * @param string|null $idempotencyKey Caller-derived idempotency key, passed straight through
	 *                                    to Stripe so a duplicate submission replays the original
	 *                                    refund instead of refunding twice.
	 * @return RefundResult
	 * @throws GatewayConfigurationException When no secret key is configured for the active mode.
	 * @throws GatewayRequestException       When the order carries no gateway transaction id, the
	 *                                       API call fails, or the response lacks a refund id.
	 */
	public function refund( Order $order, int $amount, ?string $idempotencyKey = null ): RefundResult {
		$secretKey = $this->settings->secretKey();

		if ( null === $secretKey ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new GatewayConfigurationException( __( 'Stripe is not configured for the current mode. Enter your Stripe keys in the payment settings.', 'releasecart' ) );
		}

		$paymentIntent = $order->gatewayTxnId();

		if ( ! is_string( $paymentIntent ) || '' === $paymentIntent ) {
			throw new GatewayRequestException( 'Stripe refund failed: order has no gateway transaction id to refund against.' );
		}

		$response = $this->client->post(
			$secretKey,
			'/v1/refunds',
			array(
				'payment_intent' => $paymentIntent,
				'amount'         => $amount,
			),
			$idempotencyKey
		);

		$id = $response['id'] ?? null;

		if ( ! is_string( $id ) || '' === $id ) {
			throw new GatewayRequestException( 'Stripe refund response is missing its refund id.' );
		}

		return new RefundResult(
			(string) $response['id'],
			(int) ( $response['amount'] ?? $amount ),
			(string) ( $response['status'] ?? '' )
		);
	}

	/**
	 * Return the Stripe settings fields for the admin form.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array<string, mixed>> The field definitions.
	 */
	public function settingsFields(): array {
		return array(
			array(
				'key'   => 'mode',
				'label' => __( 'Mode', 'releasecart' ),
				'type'  => 'select',
				'mode'  => null,
			),
			array(
				'key'   => 'publishable_key_test',
				'label' => __( 'Test publishable key', 'releasecart' ),
				'type'  => 'text',
				'mode'  => 'test',
			),
			array(
				'key'   => 'secret_key_test',
				'label' => __( 'Test secret key', 'releasecart' ),
				'type'  => 'password',
				'mode'  => 'test',
			),
			array(
				'key'   => 'webhook_secret_test',
				'label' => __( 'Test webhook signing secret', 'releasecart' ),
				'type'  => 'password',
				'mode'  => 'test',
			),
			array(
				'key'   => 'publishable_key_live',
				'label' => __( 'Live publishable key', 'releasecart' ),
				'type'  => 'text',
				'mode'  => 'live',
			),
			array(
				'key'   => 'secret_key_live',
				'label' => __( 'Live secret key', 'releasecart' ),
				'type'  => 'password',
				'mode'  => 'live',
			),
			array(
				'key'   => 'webhook_secret_live',
				'label' => __( 'Live webhook signing secret', 'releasecart' ),
				'type'  => 'password',
				'mode'  => 'live',
			),
		);
	}
}
