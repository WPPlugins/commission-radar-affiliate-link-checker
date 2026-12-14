<?php
/**
 * Links list table.
 *
 * @package CommissionRadar
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists tracked links with per-row actions. Row action forms are standalone (the table is not inside a form).
 */
class ALCHECK_List_Table extends WP_List_Table {

	const PER_PAGE = 50;

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'link',
				'plural'   => 'links',
				'ajax'     => false,
				'screen'   => 'toplevel_page_alcheck',
			)
		);
	}

	/**
	 * @return string[]
	 */
	public function get_columns() {
		return array(
			'url'          => __( 'Link', 'commission-radar-affiliate-link-checker' ),
			'status'       => __( 'Status', 'commission-radar-affiliate-link-checker' ),
			'post'         => __( 'Found in', 'commission-radar-affiliate-link-checker' ),
			'last_checked' => __( 'Last checked', 'commission-radar-affiliate-link-checker' ),
		);
	}

	/**
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		return 'url';
	}

	/**
	 * Row with a class for its tone, so problem rows stand out.
	 *
	 * @param array $item Row.
	 */
	public function single_row( $item ) {
		$tone    = $this->badge( $item )[0];
		$classes = array( 'alcheck-row--' . $tone );
		if ( ! empty( $item['ignored'] ) ) {
			$classes[] = 'is-ignored';
		}
		echo '<tr class="' . esc_attr( implode( ' ', $classes ) ) . '">';
		$this->single_row_columns( $item );
		echo '</tr>';
	}

	/**
	 * @param array $item Row.
	 * @return array{0:string,1:string} Tone and short label.
	 */
	private function badge( $item ) {
		return ALCHECK_Admin::status_badge( $item, $this->has_creds( $item ) );
	}

	/**
	 * @param array $item Row.
	 * @return bool
	 */
	private function has_creds( $item ) {
		return ALCHECK_Admin::has_creators_credentials( isset( $item['marketplace'] ) ? (string) $item['marketplace'] : null );
	}

	/**
	 * Hide the repeated column headings under the table.
	 *
	 * @param string $which top or bottom.
	 */
	protected function display_tablenav( $which ) {
		if ( 'top' === $which || $this->get_pagination_arg( 'total_pages' ) > 1 ) {
			parent::display_tablenav( $which );
		}
	}

	/**
	 * Load the current page of rows. Users without edit_others_posts only get links on their own posts
	 * (filtered in SQL, so the total and pages are exact).
	 */
	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$args                  = array();
		$view                  = ALCHECK_Admin::current_view();
		$status                = ALCHECK_Admin::current_status_filter();
		if ( '' !== $view ) {
			$args['view'] = $view;
		} elseif ( '' !== $status ) {
			$args['status'] = $status;
		}
		$page = max( 1, $this->get_pagenum() );

		if ( ! current_user_can( 'edit_others_posts' ) ) {
			$args['author_id'] = get_current_user_id();
		}
		$total = ALCHECK_Store::count( $args );
		$rows  = ALCHECK_Store::list( array_merge( $args, array( 'per_page' => self::PER_PAGE, 'page' => $page ) ) );
		// Final guard on the displayed rows only.
		$rows = array_values(
			array_filter(
				$rows,
				static function ( $row ) {
					return current_user_can( 'edit_post', $row['post_id'] );
				}
			)
		);
		$this->items = $rows;
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/** Message when empty. */
	public function no_items() {
		if ( '' !== ALCHECK_Admin::current_view() || '' !== ALCHECK_Admin::current_status_filter() ) {
			echo esc_html__( 'No links in this view.', 'commission-radar-affiliate-link-checker' );
			return;
		}
		echo esc_html__( 'No links found yet. The plugin scans your published posts in the background, so links appear here within the hour.', 'commission-radar-affiliate-link-checker' );
	}

	/**
	 * Link: host in bold, the rest muted, the whole address on hover, and the Fix panel.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_url( $item ) {
		$url  = (string) $item['url'];
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$at   = '' !== $host ? strpos( $url, $host ) : false;
		if ( false !== $at ) {
			$text = '<span class="alcheck-link__host">' . esc_html( $host ) . '</span><span class="alcheck-link__path">' . esc_html( (string) substr( $url, $at + strlen( $host ) ) ) . '</span>';
		} else {
			$text = esc_html( $url );
		}
		$out = '<div class="alcheck-link">';
		if ( isset( $item['kind'] ) && 'amazon' === $item['kind'] ) {
			$out .= '<span class="alcheck-tag alcheck-tag--amazon">' . esc_html__( 'Amazon', 'commission-radar-affiliate-link-checker' ) . '</span>';
		}
		if ( ! empty( $item['ignored'] ) ) {
			$out .= '<span class="alcheck-tag">' . esc_html__( 'Ignored', 'commission-radar-affiliate-link-checker' ) . '</span>';
		}
		if ( preg_match( '#\Ahttps?://#i', $url ) ) {
			$out .= '<a class="alcheck-link__url" href="' . esc_url( $url ) . '" title="' . esc_attr( $url ) . '" target="_blank" rel="noopener noreferrer">' . $text
				. '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'commission-radar-affiliate-link-checker' ) . '</span></a>';
		} else {
			$out .= '<span class="alcheck-link__url" title="' . esc_attr( $url ) . '">' . $text . '</span>';
		}
		$out .= '</div>';
		if ( ! current_user_can( 'edit_post', $item['post_id'] ) ) {
			return $out;
		}
		$id = (int) $item['id'];
		if ( ! empty( $item['ignored'] ) ) {
			return $out . '<div class="alcheck-actions">' . $this->button_form( 'alcheck_ignore', $id, 'alcheck_ignore_' . $id, __( 'Stop ignoring', 'commission-radar-affiliate-link-checker' ), array( 'ignore' => '0' ) ) . '</div>';
		}
		$tone    = $this->badge( $item )[0];
		$problem = in_array( $tone, array( 'danger', 'warn' ), true );
		$action  = esc_url( admin_url( 'admin-post.php' ) );
		$field   = 'alcheck-new-url-' . $id;

		$panel = '<form method="post" action="' . $action . '" class="alcheck-fix__replace">'
			. '<input type="hidden" name="action" value="alcheck_fix" />'
			. '<input type="hidden" name="link_id" value="' . esc_attr( (string) $id ) . '" />'
			. wp_nonce_field( 'alcheck_fix_' . $id, '_wpnonce', false, false )
			. '<label for="' . esc_attr( $field ) . '">' . esc_html__( 'Replace with a new link', 'commission-radar-affiliate-link-checker' ) . '</label>'
			. '<div class="alcheck-fix__row"><input type="url" id="' . esc_attr( $field ) . '" name="new_url" placeholder="https://" required /> '
			. '<button type="submit" class="button button-primary">' . esc_html__( 'Preview change', 'commission-radar-affiliate-link-checker' ) . '</button></div></form>'
			. '<div class="alcheck-fix__other"><span>' . esc_html__( 'Or:', 'commission-radar-affiliate-link-checker' ) . '</span>'
			. $this->button_form( 'alcheck_remove', $id, 'alcheck_remove_' . $id, __( 'Remove the link, keep its text', 'commission-radar-affiliate-link-checker' ) )
			. $this->button_form( 'alcheck_ignore', $id, 'alcheck_ignore_' . $id, __( 'Ignore this link', 'commission-radar-affiliate-link-checker' ), array( 'ignore' => '1' ) )
			. '</div>';

		return $out . '<div class="alcheck-actions"><details class="alcheck-fix' . ( $problem ? ' alcheck-fix--primary' : '' ) . '"><summary>'
			. esc_html( $problem ? __( 'Fix this link', 'commission-radar-affiliate-link-checker' ) : __( 'Edit link', 'commission-radar-affiliate-link-checker' ) )
			. '</summary><div class="alcheck-fix__panel">' . $panel . '</div></details></div>';
	}

	/**
	 * @param string $action Action name.
	 * @param int    $id     Link or fix id.
	 * @param string $nonce  Nonce action.
	 * @param string $label  Button label.
	 * @param array  $extra  Extra hidden fields.
	 * @return string
	 */
	private function button_form( $action, $id, $nonce, $label, array $extra = array() ) {
		$out = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="alcheck-inline">'
			. '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />'
			. '<input type="hidden" name="link_id" value="' . esc_attr( (string) $id ) . '" />'
			. wp_nonce_field( $nonce, '_wpnonce', false, false );
		foreach ( $extra as $k => $v ) {
			$out .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '" />';
		}
		return $out . '<button type="submit" class="button-link">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_post( $item ) {
		$title = get_the_title( $item['post_id'] );
		$title = '' === $title ? '#' . (int) $item['post_id'] : $title;
		$link  = get_edit_post_link( $item['post_id'], 'raw' );
		return $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
	}

	/**
	 * Status badge, then the reason in plain words (the raw code is kept in the title).
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_status( $item ) {
		list( $tone, $label ) = $this->badge( $item );
		$full                 = ALCHECK_Admin::status_label( $item, $this->has_creds( $item ) );
		$out                  = '<span class="alcheck-badge alcheck-badge--' . esc_attr( $tone ) . '" title="' . esc_attr( $full ) . '">' . esc_html( $label ) . '</span>';
		$code                 = isset( $item['reason'] ) ? (string) $item['reason'] : '';
		if ( '' !== $code && 'ok' !== $code ) {
			$out .= '<span class="alcheck-reason" title="' . esc_attr( $code ) . '">' . esc_html( ALCHECK_Reasons::label( $code ) ) . '</span>';
		} elseif ( $full !== $label ) {
			$out .= '<span class="alcheck-reason">' . esc_html( $full ) . '</span>';
		}
		return $out;
	}

	/**
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_last_checked( $item ) {
		return empty( $item['last_checked_at'] ) ? '<span class="alcheck-when">&mdash;</span>' : '<span class="alcheck-when">' . ALCHECK_Admin::when( (string) $item['last_checked_at'] ) . '</span>';
	}

	/**
	 * @param array  $item        Row.
	 * @param string $column_name Column.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		return '';
	}
}
