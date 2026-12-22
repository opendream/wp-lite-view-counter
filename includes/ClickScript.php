<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * The click script (I.clickscript): an inline script in `wp_footer` that POSTs one click per target per tab.
 *
 * Like the view beacon it needs no nonce, so a page served from a full-page cache still counts (V35). The
 * client check only avoids useless requests; the server decides (V33, V34). It never calls `preventDefault`
 * and never waits, so navigation is not delayed. No cookie, no `localStorage`.
 */
final class ClickScript {

	public const SCRIPT_ID = 'lvc-clicks';

	private Config $config;

	private Beacon $beacon;

	public function __construct( Config $config, Beacon $beacon ) {
		$this->config = $config;
		$this->beacon = $beacon;
	}

	/** `wp_footer`. */
	public function print(): void {
		if ( is_user_logged_in() || is_preview() || is_admin() ) {
			return;
		}
		wp_print_inline_script_tag( $this->script(), array( 'id' => self::SCRIPT_ID ) );
	}

	/** Endpoint URL: REST, or admin-ajax when `LVC_ENDPOINT` is `ajax`. Not HTML-escaped: it goes into JSON. */
	public function url(): string {
		if ( 'ajax' === $this->config->endpoint() ) {
			return add_query_arg( 'action', ClickEndpoint::AJAX_ACTION, admin_url( 'admin-ajax.php' ) );
		}
		return rest_url( Endpoint::REST_NAMESPACE . ClickEndpoint::REST_ROUTE );
	}

	public function script(): string {
		$data = wp_json_encode(
			array(
				'url'  => $this->url(),
				'up'   => UploadsDir::current()->baseurl,
				'ext'  => array_values( $this->config->download_extensions() ),
				'host' => strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
				'post' => $this->beacon->post_id() ?? 0,
			),
			JSON_UNESCAPED_SLASHES | JSON_HEX_TAG
		);

		// Storage that throws (blocked or full) means a repeat cannot be detected: skip rather than count twice (V35).
		return '(function(c){var n=navigator,d=document;if(n.webdriver)return;var ub;try{ub=new URL(c.up)}catch(e){return}'
			. "var base=ub.pathname.replace(/\\/?\$/,'/');"
			. 'function hint(u){var p=u.pathname;'
			. "if(u.hostname===ub.hostname&&p.indexOf(base)===0){var m=/\\.([^.\\/]+)\$/.exec(p);return !!m&&c.ext.indexOf(m[1].toLowerCase())>-1}"
			. 'return u.hostname!==c.host&&c.post>0}'
			. 'function on(e){var a=e.target&&e.target.closest&&e.target.closest("a[href]");if(!a)return;var u;'
			. "try{u=new URL(a.href)}catch(x){return}if(u.protocol!=='http:'&&u.protocol!=='https:'||!hint(u))return;"
			. "try{var s=window.sessionStorage,k='lvc:c:'+a.href;if(s.getItem(k))return;s.setItem(k,'1')}catch(x){return}"
			. "var b=new URLSearchParams({u:a.href,p:String(c.post)});"
			. 'if(n.sendBeacon&&n.sendBeacon(c.url,b))return;'
			. "if(window.fetch)fetch(c.url,{method:'POST',body:b,keepalive:true,credentials:'omit'}).catch(function(){})}"
			. "d.addEventListener('click',on,true);"
			. "d.addEventListener('auxclick',function(e){if(e.button===1)on(e)},true)"
			. '})(' . $data . ');';
	}
}

function click_script(): ClickScript {
	static $script = null;

	return $script ??= new ClickScript( config(), beacon() );
}
