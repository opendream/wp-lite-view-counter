<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/** How a click target is shown in wp-admin: the one renderer for the Downloads & links list and the per-post history. */
final class TargetLabel {

	/** A file shows its name and links to the file; a link shows host and path and links out. The full URL is the title. */
	public static function html( ClickKind $kind, string $url, bool $strong ): string {
		$parts = wp_parse_url( $url );
		$path  = is_array( $parts ) ? (string) ( $parts['path'] ?? '' ) : '';
		if ( ClickKind::File === $kind ) {
			$name = basename( rawurldecode( $path ) );
			$text = '' === $name ? $url : $name;
			$rel  = '';
		} else {
			$host = is_array( $parts ) ? (string) ( $parts['host'] ?? '' ) : '';
			$text = '' === $host ? $url : $host . $path;
			$rel  = ' target="_blank" rel="noopener noreferrer"';
		}
		$link = sprintf( '<a%s href="%s" title="%s"%s>%s</a>', $strong ? ' class="row-title"' : '', esc_url( $url, array( 'http', 'https' ) ), esc_attr( $url ), $rel, esc_html( $text ) );

		return $strong ? "<strong>{$link}</strong>" : $link;
	}

	public static function kind_name( ClickKind $kind ): string {
		return ClickKind::File === $kind ? __( 'File', 'wp-lite-view-counter' ) : __( 'Link', 'wp-lite-view-counter' );
	}
}

/** Clicks on the targets of one post for a history range (I.history v1.2): one SELECT, no writes (V24, V39). */
final class ClickHistory {

	private PeriodViews $clicks;

	public function __construct( private \wpdb $db, private Schema $schema ) {
		$this->clicks = PeriodViews::clicks( $schema );
	}

	/**
	 * Targets clicked from `$post_id` in the range, most clicks first, then by target.
	 *
	 * @return array<int, array{kind: ClickKind, url: string, clicks: int}>
	 */
	public function rows( int $post_id, Period $period ): array {
		if ( null === $period->start || null === $period->end ) {
			return array();
		}
		$sql  = "SELECT t.kind AS kind, t.url AS url, p.v AS clicks FROM ({$this->clicks->sql( $period, $post_id )}) p INNER JOIN `{$this->schema->targets_table()}` t ON t.target = p.target ORDER BY p.v DESC, p.target";
		$out  = array();
		foreach ( (array) $this->db->get_results( $sql, ARRAY_A ) as $row ) {
			$kind = ClickKind::tryFrom( (int) $row['kind'] );
			if ( null !== $kind ) {
				$out[] = array( 'kind' => $kind, 'url' => (string) $row['url'], 'clicks' => (int) $row['clicks'] );
			}
		}

		return $out;
	}
}
