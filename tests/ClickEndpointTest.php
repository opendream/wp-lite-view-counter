<?php
declare(strict_types=1);

require_once __DIR__ . '/support/IsolatesPluginTables.php';

/** T24: the click endpoint over REST (I.clicks_rest): V7, V32, V33, V34, V41. */
final class ClickEndpointTest extends WP_UnitTestCase {

	use IsolatesPluginTables;

	private const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
	private const UPLOADS = 'http://example.org/wp-content/uploads';

	private string $dir = '';

	/** @var array<string, mixed> */
	private array $saved_server = array();

	public function set_up(): void {
		parent::set_up();
		$this->empty_plugin_tables();
		$this->saved_server = $_SERVER;
		$this->dir          = sys_get_temp_dir() . '/lvc-click-uploads-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir . '/2026/12', 0777, true );
		file_put_contents( $this->dir . '/2026/12/a.pdf', 'x' );
		file_put_contents( $this->dir . '/2026/12/run.exe', 'x' );
		file_put_contents( $this->dir . '/secret.pdf', 'x' );
		$dir = $this->dir;
		add_filter(
			'upload_dir',
			static fn ( array $u ): array => array_merge( $u, array( 'basedir' => $dir, 'baseurl' => self::UPLOADS ) )
		);
		$GLOBALS['wp_rest_server'] = null;
	}

	public function tear_down(): void {
		exec( 'rm -rf ' . escapeshellarg( $this->dir ) );
		$_SERVER                   = $this->saved_server;
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
		$this->empty_plugin_tables();
	}

	private function click( string $u, string|int $p = 0, string $user_agent = self::BROWSER ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/lvc/v1/clicks' );
		$request->set_header( 'User-Agent', $user_agent );
		$request->set_body_params( array( 'u' => $u, 'p' => (string) $p ) );
		return rest_get_server()->dispatch( $request );
	}

	/** @return array<int, array{string, string, int}> rows of kind, url, post_id */
	private function rows(): array {
		global $wpdb;
		$schema = LVC\schema();
		$rows   = $wpdb->get_results(
			"SELECT t.kind, t.url, d.post_id, d.clicks FROM `{$schema->click_days_table()}` d JOIN `{$schema->targets_table()}` t ON t.target = d.target ORDER BY t.url, d.post_id",
			ARRAY_A
		);
		return array_map( static fn ( array $r ): array => array( (string) $r['kind'], (string) $r['url'], (int) $r['post_id'], (int) $r['clicks'] ), $rows );
	}

	private function post_with( string $content, array $args = array() ): int {
		return self::factory()->post->create( array_merge( array( 'post_content' => $content ), $args ) );
	}

	private function pdf( string $name = 'a.pdf' ): string {
		return self::UPLOADS . '/2026/12/' . $name;
	}

	public function test_file_click_is_accepted_and_stored_with_its_source_post(): void {
		$id = $this->post_with( '<a href="' . esc_url( $this->pdf() ) . '">a</a>' );

		$response = $this->click( $this->pdf() . '?download=1#x', $id );

		$this->assertSame( 204, $response->get_status() );
		$this->assertNull( $response->get_data() );
		$this->assertSame( array( array( '1', $this->pdf(), $id, 1 ) ), $this->rows() );
	}

	/** @dataProvider rejected_files */
	public function test_file_that_is_not_a_target_answers_404_without_write( string $name ): void {
		$this->assertSame( 404, $this->click( self::UPLOADS . $name )->get_status() );
		$this->assertSame( array(), $this->rows() );
		$this->assert_nothing_written();
	}

	public static function rejected_files(): array {
		return array(
			'missing'         => array( '/2026/12/missing.pdf' ),
			'dot dot'         => array( '/2026/12/../secret.pdf' ),
			'encoded dot dot' => array( '/2026/12/%2e%2e/secret.pdf' ),
			'wrong extension' => array( '/2026/12/run.exe' ),
			'directory'       => array( '/2026/12' ),
		);
	}

	private function assert_nothing_written(): void {
		global $wpdb;
		$schema = LVC\schema();
		foreach ( array( $schema->table(), $schema->targets_table(), $schema->click_days_table(), $schema->click_months_table() ) as $table ) {
			$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ), $table );
		}
	}

	public function test_file_click_with_a_bad_source_post_is_stored_as_zero(): void {
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$page  = self::factory()->post->create( array( 'post_type' => 'page' ) );

		foreach ( array( 0, $draft, $page, 99999999 ) as $p ) {
			$this->assertSame( 204, $this->click( $this->pdf(), $p )->get_status(), (string) $p );
		}
		$this->assertSame( array( array( '1', $this->pdf(), 0, 4 ) ), $this->rows() );
	}

	/** B5: a file click keeps its post only when that post links the file; any other source counts under post 0 (V34). */
	public function test_B5_file_click_is_credited_only_to_a_post_that_links_the_file(): void {
		$absolute = $this->post_with( '<a href="HTTP://EXAMPLE.ORG/wp-content/uploads/2026/12/%61.pdf?dl=1#top">a</a>' );
		$relative = $this->post_with( '<p><a href="/wp-content/uploads/2026/12/a.pdf">a</a></p>' );
		$others   = self::factory()->post->create_many( 40, array( 'post_content' => '<a href="' . esc_url( $this->pdf( 'run.exe' ) ) . '">no link to the file here</a>' ) );

		foreach ( array_merge( array( $absolute, $relative ), $others ) as $p ) {
			$this->assertSame( 204, $this->click( $this->pdf(), $p )->get_status(), (string) $p );
		}

		$this->assertEqualsCanonicalizing(
			array( array( '1', $this->pdf(), 0, 40 ), array( '1', $this->pdf(), $absolute, 1 ), array( '1', $this->pdf(), $relative, 1 ) ),
			$this->rows()
		);
	}

	/** SELECTs one file click runs on a cold object cache, options already loaded as on a real request. */
	private function selects_for_file_click( int $p ): array {
		global $wpdb;
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true );
		}
		rest_get_server();
		wp_cache_flush();
		wp_load_alloptions();
		home_url();
		wp_upload_dir( null, false );
		get_option( 'permalink_structure' );
		get_option( 'category_base' );
		$wpdb->queries = array();

		$this->assertSame( 204, $this->click( $this->pdf(), $p )->get_status() );

		return array_values( array_filter( array_column( $wpdb->queries, 0 ), static fn ( string $q ): bool => 1 === preg_match( '/^\s*SELECT/i', $q ) ) );
	}

	/** B8: a file click credited to a post reads the post once; permalink terms only for a path-relative href (V33). */
	public function test_B8_file_click_with_source_post_reads_the_post_once(): void {
		$this->set_permalink_structure( '/%category%/%postname%/' );
		$root = $this->post_with( '<a href="/wp-content/uploads/2026/12/a.pdf">a</a> <a href="//example.org/x">x</a>' );

		$this->assertCount( 0, $this->selects_for_file_click( 0 ), 'p = 0' );
		$this->assertCount( 1, $this->selects_for_file_click( $root ), 'p = a post that links the file by root-relative href' );

		$permalinks = 0;
		add_filter( 'post_link', static function ( string $link ) use ( &$permalinks ): string {
			++$permalinks;
			return $link;
		} );
		$relative = $this->post_with( '<a href="x.pdf">x</a> <a href="?q=1">q</a> <a href="../../wp-content/uploads/2026/12/a.pdf">a</a>' );
		$scheme   = $this->post_with( '<a href="http:../../wp-content/uploads/2026/12/a.pdf">a</a>' );
		$permalinks = 0;
		$this->assertSame( 204, $this->click( $this->pdf(), $relative )->get_status() );
		$this->assertSame( 1, $permalinks, 'the permalink is built once per click' );
		$this->assertSame( 204, $this->click( $this->pdf(), $scheme )->get_status() );

		$this->assertEqualsCanonicalizing(
			array( array( '1', $this->pdf(), 0, 1 ), array( '1', $this->pdf(), $root, 1 ), array( '1', $this->pdf(), $relative, 1 ), array( '1', $this->pdf(), $scheme, 1 ) ),
			$this->rows(),
			'path-relative hrefs resolve against the permalink, so they still credit their post'
		);
	}

	/** B6: a password-protected post accepts no link, so the answer reveals nothing of its content (V34). */
	public function test_B6_password_post_accepts_no_link_and_credits_no_file(): void {
		$id = $this->post_with(
			'<a href="https://hidden-partner.example/deal">x</a> <a href="' . esc_url( $this->pdf() ) . '">a</a>',
			array( 'post_password' => 'secret' )
		);

		$this->assertSame( 404, $this->click( 'https://hidden-partner.example/deal', $id )->get_status(), 'link in content' );
		$this->assertSame( 404, $this->click( 'https://hidden-partner.example/other', $id )->get_status(), 'link not in content' );
		$this->assertSame( 204, $this->click( $this->pdf(), $id )->get_status(), 'a file click still counts' );
		$this->assertSame( array( array( '1', $this->pdf(), 0, 1 ) ), $this->rows() );
	}

	/** @dataProvider bad_p */
	public function test_malformed_p_answers_404_without_write( string $p ): void {
		$this->assertSame( 404, $this->click( $this->pdf(), $p )->get_status() );
		$this->assert_nothing_written();
	}

	public static function bad_p(): array {
		return array(
			'empty'        => array( '' ),
			'letters'      => array( 'abc' ),
			'leading zero' => array( '01' ),
			'negative'     => array( '-1' ),
			'20 digits'    => array( '12345678901234567890' ),
			'space'        => array( ' 1' ),
		);
	}

	public function test_link_present_in_content_counts_with_the_post(): void {
		$id = $this->post_with( '<p>See <a href="https://Other.example.com/Page?a=1&amp;b=2#top">this</a></p>' );

		$this->assertSame( 204, $this->click( 'https://other.example.com/Page?a=1&b=2', $id )->get_status() );
		$this->assertSame( array( array( '2', 'https://other.example.com/Page?a=1&b=2', $id, 1 ) ), $this->rows() );
	}

	public function test_link_not_in_content_p_zero_or_wrong_post_answers_404(): void {
		$id    = $this->post_with( '<a href="https://other.example.com/in">in</a>' );
		$other = $this->post_with( 'nothing here' );

		$this->assertSame( 404, $this->click( 'https://other.example.com/out', $id )->get_status(), 'not in content' );
		$this->assertSame( 404, $this->click( 'https://other.example.com/in', 0 )->get_status(), 'p = 0' );
		$this->assertSame( 404, $this->click( 'https://other.example.com/in', $other )->get_status(), 'other post' );
		$this->assertSame( 404, $this->click( 'https://other.example.com/in?x=1', $id )->get_status(), 'query differs' );
		$this->assert_nothing_written();
	}

	public function test_relative_and_same_host_links_are_not_targets(): void {
		$id = $this->post_with( '<a href="/local">a</a> <a href="http://example.org/same">b</a> <a href="mailto:a@b.c">c</a>' );

		foreach ( array( '/local', 'http://example.org/same', 'mailto:a@b.c' ) as $u ) {
			$this->assertSame( 404, $this->click( $u, $id )->get_status(), $u );
		}
		$this->assert_nothing_written();
	}

	public function test_link_from_draft_or_uncounted_post_type_answers_404(): void {
		$content = '<a href="https://other.example.com/x">x</a>';
		$draft   = $this->post_with( $content, array( 'post_status' => 'draft' ) );
		$page    = $this->post_with( $content, array( 'post_type' => 'page' ) );

		$this->assertSame( 404, $this->click( 'https://other.example.com/x', $draft )->get_status() );
		$this->assertSame( 404, $this->click( 'https://other.example.com/x', $page )->get_status() );
		$this->assert_nothing_written();

		add_filter( 'lvc_post_types', static fn (): array => array( 'page' ) );
		$this->assertSame( 204, $this->click( 'https://other.example.com/x', $page )->get_status() );
	}

	public function test_thai_path_and_query_in_content_match_the_browser_encoding(): void {
		$id = $this->post_with( '<a href="https://news.example.com/ข่าว/หน้า?q=สวัสดี ครับ&amp;n=1">ข่าว</a>' );
		// What a browser reads from a.href: UTF-8 bytes and the space percent-encoded, upper-case hex.
		$href = 'https://news.example.com/%E0%B8%82%E0%B9%88%E0%B8%B2%E0%B8%A7/%E0%B8%AB%E0%B8%99%E0%B9%89%E0%B8%B2?q=%E0%B8%AA%E0%B8%A7%E0%B8%B1%E0%B8%AA%E0%B8%94%E0%B8%B5%20%E0%B8%84%E0%B8%A3%E0%B8%B1%E0%B8%9A&n=1';

		$this->assertSame( 204, $this->click( $href, $id )->get_status() );
		$this->assertSame( array( array( '2', $href, $id, 1 ) ), $this->rows() );
		// Lower-case hex is not what a browser sends.
		$this->assertSame( 404, $this->click( strtolower( $href ), $id )->get_status() );
	}

	public function test_thai_host_matches_its_punycode_form(): void {
		if ( ! function_exists( 'idn_to_ascii' ) ) {
			$this->markTestSkipped( 'intl is not available; such links are documented as not counted (C25).' );
		}
		$id = $this->post_with( '<a href="https://ตัวอย่าง.example.com/a">x</a>' );
		$this->assertSame( 204, $this->click( 'https://' . idn_to_ascii( 'ตัวอย่าง.example.com', IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46 ) . '/a', $id )->get_status() );
	}

	/** B2: every spelling of one real file is one target, stored as its canonical URL (C27). */
	public function test_B2_one_real_file_is_one_target(): void {
		$counted = array(
			'canonical'      => self::UPLOADS . '/2026/12/a.pdf',
			'https'          => 'https://example.org/wp-content/uploads/2026/12/a.pdf',
			'default port'   => 'http://example.org:80/wp-content/uploads/2026/12/a.pdf',
			'https port 443' => 'https://example.org:443/wp-content/uploads/2026/12/a.pdf',
			'pct letter'     => self::UPLOADS . '/2026/12/%61.pdf',
			'pct dot ext'    => self::UPLOADS . '/2026/12/%61%2e%70df',
			'pct upper dot'  => self::UPLOADS . '/2026/12/a%2Epdf',
			'pct slash'      => self::UPLOADS . '/2026%2F12%2Fa.pdf',
			'pct digit'      => self::UPLOADS . '/%32026/12/a.pdf',
		);
		$rejected = array(
			'port 1'         => 'http://example.org:1/wp-content/uploads/2026/12/a.pdf',
			'port 65535'     => 'http://example.org:65535/wp-content/uploads/2026/12/a.pdf',
			'userinfo'       => 'http://x1@example.org/wp-content/uploads/2026/12/a.pdf',
			'user and pass'  => 'http://any-text:pw@example.org/wp-content/uploads/2026/12/a.pdf',
		);
		foreach ( $counted as $name => $u ) {
			$this->assertSame( 204, $this->click( $u )->get_status(), $name );
		}
		foreach ( $rejected as $name => $u ) {
			$this->assertSame( 404, $this->click( $u )->get_status(), $name );
		}
		for ( $i = 0; $i < 20; $i++ ) {
			$this->click( "http://u{$i}@example.org/wp-content/uploads/2026/12/a.pdf" );
		}

		$this->assertSame( array( array( '1', $this->pdf(), 0, count( $counted ) ) ), $this->rows() );
	}

	/** B3: a real click sends what the browser reads from `a.href` for the content href (V42), and it counts. */
	public function test_B3_real_clicks_on_content_links_count(): void {
		$cases = array(
			'bare host'         => array( 'https://example.com', 'https://example.com/' ),
			'bare host + query' => array( 'https://example.com?x=1', 'https://example.com/?x=1' ),
			'protocol-relative' => array( '//example.com/x', 'http://example.com/x' ),
			'default port'      => array( 'https://example.com:443/a', 'https://example.com/a' ),
			'dot segment'       => array( 'https://example.com/a/../b', 'https://example.com/b' ),
			'quote in path'     => array( 'https://example.com/a"b', 'https://example.com/a%22b' ),
			'apostrophe query'  => array( "https://example.com/a?q='x'", 'https://example.com/a?q=%27x%27' ),
			'braces in path'    => array( 'https://example.com/{x}', 'https://example.com/%7Bx%7D' ),
		);
		$want = array();
		foreach ( $cases as $name => [ $href, $a_href ] ) {
			$id = $this->post_with( '<p><a href="' . esc_attr( $href ) . '">x</a></p>' );
			$this->assertSame( 204, $this->click( $a_href, $id )->get_status(), $name );
			$want[] = array( '2', $a_href, $id, 1 );
		}

		$rows = $this->rows();
		sort( $want );
		sort( $rows );
		$this->assertSame( $want, $rows, 'stored as the browser sends it' );
	}

	/** @dataProvider bots */
	public function test_bot_answers_204_without_write( string $user_agent ): void {
		$id = $this->post_with( '<a href="https://other.example.com/x">x</a>' );

		$this->assertSame( 204, $this->click( $this->pdf(), $id, $user_agent )->get_status() );
		$this->assertSame( 204, $this->click( 'https://other.example.com/x', $id, $user_agent )->get_status() );
		$this->assertSame( 204, $this->click( 'garbage', 'zz', $user_agent )->get_status(), 'bot first: even a bad request is 204' );
		$this->assert_nothing_written();
	}

	public static function bots(): array {
		return array(
			'empty'     => array( '' ),
			'googlebot' => array( 'Mozilla/5.0 (compatible; Googlebot/2.1)' ),
			'curl'      => array( 'curl/8.4.0' ),
		);
	}

	public function test_oversize_url_answers_404(): void {
		$id = $this->post_with( 'x' );

		$this->assertSame( 404, $this->click( 'https://other.example.com/' . str_repeat( 'a', 4100 ), $id )->get_status() );
		$this->assertSame( 404, $this->click( 'https://other.example.com/' . str_repeat( 'a', 2100 ), $id )->get_status(), 'over 2048 is not a target' );
		$this->assert_nothing_written();
	}

	public function test_missing_or_array_fields_answer_404(): void {
		$request = new WP_REST_Request( 'POST', '/lvc/v1/clicks' );
		$request->set_header( 'User-Agent', self::BROWSER );
		$this->assertSame( 404, rest_get_server()->dispatch( $request )->get_status() );

		$request->set_body_params( array( 'u' => array( 'x' ), 'p' => '0' ) );
		$this->assertSame( 404, rest_get_server()->dispatch( $request )->get_status() );
		$this->assert_nothing_written();
	}

	public function test_get_is_not_routed_and_the_route_is_public(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 204, $this->click( $this->pdf() )->get_status() );
		$get = new WP_REST_Request( 'GET', '/lvc/v1/clicks' );
		$this->assertSame( 404, rest_get_server()->dispatch( $get )->get_status() );
	}

	public function test_accepted_click_writes_only_the_three_click_tables(): void {
		$this->click( $this->pdf( 'a.pdf' ) ); // Warm per-request caches.
		$writes = array();
		add_filter(
			'query',
			$spy = static function ( string $q ) use ( &$writes ): string {
				if ( 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $q ) ) {
					$writes[] = $q;
				}
				return $q;
			}
		);
		$this->assertSame( 204, $this->click( $this->pdf() )->get_status() );
		remove_filter( 'query', $spy );

		$schema = LVC\schema();
		$this->assertCount( 3, $writes );
		foreach ( array( $schema->targets_table(), $schema->click_days_table(), $schema->click_months_table() ) as $i => $table ) {
			$this->assertStringStartsWith( 'INSERT INTO `' . $table . '` ', $writes[ $i ] );
			$this->assertStringNotContainsString( self::BROWSER, $writes[ $i ] );
		}
	}

	public function test_served_response_has_no_body_and_no_cookie(): void {
		$_SERVER['REQUEST_METHOD']  = 'POST';
		$_SERVER['HTTP_USER_AGENT'] = self::BROWSER;
		$_POST                      = array( 'u' => $this->pdf(), 'p' => '0' );
		add_filter( 'wp_rest_server_class', static fn (): string => Spy_REST_Server::class );
		$server = rest_get_server();

		$server->serve_request( '/lvc/v1/clicks' );
		$this->assertSame( 204, $server->status );
		$this->assertSame( '', $server->sent_body );
		$this->assertNotContains( 'set-cookie', array_map( 'strtolower', array_keys( $server->sent_headers ) ) );
		$this->assertCount( 1, $this->rows() );
		$_POST = array();
	}
}
