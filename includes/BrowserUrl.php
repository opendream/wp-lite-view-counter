<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * An http(s) URL as a browser reads it from `a.href` (V42): the WHATWG URL parser for the two special schemes
 * `http` and `https`, without the fragment. One serialiser for the click `u` and for every content href, so a
 * real click and the href it came from meet in one form. Idempotent: `parse( $u->href() )->href() === $u->href()`.
 *
 * Beyond WHATWG, `|` in the path is percent-encoded, as Chromium does: encoding a superset of what any browser
 * encodes still meets every browser's `a.href` in the same form. A non-ASCII host needs `idn_to_ascii` (intl);
 * without it such a URL does not parse, so the link is not counted (C25).
 */
final class BrowserUrl {

	private const DEFAULT_PORT = array(
		'http'  => 80,
		'https' => 443,
	);

	private const PATH_SET     = '/[\x00-\x20\x7F-\xFF"#<>?^`{}|]/';
	private const QUERY_SET    = '/[\x00-\x20\x7F-\xFF"#<>\']/';
	private const USERINFO_SET = '/[\x00-\x20\x7F-\xFF"#<>?^`{}|\/:;=@\[\\\\\]]/';
	private const SCHEME       = '/^([A-Za-z][A-Za-z0-9+.\-]*):/';
	private const FORBIDDEN    = '/[\x00-\x20\x7F#%\/:<>?@\[\\\\\]^|]/';

	/** @param string[] $path Segments, already percent-encoded; the path is `/` + them joined by `/`. */
	private function __construct(
		public readonly string $scheme,
		public readonly string $userinfo,
		public readonly string $host,
		public readonly ?int $port,
		private readonly array $path,
		public readonly ?string $query
	) {
	}

	/** Null when `$href` is not an http(s) URL, alone or resolved against `$base`. */
	public static function parse( string $href, ?self $base = null ): ?self {
		$href = self::clean( $href );
		if ( 1 === preg_match( self::SCHEME, $href, $m ) ) {
			$scheme = strtolower( $m[1] );
			$rest   = substr( $href, strlen( $m[0] ) );
			if ( ! isset( self::DEFAULT_PORT[ $scheme ] ) ) {
				return null;
			}
			if ( null === $base || $base->scheme !== $scheme ) {
				return self::authority( $scheme, ltrim( $rest, '/\\' ) );
			}
			return self::relative( $rest, $base );
		}
		return null === $base ? null : self::relative( $href, $base );
	}

	/**
	 * True when `$href` resolved against this URL takes this URL's path or query, as `a.pdf`, `../x`, `?q`, `#x`
	 * and `http:x` against an `http` URL do. False when only the scheme, userinfo, host and port could count:
	 * an absolute, protocol-relative or root-relative href, or one that does not parse.
	 */
	public function lends_path_to( string $href ): bool {
		$href = self::clean( $href );
		if ( 1 === preg_match( self::SCHEME, $href, $m ) ) {
			if ( strtolower( $m[1] ) !== $this->scheme ) {
				return false;
			}
			$href = substr( $href, strlen( $m[0] ) );
		}
		$first = $href[0] ?? '';
		return '/' !== $first && '\\' !== $first;
	}

	/** The URL without its fragment. */
	public function href(): string {
		return $this->scheme . '://' . ( '' === $this->userinfo ? '' : $this->userinfo . '@' ) . $this->host
			. ( null === $this->port ? '' : ':' . $this->port ) . $this->path()
			. ( null === $this->query ? '' : '?' . $this->query );
	}

	/** Scheme, host and port: `https://example.com:8080`. */
	public function origin(): string {
		return $this->scheme . '://' . $this->host . ( null === $this->port ? '' : ':' . $this->port );
	}

	public function path(): string {
		return '/' . implode( '/', $this->path );
	}

	/** WHATWG relative state: `$rest` against the base, after a scheme equal to the base's or none. */
	private static function relative( string $rest, self $base ): ?self {
		$first = $rest[0] ?? '';
		if ( '/' === $first || '\\' === $first ) {
			$second = $rest[1] ?? '';
			if ( '/' === $second || '\\' === $second ) {
				return self::authority( $base->scheme, ltrim( $rest, '/\\' ) );
			}
			return self::rest( $base->scheme, $base->userinfo, $base->host, $base->port, array(), $rest );
		}
		if ( '' === $rest || '#' === $first ) {
			return new self( $base->scheme, $base->userinfo, $base->host, $base->port, $base->path, $base->query );
		}
		if ( '?' === $first ) {
			$query = explode( '#', substr( $rest, 1 ), 2 )[0];
			return new self( $base->scheme, $base->userinfo, $base->host, $base->port, $base->path, self::encode( $query, self::QUERY_SET ) );
		}
		return self::rest( $base->scheme, $base->userinfo, $base->host, $base->port, array_slice( $base->path, 0, -1 ), $rest );
	}

	/** Authority state: userinfo, host and port up to the first `/`, `\`, `?` or `#`, then the rest. */
	private static function authority( string $scheme, string $s ): ?self {
		$end      = strcspn( $s, '/\\?#' );
		$auth     = substr( $s, 0, $end );
		$at       = strrpos( $auth, '@' );
		$userinfo = '';
		if ( false !== $at ) {
			$credentials = explode( ':', substr( $auth, 0, $at ), 2 );
			$user        = self::encode( $credentials[0], self::USERINFO_SET );
			$password    = self::encode( $credentials[1] ?? '', self::USERINFO_SET );
			$userinfo    = $user . ( '' === $password ? '' : ':' . $password );
			$auth        = substr( $auth, $at + 1 );
		}

		$host = $auth;
		$port = '';
		if ( str_starts_with( $auth, '[' ) ) {
			$close = strpos( $auth, ']' );
			if ( false === $close ) {
				return null;
			}
			$host  = substr( $auth, 0, $close + 1 );
			$after = substr( $auth, $close + 1 );
			if ( '' !== $after && ! str_starts_with( $after, ':' ) ) {
				return null;
			}
			$port = substr( $after, 1 );
		} elseif ( false !== strpos( $auth, ':' ) ) {
			[ $host, $port ] = explode( ':', $auth, 2 );
		}

		$host = '' === $host ? null : self::host( $host );
		if ( null === $host || ( '' !== $port && 1 !== preg_match( '/^\d+$/', $port ) ) ) {
			return null;
		}
		$number = '' === $port ? null : ( strlen( ltrim( $port, '0' ) ) > 5 ? 65536 : (int) $port );
		if ( null !== $number && $number > 65535 ) {
			return null;
		}
		if ( self::DEFAULT_PORT[ $scheme ] === $number ) {
			$number = null;
		}

		return self::rest( $scheme, $userinfo, $host, $number, array(), substr( $s, $end ) );
	}

	/**
	 * Path and query states: `$rest` up to the fragment, its path resolved onto `$path` (dot segments removed,
	 * `\` read as `/`), each part percent-encoded with its WHATWG set.
	 *
	 * @param string[] $path
	 */
	private static function rest( string $scheme, string $userinfo, string $host, ?int $port, array $path, string $rest ): self {
		$parts = explode( '?', explode( '#', $rest, 2 )[0], 2 );
		$raw   = $parts[0];
		if ( '' !== $raw && ( '/' === $raw[0] || '\\' === $raw[0] ) ) {
			$raw = substr( $raw, 1 );
		}
		$segments = preg_split( '#[/\\\\]#', $raw );
		$last     = count( $segments ) - 1;
		foreach ( $segments as $i => $segment ) {
			$segment = self::encode( $segment, self::PATH_SET );
			$lower   = strtolower( $segment );
			if ( in_array( $lower, array( '..', '.%2e', '%2e.', '%2e%2e' ), true ) ) {
				array_pop( $path );
				if ( $i === $last ) {
					$path[] = '';
				}
			} elseif ( in_array( $lower, array( '.', '%2e' ), true ) ) {
				if ( $i === $last ) {
					$path[] = '';
				}
			} else {
				$path[] = $segment;
			}
		}

		return new self( $scheme, $userinfo, $host, $port, $path, isset( $parts[1] ) ? self::encode( $parts[1], self::QUERY_SET ) : null );
	}

	/** Host parser for a special scheme: IPv6, else a percent-decoded domain to ASCII, then IPv4 when it ends in a number. */
	private static function host( string $input ): ?string {
		if ( str_starts_with( $input, '[' ) ) {
			return str_ends_with( $input, ']' ) ? self::ipv6( substr( $input, 1, -1 ) ) : null;
		}
		$domain = rawurldecode( $input );
		if ( 1 === preg_match( '/[^\x00-\x7F]/', $domain ) ) {
			if ( ! function_exists( 'idn_to_ascii' ) ) {
				return null;
			}
			$domain = idn_to_ascii( $domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46 );
			if ( ! is_string( $domain ) || '' === $domain ) {
				return null;
			}
		}
		$domain = strtolower( $domain );
		if ( 1 === preg_match( self::FORBIDDEN, $domain ) ) {
			return null;
		}

		return self::ends_in_number( $domain ) ? self::ipv4( $domain ) : $domain;
	}

	private static function ends_in_number( string $domain ): bool {
		$parts = explode( '.', $domain );
		if ( '' === end( $parts ) && count( $parts ) > 1 ) {
			array_pop( $parts );
		}
		$last = (string) end( $parts );

		return ( '' !== $last && ctype_digit( $last ) ) || null !== self::ipv4_number( $last );
	}

	private static function ipv4( string $domain ): ?string {
		$parts = explode( '.', $domain );
		if ( '' === end( $parts ) && count( $parts ) > 1 ) {
			array_pop( $parts );
		}
		$count = count( $parts );
		if ( $count > 4 ) {
			return null;
		}
		$numbers = array();
		foreach ( $parts as $i => $part ) {
			$n = self::ipv4_number( $part );
			if ( null === $n || ( $i < $count - 1 && $n > 255 ) ) {
				return null;
			}
			$numbers[] = $n;
		}
		$address = (int) array_pop( $numbers );
		if ( $address >= 256 ** ( 5 - $count ) ) {
			return null;
		}
		foreach ( $numbers as $i => $n ) {
			$address += $n * 256 ** ( 3 - $i );
		}

		return long2ip( $address );
	}

	/** One IPv4 part: decimal, `0x` hex or `0` octal; null when it is none of them. */
	private static function ipv4_number( string $part ): ?int {
		if ( '' === $part ) {
			return null;
		}
		$radix = 10;
		if ( 1 === preg_match( '/^0[xX]/', $part ) ) {
			$part  = substr( $part, 2 );
			$radix = 16;
		} elseif ( strlen( $part ) > 1 && '0' === $part[0] ) {
			$part  = substr( $part, 1 );
			$radix = 8;
		}
		if ( '' === $part ) {
			return 0;
		}
		$digits = array(
			10 => '/^\d+$/',
			16 => '/^[0-9A-Fa-f]+$/',
			8  => '/^[0-7]+$/',
		);
		if ( 1 !== preg_match( $digits[ $radix ], $part ) ) {
			return null;
		}

		return strlen( ltrim( $part, '0' ) ) > 11 ? PHP_INT_MAX : (int) intval( $part, $radix );
	}

	/** WHATWG IPv6 serialisation: lower-case hex, the first longest run of two or more zero pieces as `::`. */
	private static function ipv6( string $inner ): ?string {
		$bytes = inet_pton( $inner );
		if ( ! is_string( $bytes ) || 16 !== strlen( $bytes ) ) {
			return null;
		}
		$pieces = array_values( (array) unpack( 'n8', $bytes ) );

		$start = -1;
		$len   = 1;
		for ( $i = 0; $i < 8; $i++ ) {
			$run = 0;
			while ( $i + $run < 8 && 0 === $pieces[ $i + $run ] ) {
				++$run;
			}
			if ( $run > $len ) {
				$start = $i;
				$len   = $run;
			}
		}
		$hex = array_map( 'dechex', $pieces );
		if ( -1 === $start ) {
			return '[' . implode( ':', $hex ) . ']';
		}

		return '[' . implode( ':', array_slice( $hex, 0, $start ) ) . '::' . implode( ':', array_slice( $hex, $start + $len ) ) . ']';
	}

	/** Leading and trailing C0 controls and spaces trimmed, tabs and newlines removed, as the URL parser does first. */
	private static function clean( string $href ): string {
		return str_replace( array( "\t", "\n", "\r" ), '', trim( $href, "\x00..\x20" ) );
	}

	private static function encode( string $s, string $set ): string {
		return (string) preg_replace_callback( $set, static fn ( array $b ): string => '%' . strtoupper( bin2hex( $b[0] ) ), $s );
	}
}
