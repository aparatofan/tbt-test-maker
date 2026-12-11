<?php
/**
 * QSM → Test Maker: import, undo and ignore one quiz at a time.
 *
 * A test is only ever written through Test Maker's own code:
 * TBTTM_Validator, then TBTTM_DB::insert_test(). A quiz that converts
 * cleanly and passes validate() becomes a published test; anything else is
 * imported as a draft through sanitise(), with notes saying what to fix.
 * Publishing shows the test to no one until 0.11.0 puts it in a lesson.
 */

defined( 'ABSPATH' ) || exit;

class TBTTM_QSM_Import {

	/** Seconds after which a lock left by a failed request is ignored. */
	const LOCK_TTL = 120;

	/**
	 * Import one QSM quiz.
	 *
	 * @param int $qsm_id  QSM quiz ID.
	 * @param int $user_id The admin running the import, who owns the tests.
	 * @return array|WP_Error { test_id, test_ids, status, statuses, notes, edit_url, edit_urls }
	 */
	public static function import( $qsm_id, $user_id ) {
		$qsm_id = (int) $qsm_id;

		$map = TBTTM_QSM::live_map();
		if ( isset( $map[ $qsm_id ] ) ) {
			return self::in_map_error( $map[ $qsm_id ] );
		}
		if ( ! self::lock( $qsm_id ) ) {
			return new WP_Error( 'tbttm_qsm_busy', __( 'This quiz is being imported already.', 'tbt-test-maker' ), array( 'status' => 409 ) );
		}

		$result = self::import_locked( $qsm_id, (int) $user_id );
		self::unlock( $qsm_id );
		return $result;
	}

	/**
	 * Import, once the lock is held.
	 *
	 * @param int $qsm_id  QSM quiz ID.
	 * @param int $user_id Owner.
	 * @return array|WP_Error
	 */
	private static function import_locked( $qsm_id, $user_id ) {
		// Read the map again under the lock: a second request may have won.
		$map = TBTTM_QSM::live_map();
		if ( isset( $map[ $qsm_id ] ) ) {
			return self::in_map_error( $map[ $qsm_id ] );
		}

		$data = TBTTM_QSM::quiz( $qsm_id );
		if ( ! $data ) {
			return new WP_Error( 'tbttm_qsm_no_quiz', __( 'That QSM quiz no longer exists.', 'tbt-test-maker' ), array( 'status' => 404 ) );
		}
		$converted = TBTTM_QSM_Convert::convert( $data['quiz'], $data['questions'] );
		if ( ! $converted['importable'] ) {
			return new WP_Error( 'tbttm_qsm_not_a_test', self::cant_text( $converted['reason'] ), array( 'status' => 400 ) );
		}

		$validator = new TBTTM_Validator();
		$notes     = $converted['notes'];
		$ids       = array();
		$statuses  = array();

		foreach ( $converted['payloads'] as $payload ) {
			$payload['bulls'] = true; // A new test in the builder starts with the bulls on.
			$clean            = null;
			$status           = TBTTM_DB::STATUS_DRAFT;

			if ( ! $converted['notes'] ) {
				$valid = $validator->validate( $payload );
				if ( is_wp_error( $valid ) ) {
					$notes = array_merge( $notes, self::problems( $payload, $valid, count( $converted['payloads'] ) > 1 ) );
				} else {
					$clean  = $valid;
					$status = TBTTM_DB::STATUS_PUBLISHED;
				}
			}
			if ( null === $clean ) {
				$clean = $validator->sanitise( $payload );
			}

			$id = TBTTM_DB::insert_test( $clean, $status, $user_id );
			if ( ! $id ) {
				foreach ( $ids as $done ) {
					TBTTM_DB::delete_test( $done );
				}
				return new WP_Error( 'tbttm_save_failed', __( 'The test could not be saved. Try again.', 'tbt-test-maker' ), array( 'status' => 500 ) );
			}
			$ids[]      = $id;
			$statuses[] = $status;
		}

		$first = TBTTM_DB::get_test( $ids[0] );
		$entry = array(
			'imported_at' => $first ? (string) $first->created_at : TBTTM_DB::now(),
			'status'      => 'imported',
			'qsm_url'     => TBTTM_QSM::qsm_url( $qsm_id ),
		);
		if ( count( $ids ) > 1 ) {
			$entry = array( 'test_ids' => $ids ) + $entry;
		} else {
			$entry = array( 'test_id' => $ids[0] ) + $entry;
		}

		$map            = TBTTM_QSM::map();
		$map[ $qsm_id ] = $entry;
		TBTTM_QSM::save_map( $map );

		return array(
			'test_id'   => $ids[0],
			'test_ids'  => $ids,
			'status'    => $statuses[0],
			'statuses'  => $statuses,
			'notes'     => $notes,
			'edit_url'  => TBTTM_Urls::edit_url( $ids[0] ),
			'edit_urls' => array_map( array( 'TBTTM_Urls', 'edit_url' ), $ids ),
		);
	}

	/**
	 * Undo an import: delete its test (both, for a split quiz) and its map
	 * entry, but only while every test is untaken and unsaved since the
	 * import. A test already deleted in Test Maker is simply forgotten.
	 *
	 * @param int $qsm_id QSM quiz ID.
	 * @return true|WP_Error
	 */
	public static function undo( $qsm_id ) {
		$qsm_id = (int) $qsm_id;
		$map    = TBTTM_QSM::map();
		$entry  = $map[ $qsm_id ] ?? null;
		if ( ! is_array( $entry ) || 'imported' !== ( $entry['status'] ?? '' ) ) {
			return new WP_Error( 'tbttm_qsm_not_imported', __( 'This quiz has not been imported.', 'tbt-test-maker' ), array( 'status' => 404 ) );
		}

		$rows = array();
		foreach ( TBTTM_QSM::test_ids( $entry ) as $id ) {
			$row = TBTTM_DB::get_test( $id );
			if ( ! $row ) {
				continue;
			}
			if ( TBTTM_DB::count_attempts( $id ) > 0 || (string) $row->updated_at !== (string) $row->created_at ) {
				return new WP_Error(
					'tbttm_qsm_changed',
					__( 'This test has been changed or taken since the import. Delete it in Test Maker if you really want to.', 'tbt-test-maker' ),
					array( 'status' => 409 )
				);
			}
			$rows[] = $row;
		}

		foreach ( $rows as $row ) {
			TBTTM_DB::delete_test( (int) $row->id );
		}
		$map = TBTTM_QSM::map();
		unset( $map[ $qsm_id ] );
		TBTTM_QSM::save_map( $map );
		return true;
	}

	/**
	 * Mark a quiz as ignored, or bring it back. An imported quiz can't be
	 * ignored.
	 *
	 * @param int  $qsm_id QSM quiz ID.
	 * @param bool $on     Ignore (true) or show again (false).
	 * @return true|WP_Error
	 */
	public static function ignore( $qsm_id, $on ) {
		$qsm_id = (int) $qsm_id;
		$map    = TBTTM_QSM::live_map();
		$entry  = $map[ $qsm_id ] ?? null;

		if ( is_array( $entry ) && 'imported' === ( $entry['status'] ?? '' ) ) {
			return new WP_Error( 'tbttm_qsm_imported', __( "An imported quiz can't be ignored. Undo the import first.", 'tbt-test-maker' ), array( 'status' => 409 ) );
		}
		if ( $on ) {
			$map[ $qsm_id ] = array(
				'test_id'     => 0,
				'imported_at' => TBTTM_DB::now(),
				'status'      => 'ignored',
				'qsm_url'     => '',
			);
		} else {
			unset( $map[ $qsm_id ] );
		}
		TBTTM_QSM::save_map( $map );
		return true;
	}

	/* ---------------------------------------------------------------------
	 * The list
	 * ------------------------------------------------------------------- */

	/**
	 * One quiz as the screen lists it, from a dry-run conversion.
	 *
	 * @param array $item { quiz, questions } from TBTTM_QSM.
	 * @param array $used Published posts per quiz ID.
	 * @param array $map  The import map, from TBTTM_QSM::live_map().
	 * @return array
	 */
	public static function row( array $item, array $used, array $map ) {
		$quiz      = $item['quiz'];
		$id        = (int) $quiz['quiz_id'];
		$converted = TBTTM_QSM_Convert::convert( $quiz, $item['questions'] );
		$entry     = $map[ $id ] ?? null;
		$notes     = $converted['notes'];
		$tests     = array();

		if ( is_array( $entry ) && 'imported' === ( $entry['status'] ?? '' ) ) {
			$status = 'imported';
			foreach ( TBTTM_QSM::test_ids( $entry ) as $test_id ) {
				$test = TBTTM_DB::get_test( $test_id );
				if ( $test ) {
					$tests[] = array(
						'id'     => (int) $test->id,
						'title'  => (string) $test->title,
						'status' => (string) $test->status,
						'url'    => TBTTM_Urls::edit_url( (int) $test->id ),
					);
				}
			}
			if ( $tests && count( $tests ) < count( TBTTM_QSM::test_ids( $entry ) ) ) {
				$notes = array( __( 'One of the two tests was deleted.', 'tbt-test-maker' ) );
			} else {
				$notes = array();
			}
		} elseif ( is_array( $entry ) && 'ignored' === ( $entry['status'] ?? '' ) ) {
			$status = 'ignored';
		} elseif ( ! $converted['importable'] ) {
			$status = 'cant';
		} else {
			if ( ! $notes ) {
				$validator = new TBTTM_Validator();
				foreach ( $converted['payloads'] as $payload ) {
					$payload['bulls'] = true;
					$valid            = $validator->validate( $payload );
					if ( is_wp_error( $valid ) ) {
						$notes = array_merge( $notes, self::problems( $payload, $valid, count( $converted['payloads'] ) > 1 ) );
					}
				}
			}
			$status = $notes ? 'look' : 'ready';
		}

		$c = $converted['counts'];
		return array(
			'id'        => $id,
			'title'     => TBTTM_QSM_Convert::line( TBTTM_QSM_Convert::plain( (string) ( $quiz['quiz_name'] ?? '' ) ) ),
			'questions' => $c['choice'] + $c['gap'] + $c['other'],
			'counts'    => $c,
			'kind'      => $converted['kind'],
			'split'     => $converted['split'],
			'used_in'   => (int) ( $used[ $id ] ?? 0 ),
			'status'    => $status,
			'reason'    => 'cant' === $status ? self::cant_text( $converted['reason'] ) : '',
			'notes'     => 'cant' === $status ? array() : $notes,
			'info'      => 'cant' === $status ? array() : $converted['info'],
			'tests'     => $tests,
		);
	}

	/**
	 * A converted quiz as the preview shows it: the settings and the
	 * questions with their answers.
	 *
	 * @param int $qsm_id QSM quiz ID.
	 * @return array|WP_Error
	 */
	public static function preview( $qsm_id ) {
		$data = TBTTM_QSM::quiz( (int) $qsm_id );
		if ( ! $data ) {
			return new WP_Error( 'tbttm_qsm_no_quiz', __( 'That QSM quiz no longer exists.', 'tbt-test-maker' ), array( 'status' => 404 ) );
		}
		$converted = TBTTM_QSM_Convert::convert( $data['quiz'], $data['questions'] );
		if ( ! $converted['importable'] ) {
			return array(
				'importable' => false,
				'reason'     => self::cant_text( $converted['reason'] ),
				'tests'      => array(),
				'notes'      => array(),
				'info'       => array(),
			);
		}

		$validator = new TBTTM_Validator();
		$tests     = array();
		foreach ( $converted['payloads'] as $payload ) {
			$payload['bulls'] = true;
			$clean            = $validator->sanitise( $payload );
			$questions        = array();
			foreach ( $clean['questions'] as $q ) {
				$questions[] = 'gap' === $q['type']
					? array(
						'type' => 'gap',
						'body' => $q['body'],
					)
					: array(
						'type'    => 'choice',
						'body'    => $q['body'],
						'options' => $q['options'],
						'correct' => $q['correct'],
					);
			}
			$tests[] = array(
				'title'       => $clean['title'],
				'kind'        => $clean['kind'],
				'intro'       => $clean['intro'],
				'pass_mark'   => $clean['pass_mark'],
				'access'      => $clean['access'],
				'certificate' => $clean['certificate'],
				'feedback'    => $clean['feedback'],
				'questions'   => $questions,
			);
		}
		return array(
			'importable' => true,
			'reason'     => '',
			'tests'      => $tests,
			'notes'      => $converted['notes'],
			'info'       => $converted['info'],
		);
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------- */

	/**
	 * What validate() refused, as notes: TBTTM_Validator::problem() for each
	 * question, as it words it, or the error itself when no question is to
	 * blame (no title, too many questions).
	 *
	 * @param array    $payload The payload validated.
	 * @param WP_Error $error   validate()'s refusal.
	 * @param bool     $split   Whether the quiz is imported as two tests.
	 * @return string[]
	 */
	private static function problems( array $payload, $error, $split ) {
		$prefix = $split ? ( 'gap' === $payload['kind'] ? '(fill in the gaps) ' : '(multiple choice) ' ) : '';
		$clean  = ( new TBTTM_Validator() )->sanitise( $payload );
		$out    = array();
		foreach ( $clean['questions'] as $i => $q ) {
			$problem = TBTTM_Validator::problem( $q );
			if ( '' !== $problem ) {
				$out[] = $prefix . sprintf( 'Question %d: %s.', $i + 1, $problem );
			}
		}
		if ( ! $out ) {
			$out[] = $prefix . $error->get_error_message();
		}
		return $out;
	}

	/**
	 * Why a quiz can't be imported.
	 *
	 * @param string $reason 'empty' or 'other'.
	 * @return string
	 */
	public static function cant_text( $reason ) {
		return 'empty' === $reason
			? __( 'no questions', 'tbt-test-maker' )
			: __( 'a survey, flashcards or matching: not a test', 'tbt-test-maker' );
	}

	/**
	 * The error for a quiz already in the map.
	 *
	 * @param mixed $entry Map entry.
	 * @return WP_Error
	 */
	private static function in_map_error( $entry ) {
		$ignored = is_array( $entry ) && 'ignored' === ( $entry['status'] ?? '' );
		return new WP_Error(
			'tbttm_qsm_in_map',
			$ignored
				? __( 'This quiz is ignored. Show it again first.', 'tbt-test-maker' )
				: __( 'This quiz is already imported. Undo the import first.', 'tbt-test-maker' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Take the import lock for one quiz. add_option() only succeeds for the
	 * first caller, so two requests can't import the same quiz twice.
	 *
	 * @param int $qsm_id QSM quiz ID.
	 * @return bool
	 */
	private static function lock( $qsm_id ) {
		$key = 'tbttm_qsm_lock_' . (int) $qsm_id;
		if ( add_option( $key, time(), '', 'no' ) ) {
			return true;
		}
		$since = (int) get_option( $key, 0 );
		if ( $since > 0 && time() - $since > self::LOCK_TTL ) {
			delete_option( $key );
			return add_option( $key, time(), '', 'no' );
		}
		return false;
	}

	/**
	 * Release the import lock.
	 *
	 * @param int $qsm_id QSM quiz ID.
	 */
	private static function unlock( $qsm_id ) {
		delete_option( 'tbttm_qsm_lock_' . (int) $qsm_id );
	}
}
