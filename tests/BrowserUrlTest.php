<?php
declare(strict_types=1);

use LVC\BrowserUrl;

/**
 * V42: the one serialiser for click `u` and content hrefs. Expected values are what Chromium's `a.href` reads
 * (`new URL( href, base ).href`, fragment dropped), recorded 2026-12-22 from Playwright Chromium.
 */
final class BrowserUrlTest extends WP_UnitTestCase {

	/** @dataProvider browser_hrefs */
	public function test_serialises_like_a_browser_and_is_idempotent( string $href, ?string $base, ?string $want ): void {
		$url = BrowserUrl::parse( $href, null === $base ? null : BrowserUrl::parse( $base ) );

		$this->assertSame( $want, $url?->href() );
		if ( null !== $want ) {
			$this->assertSame( $want, BrowserUrl::parse( $want )?->href(), 'idempotent' );
		}
	}

	public static function browser_hrefs(): array {
		$post   = 'https://example.org/2026/12/post/?old=1';
		$plain  = 'http://example.org/?p=5';
		$thai   = 'https://news.example.com/%E0%B8%82%E0%B9%88%E0%B8%B2%E0%B8%A7?q=%E0%B8%AA%E0%B8%A7%E0%B8%B1%E0%B8%AA%E0%B8%94%E0%B8%B5%20%E0%B8%84%E0%B8%A3%E0%B8%B1%E0%B8%9A&n=1';
		return array(
			// The review inputs (B3).
			'bare host'                  => array( 'https://example.com', null, 'https://example.com/' ),
			'bare host + query'          => array( 'https://example.com?x=1', null, 'https://example.com/?x=1' ),
			'protocol-relative'          => array( '//EXAMPLE.com/x', $plain, 'http://example.com/x' ),
			'default port https'         => array( 'https://example.com:443/a', null, 'https://example.com/a' ),
			'default port http'          => array( 'http://example.com:80/a', null, 'http://example.com/a' ),
			'dot segments'               => array( 'https://example.com/a/../b', null, 'https://example.com/b' ),
			'quote in path'              => array( 'https://example.com/a"b', null, 'https://example.com/a%22b' ),
			'apostrophe in query'        => array( "https://example.com/a?q='x'", null, 'https://example.com/a?q=%27x%27' ),
			'braces in path'             => array( 'https://example.com/{x}', null, 'https://example.com/%7Bx%7D' ),
			// Scheme, host, port.
			'case'                       => array( 'HTTPS://Example.COM/Path/File.PDF', null, 'https://example.com/Path/File.PDF' ),
			'other port kept'            => array( 'https://example.com:80/a', null, 'https://example.com:80/a' ),
			'empty port'                 => array( 'https://example.com:/a', null, 'https://example.com/a' ),
			'leading zero port'          => array( 'https://example.com:0443/a', null, 'https://example.com/a' ),
			'port too big'               => array( 'https://example.com:65536/a', null, null ),
			'port not a number'          => array( 'https://example.com:8x/a', null, null ),
			'percent-encoded host'       => array( 'https://EX%41MPLE.com/', null, 'https://example.com/' ),
			'space in host'              => array( 'https://exa%20mple.com/', null, null ), // WHATWG; Chromium alone keeps it.
			'forbidden host code point'  => array( 'https://exa<mple.com/', null, null ),
			'trailing dot host'          => array( 'https://example.com./', null, 'https://example.com./' ),
			'ipv4 short and hex'         => array( 'http://0x7f.1/', null, 'http://127.0.0.1/' ),
			'ipv4 octal'                 => array( 'http://0300.0250.1/', null, 'http://192.168.0.1/' ),
			'ipv4 one number'            => array( 'http://4294967295/', null, 'http://255.255.255.255/' ),
			'ipv4 out of range'          => array( 'http://192.168.0.257/', null, null ),
			'ipv4 bad octal'             => array( 'http://1.2.3.09/', null, null ),
			'name ending in a number'    => array( 'http://foo.1/', null, null ),
			'ipv6 compressed'            => array( 'http://[2001:DB8:0:0:1:0:0:1]/', null, 'http://[2001:db8::1:0:0:1]/' ),
			'ipv6 first longest run'     => array( 'http://[1:0:0:2:0:0:0:3]/', null, 'http://[1:0:0:2::3]/' ),
			'ipv6 single zero piece'     => array( 'http://[::1:2:3:4:5:6:7]/', null, 'http://[0:1:2:3:4:5:6:7]/' ),
			'ipv6 embedded ipv4'         => array( 'http://[0:0:0:0:0:ffff:1.2.3.4]:80/', null, 'http://[::ffff:102:304]/' ),
			'ipv6 invalid'               => array( 'http://[zz::1]/', null, null ),
			// Userinfo.
			'userinfo kept'              => array( 'https://User:Pw@Example.com:8080/A', null, 'https://User:Pw@example.com:8080/A' ),
			'empty password'             => array( 'https://user:@example.com/a', null, 'https://user@example.com/a' ),
			'empty userinfo'             => array( 'https://@example.com/a', null, 'https://example.com/a' ),
			'two at signs'               => array( 'https://a@b@example.com/a', null, 'https://a%40b@example.com/a' ),
			'no host after userinfo'     => array( 'https://example.com@', null, null ),
			// Path.
			'dot segments, trailing'     => array( 'https://example.com/a/./b/.', null, 'https://example.com/a/b/' ),
			'encoded dot segments'       => array( 'https://example.com/a/%2e%2E/b/%2E', null, 'https://example.com/b/' ),
			'dot dot above the root'     => array( 'https://example.com/../../a', null, 'https://example.com/a' ),
			'backslash'                  => array( 'https:\\\\example.com\\a\\b', null, 'https://example.com/a/b' ),
			'extra slashes'              => array( 'https:///example.com/a', null, 'https://example.com/a' ),
			'caret and backtick'         => array( 'https://example.com/a^b`c?d`e{f}', null, 'https://example.com/a%5Eb%60c?d`e{f}' ),
			'pipe'                       => array( 'https://example.com/a|b?c|d', null, 'https://example.com/a%7Cb?c|d' ), // Chromium; WHATWG keeps `|`.
			'space'                      => array( 'https://example.com/a b?c d', null, 'https://example.com/a%20b?c%20d' ),
			'thai path and query'        => array( 'https://news.example.com/ข่าว?q=สวัสดี ครับ&n=1', null, $thai ),
			'emoji'                      => array( 'https://example.com/😀', null, 'https://example.com/%F0%9F%98%80' ),
			'percent kept as is'         => array( 'https://example.com/%zz/%?x=%2&y=%e0', null, 'https://example.com/%zz/%?x=%2&y=%e0' ),
			'encoded slash kept'         => array( 'https://example.com/a%2fb%2F', null, 'https://example.com/a%2fb%2F' ),
			'sub-delims kept'            => array( "https://example.com/~u/(1)!*'\$,;=:@&+", null, "https://example.com/~u/(1)!*'\$,;=:@&+" ),
			'angle brackets'             => array( 'https://example.com/<x>?<y>', null, 'https://example.com/%3Cx%3E?%3Cy%3E' ),
			'control bytes'              => array( "https://example.com/a\x01b?c\x7Fd", null, 'https://example.com/a%01b?c%7Fd' ),
			'surrounding space, tab, nl' => array( "\x01  https://exa\tmple.com/a\nb \n", null, 'https://example.com/ab' ),
			'empty query kept'           => array( 'https://example.com/?', null, 'https://example.com/?' ),
			'fragment dropped'           => array( 'https://example.com?a#b?c', null, 'https://example.com/?a' ),
			// Relative to the post permalink.
			'relative path'              => array( 'foo/bar', $post, 'https://example.org/2026/12/post/foo/bar' ),
			'relative dot dot'           => array( '../up.pdf', $post, 'https://example.org/2026/12/up.pdf' ),
			'root relative'              => array( '/root/x', $post, 'https://example.org/root/x' ),
			'query only'                 => array( '?q=1', $post, 'https://example.org/2026/12/post/?q=1' ),
			'fragment only'              => array( '#f', $post, $post ),
			'empty href'                 => array( '', $post, $post ),
			'same scheme, no slashes'    => array( 'http:example.com/a', $plain, 'http://example.org/example.com/a' ),
			'other scheme, no slashes'   => array( 'https:example.com/a', $plain, 'https://example.com/a' ),
			'backslash authority'        => array( '\\\\example.com\\x', $plain, 'http://example.com/x' ),
			'relative file with space'   => array( 'wp-content/uploads/a b.pdf', $plain, 'http://example.org/wp-content/uploads/a%20b.pdf' ),
			// Not http(s).
			'relative without a base'    => array( '/relative', null, null ),
			'ftp'                        => array( 'ftp://example.com/a', null, null ),
			'mailto'                     => array( 'mailto:a@b.c', null, null ),
			'javascript'                 => array( 'javascript:alert(1)', null, null ),
			'no host'                    => array( 'https://', null, null ),
		);
	}

	public function test_idn_host_becomes_punycode(): void {
		if ( ! function_exists( 'idn_to_ascii' ) ) {
			$this->assertNull( BrowserUrl::parse( 'https://ตัวอย่าง.com/a' ), 'without intl a non-ASCII host does not parse (C25)' );
			$this->markTestSkipped( 'intl is not available; such links are documented as not counted (C25).' );
		}
		$this->assertSame( 'https://xn--72c1a1bt4awk9o.com/a', BrowserUrl::parse( 'https://ตัวอย่าง.com/a' )?->href() );
		$this->assertSame( 'https://xn--xample-9ua.com/a', BrowserUrl::parse( 'https://ÉXAMPLE.com/a' )?->href() );
	}
}
