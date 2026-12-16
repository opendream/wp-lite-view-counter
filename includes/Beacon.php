<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * The view beacon (I.beacon): a small inline script in `wp_footer` that POSTs one view per post per tab.
 *
 * Everything it needs (post id, endpoint URL) is in the HTML, with no nonce, so a page served from a
 * full-page cache still counts (V18). It skips `navigator.webdriver` and repeats in the same tab
 * (`sessionStorage`); it reads and writes no cookie and no `localStorage` (V1).
 */
final class Beacon {

	public const SCRIPT_ID = 'lvc-beacon';

	private Config $config;

	public function __construct( Config $config ) {
		$this->config = $config;
	}

	/** `wp_footer`. */
	public function print(): void {
		$post_id = $this->post_id();
		if ( null === $post_id ) {
			return;
		}
		wp_print_inline_script_tag( $this->script( $post_id ), array( 'id' => self::SCRIPT_ID ) );
	}

	/** The post the current request should count, or null when no beacon belongs on this page. */
	public function post_id(): ?int {
		if ( is_user_logged_in() || is_preview() || ! is_singular( $this->config->post_types() ) ) {
			return null;
		}
		$post_id = (int) get_queried_object_id();

		return $post_id > 0 ? $post_id : null;
	}

	/** Endpoint URL for one post's view: REST, or admin-ajax when `LVC_ENDPOINT` is `ajax`. Not HTML-escaped: it goes into JSON (`script()` hex-escapes `<` and `>`). */
	public function url( int $post_id ): string {
		if ( 'ajax' === $this->config->endpoint() ) {
			return add_query_arg(
				array(
					'action' => Endpoint::AJAX_ACTION,
					'id'     => $post_id,
				),
				admin_url( 'admin-ajax.php' )
			);
		}
		return rest_url( Endpoint::REST_NAMESPACE . '/views/' . $post_id );
	}

	public function script( int $post_id ): string {
		$args = wp_json_encode( $post_id ) . ',' . wp_json_encode( $this->url( $post_id ), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG );

		// Storage that throws (blocked or full) means a repeat cannot be detected: skip rather than count twice (V18).
		return '(function(id,url){var n=navigator;if(n.webdriver)return;'
			. "try{var s=window.sessionStorage,k='lvc:'+id;if(s.getItem(k))return;s.setItem(k,'1')}catch(e){return}"
			. 'if(n.sendBeacon&&n.sendBeacon(url))return;'
			. "if(window.fetch)fetch(url,{method:'POST',keepalive:true,credentials:'omit'}).catch(function(){})"
			. '})(' . $args . ');';
	}
}

function beacon(): Beacon {
	static $beacon = null;

	return $beacon ??= new Beacon( config() );
}
