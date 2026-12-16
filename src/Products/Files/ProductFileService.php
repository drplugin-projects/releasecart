<?php
/**
 * Adds, replaces and removes a product's files.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Products\Files;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Database\AdvisoryLock;
use DrPlugin\WP\ReleaseCart\Database\AdvisoryLockException;
use DrPlugin\WP\ReleaseCart\Database\Logger;
use DrPlugin\WP\ReleaseCart\Products\Product;
use DrPlugin\WP\ReleaseCart\Products\ProductException;
use DrPlugin\WP\ReleaseCart\Products\ProductNotFoundException;
use DrPlugin\WP\ReleaseCart\Products\ProductPersistenceException;
use DrPlugin\WP\ReleaseCart\Products\ProductRepository;
use DrPlugin\WP\ReleaseCart\Storage\StorageException;
use DrPlugin\WP\ReleaseCart\Storage\StorageManager;
use DrPlugin\WP\ReleaseCart\Storage\StoredFile;
use Throwable;

/**
 * Adds, replaces and removes product files, and works out the list a product save stores.
 *
 * Each change reads the stored list under a per-product lock and writes the list
 * alone. Only objects under the product's own `{id}/files/` prefix are ever deleted.
 *
 * @since 1.2.0
 */
class ProductFileService {

	/**
	 * The provider new files go to.
	 *
	 * @var string
	 */
	private const PROVIDER = 'local';

	/**
	 * Wire the service.
	 *
	 * @since 1.2.0
	 *
	 * @param ProductRepository $products Product reads and the files write.
	 * @param StorageManager    $storage  Stores and deletes the objects.
	 * @param FileTypes         $types    The type check.
	 * @param AdvisoryLock      $lock     The per-product files lock.
	 * @param Logger|null       $logger   Records an object that could not be deleted.
	 */
	public function __construct(
		private readonly ProductRepository $products,
		private readonly StorageManager $storage,
		private readonly FileTypes $types,
		private readonly AdvisoryLock $lock,
		private readonly ?Logger $logger = null
	) {
	}

	/**
	 * Store an upload and add it to the end of the product's files.
	 *
	 * The copy runs before the lock, so a large file does not hold up a save.
	 *
	 * @since 1.2.0
	 *
	 * @param int          $productId The product id.
	 * @param UploadedFile $upload    The upload.
	 * @param string       $label     The link text, or '' for the file name.
	 * @return array{file: ProductFile, files: array<int, ProductFile>} The new entry and the whole list.
	 *
	 * @throws ProductNotFoundException    When the product does not exist.
	 * @throws ProductFileException        When the upload or the product refuses the file.
	 * @throws ProductPersistenceException When the list cannot be written or the lock is busy.
	 * @throws StorageException            When the file cannot be stored.
	 */
	public function add( int $productId, UploadedFile $upload, string $label = '' ): array {
		$this->refuseBundle( $this->requireProduct( $productId ) );

		$stored = $this->store( $productId, $this->accept( $upload ), $upload );
		$file   = ProductFile::fromArray(
			array(
				'id'       => ProductFile::newId(),
				'provider' => $stored->providerId(),
				'key'      => $stored->key(),
				'label'    => trim( $label ),
				'size'     => $stored->filesize(),
			)
		);

		return $this->lockedOrUnstore(
			$productId,
			$file,
			function () use ( $productId, $file ): array {
				$product = $this->requireFresh( $productId );
				$this->refuseBundle( $product );

				$files   = $this->entries( $product );
				$files[] = $file;

				$this->write( $productId, $files );

				return array(
					'file'  => $file,
					'files' => $files,
				);
			}
		);
	}

	/**
	 * Store an upload in place of a file, keeping its id, label and place.
	 *
	 * @since 1.2.0
	 *
	 * @param int          $productId The product id.
	 * @param string       $fileId    The file id.
	 * @param UploadedFile $upload    The upload.
	 * @return array{file: ProductFile, files: array<int, ProductFile>} The changed entry and the whole list.
	 *
	 * @throws ProductNotFoundException     When the product does not exist.
	 * @throws ProductFileNotFoundException When the product has no such file.
	 * @throws ProductFileException         When the upload or the product refuses the file.
	 * @throws ProductPersistenceException  When the list cannot be written or the lock is busy.
	 * @throws StorageException             When the file cannot be stored.
	 */
	public function replace( int $productId, string $fileId, UploadedFile $upload ): array {
		$product = $this->requireProduct( $productId );

		// An unknown file answers not found before the upload is judged.
		$this->indexOf( $this->entries( $product ), $productId, $fileId );
		$this->refuseBundle( $product );

		$stored = $this->store( $productId, $this->accept( $upload ), $upload );

		return $this->lockedOrUnstore(
			$productId,
			ProductFile::fromArray(
				array(
					'provider' => $stored->providerId(),
					'key'      => $stored->key(),
				)
			),
			function () use ( $productId, $fileId, $stored ): array {
				$product = $this->requireFresh( $productId );
				$this->refuseBundle( $product );

				$files = $this->entries( $product );
				$index = $this->indexOf( $files, $productId, $fileId );
				$old   = $files[ $index ];
				$file  = $old->withObject( $stored->providerId(), $stored->key(), $stored->filesize() );

				$files[ $index ] = $file;

				$this->write( $productId, $files );
				$this->deleteIfUnused( $productId, $old, $files );

				return array(
					'file'  => $file,
					'files' => $files,
				);
			}
		);
	}

	/**
	 * Remove a file from the product, and delete its object when the product owns it.
	 *
	 * @since 1.2.0
	 *
	 * @param int    $productId The product id.
	 * @param string $fileId    The file id.
	 * @return array<int, ProductFile> The list left.
	 *
	 * @throws ProductNotFoundException     When the product does not exist.
	 * @throws ProductFileNotFoundException When the product has no such file.
	 * @throws ProductPersistenceException  When the list cannot be written or the lock is busy.
	 */
	public function remove( int $productId, string $fileId ): array {
		$this->requireProduct( $productId );

		return $this->locked(
			$productId,
			function () use ( $productId, $fileId ): array {
				$files = $this->entries( $this->requireFresh( $productId ) );
				$index = $this->indexOf( $files, $productId, $fileId );
				$old   = $files[ $index ];

				unset( $files[ $index ] );
				$files = array_values( $files );

				$this->write( $productId, $files );
				$this->deleteIfUnused( $productId, $old, $files );

				return $files;
			}
		);
	}

	/**
	 * The files list a product save stores. Call it under the lock, on the list read there.
	 *
	 * A sent entry matched by id, or by pointer when it has no id, takes its label and
	 * place from the request and keeps everything else. Stored entries under the
	 * product's own prefix that the save leaves out stay, after the named ones; other
	 * entries it leaves out are dropped. A sent entry that matches nothing is new: dropped
	 * when it has an id and no pointer, or a key under any product's own prefix; refused
	 * when it repeats another entry's pointer; otherwise taken with a new id. Nothing is
	 * deleted.
	 *
	 * @since 1.2.0
	 *
	 * @param int                      $productId The product id.
	 * @param array<int, ProductFile>  $stored    The stored entries.
	 * @param array<int|string, mixed> $sent      The entries the save sent.
	 * @return array<int, ProductFile>
	 *
	 * @throws ProductException When a new entry is not a valid storage reference, or a
	 *                          ProductFileException when it repeats another entry's pointer.
	 */
	public function reconcile( int $productId, array $stored, array $sent ): array {
		$stored = array_values( $stored );
		$taken  = array();
		$result = array();
		$added  = array();

		foreach ( $sent as $entry ) {
			if ( ! is_array( $entry ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
				throw new ProductException( __( 'A product file must be a storage reference array, not a raw path.', 'releasecart' ) );
			}

			$index = $this->match( $stored, $taken, $entry );

			if ( null !== $index ) {
				$taken[ $index ] = true;
				$file            = $stored[ $index ];
				$result[]        = isset( $entry['label'] ) && is_scalar( $entry['label'] ) ? $file->withLabel( trim( (string) $entry['label'] ) ) : $file;
				continue;
			}

			// An id alone names a file another change removed: nothing to put back.
			if ( ! empty( $entry['id'] ) && ( empty( $entry['provider'] ) || empty( $entry['key'] ) ) ) {
				continue;
			}

			$file = ProductFile::fromArray( $entry );

			// Only the upload route makes keys under a product's own prefix.
			if ( $file->isUploadKey() ) {
				continue;
			}

			$file     = ProductFile::fromArray( array_merge( $file->toArray(), array( 'size' => null ) ) )->withId( ProductFile::newId() );
			$added[]  = count( $result );
			$result[] = $file;
		}

		foreach ( $stored as $index => $file ) {
			if ( ! isset( $taken[ $index ] ) && $file->isOwnedBy( $productId ) ) {
				$result[] = $file;
			}
		}

		$this->refuseRepeats( $result, $added );

		return $result;
	}

	/**
	 * The files list of a new product: each entry with a new id.
	 *
	 * A key under any product's own `{id}/files/` prefix is dropped: the new product's
	 * id is not known yet, and only the upload route makes such keys.
	 *
	 * @since 1.2.0
	 *
	 * @param array<int|string, mixed> $sent The entries the create sent.
	 * @return array<int, ProductFile>
	 *
	 * @throws ProductFileException When an entry repeats another entry's pointer.
	 * @throws ProductException     When an entry is not a valid storage reference.
	 */
	public function forCreate( array $sent ): array {
		$result = array();

		foreach ( ProductFile::listFromArray( $sent ) as $file ) {
			if ( $file->isUploadKey() ) {
				continue;
			}

			$result[] = ProductFile::fromArray( array_merge( $file->toArray(), array( 'size' => null ) ) )->withId( ProductFile::newId() );
		}

		$this->refuseRepeats( $result, array_keys( $result ) );

		return $result;
	}

	/**
	 * Delete the objects of a deleted product that it owned.
	 *
	 * Keys outside the product's own prefix are left alone. A fault is logged.
	 *
	 * @since 1.2.0
	 *
	 * @param Product $product The product as it was before the delete.
	 * @return void
	 */
	public function deleteAllFor( Product $product ): void {
		$productId = (int) $product->id();

		foreach ( $this->entries( $product ) as $file ) {
			if ( $file->isOwnedBy( $productId ) ) {
				$this->deleteObject( $productId, $file );
			}
		}
	}

	/**
	 * Run work under the product's files lock.
	 *
	 * @since 1.2.0
	 *
	 * @template T
	 * @param int           $productId The product id.
	 * @param callable(): T $work      The work.
	 * @return T
	 *
	 * @throws ProductPersistenceException When another change holds the lock too long.
	 */
	public function locked( int $productId, callable $work ) {
		try {
			return $this->lock->withLock( $productId, $work );
		} catch ( AdvisoryLockException ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new ProductPersistenceException( sprintf( 'Another change to the files of product %d is running.', $productId ) );
		}
	}

	/**
	 * The entries of a product.
	 *
	 * @since 1.2.0
	 *
	 * @param Product $product The product.
	 * @return array<int, ProductFile>
	 */
	public function entries( Product $product ): array {
		return array_map( array( ProductFile::class, 'fromArray' ), $product->files() );
	}

	/**
	 * Find the stored entry a sent entry names: by id, or by pointer when it has no id.
	 *
	 * @since 1.2.0
	 *
	 * @param array<int, ProductFile> $stored The stored entries.
	 * @param array<int, bool>        $taken  Stored entries an earlier sent entry matched.
	 * @param array<string, mixed>    $entry  The sent entry.
	 * @return int|null The stored index, or null.
	 */
	private function match( array $stored, array $taken, array $entry ): ?int {
		$id = $entry['id'] ?? null;

		if ( null !== $id && '' !== $id ) {
			foreach ( $stored as $index => $file ) {
				if ( ! isset( $taken[ $index ] ) && is_string( $id ) && $file->id() === $id ) {
					return $index;
				}
			}

			return null;
		}

		try {
			$pointer = ProductFile::fromArray( $entry );
		} catch ( ProductException ) {
			// A malformed entry matches nothing; reconcile() reports it.
			return null;
		}

		foreach ( $stored as $index => $file ) {
			if ( ! isset( $taken[ $index ] ) && $file->samePointer( $pointer ) ) {
				return $index;
			}
		}

		return null;
	}

	/**
	 * Refuse a new entry that repeats another entry's pointer.
	 *
	 * @since 1.2.0
	 *
	 * @param array<int, ProductFile> $files The whole list.
	 * @param array<int, int>         $added The indexes of the new entries.
	 * @return void
	 *
	 * @throws ProductFileException On a repeat.
	 */
	private function refuseRepeats( array $files, array $added ): void {
		foreach ( $added as $index ) {
			foreach ( $files as $other => $file ) {
				if ( $other !== $index && $file->samePointer( $files[ $index ] ) ) {
					/* translators: %s: a file name. */
					$message = sprintf( __( 'The file %s is listed more than once.', 'releasecart' ), $file->name() );

					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
					throw new ProductFileException( $message );
				}
			}
		}
	}

	/**
	 * Check an upload: arrived whole, within the media limit, of an allowed type.
	 *
	 * @since 1.2.0
	 *
	 * @param UploadedFile $upload The upload.
	 * @return string The name to store it under.
	 *
	 * @throws ProductFileException When the upload is refused.
	 */
	private function accept( UploadedFile $upload ): string {
		$limit = (int) wp_max_upload_size();

		if ( ! $upload->ok() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new ProductFileException( $upload->message( $limit ) );
		}

		// PHP may take a file the upload_size_limit filter or a network cap refuses.
		if ( $limit > 0 && $upload->size() > $limit ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new ProductFileException( UploadedFile::tooLargeMessage( $limit ) );
		}

		$checked = $this->types->check( $upload->path(), $upload->name() );

		if ( null === $checked ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new ProductFileException( __( 'This type of file cannot be added to a product.', 'releasecart' ) );
		}

		return $checked['name'];
	}

	/**
	 * Refuse a change that would give a bundle files of its own.
	 *
	 * @since 1.2.0
	 *
	 * @param Product $product The product.
	 * @return void
	 *
	 * @throws ProductFileException For a bundle.
	 */
	private function refuseBundle( Product $product ): void {
		if ( $product->isBundle() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new ProductFileException( __( 'A bundle delivers the files of the products in it, so it takes no files of its own.', 'releasecart' ) );
		}
	}

	/**
	 * Store an upload under a new key of the product's own prefix.
	 *
	 * @since 1.2.0
	 *
	 * @param int          $productId The product id.
	 * @param string       $name      The stored name.
	 * @param UploadedFile $upload    The upload.
	 * @return StoredFile
	 *
	 * @throws StorageException When the file cannot be stored.
	 */
	private function store( int $productId, string $name, UploadedFile $upload ): StoredFile {
		return $this->storage->for( self::PROVIDER )->store( $upload->path(), $this->newKey( $productId, $name ) );
	}

	/**
	 * Run work under the lock, and delete a just-stored object when anything fails.
	 *
	 * @since 1.2.0
	 *
	 * @template T
	 * @param int           $productId The product id.
	 * @param ProductFile   $stored    An entry pointing at the object stored for this change.
	 * @param callable(): T $work      The work.
	 * @return T
	 *
	 * @throws Throwable Whatever the lock or the work throws, after the delete.
	 */
	private function lockedOrUnstore( int $productId, ProductFile $stored, callable $work ) {
		try {
			return $this->locked( $productId, $work );
		} catch ( Throwable $e ) {
			$this->deleteObject( $productId, $stored );

			throw $e;
		}
	}

	/**
	 * Write the list.
	 *
	 * @since 1.2.0
	 *
	 * @param int                     $productId The product id.
	 * @param array<int, ProductFile> $files     The entries.
	 * @return void
	 *
	 * @throws ProductPersistenceException When the write fails.
	 */
	private function write( int $productId, array $files ): void {
		$this->products->updateFiles(
			$productId,
			array_map( static fn ( ProductFile $file ): array => $file->toArray(), $files )
		);
	}

	/**
	 * Delete an entry's object once nothing points at it, when the product owns it.
	 *
	 * @since 1.2.0
	 *
	 * @param int                     $productId The product id.
	 * @param ProductFile             $old       The entry that left the list.
	 * @param array<int, ProductFile> $files     The list as written.
	 * @return void
	 */
	private function deleteIfUnused( int $productId, ProductFile $old, array $files ): void {
		if ( ! $old->isOwnedBy( $productId ) ) {
			return;
		}

		foreach ( $files as $file ) {
			if ( $file->samePointer( $old ) ) {
				return;
			}
		}

		$this->deleteObject( $productId, $old );
	}

	/**
	 * Delete an object. A fault is logged and leaves an orphan.
	 *
	 * @since 1.2.0
	 *
	 * @param int         $productId The product id.
	 * @param ProductFile $file      The entry whose object goes.
	 * @return void
	 */
	private function deleteObject( int $productId, ProductFile $file ): void {
		try {
			$this->storage->for( $file->provider() )->delete( $file->key() );
		} catch ( Throwable $e ) {
			$this->logger?->log(
				'error',
				sprintf( 'Could not delete the stored product file %s: %s', $file->key(), $e->getMessage() ),
				array( 'provider' => $file->provider() ),
				'product',
				$productId
			);
		}
	}

	/**
	 * Find a file's place in the list.
	 *
	 * @since 1.2.0
	 *
	 * @param array<int, ProductFile> $files     The entries.
	 * @param int                     $productId The product id.
	 * @param string                  $fileId    The file id.
	 * @return int The index.
	 *
	 * @throws ProductFileNotFoundException When no entry has the id.
	 */
	private function indexOf( array $files, int $productId, string $fileId ): int {
		foreach ( $files as $index => $file ) {
			if ( hash_equals( $file->id(), $fileId ) ) {
				return $index;
			}
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
		throw ProductFileNotFoundException::forId( $productId, $fileId );
	}

	/**
	 * A new key under the product's own prefix.
	 *
	 * @since 1.2.0
	 *
	 * @param int    $productId The product id.
	 * @param string $name      The stored name.
	 * @return string
	 */
	private function newKey( int $productId, string $name ): string {
		return $productId . '/files/' . bin2hex( random_bytes( 16 ) ) . '/' . $name;
	}

	/**
	 * Fail when the product does not exist.
	 *
	 * @since 1.2.0
	 *
	 * @param int $productId The product id.
	 * @return Product
	 *
	 * @throws ProductNotFoundException When it does not.
	 */
	private function requireProduct( int $productId ): Product {
		$product = $this->products->find( $productId );

		if ( null === $product ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw ProductNotFoundException::forId( $productId );
		}

		return $product;
	}

	/**
	 * Read the product past the cache, under the lock.
	 *
	 * @since 1.2.0
	 *
	 * @param int $productId The product id.
	 * @return Product
	 *
	 * @throws ProductNotFoundException When it was deleted meanwhile.
	 */
	private function requireFresh( int $productId ): Product {
		$product = $this->products->findFresh( $productId );

		if ( null === $product ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw ProductNotFoundException::forId( $productId );
		}

		return $product;
	}
}
