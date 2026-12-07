<?php
/**
 * REST routes for store setup.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\REST;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Core\PageProvisioner;
use DrPlugin\WP\ReleaseCart\Frontend\PageResolver;
use DrPlugin\WP\ReleaseCart\Onboarding\OnboardingState;
use DrPlugin\WP\ReleaseCart\Onboarding\SetupChecklist;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Reads and writes the setup state, and creates the missing store pages.
 *
 * Every route needs the settings capability.
 *
 * @since 1.1.0
 */
final class SetupController extends AbstractRestController {

	/**
	 * The user guide the wizard links to.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	private const GUIDE_URL = 'https://drplugin.com/docs/releasecart';

	/**
	 * The onboarding state.
	 *
	 * @var OnboardingState
	 */
	private OnboardingState $state;

	/**
	 * The setup checklist.
	 *
	 * @var SetupChecklist
	 */
	private SetupChecklist $checklist;

	/**
	 * The store page provisioner.
	 *
	 * @var PageProvisioner
	 */
	private PageProvisioner $pages;

	/**
	 * The storefront page resolver.
	 *
	 * @var PageResolver
	 */
	private PageResolver $resolver;

	/**
	 * Wire the controller.
	 *
	 * @since 1.1.0
	 *
	 * @param OnboardingState $state     The onboarding state.
	 * @param SetupChecklist  $checklist The setup checklist.
	 * @param PageProvisioner $pages     The store page provisioner.
	 * @param PageResolver    $resolver  The storefront page resolver.
	 */
	public function __construct( OnboardingState $state, SetupChecklist $checklist, PageProvisioner $pages, PageResolver $resolver ) {
		$this->state     = $state;
		$this->checklist = $checklist;
		$this->pages     = $pages;
		$this->resolver  = $resolver;
	}

	/**
	 * Register the setup routes.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		register_rest_route(
			self::API_NAMESPACE,
			'/setup',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'settingsPermission' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'settingsPermission' ),
					'args'                => array(
						'step'      => array(
							'description'       => __( 'A wizard step to mark as completed.', 'releasecart' ),
							'type'              => 'string',
							'validate_callback' => array( $this, 'validateStep' ),
						),
						'status'    => array(
							'description' => __( 'The setup status.', 'releasecart' ),
							'type'        => 'string',
							'enum'        => OnboardingState::STATUSES,
						),
						'dismissed' => array(
							'description' => __( 'Whether the setup card on the Dashboard is dismissed.', 'releasecart' ),
							'type'        => 'boolean',
						),
					),
				),
			)
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/setup/pages',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'createPages' ),
					'permission_callback' => array( $this, 'settingsPermission' ),
				),
			)
		);
	}

	/**
	 * Return the setup payload. When every task is done, store setup as completed.
	 *
	 * @since 1.1.0
	 *
	 * @return WP_REST_Response
	 */
	public function show(): WP_REST_Response {
		$tasks = $this->checklist->tasks();

		if ( OnboardingState::COMPLETED !== $this->state->status() && ! in_array( false, array_column( $tasks, 'done' ), true ) ) {
			$this->state->setStatus( OnboardingState::COMPLETED );
		}

		return new WP_REST_Response( $this->payload( $tasks ), 200 );
	}

	/**
	 * Store a completed step, a status or the dismissal, then return the payload.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update( WP_REST_Request $request ) {
		$step      = $request->get_param( 'step' );
		$status    = $request->get_param( 'status' );
		$dismissed = $request->get_param( 'dismissed' );

		if ( null === $step && null === $status && null === $dismissed ) {
			return $this->invalidParams( array( __( 'Send a step, a status or the dismissal.', 'releasecart' ) ) );
		}

		if ( null !== $step ) {
			$this->state->completeStep( (string) $step );
		}

		// Before the dismissal, as pending clears it.
		if ( null !== $status ) {
			$this->state->setStatus( (string) $status );
		}

		if ( null !== $dismissed ) {
			$this->state->setDismissed( (bool) $dismissed );
		}

		return new WP_REST_Response( $this->payload( $this->checklist->tasks() ), 200 );
	}

	/**
	 * Create the missing store pages and wire their slots.
	 *
	 * @since 1.1.0
	 *
	 * @return WP_REST_Response
	 */
	public function createPages(): WP_REST_Response {
		$result = $this->pages->provision();

		return new WP_REST_Response(
			array(
				'created' => (object) $result['created'],
				'wired'   => (object) $result['wired'],
				'pages'   => $this->pageList(),
			),
			200
		);
	}

	/**
	 * Validate a step id.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $value The step id.
	 * @return true|WP_Error
	 */
	public function validateStep( $value ) {
		if ( OnboardingState::isValidStep( $value ) ) {
			return true;
		}

		return new WP_Error(
			'rest_invalid_param',
			__( 'A step id is a lowercase key of at most 64 characters.', 'releasecart' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * The setup payload.
	 *
	 * @since 1.1.0
	 *
	 * @param array<int, array<string, mixed>> $tasks The checklist tasks.
	 * @return array<string, mixed>
	 */
	private function payload( array $tasks ): array {
		return array_merge(
			$this->state->toArray(),
			array(
				'tasks' => $tasks,
				'pages' => $this->pageList(),
				'links' => array(
					'store' => $this->resolver->url( PageResolver::STORE ),
					'guide' => self::GUIDE_URL,
				),
			)
		);
	}

	/**
	 * The store pages with their links.
	 *
	 * @since 1.1.0
	 *
	 * @return array<int, array{key: string, title: string, page_id: int, url: string|null, exists: bool}>
	 */
	private function pageList(): array {
		$list = array();

		foreach ( $this->pages->pages() as $page ) {
			$url = $page['exists'] ? get_permalink( $page['page_id'] ) : false;

			$list[] = array(
				'key'     => $page['key'],
				'title'   => $page['title'],
				'page_id' => $page['page_id'],
				'url'     => is_string( $url ) && '' !== $url ? $url : null,
				'exists'  => $page['exists'],
			);
		}

		return $list;
	}
}
