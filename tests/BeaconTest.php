<?php
declare(strict_types=1);

use LVC\Beacon;

final class BeaconTest extends WP_UnitTestCase {

	private function footer_at( string $url ): string {
		$this->go_to( $url );
		return get_echo( array( LVC\beacon(), 'print' ) );
	}

	private function has_beacon( string $html ): bool {
		return str_contains( $html, 'id="' . Beacon::SCRIPT_ID . '"' );
	}

	public function test_printed_on_single_post_for_anonymous_with_id_and_rest_url(): void {
		$id = self::factory()->post->create();
		wp_set_current_user( 0 );

		$html = $this->footer_at( get_permalink( $id ) );

		$this->assertTrue( $this->has_beacon( $html ) );
		$this->assertSame( 1, substr_count( $html, 'id="' . Beacon::SCRIPT_ID . '"' ) );
		$url = rest_url( 'lvc/v1/views/' . $id );
		$this->assertStringContainsString( '})(' . $id . ',' . wp_json_encode( $url, JSON_UNESCAPED_SLASHES ) . ');', $html );
	}

	public function test_hooked_on_wp_footer(): void {
		$this->assertNotFalse( has_action( 'wp_footer' ) );
		$id = self::factory()->post->create();
		wp_set_current_user( 0 );
		$this->go_to( get_permalink( $id ) );

		$printed = '';
		foreach ( $GLOBALS['wp_filter']['wp_footer']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( $callback['function'] instanceof Closure ) {
					$printed .= get_echo( $callback['function'] );
				}
			}
		}
		$this->assertStringContainsString( 'id="' . Beacon::SCRIPT_ID . '"', $printed );
	}

	public function test_script_uses_beacon_then_credentialless_fetch_and_session_storage_only(): void {
		$script = LVC\beacon()->script( 42 );

		$this->assertStringContainsString( 'n.webdriver', $script );
		$this->assertStringContainsString( 'sessionStorage', $script );
		$this->assertStringContainsString( "'lvc:'+id", $script );
		$this->assertStringContainsString( 'sendBeacon(url)', $script );
		$this->assertStringContainsString( "credentials:'omit'", $script );
		$this->assertStringContainsString( 'keepalive:true', $script );
		$this->assertStringContainsString( "method:'POST'", $script );
		foreach ( array( 'cookie', 'localStorage', 'nonce', 'X-WP-Nonce' ) as $forbidden ) {
			$this->assertStringNotContainsStringIgnoringCase( $forbidden, $script );
		}
	}

	public function test_endpoint_url_cannot_close_the_script_tag(): void {
		$evil = 'http://example.org/wp-json/lvc/v1/views/7?x=</script><script>alert(1)</script>';
		add_filter( 'rest_url', static fn (): string => $evil );

		$script = LVC\beacon()->script( 7 );

		$this->assertStringNotContainsStringIgnoringCase( '</script', $script );
		$this->assertStringNotContainsString( '<', $script );
		$this->assertSame( 1, preg_match( '/\}\)\(7,("(?:[^"\\\\]|\\\\.)*")\);$/', $script, $m ) );
		$this->assertSame( $evil, json_decode( $m[1] ), 'the URL the browser gets is unchanged' );
	}

	public function test_not_printed_for_logged_in_user(): void {
		$id = self::factory()->post->create();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertFalse( $this->has_beacon( $this->footer_at( get_permalink( $id ) ) ) );
	}

	public function test_not_printed_on_preview(): void {
		$id = self::factory()->post->create();
		wp_set_current_user( 0 );

		$html = $this->footer_at( add_query_arg( 'preview', 'true', get_permalink( $id ) ) );

		$this->assertTrue( is_preview() );
		$this->assertFalse( $this->has_beacon( $html ) );
	}

	public function test_not_printed_on_uncounted_type_archive_or_home(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		self::factory()->post->create();
		wp_set_current_user( 0 );

		$this->assertFalse( $this->has_beacon( $this->footer_at( get_permalink( $page ) ) ) );
		$this->assertFalse( $this->has_beacon( $this->footer_at( home_url( '/' ) ) ) );
		$this->assertFalse( $this->has_beacon( $this->footer_at( get_post_type_archive_link( 'post' ) ?: home_url( '/?m=' . gmdate( 'Y' ) ) ) ) );
	}

	public function test_counted_types_follow_the_filter(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$post = self::factory()->post->create();
		wp_set_current_user( 0 );
		add_filter( 'lvc_post_types', static fn (): array => array( 'page' ) );

		$this->assertTrue( $this->has_beacon( $this->footer_at( get_permalink( $page ) ) ) );
		$this->assertFalse( $this->has_beacon( $this->footer_at( get_permalink( $post ) ) ) );
	}

	public function test_printing_writes_nothing_and_sets_no_cookie(): void {
		$id = self::factory()->post->create();
		wp_set_current_user( 0 );
		$this->go_to( get_permalink( $id ) );

		$writes = array();
		$spy    = static function ( string $q ) use ( &$writes ): string {
			if ( 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $q ) ) {
				$writes[] = $q;
			}
			return $q;
		};
		add_filter( 'query', $spy );
		$html = get_echo( array( LVC\beacon(), 'print' ) );
		remove_filter( 'query', $spy );

		$this->assertTrue( $this->has_beacon( $html ) );
		$this->assertSame( array(), $writes );
		$this->assertSame( 0, LVC\reader()->get( $id ) );
	}
}
