<?php
/**
 * One downloadable file of a product.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Products\Files;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

use DrPlugin\WP\ReleaseCart\Products\ProductException;

/**
 * A product file entry: a stable id, a storage pointer, a label and the size.
 *
 * The id outlives a replaced file, so download links stay valid.
 *
 * @since 1.2.0
 */
final class ProductFile {

	/**
	 * Build an entry. Use fromArray() for input that is not checked yet.
	 *
	 * @since 1.2.0
	 *
	 * @param string   $id       32 lowercase hex characters.
	 * @param string   $provider The storage provider id.
	 * @param string   $key      The provider-scoped key.
	 * @param string   $label    The link text, or '' for the file name.
	 * @param int|null $size     The size in bytes, or null when not known.
	 */
	private function __construct(
		private readonly string $id,
		private readonly string $provider,
		private readonly string $key,
		private readonly string $label,
		private readonly ?int $size
	) {
	}

	/**
	 * Build an entry from a stored or sent array.
	 *
	 * An entry stored before 1.2.0 has no id, so it reads one from its pointer.
	 *
	 * @since 1.2.0
	 *
	 * @param array<string, mixed> $data The entry fields.
	 * @return self
	 *
	 * @throws ProductException When the provider or key is missing, or the key is a path.
	 */
	public static function fromArray( array $data ): self {
		$provider = isset( $data['provider'] ) && is_scalar( $data['provider'] ) ? (string) $data['provider'] : '';
		$key      = isset( $data['key'] ) && is_scalar( $data['key'] ) ? (string) $data['key'] : '';

		if ( '' === $provider || '' === $key ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new ProductException( __( 'A product file reference requires both a provider and a key.', 'releasecart' ) );
		}

		if ( 1 === preg_match( '#^([a-zA-Z]:[\\\\/]|[\\\\/])#', $key ) || str_contains( $key, '..' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
			throw new ProductException( __( 'A product file key must be a storage key, not a raw or absolute path.', 'releasecart' ) );
		}

		$id = isset( $data['id'] ) && is_string( $data['id'] ) ? $data['id'] : '';

		if ( 1 !== preg_match( '/^[0-9a-f]{32}\z/', $id ) ) {
			$id = substr( hash( 'sha256', $provider . '|' . $key ), 0, 32 );
		}

		return new self(
			$id,
			$provider,
			$key,
			isset( $data['label'] ) && is_scalar( $data['label'] ) ? (string) $data['label'] : '',
			self::readSize( $data['size'] ?? null )
		);
	}

	/**
	 * Build every entry of a list.
	 *
	 * @since 1.2.0
	 *
	 * @param array<int|string, mixed> $files The entries.
	 * @return array<int, self>
	 *
	 * @throws ProductException When an entry is not an array, or fromArray() refuses it.
	 */
	public static function listFromArray( array $files ): array {
		$list = array();

		foreach ( $files as $file ) {
			if ( ! is_array( $file ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output here; escaped where printed.
				throw new ProductException( __( 'A product file must be a storage reference array, not a raw path.', 'releasecart' ) );
			}

			$list[] = self::fromArray( $file );
		}

		return $list;
	}

	/**
	 * Make a new id for an upload.
	 *
	 * @since 1.2.0
	 *
	 * @return string 32 lowercase hex characters.
	 */
	public static function newId(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * The stable id.
	 *
	 * @since 1.2.0
	 *
	 * @return string
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * The storage provider id.
	 *
	 * @since 1.2.0
	 *
	 * @return string
	 */
	public function provider(): string {
		return $this->provider;
	}

	/**
	 * The provider-scoped key.
	 *
	 * @since 1.2.0
	 *
	 * @return string
	 */
	public function key(): string {
		return $this->key;
	}

	/**
	 * The link text, or '' when the file name is shown.
	 *
	 * @since 1.2.0
	 *
	 * @return string
	 */
	public function label(): string {
		return $this->label;
	}

	/**
	 * The size in bytes, or null for an entry stored before 1.2.0.
	 *
	 * @since 1.2.0
	 *
	 * @return int|null
	 */
	public function size(): ?int {
		return $this->size;
	}

	/**
	 * The stored file's name, which the download uses.
	 *
	 * @since 1.2.0
	 *
	 * @return string
	 */
	public function name(): string {
		return basename( $this->normalizedKey() );
	}

	/**
	 * The token a download link names since 1.2.0. A replacement keeps it.
	 *
	 * @since 1.2.0
	 *
	 * @return string 64 hex characters.
	 */
	public function grantToken(): string {
		return hash( 'sha256', 'file|' . $this->id );
	}

	/**
	 * The token links signed before 1.2.0 name. It follows the stored object.
	 *
	 * @since 1.2.0
	 *
	 * @return string 64 hex characters.
	 */
	public function pointerToken(): string {
		return hash( 'sha256', $this->provider . '|' . $this->key );
	}

	/**
	 * Whether the key is under the product's own `{id}/files/` prefix.
	 *
	 * Only the upload route makes such keys, in local storage, so only those objects are deleted.
	 *
	 * @since 1.2.0
	 *
	 * @param int $productId The product id.
	 * @return bool
	 */
	public function isOwnedBy( int $productId ): bool {
		return 'local' === $this->provider && str_starts_with( $this->foldedKey(), $productId . '/files/' );
	}

	/**
	 * Whether the key is under any product's own `{id}/files/` prefix.
	 *
	 * Only the upload route makes such keys, so a save never takes one as a new pointer.
	 *
	 * @since 1.2.0
	 *
	 * @return bool
	 */
	public function isUploadKey(): bool {
		return 1 === preg_match( '#^\d+/files/#', $this->foldedKey() );
	}

	/**
	 * Whether another entry names the same stored object.
	 *
	 * Keys compare without case, since a case-insensitive disk opens one file under both.
	 *
	 * @since 1.2.0
	 *
	 * @param self $other The other entry.
	 * @return bool
	 */
	public function samePointer( self $other ): bool {
		return $this->provider === $other->provider && $this->foldedKey() === $other->foldedKey();
	}

	/**
	 * A copy with another label.
	 *
	 * @since 1.2.0
	 *
	 * @param string $label The new label.
	 * @return self
	 */
	public function withLabel( string $label ): self {
		return new self( $this->id, $this->provider, $this->key, $label, $this->size );
	}

	/**
	 * A copy that points at a new stored object, with the same id and label.
	 *
	 * @since 1.2.0
	 *
	 * @param string   $provider The storage provider id.
	 * @param string   $key      The provider-scoped key.
	 * @param int|null $size     The size in bytes.
	 * @return self
	 */
	public function withObject( string $provider, string $key, ?int $size ): self {
		return new self( $this->id, $provider, $key, $this->label, $size );
	}

	/**
	 * A copy with another id, for an entry a save adds.
	 *
	 * @since 1.2.0
	 *
	 * @param string $id 32 lowercase hex characters.
	 * @return self
	 */
	public function withId( string $id ): self {
		return new self( $id, $this->provider, $this->key, $this->label, $this->size );
	}

	/**
	 * The stored shape.
	 *
	 * @since 1.2.0
	 *
	 * @return array{id: string, provider: string, key: string, label: string, size: int|null}
	 */
	public function toArray(): array {
		return array(
			'id'       => $this->id,
			'provider' => $this->provider,
			'key'      => $this->key,
			'label'    => $this->label,
			'size'     => $this->size,
		);
	}

	/**
	 * The key as the filesystem resolves it: forward slashes, no empty or "." segments.
	 *
	 * So `5//files/x` and `./5/files/x` compare as `5/files/x`.
	 *
	 * @since 1.2.0
	 *
	 * @return string
	 */
	private function normalizedKey(): string {
		$segments = array_filter(
			explode( '/', str_replace( '\\', '/', $this->key ) ),
			static fn ( string $segment ): bool => '' !== $segment && '.' !== $segment
		);

		return implode( '/', $segments );
	}

	/**
	 * The normalized key in lower case, for comparisons.
	 *
	 * @since 1.2.0
	 *
	 * @return string
	 */
	private function foldedKey(): string {
		return mb_strtolower( $this->normalizedKey(), 'UTF-8' );
	}

	/**
	 * Read a size in bytes.
	 *
	 * @since 1.2.0
	 *
	 * @param mixed $value The stored value.
	 * @return int|null The size, or null when it is not a whole number of 0 or more.
	 */
	private static function readSize( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}

		if ( is_string( $value ) && 1 === preg_match( '/^\d+\z/', $value ) ) {
			return (int) $value;
		}

		return null;
	}
}
