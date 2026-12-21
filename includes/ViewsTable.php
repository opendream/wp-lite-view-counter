<?php
declare(strict_types=1);

namespace LVC;

defined( 'ABSPATH' ) || exit;

/**
 * The list on Dashboard > View counts. Loaded only by AdminPage::render(), after core's
 * WP_List_Table is available.
 */
final class ViewsTable extends \WP_List_Table {

	public const PAGE_FORM = 'lvc-page-form';

	private ViewsRequest $request;

	/** @var string[] */
	private array $types;

	private AdminPage $page;

	private \wpdb $db;

	/** @param string[] $types Counted post types. */
	public function __construct( ViewsRequest $request, array $types, AdminPage $page, \wpdb $db ) {
		parent::__construct( array( 'singular' => 'lvc-post', 'plural' => 'lvc-posts', 'ajax' => false ) );
		$this->request = $request;
		$this->types   = $types;
		$this->page    = $page;
		$this->db      = $db;
	}

	public function prepare_items(): void {
		$query       = $this->page->list_query( $this->request, $this->types );
		$this->items = $query->posts;
		$this->set_pagination_args(
			array(
				'total_items' => (int) $query->found_posts,
				'per_page'    => ViewsRequest::PER_PAGE,
			)
		);
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'title' );
	}

	/** @return array<string, string> */
	public function get_columns(): array {
		return array(
			'title'    => __( 'Title', 'wp-lite-view-counter' ),
			'type'     => __( 'Type', 'wp-lite-view-counter' ),
			'date'     => __( 'Published', 'wp-lite-view-counter' ),
			'imported' => __( 'Imported', 'wp-lite-view-counter' ),
			'counted'  => __( 'Counted', 'wp-lite-view-counter' ),
			'total'    => __( 'Total', 'wp-lite-view-counter' ),
		);
	}

	/** @return array<string, array<int, mixed>> */
	protected function get_sortable_columns(): array {
		return array(
			'title' => array( 'title', false ),
			'date'  => array( 'date', true ),
			'total' => array( 'total', true, '', '', 'desc' ),
		);
	}

	/** @return array<string, string> */
	protected function get_views(): array {
		$counts  = $this->page->counts( $this->types );
		$labels  = array(
			Has::All->value  => __( 'All', 'wp-lite-view-counter' ),
			Has::With->value => __( 'With views', 'wp-lite-view-counter' ),
			Has::None->value => __( 'No views yet', 'wp-lite-view-counter' ),
		);
		$views   = array();
		foreach ( $labels as $key => $label ) {
			$url          = Has::All->value === $key
				? add_query_arg( 'page', AdminPage::SLUG, admin_url( 'index.php' ) )
				: add_query_arg( array( 'page' => AdminPage::SLUG, ViewsRequest::HAS_VAR => $key ), admin_url( 'index.php' ) );
			$current      = $this->request->has->value === $key ? ' class="current" aria-current="page"' : '';
			$views[ $key ] = sprintf( '<a href="%s"%s>%s <span class="count">(%s)</span></a>', esc_url( $url ), $current, esc_html( $label ), esc_html( number_format_i18n( $counts[ $key ] ) ) );
		}
		return $views;
	}

	public function search_box_html(): void {
		printf(
			'<p class="search-box"><label class="screen-reader-text" for="lvc-search">%1$s</label><input type="search" id="lvc-search" name="s" value="%2$s"> <input type="submit" class="button" value="%1$s"></p>',
			esc_attr__( 'Search posts', 'wp-lite-view-counter' ),
			esc_attr( $this->request->search )
		);
	}

	/** @param string $which */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		echo '<div class="alignleft actions">';
		if ( count( $this->types ) > 1 ) {
			echo '<select name="' . esc_attr( ViewsRequest::TYPE_PARAM ) . '"><option value="">' . esc_html__( 'All types', 'wp-lite-view-counter' ) . '</option>';
			foreach ( $this->types as $type ) {
				$object = get_post_type_object( $type );
				printf( '<option value="%s"%s>%s</option>', esc_attr( $type ), selected( $this->request->type, $type, false ), esc_html( null === $object ? $type : $object->labels->name ) );
			}
			echo '</select>';
		}
		$this->months_select();
		if ( in_array( 'post', $this->types, true ) ) {
			wp_dropdown_categories(
				array(
					'show_option_all' => __( 'All categories', 'wp-lite-view-counter' ),
					'hide_empty'      => 0,
					'hierarchical'    => true,
					'name'            => 'cat',
					'selected'        => $this->request->cat,
				)
			);
		}
		echo '<input type="submit" class="button" value="' . esc_attr__( 'Filter', 'wp-lite-view-counter' ) . '"></div>';
	}

	/** @param string $which */
	protected function display_tablenav( $which ): void {
		echo '<div class="tablenav ' . esc_attr( $which ) . '">';
		$this->extra_tablenav( $which );
		ob_start();
		$this->pagination( $which );
		echo preg_replace( "/name='paged'/", "name='paged' form='" . self::PAGE_FORM . "'", (string) ob_get_clean() );
		echo '</div>';
	}

	/** Current page from the validated request; core's version reads $_REQUEST. */
	public function get_pagenum(): int {
		$pages = (int) ( $this->_pagination_args['total_pages'] ?? 0 );

		return $pages > 0 ? min( $this->request->paged, $pages ) : $this->request->paged;
	}

	public function no_items(): void {
		esc_html_e( 'No posts match.', 'wp-lite-view-counter' );
	}

	/** @param \WP_Post $item */
	protected function column_title( $item ): string {
		$title   = '' === trim( $item->post_title ) ? __( '(no title)', 'wp-lite-view-counter' ) : $item->post_title;
		$edit    = get_edit_post_link( $item->ID );
		$heading = null === $edit ? esc_html( $title ) : sprintf( '<a class="row-title" href="%s">%s</a>', esc_url( $edit ), esc_html( $title ) );

		return '<strong>' . $heading . '</strong>';
	}

	/**
	 * Edit and View links, with the one small-screen toggle button row_actions() adds.
	 *
	 * @param \WP_Post $item
	 * @param string   $column_name
	 * @param string   $primary
	 */
	protected function handle_row_actions( $item, $column_name, $primary ): string {
		if ( $column_name !== $primary ) {
			return '';
		}
		$actions = array();
		$edit    = get_edit_post_link( $item->ID );
		if ( null !== $edit ) {
			$actions['edit'] = sprintf( '<a href="%s">%s</a>', esc_url( $edit ), esc_html__( 'Edit', 'wp-lite-view-counter' ) );
		}
		$actions['view'] = sprintf( '<a href="%s">%s</a>', esc_url( (string) get_permalink( $item ) ), esc_html__( 'View', 'wp-lite-view-counter' ) );

		return $this->row_actions( $actions );
	}

	/** @param \WP_Post $item */
	protected function column_type( $item ): string {
		$object = get_post_type_object( $item->post_type );

		return esc_html( null === $object ? $item->post_type : $object->labels->singular_name );
	}

	/** @param \WP_Post $item */
	protected function column_date( $item ): string {
		return esc_html( mysql2date( get_option( 'date_format' ), $item->post_date ) );
	}

	/** @param \WP_Post $item */
	protected function column_imported( $item ): string {
		return esc_html( number_format_i18n( reader()->breakdown( $item->ID )['initial_value'] ) );
	}

	/** @param \WP_Post $item */
	protected function column_counted( $item ): string {
		return esc_html( number_format_i18n( reader()->breakdown( $item->ID )['views'] ) );
	}

	/** @param \WP_Post $item */
	protected function column_total( $item ): string {
		return esc_html( number_format_i18n( reader()->breakdown( $item->ID )['total'] ) );
	}

	/** Publish months of the counted types, newest first. */
	private function months_select(): void {
		global $wp_locale;

		$marks  = implode( ',', array_fill( 0, count( $this->types ), '%s' ) );
		$months = $this->db->get_results(
			$this->db->prepare(
				"SELECT DISTINCT YEAR(post_date) AS y, MONTH(post_date) AS m FROM {$this->db->posts} WHERE post_status = 'publish' AND post_type IN ({$marks}) ORDER BY y DESC, m DESC",
				...$this->types
			)
		);
		if ( ! is_array( $months ) || array() === $months ) {
			return;
		}
		echo '<select name="m"><option value="0">' . esc_html__( 'All dates', 'wp-lite-view-counter' ) . '</option>';
		foreach ( $months as $row ) {
			$value = sprintf( '%04d%02d', (int) $row->y, (int) $row->m );
			printf(
				'<option value="%s"%s>%s %d</option>',
				esc_attr( $value ),
				selected( (string) $this->request->month, $value, false ),
				esc_html( $wp_locale->get_month( (int) $row->m ) ),
				(int) $row->y
			);
		}
		echo '</select>';
	}
}
