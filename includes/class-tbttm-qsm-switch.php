<?php
/**
 * QSM → Test Maker, the switch: QSM quizzes in lessons become Test Maker
 * tests.
 *
 * In post_content (and Divi's _et_pb_old_content copy) of published and
 * draft posts, pages and Divi library layouts, every QSM shortcode or block
 * for a quiz that was imported becomes [tbt_test test="…"]. A quiz that was
 * ignored or can't be imported is left in place; TBTTM_QSM_Legacy makes it
 * show nothing once QSM is off.
 *
 * The write follows the Flashcards glossary move (2.4.0): the original
 * content is backed up once, the new content is written with $wpdb (no
 * revision, no save_post), then the post cache is cleared. Undo restores
 * the backups.
 *
 * find() and swap() are plain PHP, so tests/test-qsm-switch.php runs them
 * without WordPress.
 */

defined( 'ABSPATH' ) || exit;

class TBTTM_QSM_Switch {

	/** Post meta: post_content before the first switch, written once. */
	const BACKUP = '_tbttm_qsm_backup';

	/** Post meta: _et_pb_old_content before the first switch, written once. */
	const BACKUP_OLD = '_tbttm_qsm_backup_old';

	/** Post types whose content is switched. */
	const TYPES = array( 'post', 'page', 'et_pb_layout' );

	/** Post statuses whose content is switched. */
	const STATUSES = array( 'publish', 'draft' );

	/** A quote around a shortcode value, as typed or as the editor stores it. */
	const QUOTE = '(?:["\'\x{201C}\x{201D}\x{2033}]|&quot;|&\#8220;|&\#8221;|&\#8243;|&\#039;)?';

	/* ---------------------------------------------------------------------
	 * Finding and swapping (plain PHP)
	 * ------------------------------------------------------------------- */

	/**
	 * Every QSM embed in a text, in order:
	 *   [qsm quiz=N] and [mlw_quizmaster quiz=N], other attributes ignored;
	 *   [qsm_link id=N]text[/qsm_link];
	 *   the qsm/quiz block, self-closing or wrapping its inner blocks.
	 *
	 * @param string $content Text.
	 * @return array[] Each { form, quiz_id, match, offset, text }. `text` is
	 *                 a qsm_link's link text; '' for the other forms.
	 */
	public static function find( $content ) {
		$content = (string) $content;
		$found   = array();

		// Blocks first: a wrapping block's inner blocks are part of its match.
		if ( preg_match_all( '#<!--\s*wp:qsm/quiz\s+(\{.*?\})?\s*(/)?-->#su', $content, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
			foreach ( $m as $hit ) {
				$start = $hit[0][1];
				$match = $hit[0][0];
				if ( empty( $hit[2][0] ) ) {
					// A wrapping block: its match runs to the closing comment.
					$close = '#<!--\s*/wp:qsm/quiz\s*-->#u';
					if ( preg_match( $close, $content, $end, PREG_OFFSET_CAPTURE, $start + strlen( $match ) ) ) {
						$match = substr( $content, $start, $end[0][1] + strlen( $end[0][0] ) - $start );
					}
				}
				$attrs = isset( $hit[1][0] ) && '' !== $hit[1][0] ? json_decode( $hit[1][0], true ) : array();
				$found[] = array(
					'form'    => 'block',
					'quiz_id' => is_array( $attrs ) && isset( $attrs['quizID'] ) ? (int) $attrs['quizID'] : 0,
					'match'   => $match,
					'offset'  => $start,
					'text'    => '',
				);
			}
		}

		if ( preg_match_all( '#\[(qsm|mlw_quizmaster)(\s[^\]]*)?\]#iu', $content, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
			foreach ( $m as $hit ) {
				$attrs = isset( $hit[2][0] ) ? $hit[2][0] : '';
				$found[] = array(
					'form'    => strtolower( $hit[1][0] ),
					'quiz_id' => self::attr_id( $attrs, 'quiz' ),
					'match'   => $hit[0][0],
					'offset'  => $hit[0][1],
					'text'    => '',
				);
			}
		}

		if ( preg_match_all( '#\[qsm_link(\s[^\]]*)?\](?:(.*?)\[/qsm_link\])?#isu', $content, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
			foreach ( $m as $hit ) {
				$found[] = array(
					'form'    => 'qsm_link',
					'quiz_id' => self::attr_id( isset( $hit[1][0] ) ? $hit[1][0] : '', 'id' ),
					'match'   => $hit[0][0],
					'offset'  => $hit[0][1],
					'text'    => isset( $hit[2][0] ) ? (string) $hit[2][0] : '',
				);
			}
		}

		// In order, without an embed found inside another (a shortcode in a block).
		usort(
			$found,
			static function ( $a, $b ) {
				return $a['offset'] <=> $b['offset'];
			}
		);
		$out = array();
		$end = -1;
		foreach ( $found as $hit ) {
			if ( $hit['quiz_id'] <= 0 || $hit['offset'] < $end ) {
				continue;
			}
			$out[] = $hit;
			$end   = $hit['offset'] + strlen( $hit['match'] );
		}
		return $out;
	}

	/**
	 * Replace the embeds of imported quizzes.
	 *
	 * @param string $content Text.
	 * @param array  $map     The imported quizzes: quiz ID → { slugs: string[],
	 *                        urls: string[] } (a split quiz has two of each).
	 *                        Quizzes not in it are left as they are.
	 * @return array{content:string, swapped:int[], left:int[]}
	 */
	public static function swap( $content, array $map ) {
		$content = (string) $content;
		$swapped = array();
		$left    = array();
		$out     = '';
		$at      = 0;

		foreach ( self::find( $content ) as $hit ) {
			$id   = (int) $hit['quiz_id'];
			$with = isset( $map[ $id ] ) ? self::replacement( $hit, $map[ $id ] ) : null;
			if ( null === $with ) {
				$left[] = $id;
				continue;
			}
			$out      .= substr( $content, $at, $hit['offset'] - $at ) . $with;
			$at        = $hit['offset'] + strlen( $hit['match'] );
			$swapped[] = $id;
		}
		$out .= substr( $content, $at );

		return array(
			'content' => $out,
			'swapped' => array_values( array_unique( $swapped ) ),
			'left'    => array_values( array_unique( array_diff( $left, $swapped ) ) ),
		);
	}

	/**
	 * What one embed becomes, or null to leave it.
	 *
	 * @param array $hit    From find().
	 * @param array $target { slugs, urls }.
	 * @return string|null
	 */
	private static function replacement( array $hit, array $target ) {
		$slugs = array_values( array_filter( array_map( 'strval', (array) ( $target['slugs'] ?? array() ) ) ) );
		if ( ! $slugs ) {
			return null;
		}

		if ( 'qsm_link' === $hit['form'] ) {
			$url = (string) ( ( (array) ( $target['urls'] ?? array() ) )[0] ?? '' );
			if ( '' === $url ) {
				return null; // No student page to link to: left for the quiet shortcode.
			}
			return '<a href="' . htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ) . '">' . $hit['text'] . '</a>';
		}

		$codes = array();
		foreach ( $slugs as $slug ) {
			$codes[] = '[tbt_test test="' . preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $slug ) ) . '"]';
		}
		if ( 'block' === $hit['form'] ) {
			// A block becomes a Shortcode block, so the block editor still reads it.
			return "<!-- wp:shortcode -->\n" . implode( "\n", $codes ) . "\n<!-- /wp:shortcode -->";
		}
		return implode( "\n", $codes );
	}

	/**
	 * A quiz ID from shortcode attributes: `quiz` or `id`, quoted or not.
	 *
	 * @param string $attrs The text between the shortcode name and "]".
	 * @param string $name  Attribute name.
	 * @return int
	 */
	private static function attr_id( $attrs, $name ) {
		if ( preg_match( '#(?:^|\s)' . preg_quote( $name, '#' ) . '\s*=\s*' . self::QUOTE . '\s*(\d+)(?!\d)#iu', (string) $attrs, $m ) ) {
			return (int) $m[1];
		}
		return 0;
	}

	/* ---------------------------------------------------------------------
	 * WordPress
	 * ------------------------------------------------------------------- */

	/**
	 * The imported quizzes that can be switched: quiz ID → { slugs, urls },
	 * from the live map. Only published tests count.
	 *
	 * @return array
	 */
	public static function targets() {
		$out = array();
		foreach ( TBTTM_QSM::live_map() as $qsm_id => $entry ) {
			if ( ! is_array( $entry ) || 'imported' !== ( $entry['status'] ?? '' ) ) {
				continue;
			}
			$slugs = array();
			$urls  = array();
			foreach ( TBTTM_QSM::test_ids( $entry ) as $test_id ) {
				$test = TBTTM_DB::get_test( $test_id );
				if ( $test && TBTTM_DB::STATUS_PUBLISHED === $test->status ) {
					$slugs[] = (string) $test->slug;
					$urls[]  = TBTTM_Urls::test_url( (string) $test->slug );
				}
			}
			if ( $slugs ) {
				$out[ (int) $qsm_id ] = array(
					'slugs' => $slugs,
					'urls'  => $urls,
				);
			}
		}
		return $out;
	}

	/**
	 * Posts that use QSM, or were switched: each with its quizzes and
	 * whether it can be switched.
	 *
	 * @return array[]
	 */
	public static function posts() {
		global $wpdb;
		$types    = "'" . implode( "','", self::TYPES ) . "'";
		$statuses = "'" . implode( "','", self::STATUSES ) . "'";
		$like     = "( p.post_content LIKE '%[qsm%' OR p.post_content LIKE '%[mlw\\_quizmaster%' OR p.post_content LIKE '%wp:qsm/quiz%' )";
		$old_like = "( m.meta_value LIKE '%[qsm%' OR m.meta_value LIKE '%[mlw\\_quizmaster%' OR m.meta_value LIKE '%wp:qsm/quiz%' )";

		// Posts with QSM in their content, in Divi's old copy, or a backup.
		$ids = $wpdb->get_col(
			"SELECT p.ID FROM {$wpdb->posts} p
			WHERE p.post_type IN ( {$types} ) AND p.post_status IN ( {$statuses} ) AND {$like}
			UNION
			SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_et_pb_old_content'
			WHERE p.post_type IN ( {$types} ) AND p.post_status IN ( {$statuses} ) AND {$old_like}
			UNION
			SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '" . self::BACKUP . "'
			WHERE p.post_type IN ( {$types} )"
		);

		$targets = self::targets();
		$map     = TBTTM_QSM::map();
		$names   = self::quiz_names();
		$out     = array();
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$row = self::row( $id, $targets, $map, $names );
			if ( $row ) {
				$out[] = $row;
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcasecmp( $a['title'], $b['title'] );
			}
		);
		return $out;
	}

	/**
	 * One post as the Switch lessons tab lists it, or null.
	 *
	 * @param int        $id      Post ID.
	 * @param array|null $targets From targets(); read when null.
	 * @param array|null $map     The import map; read when null.
	 * @param array|null $names   QSM quiz names; read when null.
	 * @return array|null
	 */
	public static function row( $id, $targets = null, $map = null, $names = null ) {
		$post = get_post( (int) $id );
		if ( ! $post || ! in_array( $post->post_type, self::TYPES, true ) ) {
			return null;
		}
		$targets = null === $targets ? self::targets() : $targets;
		$map     = null === $map ? TBTTM_QSM::map() : $map;

		$backup  = get_post_meta( $post->ID, self::BACKUP, true );
		$swapped = is_string( $backup ) && '' !== $backup;
		$old     = get_post_meta( $post->ID, '_et_pb_old_content', true );
		$old     = is_string( $old ) ? $old : '';

		// What can be switched now, in the content or Divi's copy.
		$now       = self::swap( $post->post_content, $targets );
		$now_old   = self::swap( $old, $targets );
		$can       = $now['swapped'] || $now_old['swapped'];
		$remaining = array_merge( $now['left'], $now_old['left'] );

		// Quizzes to show: from the original content once switched.
		$ids = array();
		foreach ( self::find( $swapped ? $backup : $post->post_content ) as $hit ) {
			$ids[] = (int) $hit['quiz_id'];
		}
		foreach ( self::find( $old ) as $hit ) {
			$ids[] = (int) $hit['quiz_id'];
		}
		$ids = array_values( array_unique( array_merge( $ids, $remaining ) ) );
		if ( ! $ids && ! $swapped ) {
			return null;
		}
		$names = null === $names ? self::quiz_names( $ids ) : $names;

		$quizzes = array();
		foreach ( $ids as $qsm_id ) {
			$entry = $map[ $qsm_id ] ?? null;
			$state = 'other';
			if ( isset( $targets[ $qsm_id ] ) ) {
				$state = 'imported';
			} elseif ( is_array( $entry ) && 'ignored' === ( $entry['status'] ?? '' ) ) {
				$state = 'ignored';
			} elseif ( isset( $names[ $qsm_id ] ) && 'cant' === $names[ $qsm_id ]['state'] ) {
				$state = 'cant';
			} elseif ( $names && ! isset( $names[ $qsm_id ] ) ) {
				$state = 'gone'; // Deleted in QSM.
			}
			$quizzes[] = array(
				'id'        => $qsm_id,
				'title'     => isset( $names[ $qsm_id ] ) ? $names[ $qsm_id ]['title'] : '',
				'state'     => $state,
				'test_slug' => isset( $targets[ $qsm_id ] ) ? implode( ', ', $targets[ $qsm_id ]['slugs'] ) : '',
			);
		}

		$view = 'publish' === $post->post_status && 'et_pb_layout' !== $post->post_type ? get_permalink( $post ) : '';
		return array(
			'id'        => (int) $post->ID,
			'title'     => '' !== $post->post_title ? html_entity_decode( $post->post_title, ENT_QUOTES, 'UTF-8' ) : '#' . $post->ID,
			'type'      => $post->post_type,
			'status'    => $post->post_status,
			'edit_link' => (string) get_edit_post_link( $post->ID, 'raw' ),
			'view_link' => $view ? (string) $view : '',
			'quizzes'   => $quizzes,
			'swapped'   => $swapped,
			'state'     => $can ? 'ready' : ( $swapped ? 'switched' : 'nothing' ),
		);
	}

	/**
	 * Switch one post: back up, swap, write with $wpdb, and the same for
	 * Divi's _et_pb_old_content copy.
	 *
	 * @param int $id Post ID.
	 * @return true|WP_Error
	 */
	public static function switch_post( $id ) {
		global $wpdb;
		$post = get_post( (int) $id );
		if ( ! $post || ! in_array( $post->post_type, self::TYPES, true ) || ! in_array( $post->post_status, self::STATUSES, true ) ) {
			return new WP_Error( 'tbttm_switch_no_post', __( 'That post can’t be switched.', 'tbt-test-maker' ), array( 'status' => 404 ) );
		}
		$targets = self::targets();
		$content = (string) $post->post_content;
		$old     = get_post_meta( $post->ID, '_et_pb_old_content', true );
		$old     = is_string( $old ) ? $old : '';
		$new     = self::swap( $content, $targets );
		$new_old = self::swap( $old, $targets );

		if ( ! $new['swapped'] && ! $new_old['swapped'] ) {
			return new WP_Error( 'tbttm_switch_nothing', __( 'This post has no imported quiz to switch.', 'tbt-test-maker' ), array( 'status' => 409 ) );
		}

		// 1. Backups, each written once.
		if ( '' === (string) get_post_meta( $post->ID, self::BACKUP, true ) ) {
			add_post_meta( $post->ID, self::BACKUP, wp_slash( $content ), true );
		}
		if ( '' !== $old && $new_old['swapped'] && '' === (string) get_post_meta( $post->ID, self::BACKUP_OLD, true ) ) {
			add_post_meta( $post->ID, self::BACKUP_OLD, wp_slash( $old ), true );
		}

		// 2. The content, without a revision or save_post.
		if ( $new['swapped'] && false === $wpdb->update( $wpdb->posts, array( 'post_content' => $new['content'] ), array( 'ID' => $post->ID ) ) ) {
			return new WP_Error( 'tbttm_switch_failed', __( 'The post could not be saved. Try again.', 'tbt-test-maker' ), array( 'status' => 500 ) );
		}

		// 3. Divi's pre-builder copy.
		if ( $new_old['swapped'] ) {
			update_post_meta( $post->ID, '_et_pb_old_content', wp_slash( $new_old['content'] ) );
		}

		self::after_change( $post->ID );
		return true;
	}

	/**
	 * Undo one post: restore both backups and delete them.
	 *
	 * @param int $id Post ID.
	 * @return true|WP_Error
	 */
	public static function undo_post( $id ) {
		global $wpdb;
		$post   = get_post( (int) $id );
		$backup = $post ? get_post_meta( $post->ID, self::BACKUP, true ) : '';
		if ( ! $post || ! in_array( $post->post_type, self::TYPES, true ) || ! is_string( $backup ) || '' === $backup ) {
			return new WP_Error( 'tbttm_switch_no_backup', __( 'Nothing to undo in this post.', 'tbt-test-maker' ), array( 'status' => 404 ) );
		}

		if ( false === $wpdb->update( $wpdb->posts, array( 'post_content' => $backup ), array( 'ID' => $post->ID ) ) ) {
			return new WP_Error( 'tbttm_switch_failed', __( 'The post could not be saved. Try again.', 'tbt-test-maker' ), array( 'status' => 500 ) );
		}
		$old = get_post_meta( $post->ID, self::BACKUP_OLD, true );
		if ( is_string( $old ) && '' !== $old ) {
			update_post_meta( $post->ID, '_et_pb_old_content', wp_slash( $old ) );
		}
		delete_post_meta( $post->ID, self::BACKUP );
		delete_post_meta( $post->ID, self::BACKUP_OLD );

		self::after_change( $post->ID );
		return true;
	}

	/**
	 * Undo every switched post.
	 *
	 * @return array{undone:int, failed:int[]}
	 */
	public static function undo_all() {
		global $wpdb;
		$ids    = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", self::BACKUP ) ) );
		$undone = 0;
		$failed = array();
		foreach ( $ids as $id ) {
			if ( true === self::undo_post( $id ) ) {
				$undone++;
			} else {
				$failed[] = $id;
			}
		}
		return array(
			'undone' => $undone,
			'failed' => $failed,
		);
	}

	/**
	 * QSM quiz names and whether each can be imported, by quiz ID; empty
	 * when the QSM tables are gone. A quiz deleted in QSM is missing.
	 *
	 * @param int[]|null $ids Only these quizzes (one read each), or all.
	 * @return array<int, array{title:string, state:string}>
	 */
	private static function quiz_names( $ids = null ) {
		if ( ! TBTTM_QSM::available() ) {
			return array();
		}
		if ( null === $ids ) {
			$items = TBTTM_QSM::quizzes();
		} else {
			$items = array();
			foreach ( $ids as $id ) {
				$item = TBTTM_QSM::quiz( (int) $id );
				if ( $item ) {
					$items[ (int) $id ] = $item;
				}
			}
		}
		$out = array();
		foreach ( $items as $id => $item ) {
			$converted  = TBTTM_QSM_Convert::convert( $item['quiz'], $item['questions'] );
			$out[ $id ] = array(
				'title' => TBTTM_QSM_Convert::line( TBTTM_QSM_Convert::plain( (string) ( $item['quiz']['quiz_name'] ?? '' ) ) ),
				'state' => $converted['importable'] ? 'importable' : 'cant',
			);
		}
		return $out;
	}

	/**
	 * Caches to clear after a post changed.
	 *
	 * @param int $id Post ID.
	 */
	private static function after_change( $id ) {
		clean_post_cache( $id );
		do_action( 'litespeed_purge_post', $id ); // No-op without LiteSpeed Cache.
	}
}
