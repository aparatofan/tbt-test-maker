<?php
/**
 * What stays of QSM after it is removed. Keep this class after QSM is gone.
 *
 * 1. Redirects: an imported quiz's old QSM page (`qsm_url` in
 *    tbttm_qsm_map) answers with a 301 to the first published post that now
 *    holds the test, or else to the test's student link. It works whether
 *    QSM is active or not.
 * 2. Quiet leftovers: while QSM is off, its shortcodes and its block render
 *    nothing (qsm_link keeps its text, unlinked), so a lesson whose quiz
 *    wasn't imported shows no shortcode text. The shortcodes stay in the
 *    content, so they can be found when the quiz is rebuilt. While QSM is
 *    active, nothing here changes how it renders.
 *
 * The map is read only when a request's path could be an old QSM page: the
 * paths are cached in a transient, refreshed whenever the map changes.
 */

defined( 'ABSPATH' ) || exit;

class TBTTM_QSM_Legacy {

	/** Transient: normalised qsm_url path → QSM quiz ID. */
	const PATHS = 'tbttm_qsm_paths';

	public function __construct() {
		add_action( 'template_redirect', array( $this, 'redirect' ), 1 );
		add_action( 'init', array( $this, 'quiet_shortcodes' ), 99 );
		add_filter( 'render_block', array( $this, 'quiet_block' ), 10, 2 );
		add_action( 'add_option_' . TBTTM_QSM::MAP, array( __CLASS__, 'forget_paths' ) );
		add_action( 'update_option_' . TBTTM_QSM::MAP, array( __CLASS__, 'forget_paths' ) );
		add_action( 'delete_option_' . TBTTM_QSM::MAP, array( __CLASS__, 'forget_paths' ) );
	}

	/* ---------------------------------------------------------------------
	 * Redirects
	 * ------------------------------------------------------------------- */

	/**
	 * Send an old QSM page to the test that replaced its quiz.
	 */
	public function redirect() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$path = self::normalise( (string) wp_parse_url( (string) $uri, PHP_URL_PATH ) );
		if ( '' === $path ) {
			return;
		}
		$paths = self::paths();
		if ( ! isset( $paths[ $path ] ) ) {
			return;
		}
		$target = self::target( (int) $paths[ $path ] );
		if ( '' !== $target ) {
			wp_safe_redirect( $target, 301, 'TBT Test Maker' );
			exit;
		}
	}

	/**
	 * Where an imported quiz's old page goes: the first published post that
	 * holds its test, else the test's student link, else ''.
	 *
	 * @param int $qsm_id QSM quiz ID.
	 * @return string
	 */
	public static function target( $qsm_id ) {
		global $wpdb;
		$map   = TBTTM_QSM::map();
		$entry = $map[ (int) $qsm_id ] ?? null;
		if ( ! is_array( $entry ) || 'imported' !== ( $entry['status'] ?? '' ) ) {
			return '';
		}
		$slugs = array();
		foreach ( TBTTM_QSM::test_ids( $entry ) as $test_id ) {
			$test = TBTTM_DB::get_test( $test_id );
			if ( $test && TBTTM_DB::STATUS_PUBLISHED === $test->status ) {
				$slugs[] = (string) $test->slug;
			}
		}
		foreach ( $slugs as $slug ) {
			$like    = '%' . $wpdb->esc_like( '[tbt_test test="' . $slug . '"]' ) . '%';
			$post_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ( 'post', 'page' ) AND post_content LIKE %s ORDER BY ID ASC LIMIT 1",
					$like
				)
			);
			if ( $post_id ) {
				$url = get_permalink( $post_id );
				if ( $url ) {
					return (string) $url;
				}
			}
		}
		foreach ( $slugs as $slug ) {
			$url = TBTTM_Urls::test_url( $slug );
			if ( '' !== $url ) {
				return $url;
			}
		}
		return '';
	}

	/**
	 * The old QSM paths of imported quizzes, cached until the map changes.
	 *
	 * @return array<string, int>
	 */
	public static function paths() {
		$cached = get_transient( self::PATHS );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$paths = array();
		foreach ( TBTTM_QSM::map() as $qsm_id => $entry ) {
			if ( ! is_array( $entry ) || 'imported' !== ( $entry['status'] ?? '' ) ) {
				continue;
			}
			$path = self::normalise( (string) ( $entry['qsm_url'] ?? '' ) );
			if ( '' !== $path ) {
				$paths[ $path ] = (int) $qsm_id;
			}
		}
		set_transient( self::PATHS, $paths ); // No expiry: autoloaded, so checking a request costs no query.
		return $paths;
	}

	/**
	 * Drop the cached paths: the map changed.
	 */
	public static function forget_paths() {
		delete_transient( self::PATHS );
	}

	/**
	 * A path as compared: decoded, lower case, no trailing slash, '' for the
	 * home page (never redirected).
	 *
	 * @param string $path URL path.
	 * @return string
	 */
	public static function normalise( $path ) {
		$path = strtolower( rawurldecode( (string) $path ) );
		$path = '/' . trim( $path, '/' );
		return '/' === $path ? '' : $path;
	}

	/* ---------------------------------------------------------------------
	 * Quiet leftovers
	 * ------------------------------------------------------------------- */

	/**
	 * While QSM is off, its shortcodes render nothing: [qsm] and
	 * [mlw_quizmaster] give '', [qsm_link] gives its text, unlinked. While
	 * QSM is on, its own shortcodes are registered and win.
	 */
	public function quiet_shortcodes() {
		foreach ( array( 'qsm', 'mlw_quizmaster' ) as $tag ) {
			if ( ! shortcode_exists( $tag ) ) {
				add_shortcode( $tag, '__return_empty_string' );
			}
		}
		if ( ! shortcode_exists( 'qsm_link' ) ) {
			add_shortcode( 'qsm_link', array( __CLASS__, 'link_text' ) );
		}
	}

	/**
	 * [qsm_link]'s stand-in: its text, without the link.
	 *
	 * @param array|string $atts    Attributes (unused).
	 * @param string|null  $content Link text.
	 * @return string
	 */
	public static function link_text( $atts, $content = null ) {
		return null === $content ? '' : do_shortcode( (string) $content );
	}

	/**
	 * While QSM's block isn't registered, a qsm/quiz block renders nothing.
	 *
	 * @param string $html  Rendered block.
	 * @param array  $block Parsed block.
	 * @return string
	 */
	public function quiet_block( $html, $block ) {
		if ( isset( $block['blockName'] ) && 'qsm/quiz' === $block['blockName'] && ! WP_Block_Type_Registry::get_instance()->is_registered( 'qsm/quiz' ) ) {
			return '';
		}
		return $html;
	}
}
