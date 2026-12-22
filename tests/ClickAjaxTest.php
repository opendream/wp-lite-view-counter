<?php
declare(strict_types=1);

use LVC\ClickEndpoint;

require_once __DIR__ . '/support/IsolatesPluginTables.php';
require_once __DIR__ . '/AjaxEndpointTest.php';

/** T24: the click endpoint through admin-ajax (I.clicks_ajax): same answers as the REST route. */
final class ClickAjaxTest extends WP_UnitTestCase {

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
		$this->dir          = sys_get_temp_dir() . '/lvc-click-ajax-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir . '/2026', 0777, true );
		file_put_contents( $this->dir . '/2026/a.pdf', 'x' );
		$dir = $this->dir;
		add_filter( 'upload_dir', static fn ( array $u ): array => array_merge( $u, array( 'basedir' => $dir, 'baseurl' => self::UPLOADS ) ) );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			static fn (): callable => static function ( $message, $title = '', $args = array() ): void {
				$args = wp_parse_args( $args, array( 'response' => 200 ) );
				throw new Lvc_Ajax_Died( is_scalar( $message ) ? (string) $message : '0', (int) $args['response'] );
			},
			99
		);
	}

	public function tear_down(): void {
		exec( 'rm -rf ' . escapeshellarg( $this->dir ) );
		$_SERVER = $this->saved_server;
		$_POST   = array();
		parent::tear_down();
		$this->empty_plugin_tables();
	}

	private function clicks(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COALESCE(SUM(clicks), 0) FROM `' . LVC\schema()->targets_table() . '`' );
	}

	/** @param array<string, mixed> $post */
	private function call( array $post, string $user_agent = self::BROWSER, string $method = 'POST', bool $logged_in = false ): Lvc_Ajax_Died {
		$_SERVER['REQUEST_METHOD']  = $method;
		$_SERVER['HTTP_USER_AGENT'] = $user_agent;
		$_POST                      = $post;
		try {
			do_action( ( $logged_in ? 'wp_ajax_' : 'wp_ajax_nopriv_' ) . ClickEndpoint::AJAX_ACTION );
		} catch ( Lvc_Ajax_Died $died ) {
			return $died;
		}
		$this->fail( 'handler returned without wp_die(); admin-ajax.php would print 0' );
	}

	public function test_both_hooks_are_registered(): void {
		$this->assertTrue( (bool) has_action( 'wp_ajax_nopriv_lvc_click' ) );
		$this->assertTrue( (bool) has_action( 'wp_ajax_lvc_click' ) );
	}

	public function test_file_click_answers_204_empty_for_anonymous_and_logged_in(): void {
		$died = $this->call( array( 'u' => self::UPLOADS . '/2026/a.pdf', 'p' => '0' ) );
		$this->assertSame( 204, $died->status );
		$this->assertSame( '', $died->body );
		$this->assertSame( 1, $this->clicks() );

		$this->assertSame( 204, $this->call( array( 'u' => self::UPLOADS . '/2026/a.pdf', 'p' => '0' ), self::BROWSER, 'POST', true )->status );
		$this->assertSame( 2, $this->clicks() );
	}

	public function test_fields_are_unslashed(): void {
		$id = self::factory()->post->create( array( 'post_content' => '<a href="https://o.example.com/a?x=\'1\'">x</a>' ) );
		// admin-ajax.php runs WordPress with magic quotes semantics: $_POST arrives slashed.
		$died = $this->call( wp_slash( array( 'u' => "https://o.example.com/a?x='1'", 'p' => (string) $id ) ) );

		$this->assertSame( 204, $died->status );
		$this->assertSame( 1, $this->clicks() );
	}

	/** @dataProvider bad_requests */
	public function test_bad_request_answers_404_empty_without_write( string $case ): void {
		[ $post, $method ] = match ( $case ) {
			'get'       => array( array( 'u' => self::UPLOADS . '/2026/a.pdf', 'p' => '0' ), 'GET' ),
			'no fields' => array( array(), 'POST' ),
			'no p'      => array( array( 'u' => self::UPLOADS . '/2026/a.pdf' ), 'POST' ),
			'array u'   => array( array( 'u' => array( 'x' ), 'p' => '0' ), 'POST' ),
			'missing'   => array( array( 'u' => self::UPLOADS . '/2026/b.pdf', 'p' => '0' ), 'POST' ),
			'link p0'   => array( array( 'u' => 'https://o.example.com/a', 'p' => '0' ), 'POST' ),
		};

		$died = $this->call( $post, self::BROWSER, $method );
		$this->assertSame( 404, $died->status );
		$this->assertSame( '', $died->body );
		$this->assertSame( 0, $this->clicks() );
	}

	public static function bad_requests(): array {
		$cases = array( 'get', 'no fields', 'no p', 'array u', 'missing', 'link p0' );
		return array_combine( $cases, array_map( static fn ( string $c ): array => array( $c ), $cases ) );
	}

	public function test_bot_answers_204_without_write(): void {
		$died = $this->call( array( 'u' => self::UPLOADS . '/2026/a.pdf', 'p' => '0' ), 'curl/8.4.0' );
		$this->assertSame( 204, $died->status );
		$this->assertSame( 0, $this->clicks() );
	}
}
