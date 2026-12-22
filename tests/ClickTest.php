<?php
declare(strict_types=1);

use LVC\ClickKind;
use LVC\Target;
use LVC\UploadsDir;

final class ClickTest extends WP_UnitTestCase {

	private const EXTENSIONS = array( 'pdf', 'zip' );

	private string $dir = '';

	public function set_up(): void {
		parent::set_up();
		$this->dir = sys_get_temp_dir() . '/lvc-uploads-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir . '/2026/12', 0777, true );
		foreach ( array( 'a.pdf', 'B.PDF', 'notes.exe', 'noext', 'dir.pdf/x' ) as $name ) {
			$path = $this->dir . '/2026/12/' . $name;
			if ( ! is_dir( dirname( $path ) ) ) {
				mkdir( dirname( $path ), 0777, true );
			}
			file_put_contents( $path, 'x' );
		}
		file_put_contents( $this->dir . '/secret.pdf', 'x' );
		file_put_contents( $this->dir . '/2026/12/sp ace.pdf', 'x' );
	}

	public function tear_down(): void {
		exec( 'rm -rf ' . escapeshellarg( $this->dir ) );
		parent::tear_down();
	}

	private function uploads(): UploadsDir {
		return new UploadsDir( 'http://Example.org/wp-content/uploads', $this->dir . '/2026' );
	}

	private function parse( string $href, string $home = 'example.org' ): ?Target {
		return Target::parse( $href, $this->uploads(), $home, self::EXTENSIONS );
	}

	/** @dataProvider normalisation */
	public function test_normalise( string $in, ClickKind $kind, ?string $want ): void {
		$this->assertSame( $want, Target::normalise( $in, $kind ) );
		if ( null !== $want ) {
			$this->assertSame( $want, Target::normalise( $want, $kind ), 'idempotent' );
		}
	}

	public static function normalisation(): array {
		$long = 'https://example.com/' . str_repeat( 'a', 2048 - strlen( 'https://example.com/' ) );
		return array(
			'case scheme and host'    => array( 'HTTPS://Example.COM/Path/File.PDF', ClickKind::Link, 'https://example.com/Path/File.PDF' ),
			'fragment dropped'        => array( 'https://example.com/a#section', ClickKind::Link, 'https://example.com/a' ),
			'query kept for a link'   => array( 'https://example.com/a?b=1&c=2#x', ClickKind::Link, 'https://example.com/a?b=1&c=2' ),
			'query dropped for file'  => array( 'https://example.com/a.pdf?b=1&c=2#x', ClickKind::File, 'https://example.com/a.pdf' ),
			'port and userinfo'       => array( 'http://User:Pw@Example.com:8080/A', ClickKind::Link, 'http://User:Pw@example.com:8080/A' ),
			'no path'                 => array( 'https://Example.com', ClickKind::Link, 'https://example.com' ),
			'query without path'      => array( 'https://Example.com?a=B', ClickKind::Link, 'https://example.com?a=B' ),
			'exactly 2048 bytes'      => array( $long, ClickKind::Link, $long ),
			'2049 bytes'              => array( $long . 'a', ClickKind::Link, null ),
			'long query on a file'    => array( 'https://example.com/a.pdf?' . str_repeat( 'q', 3000 ), ClickKind::File, 'https://example.com/a.pdf' ),
			'relative'                => array( '/a.pdf', ClickKind::File, null ),
			'protocol relative'       => array( '//example.com/a', ClickKind::Link, null ),
			'no host'                 => array( 'https:///a', ClickKind::Link, null ),
			'empty'                   => array( '', ClickKind::Link, null ),
			'percent-encoded'         => array( 'https://Example.com/a%20b/%C3%A9?q=%E2%82%AC', ClickKind::Link, 'https://example.com/a%20b/%C3%A9?q=%E2%82%AC' ),
			'space'                   => array( 'https://example.com/a b', ClickKind::Link, null ),
			'raw non-ascii byte'      => array( "https://example.com/caf\xC3\xA9", ClickKind::Link, null ),
			'invalid utf-8'           => array( "https://example.com/a\xFF", ClickKind::Link, null ),
			'control byte'            => array( "https://example.com/a\x01b", ClickKind::Link, null ),
			'newline'                 => array( "https://example.com/a\nb", ClickKind::Link, null ),
			'del byte'                => array( "https://example.com/a\x7Fb", ClickKind::Link, null ),
			'non-ascii in the query'  => array( "https://example.com/a?q=\xC3\xA9", ClickKind::Link, null ),
			'non-ascii host'          => array( "https://caf\xC3\xA9.example/a", ClickKind::Link, null ),
			'bad byte in a dropped query' => array( "https://example.com/a.pdf?q=\xFF", ClickKind::File, 'https://example.com/a.pdf' ),
		);
	}

	public function test_hash_is_the_md5_of_the_normalised_url(): void {
		$a = $this->parse( 'https://Other.com/x#frag' );
		$b = $this->parse( 'https://other.com/x' );

		$this->assertSame( md5( 'https://other.com/x', true ), $a?->hash() );
		$this->assertSame( 16, strlen( $a->hash() ) );
		$this->assertSame( $a->hash(), $b->hash() );
	}

	public function test_file_ok(): void {
		$t = $this->parse( 'HTTP://example.ORG/wp-content/uploads/12/a.pdf?download=1#top' );

		$this->assertSame( ClickKind::File, $t?->kind );
		$this->assertSame( 'http://example.org/wp-content/uploads/12/a.pdf', $t->url, 'query and fragment dropped' );
	}

	public function test_file_extension_is_case_insensitive_and_path_is_decoded(): void {
		$this->assertSame( ClickKind::File, $this->parse( 'http://example.org/wp-content/uploads/12/B.PDF' )?->kind );
		$this->assertSame( ClickKind::File, $this->parse( 'http://example.org/wp-content/uploads/12/sp%20ace.pdf' )?->kind );
	}

	/** @dataProvider rejected_files */
	public function test_file_rejected( string $href ): void {
		$this->assertNull( $this->parse( $href ) );
	}

	public static function rejected_files(): array {
		$base = 'http://example.org/wp-content/uploads';
		return array(
			'missing file'        => array( "{$base}/12/nope.pdf" ),
			'dot dot'             => array( "{$base}/12/../../secret.pdf" ),
			'encoded dot dot'     => array( "{$base}/12/%2e%2e/%2e%2e/secret.pdf" ),
			'dot segment'         => array( "{$base}/12/./a.pdf" ),
			'empty segment'       => array( "{$base}/12//a.pdf" ),
			'backslash'           => array( "{$base}/12\\a.pdf" ),
			'wrong extension'     => array( "{$base}/12/notes.exe" ),
			'no extension'        => array( "{$base}/12/noext" ),
			'a directory'         => array( "{$base}/12/dir.pdf" ),
			'not under uploads'   => array( 'http://example.org/other/12/a.pdf' ),
			'sibling prefix'      => array( 'http://example.org/wp-content/uploads2/12/a.pdf' ),
			'uploads root itself' => array( "{$base}/" ),
			'not http'            => array( 'ftp://example.org/wp-content/uploads/12/a.pdf' ),
			'relative'            => array( '/wp-content/uploads/12/a.pdf' ),
		);
	}

	public function test_a_file_url_on_another_host_is_only_ever_a_link(): void {
		$t = $this->parse( 'http://evil.example/wp-content/uploads/12/a.pdf?x=1' );

		$this->assertSame( ClickKind::Link, $t?->kind );
		$this->assertSame( 'http://evil.example/wp-content/uploads/12/a.pdf?x=1', $t->url );
	}

	public function test_file_check_runs_no_db_query(): void {
		$queries = 0;
		$count   = static function ( string $q ) use ( &$queries ): string {
			++$queries;
			return $q;
		};
		add_filter( 'query', $count );

		foreach ( array(
			'http://example.org/wp-content/uploads/12/a.pdf',
			'http://example.org/wp-content/uploads/12/nope.pdf',
			'http://example.org/wp-content/uploads/12/../../secret.pdf',
			'https://other.com/x',
		) as $href ) {
			$this->parse( $href );
		}
		remove_filter( 'query', $count );

		$this->assertSame( 0, $queries );
	}

	public function test_link_ok(): void {
		$t = $this->parse( 'HTTPS://Other.COM/Page?q=1#x' );

		$this->assertSame( ClickKind::Link, $t?->kind );
		$this->assertSame( 'https://other.com/Page?q=1', $t->url );
		$this->assertSame( ClickKind::Link, $this->parse( 'http://other.com' )?->kind );
	}

	public function test_link_to_the_home_host_is_not_a_target(): void {
		$this->assertNull( $this->parse( 'https://Example.org/about', 'example.org' ) );
		$this->assertNull( $this->parse( 'https://example.org/wp-content/uploads/12/nope.pdf' ), 'a missing file is not a link either' );
		$this->assertNotNull( $this->parse( 'https://example.org/about', 'www.example.org' ) );
	}

	/** @dataProvider non_http */
	public function test_link_needs_http_or_https( string $href ): void {
		$this->assertNull( $this->parse( $href ) );
	}

	public static function non_http(): array {
		return array(
			'mailto'     => array( 'mailto:a@b.com' ),
			'javascript' => array( 'javascript:alert(1)' ),
			'tel'        => array( 'tel:+66123' ),
			'ftp'        => array( 'ftp://other.com/x' ),
			'data'       => array( 'data:text/html,x' ),
			'relative'   => array( '/page' ),
			'fragment'   => array( '#top' ),
			'empty'      => array( '' ),
		);
	}

	public function test_too_long_is_not_a_target(): void {
		$this->assertNull( $this->parse( 'https://other.com/' . str_repeat( 'a', 2048 ) ) );
		$this->assertNotNull( $this->parse( 'https://other.com/' . str_repeat( 'a', 2048 - strlen( 'https://other.com/' ) ) ) );
	}

	public function test_stored_keeps_the_kind_it_is_given(): void {
		$file = Target::stored( ClickKind::File, 'http://example.org/wp-content/uploads/gone/deleted.pdf' );
		$link = Target::stored( ClickKind::Link, 'https://other.com/x?a=1' );
		$odd  = Target::stored( ClickKind::Link, 'http://example.org/wp-content/uploads/12/notes.exe' );

		$this->assertSame( ClickKind::File, $file?->kind, 'no is_file() at flush time (V37)' );
		$this->assertSame( ClickKind::Link, $link?->kind );
		$this->assertSame( ClickKind::Link, $odd?->kind, 'no extension list at flush time' );
		$this->assertNull( Target::stored( ClickKind::Link, 'HTTPS://Other.com/x' ), 'not normalised' );
		$this->assertNull( Target::stored( ClickKind::File, 'https://other.com/a.pdf?x=1' ), 'a file URL has no query (C27)' );
		$this->assertNull( Target::stored( ClickKind::Link, 'ftp://other.com/x' ) );
	}
}
