<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves plugin settings from constants (C5, C6) and filters (I.filters).
 *
 * Constants are read through an injected lookup so every branch can be tested;
 * filtered values are resolved on each call because themes add filters late.
 */
final class Config {

	public const BACKENDS  = array( 'redis', 'direct' );
	public const ENDPOINTS = array( 'rest', 'ajax' );

	public const DEFAULT_REDIS_DB       = 15;
	public const DEFAULT_REDIS_PORT     = 6379;
	public const DEFAULT_FLUSH_INTERVAL = 300;
	public const DEFAULT_POST_TYPES     = array( 'post' );
	public const DEFAULT_DOWNLOAD_EXTENSIONS = array( 'pdf', 'zip', 'rar', '7z', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'txt', 'csv', 'epub', 'mp3', 'mp4' );
	public const DEFAULT_BOT_PATTERN    = '~bot|crawl|spider|slurp|preview|headless|lighthouse|curl|wget|python|http-?client|okhttp|go-http|axios|guzzle|libwww|java/|node-fetch|undici~i';

	/** @var callable(string): mixed */
	private $lookup;

	private bool $has_redis_extension;

	/**
	 * @param callable(string): mixed $lookup              Returns a constant's value, or null when undefined.
	 * @param bool                    $has_redis_extension Whether the phpredis `Redis` class exists.
	 */
	public function __construct( callable $lookup, bool $has_redis_extension ) {
		$this->lookup              = $lookup;
		$this->has_redis_extension = $has_redis_extension;
	}

	public static function from_constants(): self {
		return new self(
			static fn ( string $name ): mixed => defined( $name ) ? constant( $name ) : null,
			class_exists( 'Redis' )
		);
	}

	/** `redis` or `direct`. */
	public function backend(): string {
		return $this->resolve_backend()['backend'];
	}

	/** Why the configured backend is `direct`; null when it is `redis`. */
	public function direct_reason(): ?string {
		return $this->resolve_backend()['reason'];
	}

	/** `rest` or `ajax`; unknown values fall back to `rest`. */
	public function endpoint(): string {
		$value = $this->string_constant( 'LVC_ENDPOINT' );
		$value = null === $value ? '' : strtolower( $value );

		return in_array( $value, self::ENDPOINTS, true ) ? $value : 'rest';
	}

	public function redis_db(): int {
		$value = $this->get( 'LVC_REDIS_DB' );

		return is_numeric( $value ) ? (int) $value : self::DEFAULT_REDIS_DB;
	}

	/**
	 * Host, port and password, each from LVC_REDIS_* first, then WP_REDIS_*.
	 * The password stays as given: Redis Object Cache allows an [user, pass] ACL array.
	 *
	 * @return array{host: ?string, port: int, password: string|array<int, string>|null}
	 */
	public function redis_connection(): array {
		$host = $this->first_set( 'LVC_REDIS_HOST', 'WP_REDIS_HOST' );
		$port = $this->first_set( 'LVC_REDIS_PORT', 'WP_REDIS_PORT' );
		$pass = $this->first_set( 'LVC_REDIS_PASSWORD', 'WP_REDIS_PASSWORD' );

		return array(
			'host'     => is_scalar( $host ) && '' !== trim( (string) $host ) ? trim( (string) $host ) : null,
			'port'     => is_numeric( $port ) ? (int) $port : self::DEFAULT_REDIS_PORT,
			'password' => is_string( $pass ) || is_array( $pass ) ? $pass : null,
		);
	}

	/** Seconds between flushes; always at least 1 so `intdiv(time(), interval)` is safe. */
	public function flush_interval(): int {
		$value    = $this->get( 'LVC_FLUSH_INTERVAL' );
		$interval = is_numeric( $value ) ? (int) $value : self::DEFAULT_FLUSH_INTERVAL;
		$filtered = apply_filters( 'lvc_flush_interval', $interval );

		return max( 1, is_numeric( $filtered ) ? (int) $filtered : $interval );
	}

	/** @return string[] */
	public function post_types(): array {
		$value = $this->string_constant( 'LVC_POST_TYPES' );
		$types = null === $value ? self::DEFAULT_POST_TYPES : self::clean_list( explode( ',', $value ) );
		if ( array() === $types ) {
			$types = self::DEFAULT_POST_TYPES;
		}

		$filtered = apply_filters( 'lvc_post_types', $types );

		return is_array( $filtered ) ? self::clean_list( $filtered ) : $types;
	}

	/**
	 * File extensions that count as a download (C24): lower-case, no dot.
	 *
	 * @return string[]
	 */
	public function download_extensions(): array {
		$filtered = apply_filters( 'lvc_download_extensions', self::DEFAULT_DOWNLOAD_EXTENSIONS );
		$clean    = is_array( $filtered ) ? $filtered : self::DEFAULT_DOWNLOAD_EXTENSIONS;

		return array_values( array_unique( array_map( static fn ( string $e ): string => strtolower( ltrim( $e, '.' ) ), self::clean_list( $clean ) ) ) );
	}

	/**
	 * Table name: `LVC_TABLE` taken as the full name when it is a valid identifier, else `{prefix}lite_view_counts` (C7).
	 */
	public function table( string $prefix ): string {
		$value = $this->string_constant( 'LVC_TABLE' );

		return null !== $value && 1 === preg_match( '/^[A-Za-z0-9_]{1,64}$/', $value ) ? $value : $prefix . 'lite_view_counts';
	}

	/** `DISABLE_WP_CRON` is set: flushes need `wp lvc flush` from system cron (C12). */
	public function wp_cron_disabled(): bool {
		return (bool) $this->get( 'DISABLE_WP_CRON' );
	}

	/** `LVC_DROP_TABLE_ON_UNINSTALL` (V20); the string "false" stays false. */
	public function drop_table_on_uninstall(): bool {
		return true === filter_var( $this->get( 'LVC_DROP_TABLE_ON_UNINSTALL' ), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
	}

	public function bot_pattern(): string {
		$filtered = apply_filters( 'lvc_bot_pattern', self::DEFAULT_BOT_PATTERN );

		return is_string( $filtered ) && '' !== $filtered ? $filtered : self::DEFAULT_BOT_PATTERN;
	}

	/** @return array{backend: string, reason: ?string} */
	private function resolve_backend(): array {
		$requested = $this->string_constant( 'LVC_BACKEND' );

		if ( null !== $requested ) {
			$requested = strtolower( $requested );
			if ( ! in_array( $requested, self::BACKENDS, true ) ) {
				return array( 'backend' => 'direct', 'reason' => sprintf( 'unsupported LVC_BACKEND value "%s"', $requested ) );
			}
			if ( 'direct' === $requested ) {
				return array( 'backend' => 'direct', 'reason' => 'LVC_BACKEND is direct' );
			}
			if ( ! $this->has_redis_extension ) {
				return array( 'backend' => 'direct', 'reason' => 'LVC_BACKEND is redis but phpredis is not installed' );
			}
			return $this->redis_unless_object_cache_db();
		}

		if ( ! $this->has_redis_extension ) {
			return array( 'backend' => 'direct', 'reason' => 'phpredis is not installed' );
		}
		if ( null === $this->redis_connection()['host'] ) {
			return array( 'backend' => 'direct', 'reason' => 'no Redis host configured' );
		}
		return $this->redis_unless_object_cache_db();
	}

	/**
	 * V21: counts in the object-cache db are wiped by every cache flush (`FLUSHDB`), so a clash means `direct`.
	 * A clash needs an object cache (`WP_REDIS_HOST`), the same host and port, and the same db.
	 *
	 * @return array{backend: string, reason: ?string}
	 */
	private function redis_unless_object_cache_db(): array {
		$cache_host = $this->string_constant( 'WP_REDIS_HOST' );
		if ( null === $cache_host ) {
			return array( 'backend' => 'redis', 'reason' => null );
		}
		$cache_port = $this->get( 'WP_REDIS_PORT' );
		$cache_port = is_numeric( $cache_port ) ? (int) $cache_port : self::DEFAULT_REDIS_PORT;
		$cache_db   = $this->get( 'WP_REDIS_DATABASE' );
		$cache_db   = is_numeric( $cache_db ) ? (int) $cache_db : 0;
		$ours       = $this->redis_connection();

		if ( strtolower( (string) $ours['host'] ) === strtolower( $cache_host ) && $ours['port'] === $cache_port && $this->redis_db() === $cache_db ) {
			return array(
				'backend' => 'direct',
				'reason'  => sprintf( 'LVC_REDIS_DB %d is the object-cache database (WP_REDIS_DATABASE) on %s:%d; its cache flushes would wipe pending counts', $cache_db, $cache_host, $cache_port ),
			);
		}
		return array( 'backend' => 'redis', 'reason' => null );
	}

	private function get( string $name ): mixed {
		return ( $this->lookup )( $name );
	}

	private function first_set( string ...$names ): mixed {
		foreach ( $names as $name ) {
			$value = $this->get( $name );
			if ( null !== $value && '' !== $value ) {
				return $value;
			}
		}
		return null;
	}

	/** Trimmed string value, or null when undefined, non-scalar, or blank. */
	private function string_constant( string $name ): ?string {
		$value = $this->get( $name );
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		$value = trim( (string) $value );

		return '' === $value ? null : $value;
	}

	/**
	 * @param array<mixed> $items
	 * @return string[]
	 */
	private static function clean_list( array $items ): array {
		$out = array();
		foreach ( $items as $item ) {
			if ( is_string( $item ) && '' !== trim( $item ) ) {
				$out[] = trim( $item );
			}
		}
		return array_values( array_unique( $out ) );
	}
}

function config(): Config {
	static $config = null;

	return $config ??= Config::from_constants();
}
