<?php
declare(strict_types=1);

/** Records what LVC\Cli prints. Real WP_CLI::error() exits; this one throws. */
final class WP_CLI {

	/** @var array<int, array{0: string, 1: string}> */
	public static array $out = array();

	public static function line( string $m = '' ): void {
		self::$out[] = array( 'line', $m );
	}

	public static function success( string $m ): void {
		self::$out[] = array( 'success', $m );
	}

	public static function warning( string $m ): void {
		self::$out[] = array( 'warning', $m );
	}

	public static function error( string $m ): void {
		self::$out[] = array( 'error', $m );
		throw new WP_CLI_Stub_Exit( $m );
	}
}

final class WP_CLI_Stub_Exit extends RuntimeException {}
