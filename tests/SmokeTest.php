<?php
declare(strict_types=1);

final class SmokeTest extends WP_UnitTestCase {

	public function test_plugin_is_loaded(): void {
		$this->assertTrue( defined( 'LVC_VERSION' ) );
		$this->assertSame( '0.3.0', LVC_VERSION );
	}

	public function test_harness_matches_c17(): void {
		global $wpdb;

		$this->assertSame( '8.1', PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION );
		$this->assertTrue( extension_loaded( 'redis' ), 'phpredis missing' );
		$this->assertSame( '1', $wpdb->get_var( 'SELECT 1' ) );
		$this->assertStringStartsWith( '8.0.', $wpdb->get_var( 'SELECT VERSION()' ) );

		$redis = new Redis();
		$this->assertTrue( $redis->connect( getenv( 'LVC_TEST_REDIS_HOST' ) ?: 'redis', 6379, 2.0 ) );
		$this->assertStringStartsWith( '7.', $redis->info( 'server' )['redis_version'] );
	}
}
