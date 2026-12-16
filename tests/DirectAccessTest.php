<?php
declare(strict_types=1);

/**
 * Plugin files opened directly over HTTP, outside WordPress, must stop at once: no fatal error,
 * no output (which could show the server path), no side effects.
 */
final class DirectAccessTest extends WP_UnitTestCase {

	/** @return array<string, array{string}> */
	public static function runtime_files(): array {
		$root  = dirname( __DIR__ );
		$files = array_merge(
			glob( $root . '/includes/*.php' ) ?: array(),
			glob( $root . '/adapters/*.php' ) ?: array(),
			array( $root . '/wp-lite-view-counter.php', $root . '/uninstall.php' )
		);
		$cases = array();
		foreach ( $files as $file ) {
			$cases[ substr( $file, strlen( $root ) + 1 ) ] = array( $file );
		}
		return $cases;
	}

	/** @dataProvider runtime_files */
	public function test_file_exits_silently_when_loaded_outside_wordpress( string $file ): void {
		$output = array();
		$code   = null;
		exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=1 -d error_reporting=-1 ' . escapeshellarg( $file ) . ' 2>&1', $output, $code );

		$this->assertSame( '', implode( "\n", $output ), 'output when loaded directly' );
		$this->assertSame( 0, $code, 'exit code when loaded directly' );
	}
}
