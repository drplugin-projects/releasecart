<?php
/**
 * One file field of an upload request.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Products\Files;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

/**
 * Reads a `$_FILES` entry and says what PHP made of it.
 *
 * PHP drops every field of a request over post_max_size, so an empty request
 * of that size reads as too large, not as a missing file.
 *
 * @since 1.2.0
 */
final class UploadedFile {

	/**
	 * The file arrived whole.
	 *
	 * @since 1.2.0
	 *
	 * @var string
	 */
	public const OK = 'ok';

	/**
	 * No file was sent, or PHP did not receive it with this request.
	 *
	 * @since 1.2.0
	 *
	 * @var string
	 */
	public const NONE = 'none';

	/**
	 * Over PHP's upload limit.
	 *
	 * @since 1.2.0
	 *
	 * @var string
	 */
	public const TOO_LARGE = 'too_large';

	/**
	 * The upload stopped part way.
	 *
	 * @since 1.2.0
	 *
	 * @var string
	 */
	public const PARTIAL = 'partial';

	/**
	 * The server could not keep the upload.
	 *
	 * @since 1.2.0
	 *
	 * @var string
	 */
	public const FAILED = 'failed';

	/**
	 * Zero bytes.
	 *
	 * @since 1.2.0
	 *
	 * @var string
	 */
	public const EMPTY = 'empty';

	/**
	 * Build a result.
	 *
	 * @since 1.2.0
	 *
	 * @param string               $status One of the status constants.
	 * @param array<string, mixed> $entry  The `$_FILES` entry, or none.
	 */
	private function __construct(
		private readonly string $status,
		private readonly array $entry = array()
	) {
	}

	/**
	 * Read one field of a request.
	 *
	 * @since 1.2.0
	 *
	 * @param array<string, mixed> $files          The request's file params.
	 * @param string               $field          The field name.
	 * @param int                  $contentLength  The request's Content-Length.
	 * @param int                  $postMaxSize    post_max_size in bytes, 0 for no limit.
	 * @param callable             $isUploadedFile Whether PHP received a path with this request.
	 * @return self
	 */
	public static function read( array $files, string $field, int $contentLength, int $postMaxSize, callable $isUploadedFile ): self {
		$entry = $files[ $field ] ?? null;

		if ( ! is_array( $entry ) ) {
			return new self( $postMaxSize > 0 && $contentLength > $postMaxSize ? self::TOO_LARGE : self::NONE );
		}

		$error = $entry['error'] ?? UPLOAD_ERR_OK;

		if ( ! is_int( $error ) && ! is_string( $error ) ) {
			return new self( self::NONE );
		}

		switch ( (int) $error ) {
			case UPLOAD_ERR_OK:
				break;
			case UPLOAD_ERR_INI_SIZE:
			case UPLOAD_ERR_FORM_SIZE:
				return new self( self::TOO_LARGE );
			case UPLOAD_ERR_PARTIAL:
				return new self( self::PARTIAL );
			case UPLOAD_ERR_NO_FILE:
				return new self( self::NONE );
			default:
				return new self( self::FAILED );
		}

		$path = $entry['tmp_name'] ?? null;

		if ( ! is_string( $path ) || '' === $path || ! $isUploadedFile( $path ) ) {
			return new self( self::NONE );
		}

		$size = is_file( $path ) ? (int) filesize( $path ) : 0;

		if ( 0 === $size ) {
			return new self( self::EMPTY, $entry );
		}

		$entry['size'] = $size;

		return new self( self::OK, $entry );
	}

	/**
	 * PHP's own limit for one file: the smaller of upload_max_filesize and post_max_size.
	 *
	 * @since 1.2.0
	 *
	 * @return int Bytes, or 0 when PHP sets no limit.
	 */
	public static function phpLimit(): int {
		$limits = array_filter(
			array(
				wp_convert_hr_to_bytes( (string) ini_get( 'upload_max_filesize' ) ),
				self::postMaxSize(),
			),
			static fn ( int $limit ): bool => $limit > 0
		);

		return array() === $limits ? 0 : (int) min( $limits );
	}

	/**
	 * PHP's post_max_size in bytes.
	 *
	 * @since 1.2.0
	 *
	 * @return int Bytes, or 0 when PHP sets no limit.
	 */
	public static function postMaxSize(): int {
		return max( 0, (int) wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) ) );
	}

	/**
	 * The message for a file over a limit.
	 *
	 * @since 1.2.0
	 *
	 * @param int $limit The limit to name, in bytes.
	 * @return string
	 */
	public static function tooLargeMessage( int $limit ): string {
		return sprintf(
			/* translators: %s: the upload limit, for example 64 MB. */
			__( 'The file is larger than this site accepts (%s). Ask your host to raise the upload limit.', 'releasecart' ),
			(string) size_format( $limit )
		);
	}

	/**
	 * The status.
	 *
	 * @since 1.2.0
	 *
	 * @return string One of the status constants.
	 */
	public function status(): string {
		return $this->status;
	}

	/**
	 * Whether the file arrived whole.
	 *
	 * @since 1.2.0
	 *
	 * @return bool
	 */
	public function ok(): bool {
		return self::OK === $this->status;
	}

	/**
	 * The temp file's path, or ''.
	 *
	 * @since 1.2.0
	 *
	 * @return string
	 */
	public function path(): string {
		return is_string( $this->entry['tmp_name'] ?? null ) ? $this->entry['tmp_name'] : '';
	}

	/**
	 * The name the browser sent, or ''.
	 *
	 * @since 1.2.0
	 *
	 * @return string
	 */
	public function name(): string {
		return is_string( $this->entry['name'] ?? null ) ? $this->entry['name'] : '';
	}

	/**
	 * The size in bytes.
	 *
	 * @since 1.2.0
	 *
	 * @return int
	 */
	public function size(): int {
		return (int) ( $this->entry['size'] ?? 0 );
	}

	/**
	 * The `$_FILES` entry, or an empty array.
	 *
	 * @since 1.2.0
	 *
	 * @return array<string, mixed>
	 */
	public function entry(): array {
		return $this->entry;
	}

	/**
	 * The message for a status other than OK.
	 *
	 * @since 1.2.0
	 *
	 * @param int $limit The limit a size message names, in bytes.
	 * @return string The message, or '' for OK.
	 */
	public function message( int $limit ): string {
		switch ( $this->status ) {
			case self::TOO_LARGE:
				return self::tooLargeMessage( $limit );
			case self::PARTIAL:
				return __( 'The upload did not finish. Please try again.', 'releasecart' );
			case self::FAILED:
				return __( 'The server could not save the upload. Ask your host to check the PHP upload settings.', 'releasecart' );
			case self::EMPTY:
				return __( 'The file is empty.', 'releasecart' );
			case self::NONE:
				return __( 'Choose a file to upload.', 'releasecart' );
		}

		return '';
	}
}
