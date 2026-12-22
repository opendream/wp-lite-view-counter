<?php
declare(strict_types=1);

use LVC\Beacon;
use LVC\Config;
use LVC\Endpoint;

require_once __DIR__ . '/support/IsolatesPluginTables.php';

/** Thrown by the test's wp_die handler so the handler stops like a real request does. */
final class Lvc_Ajax_Died extends RuntimeException {
	public function __construct( public readonly string $body, public readonly int $status ) {
		parent::__construct( 'wp_die' );
	}
}

/** I.ajax: same answers as I.rest (V6, V7, V8), through admin-ajax hooks. */
final class AjaxEndpointTest extends WP_UnitTestCase {

	use IsolatesPluginTables;

	private const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

	/** @var array<string, mixed> */
	private array $saved_server = array();

	/** @var array<string, mixed> */
	private array $saved_get = array();

	public function set_up(): void {
		parent::set_up();
		$this->empty_plugin_tables();
		$this->saved_server = $_SERVER;
		$this->saved_get    = $_GET;
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			static fn (): callable => static function ( $message, $title = '', $args = array() ): void {
				$args = wp_parse_args( $args, array( 'response' => 200 ) ); // _ajax_wp_die_handler's default.
				throw new Lvc_Ajax_Died( is_scalar( $message ) ? (string) $message : '0', (int) $args['response'] );
			},
			99
		);
	}

	public function tear_down(): void {
		$_SERVER = $this->saved_server;
		$_GET    = $this->saved_get;
		parent::tear_down();
		$this->empty_plugin_tables();
	}

	private function views( int $post_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT views FROM `' . LVC\schema()->table() . '` WHERE post_id = %d', $post_id ) );
	}

	private function total_views(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COALESCE(SUM(views), 0) FROM `' . LVC\schema()->table() . '`' );
	}

	/** Fires the admin-ajax hook the way admin-ajax.php does; returns the response. */
	private function call( ?string $id, string $user_agent = self::BROWSER, string $method = 'POST', bool $logged_in = false ): Lvc_Ajax_Died {
		$_SERVER['REQUEST_METHOD']  = $method;
		$_SERVER['HTTP_USER_AGENT'] = $user_agent;
		unset( $_GET['id'] );
		if ( null !== $id ) {
			$_GET['id'] = $id;
		}
		$_GET['action'] = Endpoint::AJAX_ACTION;

		try {
			do_action( ( $logged_in ? 'wp_ajax_' : 'wp_ajax_nopriv_' ) . Endpoint::AJAX_ACTION );
		} catch ( Lvc_Ajax_Died $died ) {
			return $died;
		}
		$this->fail( 'handler returned without wp_die(); admin-ajax.php would print 0' );
	}

	public function test_both_hooks_are_registered(): void {
		$this->assertTrue( has_action( 'wp_ajax_nopriv_lvc_view' ) );
		$this->assertTrue( has_action( 'wp_ajax_lvc_view' ) );
	}

	public function test_published_post_answers_204_empty_and_adds_one(): void {
		$id = self::factory()->post->create();

		$died = $this->call( (string) $id );
		$this->assertSame( 204, $died->status );
		$this->assertSame( '', $died->body );
		$this->assertSame( 1, $this->views( $id ) );

		$died = $this->call( (string) $id, self::BROWSER, 'POST', true );
		$this->assertSame( 204, $died->status );
		$this->assertSame( 2, $this->views( $id ) );
	}

	/** @dataProvider not_countable */
	public function test_bad_request_answers_404_without_write( string $case ): void {
		$post  = self::factory()->post->create();
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$page  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		[ $id, $method ] = match ( $case ) {
			'draft'    => array( (string) $draft, 'POST' ),
			'page'     => array( (string) $page, 'POST' ),
			'missing'  => array( (string) ( $post + 1000 ), 'POST' ),
			'zero'     => array( '0', 'POST' ),
			'letters'  => array( 'abc', 'POST' ),
			'mixed'    => array( $post . 'x', 'POST' ),
			'negative' => array( '-' . $post, 'POST' ),
			'no id'    => array( null, 'POST' ),
			'get'      => array( (string) $post, 'GET' ),
		};

		$died = $this->call( $id, self::BROWSER, $method );
		$this->assertSame( 404, $died->status );
		$this->assertSame( '', $died->body );
		$this->assertSame( 0, $this->total_views() );
	}

	public static function not_countable(): array {
		$cases = array( 'draft', 'page', 'missing', 'zero', 'letters', 'mixed', 'negative', 'no id', 'get' );
		return array_combine( $cases, array_map( static fn ( string $c ): array => array( $c ), $cases ) );
	}

	/** @dataProvider bots */
	public function test_bot_or_empty_user_agent_answers_204_without_write( string $user_agent ): void {
		$id = self::factory()->post->create();

		$died = $this->call( (string) $id, $user_agent );
		$this->assertSame( 204, $died->status );
		$this->assertSame( '', $died->body );
		$this->assertSame( 0, $this->views( $id ) );
	}

	public static function bots(): array {
		return array(
			'empty'     => array( '' ),
			'googlebot' => array( 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' ),
			'curl'      => array( 'curl/8.4.0' ),
		);
	}

	public function test_accepted_view_is_one_transaction_over_the_counts_tables_only(): void {
		$id = self::factory()->post->create();
		$this->call( (string) self::factory()->post->create() ); // Warm per-request caches.
		$meta = get_post_meta( $id );

		$writes = array();
		$spy    = static function ( string $q ) use ( &$writes ): string {
			if ( 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $q ) ) {
				$writes[] = $q;
			}
			return $q;
		};
		$tables = array( LVC\schema()->table(), LVC\schema()->days_table(), LVC\schema()->months_table() );
		add_filter( 'query', $spy );
		$died = $this->call( (string) $id );
		remove_filter( 'query', $spy );

		$this->assertSame( 204, $died->status );
		$this->assertCount( 3, $writes, 'counts, days and months (V25)' );
		foreach ( $writes as $i => $write ) {
			$this->assertStringStartsWith( 'INSERT INTO `' . $tables[ $i ] . '` ', $write );
			$this->assertStringNotContainsString( 'meta', $write );
			$this->assertStringNotContainsString( 'options', $write );
			$this->assertStringNotContainsString( self::BROWSER, $write );
		}
		$this->assertSame( $meta, get_post_meta( $id ) );
	}

	private static function beacon_for( ?string $endpoint ): Beacon {
		return new Beacon( new Config( static fn ( string $name ): mixed => 'LVC_ENDPOINT' === $name ? $endpoint : null, false ) );
	}

	public function test_beacon_url_follows_the_endpoint_mode(): void {
		$ajax = self::beacon_for( 'ajax' );
		$this->assertSame( admin_url( 'admin-ajax.php' ) . '?action=lvc_view&id=42', $ajax->url( 42 ) );
		$this->assertStringContainsString( '"' . admin_url( 'admin-ajax.php' ) . '?action=lvc_view&id=42"', $ajax->script( 42 ) );

		foreach ( array( null, 'rest', 'bogus' ) as $mode ) {
			$this->assertSame( rest_url( 'lvc/v1/views/42' ), self::beacon_for( $mode )->url( 42 ), (string) $mode );
		}
	}

	public function test_rest_route_stays_registered_in_ajax_mode(): void {
		// Pages cached before a switch to ajax still carry the REST URL; they keep counting.
		$this->assertArrayHasKey( '/lvc/v1/views/(?P<id>\\d+)', rest_get_server()->get_routes() );
	}
}
