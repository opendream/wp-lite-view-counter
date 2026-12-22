<?php
declare(strict_types=1);

use LVC\Config;

final class ConfigTest extends WP_UnitTestCase {

	/** @param array<string, mixed> $constants */
	private function config( array $constants = array(), bool $has_redis = true ): Config {
		return new Config( static fn ( string $name ): mixed => $constants[ $name ] ?? null, $has_redis );
	}

	public function test_defaults(): void {
		$c = $this->config();

		$this->assertSame( 'rest', $c->endpoint() );
		$this->assertSame( 15, $c->redis_db() );
		$this->assertSame( 300, $c->flush_interval() );
		$this->assertSame( array( 'post' ), $c->post_types() );
		$this->assertSame( Config::DEFAULT_BOT_PATTERN, $c->bot_pattern() );
		$this->assertSame( array( 'host' => null, 'port' => 6379, 'password' => null ), $c->redis_connection() );
	}

	public function test_constant_overrides_and_string_casts(): void {
		$c = $this->config(
			array(
				'LVC_ENDPOINT'       => 'AJAX',
				'LVC_REDIS_DB'       => '3',
				'LVC_FLUSH_INTERVAL' => '60',
				'LVC_POST_TYPES'     => ' post, news ,,page, news',
			)
		);

		$this->assertSame( 'ajax', $c->endpoint() );
		$this->assertSame( 3, $c->redis_db() );
		$this->assertSame( 60, $c->flush_interval() );
		$this->assertSame( array( 'post', 'news', 'page' ), $c->post_types() );
	}

	public function test_unknown_endpoint_falls_back_to_rest(): void {
		$this->assertSame( 'rest', $this->config( array( 'LVC_ENDPOINT' => 'graphql' ) )->endpoint() );
	}

	public function test_blank_post_types_constant_uses_default(): void {
		$this->assertSame( array( 'post' ), $this->config( array( 'LVC_POST_TYPES' => ' , ' ) )->post_types() );
	}

	/** @dataProvider backend_cases */
	public function test_backend_detection( array $constants, bool $has_redis, string $backend, ?string $reason ): void {
		$c = $this->config( $constants, $has_redis );

		$this->assertSame( $backend, $c->backend() );
		$this->assertSame( $reason, $c->direct_reason() );
	}

	public static function backend_cases(): array {
		$clash = static fn ( int $db, string $host, int $port ): string => sprintf( 'LVC_REDIS_DB %d is the object-cache database (WP_REDIS_DATABASE) on %s:%d; its cache flushes would wipe pending counts', $db, $host, $port );
		return array(
			'clash, db 0 default both'     => array( array( 'WP_REDIS_HOST' => 'redis', 'LVC_REDIS_DB' => 0 ), true, 'direct', $clash( 0, 'redis', 6379 ) ),
			'clash, explicit redis'        => array( array( 'LVC_BACKEND' => 'redis', 'WP_REDIS_HOST' => 'redis', 'LVC_REDIS_DB' => 0 ), true, 'direct', $clash( 0, 'redis', 6379 ) ),
			'clash, WP_REDIS_DATABASE set' => array( array( 'WP_REDIS_HOST' => 'redis', 'WP_REDIS_DATABASE' => '15' ), true, 'direct', $clash( 15, 'redis', 6379 ) ),
			'clash, same LVC host + port'  => array( array( 'LVC_REDIS_HOST' => 'Redis', 'LVC_REDIS_PORT' => 6380, 'WP_REDIS_HOST' => 'redis', 'WP_REDIS_PORT' => '6380', 'LVC_REDIS_DB' => 2, 'WP_REDIS_DATABASE' => 2 ), true, 'direct', $clash( 2, 'redis', 6380 ) ),
			'no clash, other db'           => array( array( 'WP_REDIS_HOST' => 'redis', 'WP_REDIS_DATABASE' => 1 ), true, 'redis', null ),
			'no clash, other host'         => array( array( 'LVC_REDIS_HOST' => 'counts', 'WP_REDIS_HOST' => 'redis', 'LVC_REDIS_DB' => 0 ), true, 'redis', null ),
			'no clash, other port'         => array( array( 'LVC_REDIS_PORT' => 6380, 'WP_REDIS_HOST' => 'redis', 'LVC_REDIS_DB' => 0 ), true, 'redis', null ),
			'no clash, no object cache'    => array( array( 'LVC_REDIS_HOST' => 'redis', 'LVC_REDIS_DB' => 0 ), true, 'redis', null ),
			'unset, no phpredis'         => array( array( 'WP_REDIS_HOST' => 'redis' ), false, 'direct', 'phpredis is not installed' ),
			'unset, no host'             => array( array(), true, 'direct', 'no Redis host configured' ),
			'unset, blank host'          => array( array( 'LVC_REDIS_HOST' => '  ' ), true, 'direct', 'no Redis host configured' ),
			'unset, LVC host'            => array( array( 'LVC_REDIS_HOST' => 'redis' ), true, 'redis', null ),
			'unset, WP host fallback'    => array( array( 'WP_REDIS_HOST' => 'redis' ), true, 'redis', null ),
			'explicit direct wins'       => array( array( 'LVC_BACKEND' => 'direct', 'WP_REDIS_HOST' => 'redis' ), true, 'direct', 'LVC_BACKEND is direct' ),
			'explicit redis, no host'    => array( array( 'LVC_BACKEND' => 'Redis' ), true, 'redis', null ),
			'explicit redis, no ext'     => array( array( 'LVC_BACKEND' => 'redis' ), false, 'direct', 'LVC_BACKEND is redis but phpredis is not installed' ),
			'dropped apcu value'         => array( array( 'LVC_BACKEND' => 'apcu', 'WP_REDIS_HOST' => 'redis' ), true, 'direct', 'unsupported LVC_BACKEND value "apcu"' ),
		);
	}

	public function test_redis_connection_prefers_lvc_then_falls_back_per_field(): void {
		$c = $this->config(
			array(
				'LVC_REDIS_HOST'    => 'lvc-redis',
				'WP_REDIS_HOST'     => 'wp-redis',
				'WP_REDIS_PORT'     => '6380',
				'WP_REDIS_PASSWORD' => array( 'user', 'secret' ),
			)
		);

		$this->assertSame(
			array( 'host' => 'lvc-redis', 'port' => 6380, 'password' => array( 'user', 'secret' ) ),
			$c->redis_connection()
		);

		$this->assertSame(
			array( 'host' => 'wp-redis', 'port' => 6390, 'password' => 'lvc-pass' ),
			$this->config(
				array(
					'WP_REDIS_HOST'      => 'wp-redis',
					'LVC_REDIS_PORT'     => 6390,
					'WP_REDIS_PORT'      => 6380,
					'LVC_REDIS_PASSWORD' => 'lvc-pass',
				)
			)->redis_connection()
		);
	}

	public function test_filters_apply_on_each_call(): void {
		$c = $this->config();

		add_filter( 'lvc_post_types', static fn (): array => array( 'post', 'video', '', 42 ) );
		add_filter( 'lvc_flush_interval', static fn (): int => 120 );
		add_filter( 'lvc_bot_pattern', static fn (): string => '~mybot~i' );

		$this->assertSame( array( 'post', 'video' ), $c->post_types() );
		$this->assertSame( 120, $c->flush_interval() );
		$this->assertSame( '~mybot~i', $c->bot_pattern() );
	}

	public function test_bad_filter_values_fall_back(): void {
		$c = $this->config();

		add_filter( 'lvc_post_types', static fn (): string => 'post' );
		add_filter( 'lvc_bot_pattern', static fn (): string => '' );

		$this->assertSame( array( 'post' ), $c->post_types() );
		$this->assertSame( Config::DEFAULT_BOT_PATTERN, $c->bot_pattern() );
	}

	public function test_flush_interval_is_at_least_one(): void {
		$this->assertSame( 1, $this->config( array( 'LVC_FLUSH_INTERVAL' => 0 ) )->flush_interval() );

		add_filter( 'lvc_flush_interval', static fn (): int => -5 );
		$this->assertSame( 1, $this->config()->flush_interval() );
	}

	/** @dataProvider user_agents */
	public function test_default_bot_pattern( string $ua, bool $is_bot ): void {
		$result = preg_match( Config::DEFAULT_BOT_PATTERN, $ua );

		$this->assertNotFalse( $result );
		$this->assertSame( $is_bot, 1 === $result );
	}

	public static function user_agents(): array {
		return array(
			'googlebot'      => array( 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', true ),
			'bing preview'   => array( 'Mozilla/5.0 BingPreview/1.0b', true ),
			'yahoo slurp'    => array( 'Mozilla/5.0 (compatible; Yahoo! Slurp)', true ),
			'headless'       => array( 'Mozilla/5.0 HeadlessChrome/120.0', true ),
			'lighthouse'     => array( 'Mozilla/5.0 Chrome-Lighthouse', true ),
			'curl'           => array( 'curl/8.4.0', true ),
			'wget'           => array( 'Wget/1.21', true ),
			'python'         => array( 'python-requests/2.31', true ),
			'guzzle'         => array( 'GuzzleHttp/7', true ),
			'okhttp'         => array( 'okhttp/4.12.0', true ),
			'go'             => array( 'Go-http-client/2.0', true ),
			'chrome desktop' => array( 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36', false ),
			'safari iphone'  => array( 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1', false ),
			'firefox'        => array( 'Mozilla/5.0 (X11; Linux x86_64; rv:121.0) Gecko/20100101 Firefox/121.0', false ),
			'line in-app'    => array( 'Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36 Chrome/120 Mobile Safari/537.36 Line/13.20.1', false ),
		);
	}

	public function test_download_extensions_default_and_filter(): void {
		$this->assertSame(
			array( 'pdf', 'zip', 'rar', '7z', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'txt', 'csv', 'epub', 'mp3', 'mp4' ),
			$this->config()->download_extensions()
		);

		add_filter( 'lvc_download_extensions', static fn (): array => array( 'PDF', '.Zip', 'pdf', '', 7 ) );
		$this->assertSame( array( 'pdf', 'zip' ), $this->config()->download_extensions(), 'cleaned: lower-case, no dot, unique' );
		remove_all_filters( 'lvc_download_extensions' );

		add_filter( 'lvc_download_extensions', static fn (): string => 'pdf' );
		$this->assertSame( Config::DEFAULT_DOWNLOAD_EXTENSIONS, $this->config()->download_extensions(), 'non-array filter result ignored' );
		remove_all_filters( 'lvc_download_extensions' );
	}

	public function test_shared_instance(): void {
		$this->assertSame( LVC\config(), LVC\config() );
		$this->assertSame( 'direct', LVC\config()->backend(), 'test env defines no Redis host constant' );
	}
}
