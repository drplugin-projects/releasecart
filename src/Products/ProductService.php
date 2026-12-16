<?php
/**
 * Product domain service: all product business logic and validation.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Products;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Database\Logger;
use DrPlugin\WP\ReleaseCart\Products\Files\ProductFile;
use DrPlugin\WP\ReleaseCart\Products\Files\ProductFileException;
use DrPlugin\WP\ReleaseCart\Products\Files\ProductFileService;
use Throwable;

/**
 * Product CRUD, validation and business rules.
 *
 * It validates category and tag assignment through {@see TermService}.
 *
 * @since 1.0.0
 */
class ProductService {

	/**
	 * The repository this service reads and writes products through.
	 *
	 * @var ProductRepository
	 */
	private ProductRepository $repository;

	/**
	 * Assigns product categories and tags.
	 *
	 * @var TermService
	 */
	private TermService $terms;

	/**
	 * Records a listener failure after a save, or null to skip the record.
	 *
	 * @var Logger|null
	 */
	private ?Logger $logger;

	/**
	 * The files service, or null to store a sent files list as 1.1.0 did.
	 *
	 * @var ProductFileService|null
	 */
	private ?ProductFileService $files;

	/**
	 * The settings key of a product's download limit, per file and order line.
	 *
	 * @since 1.2.0
	 *
	 * @var string
	 */
	public const SETTING_DOWNLOAD_LIMIT = 'download_limit';

	/**
	 * The settings key of the days a product's files stay available after the order.
	 *
	 * @since 1.2.0
	 *
	 * @var string
	 */
	public const SETTING_DOWNLOAD_EXPIRY_DAYS = 'download_expiry_days';

	/**
	 * The highest download limit a product takes.
	 *
	 * @since 1.2.0
	 *
	 * @var int
	 */
	public const MAX_DOWNLOAD_LIMIT = 1000000;

	/**
	 * The most days a product's files can stay available, about 100 years.
	 *
	 * @since 1.2.0
	 *
	 * @var int
	 */
	public const MAX_DOWNLOAD_EXPIRY_DAYS = 36500;

	/**
	 * Allowed status transitions, keyed by the current status value.
	 *
	 * Archived products return through draft. Identity transitions are allowed.
	 *
	 * @var array<string, array<int, string>>
	 */
	private const STATUS_TRANSITIONS = array(
		'draft'     => array( 'published', 'archived' ),
		'published' => array( 'archived', 'draft' ),
		'archived'  => array( 'draft' ),
	);

	/**
	 * Wire the service with its repository and the term service.
	 *
	 * @since 1.0.0
	 *
	 * @param ProductRepository       $repository Reads and writes products.
	 * @param TermService             $terms      The term service for category/tag assignment.
	 * @param Logger|null             $logger     Records a listener failure after a save.
	 * @param ProductFileService|null $files      Keeps uploads a save does not name. The container always passes it.
	 */
	public function __construct( ProductRepository $repository, TermService $terms, ?Logger $logger = null, ?ProductFileService $files = null ) {
		$this->repository = $repository;
		$this->terms      = $terms;
		$this->logger     = $logger;
		$this->files      = $files;
	}

	/**
	 * Validate and create a product.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $data Product input.
	 * @return Product Persisted product.
	 *
	 * @throws ProductValidationException  If input is invalid.
	 * @throws ProductPersistenceException If a write fails.
	 */
	public function create( array $data ): Product {
		$errors = array();

		$name   = trim( (string) ( $data['name'] ?? '' ) );
		$type   = $this->resolveType( $data['type'] ?? null, $errors );
		$status = $this->resolveStatus( $data['status'] ?? null, $errors );

		if ( '' === $name ) {
			$errors[] = __( 'A product name is required.', 'releasecart' );
		}

		// A bad name/type/status blocks everything downstream, so stop here.
		if ( array() !== $errors ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw ProductValidationException::withErrors( $errors );
		}

		$isLicensed  = (bool) ( $data['is_licensed'] ?? true );
		$slug        = $this->uniqueSlug( $this->slugSource( $data, $name ), null );
		$updateSlug  = $this->resolveUpdateSlug( $data, $isLicensed, null, $errors );
		$prices      = $this->buildPrices( $data['prices'] ?? array(), $errors );
		$priceRows   = $this->priceRows( $data['prices'] ?? array() );
		$settings    = $this->filterSettings( $data['settings'] ?? array(), $prices, null, $priceRows );
		$settings    = $this->checkDownloadSettings( $settings, $errors );
		$bundleItems = ProductType::Bundle === $type
			? $this->buildBundleItems( $data['bundle_items'] ?? array(), null, $errors )
			: array();
		$sentFiles   = is_array( $data['files'] ?? null ) ? $data['files'] : array();
		$files       = $this->filesForCreate( $sentFiles, $errors );

		if ( ProductType::Bundle === $type ) {
			if ( array() !== $sentFiles ) {
				$errors[] = $this->bundleFilesMessage();
			}

			if ( $this->hasDownloadLimits( $settings ) ) {
				$errors[] = $this->bundleLimitsMessage();
			}
		}

		$this->assertPublishable( $status, $isLicensed, $prices, $errors );
		$this->validateTermAssignments( $data, $errors );

		$errors = $this->filterErrors( $errors, $prices, $settings, null, $priceRows );

		if ( array() !== $errors ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw ProductValidationException::withErrors( $errors );
		}

		$product = Product::fromArray(
			array(
				'name'        => $name,
				'slug'        => $slug,
				'status'      => $status->value,
				'type'        => $type->value,
				'overview'    => $data['overview'] ?? null,
				'description' => $data['description'] ?? null,
				'is_licensed' => $isLicensed,
				'update_slug' => $updateSlug,
				'files'       => $files,
				'settings'    => $settings,
			),
			$prices,
			$bundleItems
		);

		$saved = $this->requireProduct( $this->repository->create( $product ) );

		try {
			$this->assignTerms( $saved, $data );
		} catch ( TermPersistenceException $e ) {
			// The product row already landed, so a failed relationship write would
			// otherwise strand a product with a partial or missing taxonomy. Compensate
			// by cascading the just-created product away, then report a generic product
			// persistence failure. The term exception's internal detail (the relationship
			// table name) is discarded here and never reaches the controller or client.
			$this->repository->delete( (int) $saved->id() );

			throw new ProductPersistenceException( 'The product could not be saved with its categories and tags.' );
		}

		$this->announceSaved( $saved, $prices, $priceRows, null );

		return $saved;
	}

	/**
	 * Validate and update a product.
	 *
	 * @since 1.0.0
	 *
	 * @param int                  $id   Product id.
	 * @param array<string, mixed> $data Partial product input.
	 * @return Product Persisted product.
	 *
	 * @throws ProductNotFoundException    If the product does not exist.
	 * @throws ProductValidationException  If input is invalid.
	 * @throws ProductPersistenceException If a write fails.
	 */
	public function update( int $id, array $data ): Product {
		$existing = $this->repository->find( $id );

		if ( null === $existing ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw ProductNotFoundException::forId( $id );
		}

		$errors = array();
		$status = $this->resolveTransition( $existing->status(), $data, $errors );

		// An invalid or forbidden transition is fatal on its own; stop before edits.
		if ( array() !== $errors ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw ProductValidationException::withErrors( $errors );
		}

		$name = array_key_exists( 'name', $data ) ? trim( (string) $data['name'] ) : $existing->name();
		if ( '' === $name ) {
			$errors[] = __( 'A product name cannot be empty.', 'releasecart' );
		}

		$type       = $this->resolveType( $data['type'] ?? $existing->type()->value, $errors );
		$isLicensed = array_key_exists( 'is_licensed', $data ) ? (bool) $data['is_licensed'] : $existing->isLicensed();

		$slug = ( isset( $data['slug'] ) && '' !== trim( (string) $data['slug'] ) )
			? $this->uniqueSlug( (string) $data['slug'], $id )
			: $existing->slug();

		// An unlicensed product carries no update slug, so de-licensing clears any
		// existing one even when the request omits update_slug. A dead slug would
		// otherwise linger as a stale /update-check routing key.
		if ( ! $isLicensed ) {
			$updateSlug = null;
		} elseif ( array_key_exists( 'update_slug', $data ) ) {
			$updateSlug = $this->resolveUpdateSlug( $data, $isLicensed, $id, $errors );
		} else {
			$updateSlug = $existing->updateSlug();
		}

		$prices = array_key_exists( 'prices', $data )
			? $this->buildPrices( $data['prices'], $errors )
			: $existing->prices();

		$priceRows    = array_key_exists( 'prices', $data ) ? $this->priceRows( $data['prices'] ) : array();
		$settingsSent = array_key_exists( 'settings', $data );
		$settings     = $this->filterSettings(
			$settingsSent ? $data['settings'] : $existing->settings(),
			$prices,
			$existing,
			$priceRows
		);

		// Values stored before 1.2.0 are not checked again on a save that does not send them.
		if ( $settingsSent ) {
			$settings = $this->checkDownloadSettings( $settings, $errors );
		}

		$this->checkBundleFiles( $type, $existing, $data, $settings, $errors );

		$bundleItems = $this->resolveBundleItems( $type, $data, $existing, $errors );

		$this->assertPublishable( $status, $isLicensed, $prices, $errors );
		$this->validateTermAssignments( $data, $errors );

		$errors = $this->filterErrors( $errors, $prices, $settings, $existing, $priceRows );

		if ( array() !== $errors ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw ProductValidationException::withErrors( $errors );
		}

		$product = Product::fromArray(
			array(
				'id'          => $id,
				'name'        => $name,
				'slug'        => $slug,
				'status'      => $status->value,
				'type'        => $type->value,
				'overview'    => array_key_exists( 'overview', $data ) ? $data['overview'] : $existing->overview(),
				'description' => array_key_exists( 'description', $data ) ? $data['description'] : $existing->description(),
				'is_licensed' => $isLicensed,
				'update_slug' => $updateSlug,
				'files'       => $existing->files(),
				'settings'    => $settings,
				'created_at'  => $existing->createdAt(),
			),
			$prices,
			$bundleItems
		);

		$filesSent    = array_key_exists( 'files', $data );
		$becomeBundle = ProductType::Bundle === $type && ! $existing->isBundle();
		$write        = function () use ( $id, $product, $data, $filesSent, $becomeBundle ): void {
			// Worked out before any write, so a refused list saves nothing.
			$files = $filesSent ? $this->filesForSave( $id, is_array( $data['files'] ) ? $data['files'] : array() ) : null;

			// An upload may have landed since the checks above read the product.
			if ( $becomeBundle && null !== $this->files && array() !== ( $this->repository->findFresh( $id )?->files() ?? array() ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
				throw ProductValidationException::withErrors( array( $this->becomeBundleMessage() ) );
			}

			$this->repository->update( $product );

			if ( null !== $files ) {
				$this->repository->updateFiles( $id, $files );
			}
		};

		if ( ( $filesSent || $becomeBundle ) && null !== $this->files ) {
			$this->files->locked( $id, $write );
		} else {
			$write();
		}

		$saved = $this->requireProduct( $id );

		// Announce before the term write: the tiers are stored even if that write fails.
		$this->announceSaved( $saved, array_key_exists( 'prices', $data ) ? $prices : array(), $priceRows, $existing );

		try {
			$this->assignTerms( $saved, $data );
		} catch ( TermPersistenceException $e ) {
			// A relationship write failed after the product columns were updated. Map it
			// to a generic product persistence failure so the controller returns a generic
			// 500 and the term exception's internal table detail never reaches the client.
			throw new ProductPersistenceException( 'The product could not be saved with its categories and tags.' );
		}

		return $saved;
	}

	/**
	 * Delete a product, failing loudly if it does not exist.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id The product id to delete.
	 * @return void
	 *
	 * @throws ProductNotFoundException When no product has the given id. A database fault,
	 *                                  or a files lock held too long, throws ProductPersistenceException.
	 */
	public function delete( int $id ): void {
		$existing = $this->repository->find( $id );

		if ( null === $existing ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw ProductNotFoundException::forId( $id );
		}

		if ( null === $this->files ) {
			$this->repository->delete( $id );
		} else {
			// Under the files lock, on the list as stored now, so an upload that just
			// landed is deleted too. Called here, not on the action: a listener that
			// throws stops the ones after it.
			$this->files->locked(
				$id,
				function () use ( $id, $existing ): void {
					$fresh = $this->repository->findFresh( $id ) ?? $existing;

					$this->repository->delete( $id );
					$this->files?->deleteAllFor( $fresh );
				}
			);
		}

		try {
			/**
			 * Fires after a product and its price tiers are deleted.
			 *
			 * An extension that stores its own data per product or tier drops it
			 * here. A listener that throws is logged and the delete still succeeds.
			 *
			 * @since 1.0.0
			 *
			 * @param Product $product The product as it was before the delete.
			 */
			do_action( 'releasecart_product_deleted', $existing );
		} catch ( Throwable $failure ) {
			$this->logListenerFailure( 'releasecart_product_deleted', $id, $failure );
		}
	}

	/**
	 * Load a product by id, or null when it does not exist.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id The product id.
	 * @return Product|null The product, or null.
	 */
	public function get( int $id ): ?Product {
		return $this->repository->find( $id );
	}

	/**
	 * Load a product by slug, or null when none carries it.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug The product slug.
	 * @return Product|null The product, or null.
	 */
	public function getBySlug( string $slug ): ?Product {
		return $this->repository->findBySlug( $slug );
	}

	/**
	 * List products for a collection view (delegates to the repository query).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args Query args (status, search, paging, ordering).
	 * @return array<int, Product> The matching products.
	 */
	public function list( array $args ): array {
		return $this->repository->query( $args );
	}

	/**
	 * Count products matching a collection query (for pagination).
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args Query args (status, search).
	 * @return int The total matching product count.
	 */
	public function count( array $args ): int {
		return $this->repository->countQuery( $args );
	}

	/**
	 * Resolve a product type value, recording an error for an unknown type.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed              $value  The raw type value (or null for the default).
	 * @param array<int, string> $errors Error accumulator, appended to by reference.
	 * @return ProductType The resolved type (defaults to digital when omitted).
	 */
	private function resolveType( $value, array &$errors ): ProductType {
		if ( null === $value ) {
			return ProductType::Digital;
		}

		$type = ProductType::tryFrom( (string) $value );

		if ( null === $type ) {
			/* translators: %s: the submitted product type value. */
			$errors[] = sprintf( __( '"%s" is not a valid product type.', 'releasecart' ), (string) $value );

			return ProductType::Digital;
		}

		return $type;
	}

	/**
	 * Resolve a product status value, recording an error for an unknown status.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed              $value  The raw status value (or null for the default).
	 * @param array<int, string> $errors Error accumulator, appended to by reference.
	 * @return ProductStatus The resolved status (defaults to draft when omitted).
	 */
	private function resolveStatus( $value, array &$errors ): ProductStatus {
		if ( null === $value ) {
			return ProductStatus::Draft;
		}

		$status = ProductStatus::tryFrom( (string) $value );

		if ( null === $status ) {
			/* translators: %s: the submitted product status value. */
			$errors[] = sprintf( __( '"%s" is not a valid product status.', 'releasecart' ), (string) $value );

			return ProductStatus::Draft;
		}

		return $status;
	}

	/**
	 * Resolve the target status for an update, enforcing the transition rules.
	 *
	 * @since 1.0.0
	 *
	 * @param ProductStatus        $current The product's current status.
	 * @param array<string, mixed> $data  The update input.
	 * @param array<int, string>   $errors  Error accumulator, appended to by reference.
	 * @return ProductStatus The target status (current when unchanged or invalid).
	 */
	private function resolveTransition( ProductStatus $current, array $data, array &$errors ): ProductStatus {
		if ( ! array_key_exists( 'status', $data ) ) {
			return $current;
		}

		$target = ProductStatus::tryFrom( (string) $data['status'] );

		if ( null === $target ) {
			/* translators: %s: the submitted product status value. */
			$errors[] = sprintf( __( '"%s" is not a valid product status.', 'releasecart' ), (string) $data['status'] );

			return $current;
		}

		if ( ! $this->canTransition( $current, $target ) ) {
			/* translators: 1: the current product status, 2: the requested product status. */
			$errors[] = sprintf( __( 'Cannot change product status from "%1$s" to "%2$s".', 'releasecart' ), $current->value, $target->value );

			return $current;
		}

		return $target;
	}

	/**
	 * Whether a status transition is permitted (identity transitions always are).
	 *
	 * @since 1.0.0
	 *
	 * @param ProductStatus $from The current status.
	 * @param ProductStatus $to   The requested status.
	 * @return bool True when the transition is allowed.
	 */
	private function canTransition( ProductStatus $from, ProductStatus $to ): bool {
		if ( $from === $to ) {
			return true;
		}

		return in_array( $to->value, self::STATUS_TRANSITIONS[ $from->value ] ?? array(), true );
	}

	/**
	 * The source string a slug is generated from: an explicit slug when supplied,
	 * otherwise the product name.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $data The product input.
	 * @param string               $name The resolved product name.
	 * @return string The slug source.
	 */
	private function slugSource( array $data, string $name ): string {
		return ( isset( $data['slug'] ) && '' !== trim( (string) $data['slug'] ) )
			? (string) $data['slug']
			: $name;
	}

	/**
	 * Generate a slug unique across products, suffixing WP-style on collision
	 * (`base`, `base-2`, `base-3`, ...).
	 *
	 * @since 1.0.0
	 *
	 * @param string   $source   The string to slugify.
	 * @param int|null $exceptId A product id to exclude from the collision check.
	 * @return string The unique slug.
	 */
	private function uniqueSlug( string $source, ?int $exceptId ): string {
		$base = sanitize_title( $source );

		if ( '' === $base ) {
			$base = 'product';
		}

		$candidate = $base;
		$suffix    = 1;

		while ( $this->repository->slugExists( $candidate, $exceptId ) ) {
			++$suffix;
			$candidate = $base . '-' . $suffix;
		}

		return $candidate;
	}

	/**
	 * Resolve a unique update slug for a licensed product.
	 *
	 * A collision is an error because this is an exact update route key.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $data       The product input.
	 * @param bool                 $isLicensed Whether the product is licensed.
	 * @param int|null             $exceptId   A product id to exclude from the check.
	 * @param array<int, string>   $errors     Error accumulator, appended by reference.
	 * @return string|null The resolved update slug, or null.
	 */
	private function resolveUpdateSlug( array $data, bool $isLicensed, ?int $exceptId, array &$errors ): ?string {
		if ( ! $isLicensed || ! isset( $data['update_slug'] ) || '' === trim( (string) $data['update_slug'] ) ) {
			return null;
		}

		$candidate = sanitize_title( (string) $data['update_slug'] );

		if ( '' !== $candidate && $this->repository->updateSlugExists( $candidate, $exceptId ) ) {
			/* translators: %s: the submitted update slug value. */
			$errors[] = sprintf( __( 'The update slug "%s" is already in use by another product.', 'releasecart' ), $candidate );

			return null;
		}

		return '' === $candidate ? null : $candidate;
	}

	/**
	 * Build price objects and collect validation errors.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed              $pricesData The raw prices input (expected: a list of arrays).
	 * @param array<int, string> $errors     Error accumulator, appended by reference.
	 * @return array<int, ProductPrice> The built price tiers.
	 */
	private function buildPrices( $pricesData, array &$errors ): array {
		if ( ! is_array( $pricesData ) ) {
			return array();
		}

		$prices = array();

		foreach ( $pricesData as $priceData ) {
			if ( ! is_array( $priceData ) ) {
				$errors[] = __( 'Each price must be provided as an object.', 'releasecart' );
				continue;
			}

			try {
				$price = ProductPrice::fromArray( $priceData );
			} catch ( ProductException $e ) {
				$errors[] = $e->getMessage();
				continue;
			}

			// Gate the license length here, on the write path only, so a day count
			// can never go back into the strtotime-string column (the corruption an
			// older build caused) while legacy freeform rows stay saveable. Hydration does
			// not run this, so an existing row still loads.
			$lengthError = ProductPrice::licenseLengthError( $price->licenseLength() );

			if ( null !== $lengthError ) {
				$errors[] = $lengthError;
				continue;
			}

			$prices[] = $price;
		}

		return $prices;
	}

	/**
	 * The price rows of a save as sent.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $pricesData The raw prices input.
	 * @return array<int|string, mixed> The rows, or an empty list when prices is not a list.
	 */
	private function priceRows( $pricesData ): array {
		return is_array( $pricesData ) ? $pricesData : array();
	}

	/**
	 * Fire the saved action, so an extension can store its own data per tier.
	 *
	 * A listener failure is logged. The save has landed, so it must not look
	 * like a failed save to the caller.
	 *
	 * @since 1.0.0
	 *
	 * @param Product                  $saved     The stored product.
	 * @param array<int, ProductPrice> $prices    The tiers as built from the input, or none when no prices were sent.
	 * @param array<int|string, mixed> $priceRows The price rows as sent.
	 * @param Product|null             $previous  The product before the save, or null on create.
	 * @return void
	 */
	private function announceSaved( Product $saved, array $prices, array $priceRows, ?Product $previous ): void {
		$tiers = $this->pairTiers( $saved, $prices, array_values( $priceRows ), $previous );

		try {
			/**
			 * Fires after a product and its price tiers are stored.
			 *
			 * Each entry of `$tiers` pairs a stored tier with the input row it was
			 * saved from, in input order, so a listener can store data for keys
			 * core does not use. Tiers the save did not send are not listed;
			 * read `$product->prices()` for every stored tier. A listener that
			 * throws is logged and the save still succeeds.
			 *
			 * @since 1.0.0
			 *
			 * @param Product                                                             $product  The stored product.
			 * @param array<int, array{price: ProductPrice, input: array<string, mixed>}> $tiers    Stored tiers with their input rows.
			 * @param Product|null                                                        $previous The product before the save, or null on create.
			 */
			do_action( 'releasecart_product_saved', $saved, $tiers, $previous );
		} catch ( Throwable $failure ) {
			$this->logListenerFailure( 'releasecart_product_saved', (int) $saved->id(), $failure );
		}
	}

	/**
	 * Log a listener that threw after a write had already landed.
	 *
	 * @since 1.0.0
	 *
	 * @param string    $hook      The action that ran.
	 * @param int       $productId The product it ran for.
	 * @param Throwable $failure   What the listener threw.
	 * @return void
	 */
	private function logListenerFailure( string $hook, int $productId, Throwable $failure ): void {
		$this->logger?->log(
			'error',
			sprintf( 'A %s listener failed for product %d: %s', $hook, $productId, $failure->getMessage() ),
			array(),
			'product',
			$productId
		);
	}

	/**
	 * Pair each stored tier with the input row it was saved from.
	 *
	 * The stored product lists tiers by sort order. A row that kept an existing
	 * tier pairs by id. Every other row was inserted in input order, so new
	 * tiers pair by ascending id.
	 *
	 * @since 1.0.0
	 *
	 * @param Product                  $saved    The stored product.
	 * @param array<int, ProductPrice> $prices   The tiers as built from the input.
	 * @param array<int, mixed>        $rows     The input rows, in the order of `$prices`.
	 * @param Product|null             $previous The product before the save, or null on create.
	 * @return array<int, array{price: ProductPrice, input: array<string, mixed>}> The pairs, in input order.
	 */
	private function pairTiers( Product $saved, array $prices, array $rows, ?Product $previous ): array {
		$previousIds = array();

		foreach ( null === $previous ? array() : $previous->prices() as $price ) {
			$previousIds[] = $price->id();
		}

		$stored = array();

		foreach ( $saved->prices() as $price ) {
			$stored[ (int) $price->id() ] = $price;
		}

		$newIds = array_values( array_diff( array_keys( $stored ), $previousIds ) );
		sort( $newIds );

		$pairs = array();

		foreach ( $prices as $index => $price ) {
			$id = $price->id();

			if ( null !== $id && in_array( $id, $previousIds, true ) ) {
				$match = $stored[ $id ] ?? null;
			} else {
				$newId = array_shift( $newIds );
				$match = null === $newId ? null : $stored[ $newId ];
			}

			$row = $rows[ $index ] ?? array();

			if ( null !== $match && is_array( $row ) ) {
				$pairs[] = array(
					'price' => $match,
					'input' => $row,
				);
			}
		}

		return $pairs;
	}

	/**
	 * Resolve the settings blob of a save through the extension filter.
	 *
	 * Core keeps keys it does not own as they arrive.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed                    $settingsData The submitted or stored settings.
	 * @param array<int, ProductPrice> $prices       The price tiers of this save.
	 * @param Product|null             $existing     The stored product, or null on create.
	 * @param array<int|string, mixed> $priceRows    The price rows as sent.
	 * @return array<string, mixed> The settings to store.
	 */
	private function filterSettings( $settingsData, array $prices, ?Product $existing, array $priceRows ): array {
		$settings = is_array( $settingsData ) ? $settingsData : array();

		/**
		 * Filters a product's settings before they are validated and stored.
		 *
		 * Runs on every save except a create with a bad name, type or status, or
		 * an update with a bad status change. An update that sends no settings
		 * passes the stored ones, so an extension can keep its keys in step with
		 * the tiers.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed>     $settings  The settings to store.
		 * @param array<int, ProductPrice> $prices    The price tiers of this save.
		 * @param Product|null             $existing  The stored product, or null on create.
		 * @param array<int|string, mixed> $priceRows The price rows as sent, keys core does not
		 *                                            use included. Empty when the save sends no prices.
		 */
		$filtered = apply_filters( 'releasecart_product_settings_before_save', $settings, $prices, $existing, $priceRows );

		return is_array( $filtered ) ? $filtered : $settings;
	}

	/**
	 * Add extension validation errors to the errors of a save.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string>       $errors    Core's errors so far.
	 * @param array<int, ProductPrice> $prices    The price tiers of this save.
	 * @param array<string, mixed>     $settings  The filtered settings of this save.
	 * @param Product|null             $existing  The stored product, or null on create.
	 * @param array<int|string, mixed> $priceRows The price rows as sent.
	 * @return array<int, string> Every error. Any error aborts the save.
	 */
	private function filterErrors( array $errors, array $prices, array $settings, ?Product $existing, array $priceRows ): array {
		/**
		 * Filters the validation errors of a product save.
		 *
		 * Any error aborts the save, and the REST response lists it with core's
		 * own errors. A string adds itself. A WP_Error, in the list or returned,
		 * adds its non-blank messages, so an empty one adds nothing. Blank
		 * strings and null entries are ignored. Any other entry, or a return
		 * that is neither a list nor a WP_Error, refuses the save with a generic
		 * message.
		 *
		 * @since 1.0.0
		 *
		 * @param array<int, string>       $errors    The errors found so far.
		 * @param array<int, ProductPrice> $prices    The price tiers of this save.
		 * @param array<string, mixed>     $settings  The settings to store.
		 * @param Product|null             $existing  The stored product, or null on create.
		 * @param array<int|string, mixed> $priceRows The price rows as sent, keys core does not
		 *                                            use included. Empty when the save sends no prices.
		 */
		$filtered = apply_filters( 'releasecart_product_validation_errors', $errors, $prices, $settings, $existing, $priceRows );

		// A non-array return keeps core's errors. Anything but a WP_Error refuses the save.
		if ( ! is_array( $filtered ) ) {
			$filtered = array_merge( $errors, array( $filtered instanceof \WP_Error ? $filtered : false ) );
		}

		$merged  = array();
		$refused = false;

		foreach ( $filtered as $error ) {
			$messages = $error instanceof \WP_Error ? $error->get_error_messages() : array( $error );

			foreach ( $messages as $message ) {
				if ( is_string( $message ) ) {
					if ( '' !== trim( $message ) ) {
						$merged[] = $message;
					}
				} elseif ( null !== $message ) {
					$refused = true;
				}
			}
		}

		if ( $refused ) {
			$merged[] = __( 'An extension refused this product.', 'releasecart' );
		}

		// A filter can add errors, never remove core's, repeats included.
		$counts = array_count_values( $merged );

		foreach ( $errors as $error ) {
			if ( ( $counts[ $error ] ?? 0 ) > 0 ) {
				--$counts[ $error ];
			} else {
				$merged[] = $error;
			}
		}

		return $merged;
	}

	/**
	 * Build bundle items and collect validation errors.
	 *
	 * Children must be published, non-bundle products and unique.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed              $itemsData The raw bundle-items input (list of arrays).
	 * @param int|null           $ownId     The bundle's own id (for self-reference guarding), or null on create.
	 * @param array<int, string> $errors    Error accumulator, appended by reference.
	 * @return array<int, BundleItem> The validated bundle items.
	 */
	private function buildBundleItems( $itemsData, ?int $ownId, array &$errors ): array {
		if ( ! is_array( $itemsData ) ) {
			return array();
		}

		$items   = array();
		$seenIds = array();

		foreach ( $itemsData as $itemData ) {
			if ( ! is_array( $itemData ) ) {
				$errors[] = __( 'Each bundle item must be provided as an object.', 'releasecart' );
				continue;
			}

			try {
				$item = BundleItem::fromArray( $itemData );
			} catch ( ProductException $e ) {
				$errors[] = $e->getMessage();
				continue;
			}

			$childId = $item->childProductId();

			// A repeated child would violate the bundle_items composite key on insert,
			// so catch it in validation before any row is written.
			if ( in_array( $childId, $seenIds, true ) ) {
				/* translators: %d: the product id. */
				$errors[] = sprintf( __( 'Bundle contains product #%d more than once.', 'releasecart' ), $childId );
				continue;
			}

			$seenIds[] = $childId;

			$this->validateBundleChild( $item, $ownId, $errors );
			$items[] = $item;
		}

		return $items;
	}

	/**
	 * Validate a single bundle child against the composition rules.
	 *
	 * @since 1.0.0
	 *
	 * @param BundleItem         $item   The bundle item to validate.
	 * @param int|null           $ownId  The bundle's own id, or null on create.
	 * @param array<int, string> $errors Error accumulator, appended by reference.
	 * @return void
	 */
	private function validateBundleChild( BundleItem $item, ?int $ownId, array &$errors ): void {
		// A bundle can never contain itself, including the request that turns a
		// product into a bundle (where the child would still read as digital).
		if ( null !== $ownId && $item->childProductId() === $ownId ) {
			$errors[] = __( 'A bundle cannot contain itself.', 'releasecart' );

			return;
		}

		$child = $this->repository->find( $item->childProductId() );

		if ( null === $child ) {
			/* translators: %d: the child product id. */
			$errors[] = sprintf( __( 'Bundle child product %d does not exist.', 'releasecart' ), $item->childProductId() );

			return;
		}

		if ( $child->isBundle() ) {
			/* translators: %d: the child product id. */
			$errors[] = sprintf( __( 'Bundle child product %d is itself a bundle; bundles cannot be nested.', 'releasecart' ), $item->childProductId() );
		}

		if ( ProductStatus::Published !== $child->status() ) {
			/* translators: %d: the child product id. */
			$errors[] = sprintf( __( 'Bundle child product %d must be published to be included in a bundle.', 'releasecart' ), $item->childProductId() );
		}
	}

	/**
	 * Resolve the bundle composition for an update: bundle types keep or replace
	 * their items; non-bundle types always have an empty composition.
	 *
	 * @since 1.0.0
	 *
	 * @param ProductType          $type     The resolved product type.
	 * @param array<string, mixed> $data   The update input.
	 * @param Product              $existing The current product.
	 * @param array<int, string>   $errors   Error accumulator, appended by reference.
	 * @return array<int, BundleItem> The resolved bundle items.
	 */
	private function resolveBundleItems( ProductType $type, array $data, Product $existing, array &$errors ): array {
		if ( ProductType::Bundle !== $type ) {
			return array();
		}

		if ( array_key_exists( 'bundle_items', $data ) ) {
			return $this->buildBundleItems( $data['bundle_items'], $existing->id(), $errors );
		}

		return $existing->bundleItems();
	}

	/**
	 * Enforce the publish invariant: a licensed product cannot be published without
	 * at least one active price tier.
	 *
	 * @since 1.0.0
	 *
	 * @param ProductStatus            $status     The target status.
	 * @param bool                     $isLicensed Whether the product is licensed.
	 * @param array<int, ProductPrice> $prices     The product's price tiers.
	 * @param array<int, string>       $errors     Error accumulator, appended by reference.
	 * @return void
	 */
	private function assertPublishable( ProductStatus $status, bool $isLicensed, array $prices, array &$errors ): void {
		if ( ProductStatus::Published !== $status || ! $isLicensed ) {
			return;
		}

		foreach ( $prices as $price ) {
			if ( $price->isActive() ) {
				return;
			}
		}

		$errors[] = __( 'A licensed product must have at least one active price before it can be published.', 'releasecart' );
	}

	/**
	 * Validate named category and tag IDs before a write.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $data   The product input.
	 * @param array<int, string>   $errors Error accumulator, appended by reference.
	 * @return void
	 */
	private function validateTermAssignments( array $data, array &$errors ): void {
		if ( array_key_exists( 'categories', $data ) ) {
			foreach ( $this->terms->validateAssignable( $this->termIdList( $data['categories'] ), ProductTaxonomy::Category ) as $error ) {
				$errors[] = $error;
			}
		}

		if ( array_key_exists( 'tags', $data ) ) {
			foreach ( $this->terms->validateAssignable( $this->termIdList( $data['tags'] ), ProductTaxonomy::Tag ) as $error ) {
				$errors[] = $error;
			}
		}
	}

	/**
	 * Apply named category and tag assignments after saving.
	 *
	 * An empty list clears its taxonomy.
	 *
	 * @since 1.0.0
	 *
	 * @param Product              $product The persisted, reloaded product.
	 * @param array<string, mixed> $data    The product input.
	 * @return void
	 */
	private function assignTerms( Product $product, array $data ): void {
		if ( array_key_exists( 'categories', $data ) ) {
			$this->terms->setProductTerms( $product, ProductTaxonomy::Category, $this->termIdList( $data['categories'] ) );
		}

		if ( array_key_exists( 'tags', $data ) ) {
			$this->terms->setProductTerms( $product, ProductTaxonomy::Tag, $this->termIdList( $data['tags'] ) );
		}
	}

	/**
	 * Normalize a raw taxonomy input value into a de-duplicated list of positive-ish
	 * integer term ids. A non-array value (or absent input) yields an empty list.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value The raw term-id input (expected: a list of ids).
	 * @return array<int, int> The normalized term ids.
	 */
	private function termIdList( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		return array_values( array_unique( array_map( 'intval', $value ) ) );
	}

	/**
	 * The files list of a new product.
	 *
	 * @since 1.2.0
	 *
	 * @param array<int|string, mixed> $sent   The entries the create sent.
	 * @param array<int, string>       $errors Error accumulator, appended by reference.
	 * @return array<int, array<string, mixed>>
	 *
	 * @throws ProductException When an entry is not a valid storage reference.
	 */
	private function filesForCreate( array $sent, array &$errors ): array {
		if ( null === $this->files ) {
			return $sent;
		}

		try {
			$files = $this->files->forCreate( $sent );
		} catch ( ProductFileException $e ) {
			$errors[] = $e->getMessage();

			return array();
		}

		return array_map( static fn ( ProductFile $file ): array => $file->toArray(), $files );
	}

	/**
	 * The files list a save stores. Runs under the files lock when there is a files service.
	 *
	 * @since 1.2.0
	 *
	 * @param int                      $id   The product id.
	 * @param array<int|string, mixed> $sent The entries the save sent.
	 * @return array<int, array<string, mixed>>
	 *
	 * @throws ProductNotFoundException   When the product was deleted meanwhile.
	 * @throws ProductValidationException When the list repeats a pointer. An entry that is
	 *                                    not a valid storage reference throws ProductException.
	 */
	private function filesForSave( int $id, array $sent ): array {
		if ( null === $this->files ) {
			$files = ProductFile::listFromArray( $sent );
		} else {
			$stored = $this->repository->findFresh( $id );

			if ( null === $stored ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
				throw ProductNotFoundException::forId( $id );
			}

			try {
				$files = $this->files->reconcile( $id, $this->files->entries( $stored ), $sent );
			} catch ( ProductFileException $e ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
				throw ProductValidationException::withErrors( array( $e->getMessage() ) );
			}
		}

		return array_map( static fn ( ProductFile $file ): array => $file->toArray(), $files );
	}

	/**
	 * Check the download limit and expiry: a whole number from 1 to the cap, blank for none.
	 *
	 * @since 1.2.0
	 *
	 * @param array<string, mixed> $settings The settings of the save.
	 * @param array<int, string>   $errors   Error accumulator, appended by reference.
	 * @return array<string, mixed> The settings with blank values dropped and numbers as integers.
	 */
	private function checkDownloadSettings( array $settings, array &$errors ): array {
		$caps = array(
			self::SETTING_DOWNLOAD_LIMIT       => self::MAX_DOWNLOAD_LIMIT,
			self::SETTING_DOWNLOAD_EXPIRY_DAYS => self::MAX_DOWNLOAD_EXPIRY_DAYS,
		);

		foreach ( $caps as $key => $cap ) {
			if ( ! array_key_exists( $key, $settings ) ) {
				continue;
			}

			$value = $settings[ $key ];

			if ( null === $value || ( is_string( $value ) && '' === trim( $value ) ) ) {
				unset( $settings[ $key ] );
				continue;
			}

			$number = null;

			if ( is_int( $value ) ) {
				$number = $value;
			} elseif ( is_string( $value ) && 1 === preg_match( '/^\d+$/', trim( $value ) ) ) {
				$number = (int) trim( $value );
			}

			if ( null === $number || $number < 1 || $number > $cap ) {
				$errors[] = $this->downloadSettingMessage( $key );
				continue;
			}

			$settings[ $key ] = $number;
		}

		return $settings;
	}

	/**
	 * The refusal for a bad download limit or expiry.
	 *
	 * @since 1.2.0
	 *
	 * @param string $key One of the two settings keys.
	 * @return string
	 */
	private function downloadSettingMessage( string $key ): string {
		if ( self::SETTING_DOWNLOAD_LIMIT === $key ) {
			return sprintf(
				/* translators: %s: the highest download limit, a formatted number. */
				__( 'The download limit must be a whole number from 1 to %s. Leave it blank for no limit.', 'releasecart' ),
				number_format_i18n( self::MAX_DOWNLOAD_LIMIT )
			);
		}

		return sprintf(
			/* translators: %s: the most days, a formatted number. */
			__( 'The download expiry must be a whole number of days from 1 to %s. Leave it blank for no expiry.', 'releasecart' ),
			number_format_i18n( self::MAX_DOWNLOAD_EXPIRY_DAYS )
		);
	}

	/**
	 * Whether settings carry a download limit or expiry.
	 *
	 * @since 1.2.0
	 *
	 * @param array<string, mixed> $settings The settings.
	 * @return bool
	 */
	private function hasDownloadLimits( array $settings ): bool {
		foreach ( array( self::SETTING_DOWNLOAD_LIMIT, self::SETTING_DOWNLOAD_EXPIRY_DAYS ) as $key ) {
			if ( isset( $settings[ $key ] ) && '' !== $settings[ $key ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Refuse a save that gives a bundle files or limits of its own.
	 *
	 * A bundle delivers the files of the products in it. One saved before 1.2.0 with
	 * files keeps them while the save sends them back unchanged.
	 *
	 * @since 1.2.0
	 *
	 * @param ProductType          $type     The type after the save.
	 * @param Product              $existing The stored product.
	 * @param array<string, mixed> $data     The save's input.
	 * @param array<string, mixed> $settings The settings after the save.
	 * @param array<int, string>   $errors   Error accumulator, appended by reference.
	 * @return void
	 */
	private function checkBundleFiles( ProductType $type, Product $existing, array $data, array $settings, array &$errors ): void {
		if ( ProductType::Bundle !== $type ) {
			return;
		}

		$addsFiles = array_key_exists( 'files', $data ) && $this->sendsNewFiles( $existing, $data['files'] );

		if ( ! $existing->isBundle() ) {
			if ( array() !== $existing->files() || $addsFiles || $this->hasDownloadLimits( $settings ) ) {
				$errors[] = $this->becomeBundleMessage();
			}

			return;
		}

		if ( $addsFiles ) {
			$errors[] = $this->bundleFilesMessage();
		}

		if ( array_key_exists( 'settings', $data ) && $this->hasDownloadLimits( $settings ) ) {
			$errors[] = $this->bundleLimitsMessage();
		}
	}

	/**
	 * Whether a sent list names an entry the product does not have, by id or by pointer.
	 *
	 * @since 1.2.0
	 *
	 * @param Product $existing The stored product.
	 * @param mixed   $sent     The sent list.
	 * @return bool
	 */
	private function sendsNewFiles( Product $existing, $sent ): bool {
		if ( ! is_array( $sent ) ) {
			return false;
		}

		$stored = ProductFile::listFromArray( $existing->files() );

		foreach ( $sent as $entry ) {
			if ( ! is_array( $entry ) ) {
				return true;
			}

			$matched = false;

			foreach ( $stored as $file ) {
				$id = $entry['id'] ?? null;

				if ( is_string( $id ) && '' !== $id ) {
					$matched = $file->id() === $id;
				} else {
					try {
						$matched = $file->samePointer( ProductFile::fromArray( $entry ) );
					} catch ( ProductException ) {
						return true;
					}
				}

				if ( $matched ) {
					break;
				}
			}

			if ( ! $matched && $this->wouldAddFile( $entry ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an entry that matches nothing stored would be taken as a new file.
	 *
	 * The files service drops an id without a pointer, and any product's upload key.
	 *
	 * @since 1.2.0
	 *
	 * @param array<string, mixed> $entry The sent entry.
	 * @return bool
	 */
	private function wouldAddFile( array $entry ): bool {
		if ( ! empty( $entry['id'] ) && ( empty( $entry['provider'] ) || empty( $entry['key'] ) ) ) {
			return false;
		}

		try {
			return ! ProductFile::fromArray( $entry )->isUploadKey();
		} catch ( ProductException ) {
			return true;
		}
	}

	/**
	 * The message for a product with files or limits that a save would make a bundle.
	 *
	 * @since 1.2.0
	 *
	 * @return string
	 */
	private function becomeBundleMessage(): string {
		return __( 'Remove this product\'s files and download limits before you make it a bundle.', 'releasecart' );
	}

	/**
	 * The message for a bundle given files of its own.
	 *
	 * @since 1.2.0
	 *
	 * @return string
	 */
	private function bundleFilesMessage(): string {
		return __( 'A bundle delivers the files of the products in it, so it takes no files of its own.', 'releasecart' );
	}

	/**
	 * The message for a bundle given a download limit or expiry.
	 *
	 * @since 1.2.0
	 *
	 * @return string
	 */
	private function bundleLimitsMessage(): string {
		return __( 'A bundle takes no download limit or expiry. Set them on the products in it.', 'releasecart' );
	}

	/**
	 * Reload a product by id after a write, failing loudly if it vanished.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id The product id.
	 * @return Product The reloaded product.
	 *
	 * @throws ProductNotFoundException When the product cannot be reloaded.
	 */
	private function requireProduct( int $id ): Product {
		$product = $this->repository->find( $id );

		if ( null === $product ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw ProductNotFoundException::forId( $id );
		}

		return $product;
	}
}
