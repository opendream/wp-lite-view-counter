<?php
declare(strict_types=1);

use LVC\Config;
use LVC\Endpoint;

require_once __DIR__ . '/support/IsolatesPluginTables.php';

final class EndpointTest extends WP_UnitTestCase {

	use IsolatesPluginTables;

	private const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

	private Spy_REST_Server $server;

	/** @var array<string, mixed> */
	private array $saved_server = array();

	public function set_up(): void {
		parent::set_up();
		$this->empty_plugin_tables();
		$this->saved_server = $_SERVER;
		add_filter( 'wp_rest_server_class', static fn (): string => Spy_REST_Server::class );
		$GLOBALS['wp_rest_server'] = null;
		$server = rest_get_server();
		$this->assertInstanceOf( Spy_REST_Server::class, $server );
		$this->server = $server;
	}

	public function tear_down(): void {
		$_SERVER                   = $this->saved_server;
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
		$this->empty_plugin_tables();
	}

	private function views( int $post_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT views FROM `' . LVC\schema()->table() . '` WHERE post_id = %d', $post_id ) );
	}

	private function post( int $post_id, string $user_agent = self::BROWSER, string $method = 'POST' ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/lvc/v1/views/' . $post_id );
		$request->set_header( 'User-Agent', $user_agent );
		return rest_get_server()->dispatch( $request );
	}

	public function test_published_post_answers_204_empty_and_adds_one(): void {
		$id = self::factory()->post->create();

		$response = $this->post( $id );
		$this->assertSame( 204, $response->get_status() );
		$this->assertNull( $response->get_data() );
		$this->assertSame( 1, $this->views( $id ) );

		$this->post( $id );
		$this->assertSame( 2, $this->views( $id ) );
	}

	/** @dataProvider not_countable */
	public function test_not_a_published_counted_post_answers_404_without_write( string $case ): void {
		$id = match ( $case ) {
			'draft'   => self::factory()->post->create( array( 'post_status' => 'draft' ) ),
			'future'  => self::factory()->post->create( array( 'post_status' => 'future', 'post_date' => '2099-01-01 00:00:00' ) ),
			'private' => self::factory()->post->create( array( 'post_status' => 'private' ) ),
			'trash'   => self::factory()->post->create( array( 'post_status' => 'trash' ) ),
			'page'    => self::factory()->post->create( array( 'post_type' => 'page' ) ),
			'missing' => self::factory()->post->create() + 1000,
			'zero'    => 0,
		};
		$before = $this->write_count();

		$this->assertSame( 404, $this->post( $id )->get_status() );
		$this->assertSame( 0, $this->views( $id ) );
		$this->assertSame( $before, $this->write_count() );
	}

	public static function not_countable(): array {
		$cases = array( 'draft', 'future', 'private', 'trash', 'page', 'missing', 'zero' );
		return array_combine( $cases, array_map( static fn ( string $c ): array => array( $c ), $cases ) );
	}

	private function write_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COALESCE(SUM(views), 0) FROM `' . LVC\schema()->table() . '`' );
	}

	public function test_counted_types_follow_the_filter(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$post = self::factory()->post->create();
		add_filter( 'lvc_post_types', static fn (): array => array( 'page' ) );

		$this->assertSame( 204, $this->post( $page )->get_status() );
		$this->assertSame( 1, $this->views( $page ) );
		$this->assertSame( 404, $this->post( $post )->get_status() );
	}

	/** @dataProvider bots */
	public function test_bot_or_empty_user_agent_answers_204_without_write( string $user_agent ): void {
		$id = self::factory()->post->create();

		$response = $this->post( $id, $user_agent );
		$this->assertSame( 204, $response->get_status() );
		$this->assertNull( $response->get_data() );
		$this->assertSame( 0, $this->views( $id ) );
	}

	public static function bots(): array {
		return array(
			'empty'      => array( '' ),
			'blank'      => array( '   ' ),
			'googlebot'  => array( 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' ),
			'bingbot'    => array( 'Mozilla/5.0 (compatible; bingbot/2.0)' ),
			'crawler'    => array( 'SomeCrawler/1.0' ),
			'spider'     => array( 'Baiduspider/2.0' ),
			'slurp'      => array( 'Mozilla/5.0 (compatible; Yahoo! Slurp)' ),
			'preview'    => array( 'Mozilla/5.0 (compatible) LinkPreview/1.0' ),
			'headless'   => array( 'Mozilla/5.0 HeadlessChrome/131.0.0.0 Safari/537.36' ),
			'lighthouse' => array( 'Mozilla/5.0 Chrome-Lighthouse' ),
			'curl'       => array( 'curl/8.4.0' ),
			'wget'       => array( 'Wget/1.21' ),
			'python'     => array( 'python-requests/2.31.0' ),
			'guzzle'     => array( 'GuzzleHttp/7' ),
			'go'         => array( 'Go-http-client/1.1' ),
			'okhttp'     => array( 'okhttp/4.12.0' ),
			'node'       => array( 'node-fetch/1.0' ),
		);
	}

	public function test_bot_pattern_follows_the_filter_and_survives_a_broken_one(): void {
		$id = self::factory()->post->create();

		add_filter( 'lvc_bot_pattern', static fn (): string => '~MyMonitor~' );
		$this->post( $id, 'MyMonitor/1.0' );
		$this->assertSame( 0, $this->views( $id ) );
		$this->post( $id, 'curl/8.4.0' ); // Default list replaced, so this one counts.
		$this->assertSame( 1, $this->views( $id ) );

		remove_all_filters( 'lvc_bot_pattern' );
		add_filter( 'lvc_bot_pattern', static fn (): string => '~(unclosed~' );
		$this->assertSame( 204, $this->post( $id, 'curl/8.4.0' )->get_status() ); // Falls back to the default list.
		$this->assertSame( 204, $this->post( $id )->get_status() );
		$this->assertSame( 2, $this->views( $id ) );
	}

	public function test_accepted_view_is_one_transaction_over_the_counts_tables_only(): void {
		$id = self::factory()->post->create();
		$this->post( self::factory()->post->create() ); // Warm per-request caches (column mode).
		$meta = get_post_meta( $id ); // Publishing adds core meta (_pingme, _encloseme); the view must add none.

		$writes = array();
		$spy    = static function ( string $q ) use ( &$writes ): string {
			if ( 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $q ) ) {
				$writes[] = $q;
			}
			return $q;
		};
		$tables = array( LVC\schema()->table(), LVC\schema()->days_table(), LVC\schema()->months_table() );
		add_filter( 'query', $spy );
		$this->assertSame( 204, $this->post( $id )->get_status() );
		remove_filter( 'query', $spy );

		$this->assertCount( 3, $writes, 'counts, days and months (V25)' );
		foreach ( $writes as $i => $write ) {
			$this->assertStringStartsWith( 'INSERT INTO `' . $tables[ $i ] . '` ', $write );
			$this->assertStringNotContainsString( 'meta', $write );
			$this->assertStringNotContainsString( 'options', $write );
			$this->assertStringNotContainsString( self::BROWSER, $write );
		}
		$this->assertSame( $meta, get_post_meta( $id ) );
	}

	public function test_served_response_has_no_body_and_no_cookie(): void {
		$id = self::factory()->post->create();
		$_SERVER['REQUEST_METHOD']  = 'POST';
		$_SERVER['HTTP_USER_AGENT'] = self::BROWSER;

		$this->server->serve_request( '/lvc/v1/views/' . $id );
		$this->assertSame( 204, $this->server->status );
		$this->assertSame( '', $this->server->sent_body );
		$this->assertSame( 1, $this->views( $id ) );

		$this->server->serve_request( '/lvc/v1/views/' . ( $id + 1000 ) );
		$this->assertSame( 404, $this->server->status );

		$names = array_map( 'strtolower', array_keys( $this->server->sent_headers ) );
		$this->assertNotContains( 'set-cookie', $names );
	}

	public function test_route_is_public_post_only(): void {
		$id = self::factory()->post->create();
		wp_set_current_user( 0 );

		$this->assertSame( 204, $this->post( $id )->get_status() );
		$this->assertSame( 404, $this->post( $id, self::BROWSER, 'GET' )->get_status() );
		$this->assertSame( 404, rest_get_server()->dispatch( new WP_REST_Request( 'POST', '/lvc/v1/views/abc' ) )->get_status() );
		$this->assertSame( 1, $this->views( $id ) );
	}

	public function test_recorder_called_once_per_accepted_view_only(): void {
		$calls    = array();
		$endpoint = new Endpoint( LVC\config(), static function ( int $id ) use ( &$calls ): void {
			$calls[] = $id;
		} );
		$id = self::factory()->post->create();

		$this->assertSame( 204, $endpoint->answer( $id, self::BROWSER ) );
		$this->assertSame( 204, $endpoint->answer( $id, 'curl/8' ) );
		$this->assertSame( 404, $endpoint->answer( $id + 1000, self::BROWSER ) );
		$this->assertSame( array( $id ), $calls );
	}
}
