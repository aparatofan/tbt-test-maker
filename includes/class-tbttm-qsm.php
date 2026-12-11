<?php
/**
 * QSM's tables, read-only.
 *
 * Reads quizzes and questions from Quiz and Survey Master's own tables. It
 * never writes to them, so it works with QSM deactivated as long as the
 * tables are still in the database. Every query with a value goes through
 * $wpdb->prepare(); every serialized value is read with
 * allowed_classes => false.
 *
 * Also keeps `tbttm_qsm_map`, the record of what has been imported or
 * ignored. Its keys are a data contract read by 0.11.0:
 *   { "<qsm_id>": { test_id: int, imported_at: "Y-m-d H:i:s",
 *                   status: "imported"|"ignored", qsm_url: "/path/" } }
 * A quiz imported as two tests has `test_ids: [int, int]` in place of
 * `test_id`; readers accept both forms (see test_ids()).
 */

defined( 'ABSPATH' ) || exit;

class TBTTM_QSM {

	const MAP = 'tbttm_qsm_map';

	public static function quizzes_table() {
		global $wpdb;
		return $wpdb->prefix . 'mlw_quizzes';
	}

	public static function questions_table() {
		global $wpdb;
		return $wpdb->prefix . 'mlw_questions';
	}

	/**
	 * Whether both QSM tables are in the database.
	 *
	 * @return bool
	 */
	public static function available() {
		global $wpdb;
		foreach ( array( self::quizzes_table(), self::questions_table() ) as $table ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			if ( $found !== $table ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Every quiz that isn't deleted, each with its questions in QSM's order,
	 * in one pass: one query for the quizzes, one for the questions.
	 *
	 * @return array[] Each { quiz: row, questions: rows }, by quiz ID.
	 */
	public static function quizzes() {
		global $wpdb;
		$quizzes = self::quizzes_table();
		$table   = self::questions_table();

		$rows = (array) $wpdb->get_results( "SELECT * FROM {$quizzes} WHERE deleted = 0 ORDER BY quiz_id ASC", ARRAY_A );
		$qs   = (array) $wpdb->get_results( "SELECT * FROM {$table} WHERE deleted = 0", ARRAY_A );

		$by_id   = array();
		$by_quiz = array();
		foreach ( $qs as $q ) {
			$q                                    = self::prepare_question( $q );
			$by_id[ (int) $q['question_id'] ]     = $q;
			$by_quiz[ (int) $q['quiz_id'] ][]     = $q;
		}

		$out = array();
		foreach ( $rows as $row ) {
			$quiz  = self::prepare_quiz( $row );
			$pages = $quiz['settings']['pages'] ?? null;
			$ids   = TBTTM_QSM_Convert::page_ids( $pages );
			if ( $ids ) {
				$candidates = array();
				foreach ( $ids as $id ) {
					if ( isset( $by_id[ $id ] ) ) {
						$candidates[] = $by_id[ $id ];
					}
				}
			} else {
				$candidates = $by_quiz[ (int) $quiz['quiz_id'] ] ?? array();
			}
			$out[ (int) $quiz['quiz_id'] ] = array(
				'quiz'      => $quiz,
				'questions' => TBTTM_QSM_Convert::order( $candidates, $ids ? $pages : null ),
			);
		}
		return $out;
	}

	/**
	 * One quiz that isn't deleted, with its questions in QSM's order.
	 *
	 * @param int $id QSM quiz ID.
	 * @return array|null { quiz: row, questions: rows }
	 */
	public static function quiz( $id ) {
		global $wpdb;
		$quizzes = self::quizzes_table();
		$table   = self::questions_table();

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$quizzes} WHERE quiz_id = %d AND deleted = 0", (int) $id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		$quiz  = self::prepare_quiz( $row );
		$pages = $quiz['settings']['pages'] ?? null;
		$ids   = TBTTM_QSM_Convert::page_ids( $pages );

		if ( $ids ) {
			$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			$qs           = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE question_id IN ( {$placeholders} ) AND deleted = 0", $ids ), ARRAY_A );
		} else {
			$qs = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE quiz_id = %d AND deleted = 0", (int) $id ), ARRAY_A );
		}

		return array(
			'quiz'      => $quiz,
			'questions' => TBTTM_QSM_Convert::order( array_map( array( __CLASS__, 'prepare_question' ), $qs ), $ids ? $pages : null ),
		);
	}

	/**
	 * How many published posts embed each quiz, by QSM quiz ID. One query
	 * for the posts that mention a QSM embed, then the IDs read in PHP.
	 *
	 * @return array<int, int>
	 */
	public static function used_in() {
		global $wpdb;
		$posts = (array) $wpdb->get_results(
			"SELECT ID, post_content FROM {$wpdb->posts}
			WHERE post_status = 'publish'
			AND post_type NOT IN ( 'revision', 'qsm_quiz', 'nav_menu_item' )
			AND ( post_content LIKE '%[qsm %' OR post_content LIKE '%[mlw_quizmaster %' OR post_content LIKE '%[qsm_link %' OR post_content LIKE '%wp:qsm/quiz%' )",
			ARRAY_A
		);
		$count = array();
		foreach ( $posts as $post ) {
			foreach ( TBTTM_QSM_Convert::embedded_ids( $post['post_content'] ) as $id ) {
				$count[ $id ] = ( $count[ $id ] ?? 0 ) + 1;
			}
		}
		return $count;
	}

	/**
	 * The path of the quiz's own QSM page (its published qsm_quiz post), or
	 * ''. With QSM deactivated the post type is gone, so the path is built
	 * the way QSM builds it: its slug setting (default "quiz"), then the
	 * post's name.
	 *
	 * @param int $id QSM quiz ID.
	 * @return string
	 */
	public static function qsm_url( $id ) {
		global $wpdb;
		$post = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT p.ID, p.post_name FROM {$wpdb->postmeta} m
				JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE m.meta_key = 'quiz_id' AND m.meta_value = %s
				AND p.post_type = 'qsm_quiz' AND p.post_status = 'publish'
				ORDER BY p.ID ASC LIMIT 1",
				(string) (int) $id
			)
		);
		if ( ! $post ) {
			return '';
		}
		if ( post_type_exists( 'qsm_quiz' ) ) {
			$path = wp_parse_url( (string) get_permalink( (int) $post->ID ), PHP_URL_PATH );
			if ( is_string( $path ) && '' !== $path && '/' !== $path ) {
				return $path;
			}
		}
		if ( '' === (string) $post->post_name ) {
			return '';
		}
		$settings = get_option( 'qmn-settings', array() );
		$slug     = is_array( $settings ) && ! empty( $settings['cpt_slug'] ) ? trim( strtolower( str_replace( ' ', '-', (string) $settings['cpt_slug'] ) ) ) : 'quiz';
		$home     = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home     = is_string( $home ) ? rtrim( $home, '/' ) : '';
		return $home . '/' . $slug . '/' . $post->post_name . '/';
	}

	/* ---------------------------------------------------------------------
	 * The import map
	 * ------------------------------------------------------------------- */

	/**
	 * The map, read fresh from the database.
	 *
	 * @return array
	 */
	public static function map() {
		wp_cache_delete( self::MAP, 'options' );
		$map = get_option( self::MAP, array() );
		return is_array( $map ) ? $map : array();
	}

	/**
	 * The map without imports whose tests were all deleted in Test Maker:
	 * those quizzes count as not imported again, so they can be imported
	 * anew. The cleaned map is saved when anything was removed.
	 *
	 * @return array
	 */
	public static function live_map() {
		$map = self::map();
		$ids = array();
		foreach ( $map as $entry ) {
			if ( is_array( $entry ) && 'imported' === ( $entry['status'] ?? '' ) ) {
				$ids = array_merge( $ids, self::test_ids( $entry ) );
			}
		}
		$pruned = self::prune( $map, TBTTM_DB::existing_test_ids( $ids ) );
		if ( count( $pruned ) !== count( $map ) ) {
			self::save_map( $pruned );
		}
		return $pruned;
	}

	/**
	 * Remove imported entries none of whose tests still exist. A split quiz
	 * with one test left keeps its entry.
	 *
	 * @param array $map      The import map.
	 * @param int[] $existing Test IDs that still exist.
	 * @return array
	 */
	public static function prune( array $map, array $existing ) {
		$existing = array_flip( array_map( 'intval', $existing ) );
		foreach ( $map as $qsm_id => $entry ) {
			if ( ! is_array( $entry ) || 'imported' !== ( $entry['status'] ?? '' ) ) {
				continue;
			}
			$ids = self::test_ids( $entry );
			if ( ! $ids ) {
				continue;
			}
			$left = array_filter(
				$ids,
				static function ( $id ) use ( $existing ) {
					return isset( $existing[ $id ] );
				}
			);
			if ( ! $left ) {
				unset( $map[ $qsm_id ] );
			}
		}
		return $map;
	}

	/**
	 * Save the map, never autoloaded.
	 *
	 * @param array $map Map.
	 */
	public static function save_map( array $map ) {
		if ( false === get_option( self::MAP, false ) ) {
			add_option( self::MAP, $map, '', 'no' );
			return;
		}
		update_option( self::MAP, $map, false );
	}

	/**
	 * The test IDs of a map entry: `test_ids` for a split quiz, else
	 * `test_id`.
	 *
	 * @param array $entry Map entry.
	 * @return int[]
	 */
	public static function test_ids( $entry ) {
		if ( ! is_array( $entry ) ) {
			return array();
		}
		if ( isset( $entry['test_ids'] ) && is_array( $entry['test_ids'] ) ) {
			return array_values( array_filter( array_map( 'intval', $entry['test_ids'] ) ) );
		}
		return ! empty( $entry['test_id'] ) ? array( (int) $entry['test_id'] ) : array();
	}

	/* ---------------------------------------------------------------------
	 * Rows
	 * ------------------------------------------------------------------- */

	/**
	 * A quiz row with `settings` (quiz_settings, each section unserialized)
	 * and `certificate_template` unserialized.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	private static function prepare_quiz( array $row ) {
		$settings = self::unserialize_value( $row['quiz_settings'] ?? '' );
		foreach ( $settings as $key => $value ) {
			if ( is_string( $value ) && self::looks_serialized( $value ) ) {
				$settings[ $key ] = self::unserialize_value( $value );
			}
		}
		$row['settings'] = $settings;

		$old                         = $row['certificate_template'] ?? '';
		$row['certificate_template'] = is_string( $old ) && self::looks_serialized( $old ) ? self::unserialize_value( $old ) : null;
		return $row;
	}

	/**
	 * A question row with answer_array and question_settings unserialized.
	 * A value that won't unserialize becomes an empty array, and the row is
	 * marked `unreadable` for a note.
	 *
	 * @param array $q Row.
	 * @return array
	 */
	private static function prepare_question( array $q ) {
		$ok_answers  = true;
		$ok_settings = true;

		$q['answer_array']      = self::unserialize_value( $q['answer_array'] ?? '', $ok_answers );
		$q['question_settings'] = self::unserialize_value( $q['question_settings'] ?? '', $ok_settings );
		if ( ! $ok_answers || ! $ok_settings ) {
			$q['unreadable'] = true;
		}
		return $q;
	}

	/**
	 * Unserialize a stored value without ever creating objects. An empty
	 * value is an empty array. A value whose string lengths were broken by a
	 * character-set conversion is repaired once before giving up.
	 *
	 * @param mixed $value Stored value.
	 * @param bool  $ok    Set to false when the value could not be read.
	 * @return array
	 */
	public static function unserialize_value( $value, &$ok = true ) {
		$ok = true;
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return array();
		}
		if ( ! self::looks_serialized( $value ) ) {
			$ok = false;
			return array();
		}
		$out = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		if ( false === $out && 'b:0;' !== $value ) {
			$fixed = preg_replace_callback(
				'/s:\d+:"(.*?)";(?=[a-zA-Z]:|\}|$)/s',
				static function ( $m ) {
					return 's:' . strlen( $m[1] ) . ':"' . $m[1] . '";';
				},
				$value
			);
			$out = is_string( $fixed ) ? @unserialize( $fixed, array( 'allowed_classes' => false ) ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		}
		if ( ! is_array( $out ) ) {
			$ok = false;
			return array();
		}
		return $out;
	}

	/**
	 * Whether a string looks like a serialized PHP value.
	 *
	 * @param string $value String.
	 * @return bool
	 */
	private static function looks_serialized( $value ) {
		return (bool) preg_match( '/^\s*(a:\d+:\{|s:\d+:"|i:-?\d+;|d:[\d.Ee+-]+;|b:[01];|N;)/', $value );
	}
}
