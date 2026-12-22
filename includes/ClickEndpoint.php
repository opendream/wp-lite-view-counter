<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * The click endpoint (I.clicks_rest; I.clicks_ajax reuses `answer_click()`).
 *
 * Bot filtering and the countable-post check stay with `Endpoint`, which this class asks, so there is one owner
 * for each. Order: bot (V7), field shape, `Target::parse` (V33), link-in-content (V34). An accepted click makes
 * exactly one call to the recorder and nothing else (V32); nothing about the client is kept (V41).
 */
final class ClickEndpoint {

	public const REST_ROUTE  = '/clicks';
	public const AJAX_ACTION = 'lvc_click';
	public const MAX_URL     = 4096;

	private Endpoint $views;

	private Config $config;

	/** @var callable(Click): mixed */
	private $record;

	/** @param callable(Click): mixed $record Writes one click to the buffer. */
	public function __construct( Endpoint $views, Config $config, callable $record ) {
		$this->views  = $views;
		$this->config = $config;
		$this->record = $record;
	}

	/** HTTP status for a click on `$u` from post `$p` sent with `$user_agent`: 204 or 404. Records the click when it counts. */
	public function answer_click( string $u, string $p, string $user_agent ): int {
		if ( $this->views->is_bot( $user_agent ) ) {
			return 204;
		}
		if ( strlen( $u ) > self::MAX_URL || 1 !== preg_match( '/^(0|[1-9]\d{0,18})$/', $p ) ) {
			return 404;
		}
		$post_id    = (int) $p;
		$uploads    = UploadsDir::current();
		$extensions = $this->config->download_extensions();
		$target     = Target::parse( $u, $uploads, (string) wp_parse_url( home_url(), PHP_URL_HOST ), $extensions );
		if ( null === $target ) {
			return 404;
		}

		if ( ClickKind::Link === $target->kind ) {
			if ( ! $this->views->is_countable( $post_id ) || ! $this->content_links_to( $post_id, $target, $uploads, $extensions ) ) {
				return 404;
			}
		} elseif ( ! $this->views->is_countable( $post_id ) ) {
			$post_id = 0; // V34: a file click from anywhere counts; the source is kept only when it is a counted post.
		}

		( $this->record )( new Click( $target, $post_id, Day::today() ) );
		return 204;
	}

	/**
	 * True when the raw `post_content` of the post holds an `<a href>` that, resolved against the permalink as a
	 * browser does (V42), names `$target` (V34).
	 *
	 * @param string[] $extensions
	 */
	private function content_links_to( int $post_id, Target $target, UploadsDir $uploads, array $extensions ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! str_contains( $post->post_content, '<' ) ) {
			return false;
		}
		$base = BrowserUrl::parse( (string) get_permalink( $post ) );
		if ( null === $base ) {
			return false;
		}
		$html = new \WP_HTML_Tag_Processor( $post->post_content );
		while ( $html->next_tag( 'a' ) ) {
			$href = $html->get_attribute( 'href' ); // Entity-decoded, as the browser sees it.
			if ( is_string( $href ) && $target->is_named_by( $href, $base, $uploads, $extensions ) ) {
				return true;
			}
		}
		return false;
	}

	/** `rest_api_init`. */
	public function register_rest(): void {
		register_rest_route(
			Endpoint::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public function rest( \WP_REST_Request $request ): \WP_REST_Response {
		$u      = $request->get_param( 'u' );
		$p      = $request->get_param( 'p' );
		$status = is_string( $u ) && is_string( $p )
			? $this->answer_click( $u, $p, (string) $request->get_header( 'user_agent' ) )
			: 404;

		return new \WP_REST_Response( null, $status );
	}

	/** `wp_ajax_nopriv_lvc_click` and `wp_ajax_lvc_click` (I.clicks_ajax). POST only, fields in the body; same ending as `Endpoint::ajax()`. */
	public function ajax(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : '';
		$u      = isset( $_POST['u'] ) && is_string( $_POST['u'] ) ? wp_unslash( $_POST['u'] ) : null;
		$p      = isset( $_POST['p'] ) && is_string( $_POST['p'] ) ? wp_unslash( $_POST['p'] ) : null;
		$agent  = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '';

		$status = 'POST' === $method && null !== $u && null !== $p ? $this->answer_click( $u, $p, $agent ) : 404;

		wp_die( '', '', array( 'response' => $status ) );
	}
}

function click_endpoint(): ClickEndpoint {
	static $endpoint = null;

	return $endpoint ??= new ClickEndpoint( endpoint(), config(), static fn ( Click $click ): bool => recorder()->record_click( $click ) );
}
