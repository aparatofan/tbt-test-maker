<?php
/**
 * The Import from QSM screen and its REST routes.
 *
 * One wp-admin screen next to Test Maker Settings, for administrators
 * (manage_options). The screen is built by assets/js/qsm-import.js from the
 * routes below; bulk import is that script calling `import` one quiz at a
 * time, so no request can time out and one bad quiz never stops the rest.
 */

defined( 'ABSPATH' ) || exit;

class TBTTM_QSM_Admin {

	const SLUG = 'tbt-test-maker-qsm-import';

	/** @var string The screen's hook suffix. */
	private $hook = '';

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		if ( is_admin() ) {
			// Just after Test Maker Settings (priority 20), so it sits next to it.
			add_action( 'admin_menu', array( $this, 'register_menu' ), 21 );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		}
	}

	/* ---------------------------------------------------------------------
	 * Screen
	 * ------------------------------------------------------------------- */

	public function register_menu() {
		$title = __( 'Import from QSM', 'tbt-test-maker' );
		if ( defined( 'TBT_HUB_SLUG' ) ) {
			$this->hook = (string) add_submenu_page( TBT_HUB_SLUG, $title, $title, 'manage_options', self::SLUG, array( $this, 'render' ) );
		} else {
			$this->hook = (string) add_options_page( $title, $title, 'manage_options', self::SLUG, array( $this, 'render' ) );
		}
	}

	/**
	 * Load the screen's script and stylesheet on this screen only.
	 *
	 * @param string $hook_suffix Current screen.
	 */
	public function enqueue( $hook_suffix ) {
		if ( '' === $this->hook || $hook_suffix !== $this->hook ) {
			return;
		}
		TBTTM_Assets::register_shared();
		wp_enqueue_style( 'tbttm-qsm-import', TBTTM_URL . 'assets/css/qsm-import.css', array( 'tbt-tokens' ), TBTTM_VERSION );
		$script = 'switch' === self::tab() ? 'qsm-switch' : 'qsm-import';
		wp_enqueue_script( 'tbttm-' . $script, TBTTM_URL . 'assets/js/' . $script . '.js', array(), TBTTM_VERSION, true );
		wp_add_inline_script(
			'tbttm-' . $script,
			'window.tbttmQsm = ' . wp_json_encode(
				array(
					'root'  => esc_url_raw( rest_url( TBTTM_Rest::NS . '/qsm/' ) ),
					'nonce' => wp_create_nonce( 'wp_rest' ),
				)
			) . ';',
			'before'
		);
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab  = self::tab();
		$base = menu_page_url( self::SLUG, false );
		echo '<div class="wrap tbttm-qsm">';
		echo '<h1>' . esc_html__( 'Import from QSM', 'tbt-test-maker' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper wp-clearfix" aria-label="' . esc_attr__( 'Import from QSM', 'tbt-test-maker' ) . '">';
		foreach ( array( 'import' => __( 'Import', 'tbt-test-maker' ), 'switch' => __( 'Switch lessons', 'tbt-test-maker' ) ) as $key => $label ) {
			$url = 'import' === $key ? $base : add_query_arg( 'tab', $key, $base );
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( $url ),
				$tab === $key ? ' nav-tab-active' : '',
				$tab === $key ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		if ( 'switch' === $tab ) {
			echo '<div id="tbttm-qsm-switch"><p>' . esc_html__( 'Reading the lessons…', 'tbt-test-maker' ) . '</p></div>';
			echo '<noscript><div class="notice notice-error inline"><p>' . esc_html__( 'This screen needs JavaScript.', 'tbt-test-maker' ) . '</p></div></noscript>';
			echo '<p class="description tbttm-qsm__footer">' . esc_html__( "After switching, deactivate QSM and its add-ons in Plugins. Lessons whose quiz wasn't imported then show nothing in its place until you rebuild it.", 'tbt-test-maker' ) . '</p>';
			echo '</div>';
			return;
		}

		if ( ! TBTTM_QSM::available() ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'There are no QSM tables in this database, so there is nothing to import.', 'tbt-test-maker' ) . '</p></div>';
		} else {
			echo '<div id="tbttm-qsm-app"><p>' . esc_html__( 'Reading the QSM quizzes…', 'tbt-test-maker' ) . '</p></div>';
			echo '<noscript><div class="notice notice-error inline"><p>' . esc_html__( 'This screen needs JavaScript.', 'tbt-test-maker' ) . '</p></div></noscript>';
		}
		echo '<p class="description tbttm-qsm__footer">' . esc_html__( "Importing doesn't change your lessons or QSM. The Switch lessons tab swaps the quizzes in your lessons.", 'tbt-test-maker' ) . '</p>';
		echo '</div>';
	}

	/**
	 * The open tab: 'import' or 'switch'.
	 *
	 * @return string
	 */
	private static function tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return 'switch' === $tab ? 'switch' : 'import';
	}

	/* ---------------------------------------------------------------------
	 * REST
	 * ------------------------------------------------------------------- */

	public function register_routes() {
		$can = array( $this, 'can_import' );
		$id  = array(
			'id' => array(
				'validate_callback' => static function ( $value ) {
					return is_numeric( $value ) && (int) $value > 0;
				},
			),
		);

		register_rest_route(
			TBTTM_Rest::NS,
			'/qsm/quizzes',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $can,
				'callback'            => array( $this, 'list_quizzes' ),
			)
		);
		register_rest_route(
			TBTTM_Rest::NS,
			'/qsm/quizzes/(?P<id>\d+)/preview',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $can,
				'callback'            => array( $this, 'preview' ),
				'args'                => $id,
			)
		);
		// Switch lessons.
		register_rest_route(
			TBTTM_Rest::NS,
			'/qsm/switch/posts',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'permission_callback' => $can,
				'callback'            => array( $this, 'switch_list' ),
			)
		);
		register_rest_route(
			TBTTM_Rest::NS,
			'/qsm/switch/posts/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => $can,
				'callback'            => array( $this, 'switch_post' ),
				'args'                => $id,
			)
		);
		register_rest_route(
			TBTTM_Rest::NS,
			'/qsm/switch/posts/(?P<id>\d+)/undo',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => $can,
				'callback'            => array( $this, 'switch_undo' ),
				'args'                => $id,
			)
		);
		register_rest_route(
			TBTTM_Rest::NS,
			'/qsm/switch/undo-all',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => $can,
				'callback'            => array( $this, 'switch_undo_all' ),
			)
		);

		foreach ( array( 'import', 'undo', 'ignore' ) as $action ) {
			register_rest_route(
				TBTTM_Rest::NS,
				'/qsm/quizzes/(?P<id>\d+)/' . $action,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => $can,
					'callback'            => array( $this, $action ),
					'args'                => $id,
				)
			);
		}
	}

	/**
	 * Every route: administrators only. The cookie nonce (wp_rest) is
	 * checked by WordPress before this runs.
	 *
	 * @return bool
	 */
	public function can_import() {
		return current_user_can( 'manage_options' );
	}

	public function list_quizzes() {
		if ( ! TBTTM_QSM::available() ) {
			return rest_ensure_response(
				array(
					'available' => false,
					'quizzes'   => array(),
				)
			);
		}
		$used = TBTTM_QSM::used_in();
		$map  = TBTTM_QSM::live_map(); // Drops imports whose tests were deleted.
		$rows = array();
		foreach ( TBTTM_QSM::quizzes() as $item ) {
			$rows[] = TBTTM_QSM_Import::row( $item, $used, $map );
		}
		return rest_ensure_response(
			array(
				'available' => true,
				'quizzes'   => $rows,
			)
		);
	}

	public function preview( WP_REST_Request $request ) {
		if ( ! TBTTM_QSM::available() ) {
			return self::no_tables();
		}
		return rest_ensure_response( TBTTM_QSM_Import::preview( (int) $request['id'] ) );
	}

	public function import( WP_REST_Request $request ) {
		if ( ! TBTTM_QSM::available() ) {
			return self::no_tables();
		}
		$result = TBTTM_QSM_Import::import( (int) $request['id'], get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['quiz'] = self::fresh_row( (int) $request['id'] );
		return rest_ensure_response( $result );
	}

	public function undo( WP_REST_Request $request ) {
		$result = TBTTM_QSM_Import::undo( (int) $request['id'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'quiz' => self::fresh_row( (int) $request['id'] ) ) );
	}

	public function ignore( WP_REST_Request $request ) {
		$params = (array) $request->get_json_params();
		$on     = isset( $params['on'] ) && true === $params['on'];
		$result = TBTTM_QSM_Import::ignore( (int) $request['id'], $on );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'quiz' => self::fresh_row( (int) $request['id'] ) ) );
	}

	public function switch_list() {
		return rest_ensure_response( array( 'posts' => TBTTM_QSM_Switch::posts() ) );
	}

	public function switch_post( WP_REST_Request $request ) {
		$result = TBTTM_QSM_Switch::switch_post( (int) $request['id'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'post' => TBTTM_QSM_Switch::row( (int) $request['id'] ) ) );
	}

	public function switch_undo( WP_REST_Request $request ) {
		$result = TBTTM_QSM_Switch::undo_post( (int) $request['id'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'post' => TBTTM_QSM_Switch::row( (int) $request['id'] ) ) );
	}

	public function switch_undo_all() {
		$result          = TBTTM_QSM_Switch::undo_all();
		$result['posts'] = TBTTM_QSM_Switch::posts();
		return rest_ensure_response( $result );
	}

	/**
	 * One quiz's row after a change. `used_in` is left to the screen, which
	 * already has it from the list.
	 *
	 * @param int $qsm_id QSM quiz ID.
	 * @return array|null
	 */
	private static function fresh_row( $qsm_id ) {
		if ( ! TBTTM_QSM::available() ) {
			return null;
		}
		$item = TBTTM_QSM::quiz( $qsm_id );
		return $item ? TBTTM_QSM_Import::row( $item, array(), TBTTM_QSM::live_map() ) : null;
	}

	private static function no_tables() {
		return new WP_Error( 'tbttm_qsm_no_tables', __( 'There are no QSM tables in this database, so there is nothing to import.', 'tbt-test-maker' ), array( 'status' => 404 ) );
	}
}
