<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/** What a click target is (C24, C26 `kind` column). */
enum ClickKind: int {

	case File = 1;
	case Link = 2;
}

/** The uploads folder as a base URL and a base directory (V33). */
final class UploadsDir {

	public function __construct(
		public readonly string $baseurl,
		public readonly string $basedir
	) {
	}

	/** Never creates the directory (`wp_upload_dir( null, false )`). */
	public static function current(): self {
		$dir = wp_upload_dir( null, false );
		return new self( (string) ( $dir['baseurl'] ?? '' ), (string) ( $dir['basedir'] ?? '' ) );
	}
}

/**
 * A validated click target. Only the factories make one, so a Target in hand is countable:
 * `parse()` for a click that just happened (C24, V33), `from_stored()` for a buffered click at flush time.
 */
final class Target {

	public const MAX_URL = 2048;

	private function __construct(
		public readonly ClickKind $kind,
		public readonly string $url
	) {
	}

	/** The table key (C26): computed here so the flush needs no id lookup. */
	public function hash(): string {
		return md5( $this->url, true );
	}

	/**
	 * C27, the one normalisation: scheme and host lower-cased, fragment dropped; a file also drops the query.
	 * Null when it is not an absolute `scheme://host…` URL or exceeds 2048 bytes. Idempotent.
	 */
	public static function normalise( string $url, ClickKind $kind ): ?string {
		if ( 1 !== preg_match( '#^([A-Za-z][A-Za-z0-9+.-]*)://([^/?\#]*)([^\#]*)#', $url, $m ) || '' === $m[2] ) {
			return null;
		}
		$at        = strrpos( $m[2], '@' );
		$authority = false === $at ? strtolower( $m[2] ) : substr( $m[2], 0, $at + 1 ) . strtolower( substr( $m[2], $at + 1 ) );
		$rest      = $m[3];
		if ( ClickKind::File === $kind ) {
			$rest = explode( '?', $rest, 2 )[0];
		}
		$out = strtolower( $m[1] ) . '://' . $authority . $rest;

		return strlen( $out ) > self::MAX_URL ? null : $out;
	}

	/**
	 * A click from the browser. File: same host as the uploads base URL, path under it, no `.`, `..` or empty
	 * segment, extension allowed, `is_file()` under the uploads directory, no DB query (V33). Link: http(s) to
	 * a host other than the home host. The link-in-post-content rule (V34) is the endpoint's.
	 *
	 * @param string[] $extensions Lower-case, no dot.
	 */
	public static function parse( string $href, UploadsDir $uploads, string $home_host, array $extensions ): ?self {
		return self::file( $href, $uploads, $extensions ) ?? self::link( $href, $home_host );
	}

	/**
	 * A click read back from the buffer, already normalised by `parse()` when it was recorded. No `is_file()`: the
	 * file may be gone by now, the click happened (V37). The kind is not in the field, so it is derived: a URL
	 * with no query under the uploads base URL and an allowed extension is a file, any other http(s) URL a link.
	 *
	 * @param string[] $extensions
	 */
	public static function from_stored( string $url, UploadsDir $uploads, array $extensions ): ?self {
		$link = self::normalise( $url, ClickKind::Link );
		if ( null === $link || $link !== $url || ! self::is_http( $link ) ) {
			return null;
		}
		return self::file_path( $link, $uploads, $extensions ) && ! str_contains( $link, '?' )
			? new self( ClickKind::File, $link )
			: new self( ClickKind::Link, $link );
	}

	/** @param string[] $extensions */
	private static function file( string $href, UploadsDir $uploads, array $extensions ): ?self {
		$url = self::normalise( $href, ClickKind::File );
		if ( null === $url || ! self::is_http( $url ) ) {
			return null;
		}
		$relative = self::file_path( $url, $uploads, $extensions );
		if ( false === $relative || '' === $uploads->basedir || ! is_file( rtrim( $uploads->basedir, '/' ) . '/' . $relative ) ) {
			return null;
		}
		return new self( ClickKind::File, $url );
	}

	private static function link( string $href, string $home_host ): ?self {
		$url = self::normalise( $href, ClickKind::Link );
		if ( null === $url || ! self::is_http( $url ) ) {
			return null;
		}
		$host = self::host( $url );
		return null === $host || $host === strtolower( $home_host ) ? null : new self( ClickKind::Link, $url );
	}

	/**
	 * The path of $url below the uploads folder, decoded; false when $url is not an allowed file path there.
	 *
	 * @param string[] $extensions
	 * @return string|false
	 */
	private static function file_path( string $url, UploadsDir $uploads, array $extensions ): string|false {
		$base = self::normalise( $uploads->baseurl, ClickKind::File );
		if ( null === $base || self::host( $url ) !== self::host( $base ) ) {
			return false;
		}
		$prefix = rtrim( (string) wp_parse_url( $base, PHP_URL_PATH ), '/' ) . '/';
		$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( ! str_starts_with( $path, $prefix ) ) {
			return false;
		}

		$relative = rawurldecode( substr( $path, strlen( $prefix ) ) );
		if ( '' === $relative || str_contains( $relative, "\0" ) || str_contains( $relative, '\\' ) ) {
			return false;
		}
		foreach ( explode( '/', $relative ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return false;
			}
		}
		$extension = strtolower( pathinfo( $relative, PATHINFO_EXTENSION ) );
		return '' !== $extension && in_array( $extension, $extensions, true ) ? $relative : false;
	}

	private static function is_http( string $url ): bool {
		return 1 === preg_match( '#^https?://#', $url );
	}

	private static function host( string $url ): ?string {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return is_string( $host ) && '' !== $host ? strtolower( $host ) : null;
	}
}

/** One accepted click: what, from which post (0 = not a counted single), on which day (C21). */
final class Click {

	public function __construct(
		public readonly Target $target,
		public readonly int $post_id,
		public readonly Day $day
	) {
	}
}
