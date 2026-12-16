<?php
/**
 * REST controller for a product's downloadable files.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\REST;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Products\Files\ProductFile;
use DrPlugin\WP\ReleaseCart\Products\Files\ProductFileException;
use DrPlugin\WP\ReleaseCart\Products\Files\ProductFileNotFoundException;
use DrPlugin\WP\ReleaseCart\Products\Files\ProductFileService;
use DrPlugin\WP\ReleaseCart\Products\Files\UploadedFile;
use DrPlugin\WP\ReleaseCart\Products\ProductNotFoundException;
use DrPlugin\WP\ReleaseCart\Products\ProductPersistenceException;
use DrPlugin\WP\ReleaseCart\Storage\StorageException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Upload, replace and remove a product's files.
 *
 * Each route moves the stored file at once. Labels and order are saved with the product.
 *
 * @since 1.2.0
 */
final class ProductFilesController extends AbstractRestController {

	/**
	 * Tells whether PHP received a temp file with this request.
	 *
	 * @var callable(string): bool
	 */
	private $isUploadedFile;

	/**
	 * Set the files service.
	 *
	 * @since 1.2.0
	 *
	 * @param ProductFileService $files          The files service.
	 * @param callable|null      $isUploadedFile Upload check; defaults to is_uploaded_file().
	 */
	public function __construct( private readonly ProductFileService $files, ?callable $isUploadedFile = null ) {
		$this->isUploadedFile = $isUploadedFile ?? static function ( string $path ): bool {
			// The WordPress test suite cannot make a real upload. Core's REST
			// attachments controller skips the check there too.
			if ( defined( 'DIR_TESTDATA' ) && DIR_TESTDATA ) {
				return is_file( $path );
			}

			return is_uploaded_file( $path );
		};
	}

	/**
	 * Register the collection and single-file routes.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function registerRoutes(): void {
		register_rest_route(
			self::API_NAMESPACE,
			'/products/(?P<id>\d+)/files',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'managePermission' ),
					'args'                => array_merge(
						$this->idArgs(),
						array(
							'label' => array(
								'description'       => __( 'The link text buyers see. Empty shows the file name.', 'releasecart' ),
								'type'              => 'string',
								'sanitize_callback' => 'sanitize_text_field',
								'validate_callback' => 'rest_validate_request_arg',
							),
						)
					),
				),
			)
		);

		register_rest_route(
			self::API_NAMESPACE,
			'/products/(?P<id>\d+)/files/(?P<file_id>[0-9a-f]{32})',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'replace' ),
					'permission_callback' => array( $this, 'managePermission' ),
					'args'                => $this->itemArgs(),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'managePermission' ),
					'args'                => $this->itemArgs(),
				),
			)
		);
	}

	/**
	 * Store an upload and add it to the product.
	 *
	 * @since 1.2.0
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return WP_REST_Response|WP_Error 201 with the entry and the list, or an error envelope.
	 */
	public function create( WP_REST_Request $request ) {
		try {
			$result = $this->files->add(
				(int) $request->get_param( 'id' ),
				$this->upload( $request ),
				(string) $request->get_param( 'label' )
			);
		} catch ( ProductNotFoundException | ProductFileNotFoundException | ProductFileException | ProductPersistenceException | StorageException $e ) {
			return $this->toErrorResponse( $e );
		}

		return new WP_REST_Response( $this->present( $result['file'], $result['files'] ), 201 );
	}

	/**
	 * Store an upload in place of a file, keeping its id, label and place.
	 *
	 * @since 1.2.0
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return WP_REST_Response|WP_Error The entry and the list, or an error envelope.
	 */
	public function replace( WP_REST_Request $request ) {
		try {
			$result = $this->files->replace(
				(int) $request->get_param( 'id' ),
				(string) $request->get_param( 'file_id' ),
				$this->upload( $request )
			);
		} catch ( ProductNotFoundException | ProductFileNotFoundException | ProductFileException | ProductPersistenceException | StorageException $e ) {
			return $this->toErrorResponse( $e );
		}

		return new WP_REST_Response( $this->present( $result['file'], $result['files'] ), 200 );
	}

	/**
	 * Remove a file from the product.
	 *
	 * @since 1.2.0
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return WP_REST_Response|WP_Error The list left, or an error envelope.
	 */
	public function delete( WP_REST_Request $request ) {
		try {
			$files = $this->files->remove( (int) $request->get_param( 'id' ), (string) $request->get_param( 'file_id' ) );
		} catch ( ProductNotFoundException | ProductFileNotFoundException | ProductPersistenceException $e ) {
			return $this->toErrorResponse( $e, __( 'The file could not be removed. Please try again.', 'releasecart' ) );
		}

		return new WP_REST_Response(
			array(
				'deleted' => true,
				'files'   => array_map( array( self::class, 'presentFile' ), $files ),
			),
			200
		);
	}

	/**
	 * One file as the REST API shows it: the stored entry and its file name.
	 *
	 * @since 1.2.0
	 *
	 * @param ProductFile $file The entry.
	 * @return array{id: string, provider: string, key: string, label: string, size: int|null, name: string}
	 */
	public static function presentFile( ProductFile $file ): array {
		return $file->toArray() + array( 'name' => $file->name() );
	}

	/**
	 * The upload in the `file` field.
	 *
	 * @since 1.2.0
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return UploadedFile
	 */
	private function upload( WP_REST_Request $request ): UploadedFile {
		return UploadedFile::read(
			$request->get_file_params(),
			'file',
			(int) $request->get_header( 'content_length' ),
			UploadedFile::postMaxSize(),
			$this->isUploadedFile
		);
	}

	/**
	 * The entry and the whole list.
	 *
	 * @since 1.2.0
	 *
	 * @param ProductFile             $file  The entry the route changed.
	 * @param array<int, ProductFile> $files The whole list.
	 * @return array<string, mixed>
	 */
	private function present( ProductFile $file, array $files ): array {
		return array(
			'file'  => self::presentFile( $file ),
			'files' => array_map( array( self::class, 'presentFile' ), $files ),
		);
	}

	/**
	 * Map a failure to its envelope. Storage and database details stay out of it.
	 *
	 * @since 1.2.0
	 *
	 * @param \Throwable $e       The failure.
	 * @param string     $message The message for any other failure, or '' for the save message.
	 * @return WP_Error
	 */
	private function toErrorResponse( \Throwable $e, string $message = '' ): WP_Error {
		if ( $e instanceof ProductNotFoundException || $e instanceof ProductFileNotFoundException ) {
			return $this->notFound();
		}

		if ( $e instanceof ProductFileException ) {
			return $this->invalidParams( array( $e->getMessage() ) );
		}

		if ( $e instanceof StorageException && $e->isFilesystemUnavailable() ) {
			return $this->error( 'releasecart_filesystem_unavailable', __( 'WordPress cannot write files directly on this site, so the file cannot be stored. Ask your host to allow direct file writes for WordPress.', 'releasecart' ), 500 );
		}

		return $this->serverError( '' !== $message ? $message : __( 'The file could not be saved. Please try again.', 'releasecart' ) );
	}

	/**
	 * The `{id}` path argument.
	 *
	 * @since 1.2.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function idArgs(): array {
		return array(
			'id' => array(
				'description'       => __( 'Unique product identifier.', 'releasecart' ),
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * The `{id}` and `{file_id}` path arguments.
	 *
	 * @since 1.2.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function itemArgs(): array {
		return array_merge(
			$this->idArgs(),
			array(
				'file_id' => array(
					'description'       => __( 'The file id.', 'releasecart' ),
					'type'              => 'string',
					'required'          => true,
					'pattern'           => '^[0-9a-f]{32}$',
					'sanitize_callback' => 'sanitize_key',
					'validate_callback' => 'rest_validate_request_arg',
				),
			)
		);
	}
}
