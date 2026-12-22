<?php
declare(strict_types=1);

use LVC\ClickScript;
use LVC\Config;

/** I.clickscript, V35: where the script is printed and what it carries. */
final class ClickScriptTest extends WP_UnitTestCase {

	private function footer_at( string $url ): string {
		$this->go_to( $url );
		return get_echo( array( LVC\click_script(), 'print' ) );
	}

	private function has_script( string $html ): bool {
		return str_contains( $html, 'id="' . ClickScript::SCRIPT_ID . '"' );
	}

	public function test_printed_for_anonymous_on_a_page_that_is_not_a_single_post(): void {
		wp_set_current_user( 0 );

		$html = $this->footer_at( home_url( '/' ) );

		$this->assertTrue( $this->has_script( $html ) );
		$this->assertSame( 1, substr_count( $html, 'id="' . ClickScript::SCRIPT_ID . '"' ) );
		$this->assertStringContainsString( '"url":"' . rest_url( 'lvc/v1/clicks' ) . '"', $html );
		$this->assertStringContainsString( '"post":0', $html );
		$this->assertStringContainsString( '"ext":["pdf",', $html );
		$this->assertStringContainsString( '"host":"example.org"', $html );
		$this->assertStringContainsString( '"up":"' . wp_upload_dir( null, false )['baseurl'] . '"', str_replace( '\/', '/', $html ) );
	}

	public function test_carries_the_source_post_on_a_counted_single(): void {
		$id = self::factory()->post->create();
		wp_set_current_user( 0 );

		$this->assertStringContainsString( '"post":' . $id, $this->footer_at( get_permalink( $id ) ) );
	}

	public function test_not_printed_for_logged_in_users_or_previews(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( $this->has_script( $this->footer_at( home_url( '/' ) ) ) );

		wp_set_current_user( 0 );
		$id = self::factory()->post->create();
		$this->assertFalse( $this->has_script( $this->footer_at( get_permalink( $id ) . '&preview=true' ) ) );
	}

	public function test_hooked_on_wp_footer(): void {
		wp_set_current_user( 0 );
		$this->go_to( home_url( '/' ) );
		$printed = '';
		foreach ( $GLOBALS['wp_filter']['wp_footer']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( $callback['function'] instanceof Closure ) {
					$printed .= get_echo( $callback['function'] );
				}
			}
		}
		$this->assertStringContainsString( 'id="' . ClickScript::SCRIPT_ID . '"', $printed );
	}

	public function test_url_follows_the_endpoint_mode(): void {
		$lookup = static fn ( ?string $mode ): Config => new Config( static fn ( string $name ): mixed => 'LVC_ENDPOINT' === $name ? $mode : null, false );

		$ajax = new ClickScript( $lookup( 'ajax' ), LVC\beacon() );
		$this->assertSame( admin_url( 'admin-ajax.php' ) . '?action=lvc_click', $ajax->url() );
		$rest = new ClickScript( $lookup( null ), LVC\beacon() );
		$this->assertSame( rest_url( 'lvc/v1/clicks' ), $rest->url() );
	}

	public function test_script_is_non_blocking_and_stores_nothing_but_session_state(): void {
		$script = LVC\click_script()->script();

		$this->assertStringContainsString( 'n.webdriver', $script );
		$this->assertStringContainsString( "'lvc:c:'+a.href", $script );
		$this->assertStringContainsString( "addEventListener('click',on,true)", $script );
		$this->assertStringContainsString( "addEventListener('auxclick'", $script );
		$this->assertStringContainsString( 'e.button===1', $script );
		$this->assertStringContainsString( "credentials:'omit'", $script );
		$this->assertStringContainsString( 'keepalive:true', $script );
		foreach ( array( 'cookie', 'localStorage', 'preventDefault', 'nonce', 'await' ) as $forbidden ) {
			$this->assertStringNotContainsStringIgnoringCase( $forbidden, $script );
		}
	}

	public function test_json_cannot_close_the_script_tag(): void {
		add_filter( 'lvc_download_extensions', static fn (): array => array( 'pdf</script><b>' ) );
		$this->assertStringNotContainsString( '</script', LVC\click_script()->script() );
	}
}
