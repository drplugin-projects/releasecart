<?php
/**
 * The file types a product file may have.
 *
 * @package DrPlugin\WP\ReleaseCart
 */

declare(strict_types=1);

namespace DrPlugin\WP\ReleaseCart\Products\Files;

// Prevent direct file access.
defined( 'ABSPATH' ) || exit;

/**
 * WordPress's upload types plus the ones digital stores sell, checked by content.
 *
 * The extra types apply to ReleaseCart's own upload only. The site's upload list stays as it is.
 *
 * @since 1.2.0
 */
final class FileTypes {

	/**
	 * Extensions that are never accepted, whatever the filter adds.
	 *
	 * @since 1.2.0
	 *
	 * @var array<int, string>
	 */
	public const DENIED = array(
		'php',
		'php3',
		'php4',
		'php5',
		'php6',
		'php7',
		'php8',
		'phtml',
		'pht',
		'phar',
		'phps',
		'cgi',
		'pl',
		'py',
		'sh',
		'asp',
		'asa',
		'aspx',
		'ashx',
		'cer',
		'cfm',
		'jsp',
		'jspx',
		'hta',
		'htaccess',
		'htm',
		'html',
		'xht',
		'xhtml',
		'shtm',
		'shtml',
		'xml',
		'xsl',
		'js',
		'mjs',
		'svg',
		'svgz',
		'swf',
	);

	/**
	 * Types added to WordPress's list: Easy Digital Downloads' additions, and DMG.
	 *
	 * @var array<string, string>
	 */
	private const ADDED = array(
		'zip'  => 'application/zip',
		'epub' => 'application/epub+zip',
		'mobi' => 'application/x-mobipocket-ebook',
		'm4r'  => 'audio/aac',
		'aif'  => 'audio/x-aiff',
		'aiff' => 'audio/x-aiff',
		'psd'  => 'image/photoshop',
		'exe'  => 'application/octet-stream',
		'apk'  => 'application/vnd.android.package-archive',
		'msi'  => 'application/x-ole-storage',
		'csv'  => 'text/csv',
		'dmg'  => 'application/x-apple-diskimage',
	);

	/**
	 * Content types libmagic reports for an added type whose mapped type WordPress would refuse.
	 *
	 * A real installer reads as application/x-msi, a compressed disk image as zlib or bzip2 data.
	 *
	 * @var array<string, array<int, string>>
	 */
	private const LEEWAY = array(
		'psd' => array( 'image/vnd.adobe.photoshop' ),
		'exe' => array( 'application/x-dosexec', 'application/vnd.microsoft.portable-executable' ),
		'msi' => array( 'application/x-msi' ),
		'dmg' => array( 'application/zlib', 'application/x-bzip2' ),
	);

	/**
	 * Longest stored name, in characters.
	 *
	 * @var int
	 */
	private const MAX_NAME = 100;

	/**
	 * Longest stored name, in bytes. Linux disks allow 255 for a name.
	 *
	 * @var int
	 */
	private const MAX_NAME_BYTES = 200;

	/**
	 * The allowed types, keyed like `upload_mimes`.
	 *
	 * Starts from the current user's WordPress list, so a network's Upload file types apply.
	 *
	 * @since 1.2.0
	 *
	 * @return array<string, string> Extensions (`a|b`) to content type.
	 */
	public function allowed(): array {
		$types = get_allowed_mime_types();

		foreach ( self::ADDED as $ext => $type ) {
			if ( ! in_array( $ext, $this->extensionsOf( $types ), true ) ) {
				$types[ $ext ] = $type;
			}
		}

		/**
		 * Filters the file types a product file may have.
		 *
		 * Keys are extensions as in `upload_mimes` (`jpg|jpeg`), values content types.
		 * PHP, HTML, JavaScript, SVG and other script types are removed after this
		 * filter, whatever it returns.
		 *
		 * @since 1.2.0
		 *
		 * @param array<string, string> $types The allowed types.
		 */
		$filtered = apply_filters( 'releasecart_product_file_types', $types );

		return $this->withoutDenied( is_array( $filtered ) ? $filtered : $types );
	}

	/**
	 * Whether the leeway takes a content type libmagic reported for an extension.
	 *
	 * @since 1.2.0
	 *
	 * @param string $ext      The extension, lower case.
	 * @param string $reported The content type libmagic reported.
	 * @return bool
	 */
	public static function acceptsReported( string $ext, string $reported ): bool {
		return in_array( $reported, self::LEEWAY[ $ext ] ?? array(), true );
	}

	/**
	 * Every allowed extension, once each.
	 *
	 * @since 1.2.0
	 *
	 * @return array<int, string>
	 */
	public function extensions(): array {
		return $this->extensionsOf( $this->allowed() );
	}

	/**
	 * Check an uploaded file under the name it will be stored as.
	 *
	 * WordPress's own check runs, with ReleaseCart's list in place for this call only.
	 *
	 * @since 1.2.0
	 *
	 * @param string $path    The uploaded temp file.
	 * @param string $rawName The name the browser sent.
	 * @return array{ext: string, type: string, name: string}|null The stored name and its type, or null when refused.
	 */
	public function check( string $path, string $rawName ): ?array {
		$name    = $this->storedName( $rawName );
		$allowed = $this->allowed();

		// WordPress's last step refuses any type outside upload_mimes.
		$mimes = static fn (): array => $allowed;

		$leeway = static function ( $result, $file, $filename, $unused, $realMime ) use ( $allowed ) {
			unset( $file, $unused );

			if ( ! is_array( $result ) || ! empty( $result['type'] ) || ! is_string( $realMime ) ) {
				return $result;
			}

			$type = wp_check_filetype( (string) $filename, $allowed );
			$ext  = is_string( $type['ext'] ) ? strtolower( $type['ext'] ) : '';

			if ( self::acceptsReported( $ext, $realMime ) ) {
				$result['ext']  = $type['ext'];
				$result['type'] = $type['type'];
			}

			return $result;
		};

		add_filter( 'upload_mimes', $mimes, PHP_INT_MAX );
		add_filter( 'wp_check_filetype_and_ext', $leeway, 10, 5 );

		try {
			$result = wp_check_filetype_and_ext( $path, $name, $allowed );
		} finally {
			remove_filter( 'upload_mimes', $mimes, PHP_INT_MAX );
			remove_filter( 'wp_check_filetype_and_ext', $leeway, 10 );
		}

		if ( empty( $result['ext'] ) || empty( $result['type'] ) ) {
			return null;
		}

		$ext = strtolower( (string) $result['ext'] );

		// A filter on WordPress's check could hand back a denied type.
		if ( in_array( $ext, self::DENIED, true ) ) {
			return null;
		}

		// WordPress names an image by its real type, as the media library does.
		if ( ! empty( $result['proper_filename'] ) ) {
			$name = $this->storedName( (string) $result['proper_filename'] );
		}

		// Such a filter could also pass a name whose own extension is denied.
		if ( in_array( strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ), self::DENIED, true ) ) {
			return null;
		}

		return array(
			'ext'  => $ext,
			'type' => (string) $result['type'],
			'name' => $name,
		);
	}

	/**
	 * The name a file is stored under.
	 *
	 * WordPress's file name rules (an extension alone becomes `unnamed-file.{ext}`),
	 * every run of dots made one, at most 100 characters and 200 bytes cut from the
	 * part before the first dot, and `file` when no name is left.
	 *
	 * @since 1.2.0
	 *
	 * @param string $rawName The name the browser sent.
	 * @return string
	 */
	public function storedName( string $rawName ): string {
		$name = (string) preg_replace( '/\.{2,}/', '.', sanitize_file_name( $rawName ) );
		$name = trim( $name, '.' );
		$dot  = strrpos( $name, '.' );

		if ( '' === $name ) {
			return 'file';
		}

		if ( false === $dot ) {
			return $this->cut( $name, '' );
		}

		$base = substr( $name, 0, $dot );
		$ext  = substr( $name, $dot + 1 );

		return $this->cut( '' === $base ? 'file' : $base, $ext );
	}

	/**
	 * Cut a name to the longest stored name, keeping the extension.
	 *
	 * @since 1.2.0
	 *
	 * @param string $base The name before the extension.
	 * @param string $ext  The extension, or ''.
	 * @return string
	 */
	private function cut( string $base, string $ext ): string {
		$suffix = '' === $ext ? '' : '.' . $ext;
		$chars  = max( 1, self::MAX_NAME - mb_strlen( $suffix, 'UTF-8' ) );
		$bytes  = max( 1, self::MAX_NAME_BYTES - strlen( $suffix ) );

		// Only the part before the first dot is cut. Inner extensions keep the "_" that
		// WordPress adds so a server never runs them, or all go when they do not fit.
		$dot   = strpos( $base, '.' );
		$stem  = false === $dot ? $base : substr( $base, 0, $dot );
		$inner = false === $dot ? '' : substr( $base, $dot );

		// Keep room for one letter of the stem, which can take four bytes.
		if ( mb_strlen( $inner, 'UTF-8' ) >= $chars || strlen( $inner ) + 4 > $bytes ) {
			$inner = '';
		}

		$chars -= mb_strlen( $inner, 'UTF-8' );
		$bytes -= strlen( $inner );

		if ( mb_strlen( $stem, 'UTF-8' ) > $chars ) {
			$stem = mb_substr( $stem, 0, $chars, 'UTF-8' );
		}

		// Disks limit a name in bytes, so letters of three or four bytes need a second cut.
		if ( strlen( $stem ) > $bytes ) {
			$stem = mb_strcut( $stem, 0, $bytes, 'UTF-8' );
		}

		return ( '' === $stem ? 'file' : $stem ) . $inner . $suffix;
	}

	/**
	 * Remove every denied extension from every key.
	 *
	 * @since 1.2.0
	 *
	 * @param array<mixed, mixed> $types The types, keyed like `upload_mimes`.
	 * @return array<string, string>
	 */
	private function withoutDenied( array $types ): array {
		$clean = array();

		foreach ( $types as $key => $type ) {
			if ( ! is_string( $key ) || ! is_string( $type ) || '' === $type ) {
				continue;
			}

			$kept = array();

			foreach ( explode( '|', strtolower( $key ) ) as $ext ) {
				$ext = trim( $ext );

				if ( '' !== $ext && ! in_array( $ext, self::DENIED, true ) ) {
					$kept[] = $ext;
				}
			}

			if ( array() !== $kept ) {
				$clean[ implode( '|', $kept ) ] = $type;
			}
		}

		return $clean;
	}

	/**
	 * The extensions in a type list, once each.
	 *
	 * @since 1.2.0
	 *
	 * @param array<string, string> $types The types, keyed like `upload_mimes`.
	 * @return array<int, string>
	 */
	private function extensionsOf( array $types ): array {
		$extensions = array();

		foreach ( array_keys( $types ) as $key ) {
			foreach ( explode( '|', (string) $key ) as $ext ) {
				$extensions[] = $ext;
			}
		}

		return array_values( array_unique( $extensions ) );
	}
}
