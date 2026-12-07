<?php
/**
 * REST routes for guided Stripe setup.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\REST;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeConnectService;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeSetupException;
use DrPlugin\WP\ReleaseCart\Payments\Stripe\StripeWebhookResult;
use DrPlugin\WP\ReleaseCart\Util\CryptoException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Connect, check, manage the webhook, disconnect.
 *
 * Every route needs the settings capability. No response carries a key or a
 * signing secret.
 *
 * @since 1.1.0
 */
final class StripeSetupController extends AbstractRestController {

	/**
	 * Wire the controller.
	 *
	 * @since 1.1.0
	 *
	 * @param StripeConnectService $service Guided Stripe setup.
	 */
	public function __construct( private readonly StripeConnectService $service ) {}

	/**
	 * Register the four routes.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		register_rest_route(
			self::API_NAMESPACE,
			'/payments/stripe/connect',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'connect' ),
					'permission_callback' => array( $this, 'settingsPermission' ),
					'args'                => array(
						'mode'            => $this->modeArg(),
						'publishable_key' => array(
							'description' => __( 'The Stripe publishable key.', 'releasecart' ),
							'type'        => 'string',
							'required'    => true,
						),
						'secret_key'      => array(
							'description' => __( 'The Stripe secret key or restricted key.', 'releasecart' ),
							'type'        => 'string',
							'required'    => true,
						),
					),
				),
			)
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/payments/stripe/status',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'status' ),
					'permission_callback' => array( $this, 'settingsPermission' ),
					'args'                => array(
						'refresh' => array(
							'description' => __( 'Check the webhook endpoint at Stripe now instead of using the last check.', 'releasecart' ),
							'type'        => 'boolean',
							'default'     => false,
						),
					),
				),
			)
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/payments/stripe/webhook',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'manageWebhook' ),
					'permission_callback' => array( $this, 'settingsPermission' ),
					'args'                => array(
						'mode'    => $this->modeArg(),
						'replace' => array(
							'description' => __( 'Endpoints on this site\'s URL that ReleaseCart may replace.', 'releasecart' ),
							'type'        => 'array',
							'items'       => array(
								'type'    => 'string',
								'pattern' => '^we_[A-Za-z0-9]+$',
							),
							'maxItems'    => 16,
							'default'     => array(),
						),
					),
				),
			)
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/payments/stripe/connection',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'disconnect' ),
					'permission_callback' => array( $this, 'settingsPermission' ),
					'args'                => array(
						'mode' => $this->modeArg(),
					),
				),
			)
		);
	}

	/**
	 * Check and store a mode's keys, then set up the webhook.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function connect( WP_REST_Request $request ) {
		try {
			$result = $this->service->connect(
				(string) $request->get_param( 'mode' ),
				(string) $request->get_param( 'publishable_key' ),
				(string) $request->get_param( 'secret_key' )
			);
		} catch ( StripeSetupException $e ) {
			return $this->refusal( $e );
		} catch ( CryptoException $e ) {
			return $this->serverError();
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Both modes' account and webhook state.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 */
	public function status( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->service->status( (bool) $request->get_param( 'refresh' ) ), 200 );
	}

	/**
	 * Create, repair or take over the mode's webhook endpoint.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function manageWebhook( WP_REST_Request $request ) {
		$mode = (string) $request->get_param( 'mode' );

		try {
			$result = $this->service->manageWebhook( $mode, (array) $request->get_param( 'replace' ) );
		} catch ( StripeSetupException $e ) {
			return $this->refusal( $e );
		}

		return $this->outcome( $mode, $result );
	}

	/**
	 * Remove the mode's endpoint, keys and account.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function disconnect( WP_REST_Request $request ) {
		$mode = (string) $request->get_param( 'mode' );

		try {
			$result = $this->service->disconnect( $mode );
		} catch ( StripeSetupException $e ) {
			return $this->refusal( $e );
		}

		return $this->outcome( $mode, $result );
	}

	/**
	 * The `mode` argument.
	 *
	 * @since 1.1.0
	 *
	 * @return array<string, mixed>
	 */
	private function modeArg(): array {
		return array(
			'description' => __( 'The Stripe mode.', 'releasecart' ),
			'type'        => 'string',
			'enum'        => array( 'test', 'live' ),
			'required'    => true,
		);
	}

	/**
	 * A webhook outcome with the mode's status, or 409 while another change runs.
	 *
	 * @since 1.1.0
	 *
	 * @param string              $mode   The mode.
	 * @param StripeWebhookResult $result The outcome.
	 * @return WP_REST_Response|WP_Error
	 */
	private function outcome( string $mode, StripeWebhookResult $result ) {
		if ( StripeWebhookResult::BUSY === $result->state() ) {
			return $this->error( 'releasecart_stripe_busy', (string) $result->message(), 409 );
		}

		return new WP_REST_Response(
			array(
				'webhook' => $result->toArray(),
				'status'  => $this->service->modeStatus( $mode ),
			),
			200
		);
	}

	/**
	 * A 400 for a refused setup action, with a message per field when it names
	 * fields, or a 409 while another change holds the lock.
	 *
	 * @since 1.1.0
	 *
	 * @param StripeSetupException $e The refusal.
	 * @return WP_Error
	 */
	private function refusal( StripeSetupException $e ): WP_Error {
		if ( $e->isBusy() ) {
			return $this->error( 'releasecart_stripe_busy', $e->getMessage(), 409 );
		}

		$fields = $e->fields();

		if ( array() === $fields ) {
			return $this->error( 'releasecart_stripe_setup', $e->getMessage(), 400 );
		}

		return $this->error(
			'releasecart_invalid_params',
			$e->getMessage(),
			400,
			array(
				'errors' => array_values( $fields ),
				'fields' => $fields,
			)
		);
	}
}
