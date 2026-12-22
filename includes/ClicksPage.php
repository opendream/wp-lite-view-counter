<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/** Sort choices of the Downloads & links page (I.clicks_admin). */
enum ClickSort: string {
	case Clicks = 'clicks';
	case Url    = 'url';
	case Period = 'period';

	public function default_order(): Order {
		return self::Url === $this ? Order::Asc : Order::Desc;
	}
}

/**
 * Validated request of the Downloads & links page: a param outside its I.clicks_admin allowlist
 * gets its default (V24, V39).
 */
final class ClicksRequest {

	public const PER_PAGE   = 20;
	public const KIND_PARAM = 'lvc_kind';

	public function __construct(
		public readonly ClickSort $sort,
		public readonly Order $order,
		public readonly ?ClickKind $kind,
		public readonly string $search,
		public readonly int $paged,
		public readonly Period $period
	) {}

	/** @param array<mixed> $get */
	public static function parse( array $get, Day $today ): self {
		$text = static fn ( string $key ): ?string => isset( $get[ $key ] ) && is_string( $get[ $key ] ) ? $get[ $key ] : null;

		$period = Period::parse( Unit::tryFrom( (string) $text( ViewsRequest::PERIOD_PARAM ) ) ?? Unit::All, $text( Period::FROM_PARAM ), $text( Period::TO_PARAM ), $today );
		$sort   = ClickSort::tryFrom( (string) $text( 'orderby' ) ) ?? self::default_sort( $period );
		$sort   = ClickSort::Period === $sort && Unit::All === $period->unit ? ClickSort::Clicks : $sort;
		$order  = Order::tryFrom( (string) $text( 'order' ) ) ?? $sort->default_order();
		$kind   = match ( $text( self::KIND_PARAM ) ) {
			'file'  => ClickKind::File,
			'link'  => ClickKind::Link,
			default => null,
		};
		$s      = null !== $text( 's' ) ? self::search_term( wp_unslash( (string) $text( 's' ) ) ) : '';
		$paged  = $text( 'paged' );
		$paged  = null !== $paged && 1 === preg_match( '/^\d+$/', $paged ) ? max( 1, (int) $paged ) : 1;

		return new self( $sort, $order, $kind, $s, $paged, $period );
	}

	/**
	 * The `s` term as typed, `%` kept: `sanitize_text_field` would strip `%XX` octets, and stored URLs hold them.
	 * Control characters become spaces, then the term is trimmed.
	 */
	private static function search_term( string $s ): string {
		return trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', wp_check_invalid_utf8( $s ) ) );
	}

	/**
	 * What `s` may match in a stored URL (I.clicks_admin): the term as typed; each `/`-separated part
	 * `rawurlencode`d as a file URL holds it, so `my file.pdf` finds `my%20file.pdf`; and only spaces, controls and
	 * non-ASCII bytes encoded as a link path holds them (V42), so `สยาม_(x)` finds `%E0%B8%AA..._(x)`.
	 *
	 * @return string[]
	 */
	public function search_forms(): array {
		return array_values(
			array_unique(
				array(
					$this->search,
					implode( '/', array_map( 'rawurlencode', explode( '/', $this->search ) ) ),
					(string) preg_replace_callback( '/[\x00-\x20\x7F-\xFF]/', static fn ( array $b ): string => '%' . strtoupper( bin2hex( $b[0] ) ), $this->search ),
				)
			)
		);
	}

	public function in_period(): bool {
		return Unit::All !== $this->period->unit;
	}

	public static function default_sort( Period $period ): ClickSort {
		return Unit::All === $period->unit ? ClickSort::Clicks : ClickSort::Period;
	}

	public static function kind_value( ?ClickKind $kind ): string {
		return match ( $kind ) {
			ClickKind::File => 'file',
			ClickKind::Link => 'link',
			default         => 'all',
		};
	}

	/** @return array<string, string> */
	public function filter_args(): array {
		$args = array();
		if ( null !== $this->kind ) {
			$args[ self::KIND_PARAM ] = self::kind_value( $this->kind );
		}
		if ( '' !== $this->search ) {
			$args['s'] = $this->search;
		}
		return $args;
	}
}

/**
 * Dashboard > Downloads & links (I.clicks_admin): a read-only list of click targets.
 * Writes nothing (V24, V39).
 */
final class ClicksPage {

	public const SLUG = 'lvc-clicks';

	private \wpdb $db;

	private Schema $schema;

	private PeriodViews $period_clicks;

	public function __construct( \wpdb $db, Schema $schema ) {
		$this->db            = $db;
		$this->schema        = $schema;
		$this->period_clicks = PeriodViews::clicks( $schema );
	}

	/** @param array<string, string> $args */
	public static function url( array $args ): string {
		return AdminPage::url( $args, self::SLUG );
	}

	/** `admin_menu` action. False when the user lacks the capability. */
	public function register_menu(): string|false {
		return add_dashboard_page(
			__( 'Downloads & links', 'wp-lite-view-counter' ),
			__( 'Downloads & links', 'wp-lite-view-counter' ),
			AdminPage::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/** Targets matching the kind and search filters, `FROM` and `WHERE` only; the period joins its pieces once (V29). */
	private function source( ClicksRequest $request ): string {
		$sql   = "FROM `{$this->schema->targets_table()}` t";
		$where = array();
		if ( $request->in_period() ) {
			$sql .= " INNER JOIN ({$this->period_clicks->sql( $request->period )}) lvc_p ON lvc_p.target = t.target";
		}
		if ( null !== $request->kind ) {
			$where[] = $this->db->prepare( 't.kind = %d', $request->kind->value );
		}
		if ( '' !== $request->search ) {
			$like    = array_map( fn ( string $form ): string => $this->db->prepare( 't.url LIKE %s', '%' . $this->db->esc_like( $form ) . '%' ), $request->search_forms() );
			$where[] = '(' . implode( ' OR ', $like ) . ')';
		}

		return $sql . ( array() === $where ? '' : ' WHERE ' . implode( ' AND ', $where ) );
	}

	public function total( ClicksRequest $request ): int {
		return (int) $this->db->get_var( 'SELECT COUNT(*) ' . $this->source( $request ) );
	}

	/**
	 * One page of targets. The period is joined once and ordered with the target tie-break (V29).
	 *
	 * @return array<int, object{kind: string, url: string, clicks: string, period_clicks: string}>
	 */
	public function rows( ClicksRequest $request, int $page ): array {
		$dir    = strtoupper( $request->order->value );
		$order  = match ( $request->sort ) {
			ClickSort::Url    => "t.url {$dir}",
			ClickSort::Period => "lvc_p.v {$dir}",
			ClickSort::Clicks => "t.clicks {$dir}",
		};
		$fields = $request->in_period() ? 't.kind, t.url, t.clicks, lvc_p.v AS period_clicks' : 't.kind, t.url, t.clicks, 0 AS period_clicks';
		$sql    = "SELECT {$fields} {$this->source( $request )} ORDER BY {$order}, t.target {$dir}";
		$rows   = $this->db->get_results( $this->db->prepare( $sql . ' LIMIT %d OFFSET %d', ClicksRequest::PER_PAGE, ( $page - 1 ) * ClicksRequest::PER_PAGE ) );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Targets per kind for the view links: all time, or those clicked in the period.
	 *
	 * @return array{all: int, file: int, link: int}
	 */
	public function counts( Period $period ): array {
		$from = "FROM `{$this->schema->targets_table()}` t";
		if ( Unit::All !== $period->unit ) {
			$from .= " INNER JOIN ({$this->period_clicks->sql( $period )}) lvc_p ON lvc_p.target = t.target";
		}
		$rows = $this->db->get_results( "SELECT t.kind AS kind, COUNT(*) AS n {$from} GROUP BY t.kind", ARRAY_A );
		$out  = array( 'all' => 0, 'file' => 0, 'link' => 0 );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$key          = ClicksRequest::kind_value( ClickKind::tryFrom( (int) $row['kind'] ) );
			$out[ $key ] += (int) $row['n'];
			$out['all']  += (int) $row['n'];
		}

		return $out;
	}

	/** First day with a click count, null while there is none (the period note). */
	public function history_start(): ?Day {
		$day = $this->db->get_var( "SELECT MIN(`day`) FROM `{$this->schema->click_days_table()}`" );

		return is_string( $day ) ? Day::from_sql( $day ) : null;
	}

	public function render(): void {
		if ( ! current_user_can( AdminPage::CAPABILITY ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		require_once __DIR__ . '/ClicksTable.php';

		$today   = Day::today();
		$request = ClicksRequest::parse( $_GET, $today );
		$table   = new ClicksTable( $request, $this, $today, $this->history_start() );
		$table->prepare_items();

		echo '<style>.column-kind{width:7em}.column-clicks,.column-period{width:11em;text-align:right}.wp-list-table th.column-clicks a,.wp-list-table th.column-period a{display:flex;justify-content:flex-end}.column-target a{word-break:break-all}' . PeriodBar::CSS . '</style>';
		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Downloads & links', 'wp-lite-view-counter' ) . '</h1><hr class="wp-header-end">';
		$table->period_bar();
		$table->views();
		echo '<form method="get">' . $this->hidden_fields( $request, array() );
		$table->search_box_html();
		$table->display();
		echo '</form>';
		echo '<form method="get" id="' . esc_attr( ClicksTable::PAGE_FORM ) . '">' . $this->hidden_fields( $request, $request->filter_args() ) . '</form></div>';
	}

	/**
	 * Hidden inputs that keep the page, sort and kind filter across a form submit.
	 *
	 * @param array<string, string> $more
	 */
	private function hidden_fields( ClicksRequest $request, array $more ): string {
		$fields = array(
			'page'    => self::SLUG,
			'orderby' => $request->sort->value,
			'order'   => $request->order->value,
		);
		if ( null !== $request->kind ) {
			$fields[ ClicksRequest::KIND_PARAM ] = ClicksRequest::kind_value( $request->kind );
		}
		$fields += ViewsRequest::period_args( $request->period );
		$html    = '';
		foreach ( $fields + $more as $name => $value ) {
			$html .= sprintf( '<input type="hidden" name="%s" value="%s">', esc_attr( $name ), esc_attr( $value ) );
		}

		return $html;
	}
}

function clicks_page(): ClicksPage {
	static $page = null;

	if ( null === $page ) {
		global $wpdb;
		$page = new ClicksPage( $wpdb, schema() );
	}
	return $page;
}
