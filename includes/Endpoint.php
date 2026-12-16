<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * The view endpoint (I.rest; I.ajax reuses `answer()`).
 *
 * Bots are dropped before the post lookup so they cost no query (V7). An accepted view makes
 * exactly one call to the recorder and nothing else (V8): no cookie, no meta, no option, and
 * nothing about the client is kept (V1, V2, V17).
 */
final class Endpoint {

	public const REST_NAMESPACE = 'lvc/v1';
	public const REST_ROUTE     = '/views/(?P<id>\\d+)';
	public const AJAX_ACTION    = 'lvc_view';

	private Config $config;

	/** @var callable(int): mixed */
	private $record;

	/**
	 * @param callable(int): mixed $record Writes one view of a post to the buffer.
	 */
	public function __construct( Config $config, callable $record ) {
		$this->config = $config;
		$this->record = $record;
	}

	/** HTTP status for a view of `$post_id` sent with `$user_agent`: 204 or 404. Records the view when it counts. */
	public function answer( int $post_id, string $user_agent ): int {
		if ( $this->is_bot( $user_agent ) ) {
			return 204;
		}
		if ( ! $this->is_countable( $post_id ) ) {
			return 404;
		}
		( $this->record )( $post_id );
		return 204;
	}

	public function is_bot( string $user_agent ): bool {
		$user_agent = trim( $user_agent );
		if ( '' === $user_agent ) {
			return true;
		}
		// A broken filtered pattern must not print a warning into the response; use the default instead.
		$matched = @preg_match( $this->config->bot_pattern(), $user_agent );
		if ( false === $matched ) {
			$matched = preg_match( Config::DEFAULT_BOT_PATTERN, $user_agent );
		}
		return 1 === $matched;
	}

	/** A published post of a counted type (V6). */
	public function is_countable( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}
		$post = get_post( $post_id );

		return $post instanceof \WP_Post
			&& 'publish' === $post->post_status
			&& in_array( $post->post_type, $this->config->post_types(), true );
	}

	/** `rest_api_init`. */
	public function register_rest(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * `wp_ajax_nopriv_lvc_view` and `wp_ajax_lvc_view` (I.ajax). POST only, id in the query string.
	 * Ends the request through `wp_die()` with an empty body: returning would let admin-ajax.php print `0`,
	 * and the Ajax die handler answers 200 unless given the status.
	 */
	public function ajax(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : '';
		$id     = isset( $_GET['id'] ) && is_string( $_GET['id'] ) ? $_GET['id'] : '';
		$agent  = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '';

		$status = 'POST' === $method && 1 === preg_match( '/^\d{1,19}$/', $id ) ? $this->answer( (int) $id, $agent ) : 404;

		wp_die( '', '', array( 'response' => $status ) );
	}

	public function rest( \WP_REST_Request $request ): \WP_REST_Response {
		$status = $this->answer( (int) $request['id'], (string) $request->get_header( 'user_agent' ) );

		return new \WP_REST_Response( null, $status );
	}
}

function endpoint(): Endpoint {
	static $endpoint = null;

	return $endpoint ??= new Endpoint( config(), static fn ( int $post_id ): bool => recorder()->record( $post_id ) );
}
