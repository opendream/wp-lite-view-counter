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
 * `parse()` for a click that just happened (C24, V33), `named()` for a URL a theme asks about (I.clicks_read),
 * `stored()` for a buffered click at flush time.
 *
 * The URL is in its one stored form (C27): a file is its canonical URL under the uploads base, a link is its
 * browser serialisation (V42). Both are printable ASCII by construction, so no stored URL can fail a flush
 * batch on charset (V12).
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
	 * A click from the browser. File: the uploads base host and port, path under it, no `.`, `..` or empty
	 * segment, extension allowed, `is_file()` under the uploads directory, no DB query (V33). Link: http(s) to
	 * a host other than the home host. The link-in-post-content rule (V34) is the endpoint's.
	 *
	 * @param string[] $extensions Lower-case, no dot.
	 */
	public static function parse( string $href, UploadsDir $uploads, string $home_host, array $extensions ): ?self {
		$url = BrowserUrl::parse( $href );
		if ( null === $url ) {
			return null;
		}
		$file = self::file( $url, $uploads, $extensions );
		if ( null !== $file && '' !== $uploads->basedir && is_file( rtrim( $uploads->basedir, '/' ) . '/' . $file[1] ) ) {
			return $file[0];
		}
		return strtolower( $url->host ) === strtolower( $home_host ) ? null : self::of( ClickKind::Link, $url->href() );
	}

	/**
	 * The one target a URL names (I.clicks_read): a file under the uploads base with an allowed extension, whether
	 * or not it still exists, else a link.
	 *
	 * @param string[] $extensions
	 */
	public static function named( string $href, UploadsDir $uploads, array $extensions ): ?self {
		$url = BrowserUrl::parse( $href );
		return null === $url ? null : ( self::file( $url, $uploads, $extensions )[0] ?? self::of( ClickKind::Link, $url->href() ) );
	}

	/**
	 * A click read back from the buffer, whose kind was decided when it was recorded (the field prefix, I.redis).
	 * Only checks that the URL is already in its stored form (C27). No uploads dir, no extension list, no
	 * `is_file()`: the file may be gone by now, the click happened (V37).
	 */
	public static function stored( ClickKind $kind, string $url ): ?self {
		$parsed = BrowserUrl::parse( $url );
		if ( null === $parsed || $parsed->href() !== $url ) {
			return null;
		}
		return ClickKind::File === $kind && ( null !== $parsed->query || '' !== $parsed->userinfo ) ? null : self::of( $kind, $url );
	}

	/**
	 * True when a content href, resolved against the post permalink (V42), names this target in its stored form:
	 * the same canonical file URL, or the same link (V34).
	 *
	 * @param string[] $extensions
	 */
	public function is_named_by( string $href, BrowserUrl $base, UploadsDir $uploads, array $extensions ): bool {
		$url = BrowserUrl::parse( $href, $base );
		if ( null === $url ) {
			return false;
		}
		$stored = ClickKind::File === $this->kind ? ( self::file( $url, $uploads, $extensions )[0] ?? null )?->url : $url->href();
		return $stored === $this->url;
	}

	/**
	 * The canonical file URL (C27) and the decoded path below the uploads folder; null when `$url` is not an
	 * allowed file path there. Canonical: the base URL's scheme, host and port, its path, then each segment of the
	 * relative path decoded and `rawurlencode`d, so every spelling of one file is one target. Userinfo, or a port
	 * other than the base port, is not the file.
	 *
	 * @param string[] $extensions
	 * @return array{0: self, 1: string}|null
	 */
	private static function file( BrowserUrl $url, UploadsDir $uploads, array $extensions ): ?array {
		$base = BrowserUrl::parse( $uploads->baseurl );
		if ( null === $base || '' !== $url->userinfo || $url->host !== $base->host || $url->port !== $base->port ) {
			return null;
		}
		$prefix = rtrim( $base->path(), '/' ) . '/';
		if ( ! str_starts_with( $url->path(), $prefix ) ) {
			return null;
		}

		$relative = rawurldecode( substr( $url->path(), strlen( $prefix ) ) );
		if ( '' === $relative || str_contains( $relative, "\0" ) || str_contains( $relative, '\\' ) ) {
			return null;
		}
		$segments = explode( '/', $relative );
		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return null;
			}
		}
		$extension = strtolower( pathinfo( $relative, PATHINFO_EXTENSION ) );
		if ( '' === $extension || ! in_array( $extension, $extensions, true ) ) {
			return null;
		}
		$target = self::of( ClickKind::File, $base->origin() . $prefix . implode( '/', array_map( 'rawurlencode', $segments ) ) );

		return null === $target ? null : array( $target, $relative );
	}

	private static function of( ClickKind $kind, string $url ): ?self {
		return strlen( $url ) > self::MAX_URL ? null : new self( $kind, $url );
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
