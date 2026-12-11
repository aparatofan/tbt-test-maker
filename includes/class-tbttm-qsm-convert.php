<?php
/**
 * QSM → Test Maker: turns one QSM quiz into the body a REST save sends.
 *
 * The converter only reshapes data. It never reads the database and never
 * writes a test: TBTTM_QSM reads QSM's tables, TBTTM_QSM_Import writes
 * through TBTTM_Validator and TBTTM_DB. Plain PHP only, like TBTTM_Gaps, so
 * tests/test-qsm.php runs it without WordPress.
 *
 * What it knows about QSM (11.x, with the Advanced Question Types, Flashcards
 * and Certificate add-ons), from QSM's source:
 *   - A quiz's questions are the IDs in its `pages` setting, page by page.
 *     Without pages, QSM falls back to question_order.
 *   - Question text is HTML stored through htmlspecialchars(): a plain title
 *     in question_settings['question_title'] and the text in question_name.
 *     QSM shows both, the title first.
 *   - answer_array is a list of [text, points, correct, (caption)].
 *   - A fill-in-the-blank answer may list alternatives separated by commas.
 *   - The certificate add-on stores enabled = 0 for "Yes" and 1 for "No".
 */

defined( 'ABSPATH' ) || exit;

class TBTTM_QSM_Convert {

	/** QSM types that become multiple choice: vertical, horizontal, drop down. */
	const CHOICE_TYPES = array( '0', '1', '2' );

	/** QSM types that become fill in the gaps. `fill-in-the-blank` is QSM's name for 14 before 6.4.12. */
	const GAP_TYPES = array( '14', 'fill-in-the-blank' );

	/** QSM's Text/HTML section: an information block, not a question. */
	const INFO_TYPE = '6';

	/** A quiz whose smaller kind has more than this many questions becomes two tests. */
	const SPLIT_OVER = 5;

	/** QSM's default text before a quiz. */
	const DEFAULT_INTRO = 'Welcome to your %QUIZ_NAME%';

	/** Names of QSM's question types, for notes. */
	const TYPE_NAMES = array(
		'0'  => 'Multiple choice',
		'1'  => 'Multiple choice (horizontal)',
		'2'  => 'Drop down',
		'3'  => 'Short answer',
		'4'  => 'Multiple response',
		'5'  => 'Paragraph',
		'6'  => 'Text/HTML section',
		'7'  => 'Number',
		'8'  => 'Opt-in',
		'9'  => 'Captcha',
		'10' => 'Multiple response (horizontal)',
		'11' => 'File upload',
		'12' => 'Date',
		'13' => 'Polar',
		'14' => 'Fill in the blank',
		'15' => 'Matching pairs',
		'16' => 'Radio grid',
		'17' => 'Checkbox grid',
		'18' => 'Flashcard',
		'19' => 'Audio question',
	);

	/* ---------------------------------------------------------------------
	 * The whole quiz
	 * ------------------------------------------------------------------- */

	/**
	 * Convert one QSM quiz.
	 *
	 * @param array $quiz      The quiz row, with `settings` (quiz_settings,
	 *                         every section unserialized) and
	 *                         `certificate_template` unserialized.
	 * @param array $questions Its question rows in QSM's order (see order()),
	 *                         with answer_array and question_settings
	 *                         unserialized. A row the reader could not
	 *                         unserialize carries `unreadable` => true.
	 * @return array {
	 *     importable: bool, reason: ''|'empty'|'other',
	 *     kind: 'choice'|'gap'|'mixed'|'empty', split: bool,
	 *     payload: array|null, payloads: array[],
	 *     notes: string[], info: string[],
	 *     counts: { questions, left_out, choice, gap, info, other },
	 * }
	 */
	public static function convert( array $quiz, array $questions ) {
		$notes = array();
		$info  = array();

		// Sort the questions into what they are.
		$choice = array();
		$gap    = array();
		$other  = array();
		$blocks = 0;
		$number = 0; // QSM's own numbering: every question but information blocks.
		foreach ( $questions as $q ) {
			$type = self::type_of( $q );
			if ( self::INFO_TYPE === $type ) {
				$blocks++;
				continue;
			}
			$number++;
			$q['_number'] = $number;
			if ( in_array( $type, self::CHOICE_TYPES, true ) ) {
				$choice[] = $q;
			} elseif ( in_array( $type, self::GAP_TYPES, true ) ) {
				$gap[] = $q;
			} else {
				$other[] = $q;
			}
		}

		$counts = array(
			'questions' => 0,
			'left_out'  => $blocks + count( $other ),
			'choice'    => count( $choice ),
			'gap'       => count( $gap ),
			'info'      => $blocks,
			'other'     => count( $other ),
		);

		$result = array(
			'importable' => false,
			'reason'     => '',
			'kind'       => 'empty',
			'split'      => false,
			'payload'    => null,
			'payloads'   => array(),
			'notes'      => array(),
			'info'       => array(),
			'counts'     => $counts,
		);

		// Only multiple choice and fill-in-the-gaps tests are imported.
		if ( ! $choice && ! $gap ) {
			$result['reason'] = 0 === $number ? 'empty' : 'other';
			return $result;
		}

		if ( $blocks > 0 ) {
			$info[] = 1 === $blocks ? '1 information block left out' : $blocks . ' information blocks left out';
		}
		foreach ( $other as $q ) {
			$notes[] = sprintf( "Question %d is a type Test Maker doesn't have (%s).", $q['_number'], self::type_name( self::type_of( $q ) ) );
		}

		$settings = self::settings( $quiz, $info );

		// The kind: the kind with more questions wins; on a tie, multiple choice.
		$parts = array();
		if ( $choice && $gap ) {
			$result['kind'] = 'mixed';
			$smaller        = min( count( $choice ), count( $gap ) );
			if ( $smaller > self::SPLIT_OVER ) {
				$result['split'] = true;
				$parts[]         = array( 'choice', $choice, ' (multiple choice)' );
				$parts[]         = array( 'gap', $gap, ' (fill in the gaps)' );
			} else {
				$winner = count( $gap ) > count( $choice ) ? 'gap' : 'choice';
				$loser  = 'gap' === $winner ? $choice : $gap;
				foreach ( $loser as $q ) {
					$counts['left_out']++;
					$info[] = sprintf( 'Question %d, %s, left out', $q['_number'], 'gap' === $winner ? 'multiple choice' : 'fill in the gaps' );
				}
				$parts[] = array( $winner, 'gap' === $winner ? $gap : $choice, '' );
			}
		} else {
			$result['kind'] = $choice ? 'choice' : 'gap';
			$parts[]        = $choice ? array( 'choice', $choice, '' ) : array( 'gap', $gap, '' );
		}

		foreach ( $parts as $part ) {
			list( $kind, $list, $suffix ) = $part;
			$prefix = $result['split'] ? ( 'gap' === $kind ? '(fill in the gaps) ' : '(multiple choice) ' ) : '';

			$out = array();
			foreach ( array_values( $list ) as $i => $q ) {
				$n          = $i + 1; // Test Maker's numbering, as the builder shows it.
				$q_notes    = array();
				$out[]      = 'gap' === $kind ? self::gap_question( $q, $q_notes ) : self::choice_question( $q, $q_notes );
				foreach ( $q_notes as $note ) {
					$notes[] = $prefix . sprintf( 0 === strpos( $note, ':' ) ? 'Question %d%s' : 'Question %d %s', $n, $note );
				}
			}
			if ( count( $out ) > 200 ) {
				$notes[] = $prefix . sprintf( 'This quiz has %d questions; Test Maker takes up to 200.', count( $out ) );
			}
			$counts['questions'] += count( $out );

			$payload              = $settings;
			$payload['kind']      = $kind;
			$payload['title']     = $settings['title'] . $suffix;
			$payload['questions'] = $out;
			$result['payloads'][] = $payload;
		}

		$result['importable'] = true;
		$result['payload']    = $result['payloads'][0];
		$result['notes']      = $notes;
		$result['info']       = $info;
		$result['counts']     = $counts;
		return $result;
	}

	/**
	 * A quiz's questions in QSM's order. With a page list, the questions on
	 * it, page by page; a question on no page is left out, and an ID on a
	 * page with no question row is skipped. Without one, question_order, then
	 * question_id. Deleted questions and questions QSM hides
	 * (isPublished = 0) are never included.
	 *
	 * @param array      $questions Rows keyed by anything, each with question_id.
	 * @param array|null $pages     The quiz's `pages` setting, or null.
	 * @return array Rows in order.
	 */
	public static function order( array $questions, $pages ) {
		$by_id = array();
		foreach ( $questions as $q ) {
			if ( ! empty( $q['deleted'] ) || self::hidden( $q ) ) {
				continue;
			}
			$by_id[ (int) $q['question_id'] ] = $q;
		}

		$ids = self::page_ids( $pages );
		if ( $ids ) {
			$out = array();
			foreach ( $ids as $id ) {
				if ( isset( $by_id[ $id ] ) ) {
					$out[] = $by_id[ $id ];
					unset( $by_id[ $id ] ); // A question listed twice appears once.
				}
			}
			return $out;
		}

		$out = array_values( $by_id );
		usort(
			$out,
			static function ( $a, $b ) {
				$oa = (int) ( $a['question_order'] ?? 0 );
				$ob = (int) ( $b['question_order'] ?? 0 );
				return $oa === $ob ? (int) $a['question_id'] <=> (int) $b['question_id'] : $oa <=> $ob;
			}
		);
		return $out;
	}

	/**
	 * The question IDs of a `pages` setting, in order: a list of pages, each
	 * a list of IDs (ints, or numeric strings in older saves).
	 *
	 * @param mixed $pages The setting.
	 * @return int[]
	 */
	public static function page_ids( $pages ) {
		$ids = array();
		if ( ! is_array( $pages ) ) {
			return $ids;
		}
		foreach ( $pages as $page ) {
			if ( ! is_array( $page ) ) {
				continue;
			}
			foreach ( $page as $id ) {
				if ( is_scalar( $id ) && preg_match( '/^\d+$/', trim( (string) $id ) ) && (int) $id > 0 ) {
					$ids[] = (int) $id;
				}
			}
		}
		return $ids;
	}

	/* ---------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------- */

	/**
	 * The test settings from the quiz. Adds info lines for the introduction.
	 *
	 * @param array $quiz  Quiz row.
	 * @param array $info  Info lines, added to.
	 * @return array
	 */
	public static function settings( array $quiz, array &$info ) {
		$sections = isset( $quiz['settings'] ) && is_array( $quiz['settings'] ) ? $quiz['settings'] : array();
		$options  = isset( $sections['quiz_options'] ) && is_array( $sections['quiz_options'] ) ? $sections['quiz_options'] : array();
		$text     = isset( $sections['quiz_text'] ) && is_array( $sections['quiz_text'] ) ? $sections['quiz_text'] : array();

		$title = self::line( self::plain( (string) ( $quiz['quiz_name'] ?? '' ) ) );
		if ( '' === $title ) {
			$title = 'QSM quiz ' . (int) ( $quiz['quiz_id'] ?? 0 );
		}

		$intro = array_key_exists( 'message_before', $text ) ? $text['message_before'] : ( $quiz['message_before'] ?? '' );
		$intro = self::intro( is_scalar( $intro ) ? (string) $intro : '', $info );

		// Who can take it: QSM's "only logged-in users", in the settings or
		// (for a quiz never opened since QSM 5) its old column.
		$login = array_key_exists( 'require_log_in', $options ) ? $options['require_log_in'] : ( $quiz['require_log_in'] ?? 0 );

		// "Show the results of each question's response in real-time". QSM
		// treats a quiz without the setting as on.
		$now = array_key_exists( 'enable_quick_result_mc', $options ) ? self::is_one( $options['enable_quick_result_mc'] ) : true;

		return array(
			'kind'         => 'choice',
			'title'        => $title,
			'intro'        => $intro,
			'image_id'     => 0,
			// QSM has no pass mark of its own.
			'pass_mark'    => null,
			'access'       => self::is_one( $login ) ? 'login' : 'open',
			'feedback'     => $now ? 'now' : 'end',
			'certificate'  => self::certificate_on( $quiz ),
			'email_result' => false,
			'bulls'        => null,
			'class_id'     => null,
			'lesson_id'    => null,
			'questions'    => array(),
		);
	}

	/**
	 * Whether the Certificate add-on is on for the quiz. The add-on keeps
	 * `certificate_settings` in quiz_settings, where enabled = 0 means "Yes".
	 * Older quizzes keep the same in the certificate_template column, at
	 * index 4. No setting means off.
	 *
	 * @param array $quiz Quiz row.
	 * @return bool
	 */
	public static function certificate_on( array $quiz ) {
		$settings = $quiz['settings']['certificate_settings'] ?? null;
		if ( is_array( $settings ) ) {
			return array_key_exists( 'enabled', $settings ) && self::is_zero( $settings['enabled'] );
		}
		$old = $quiz['certificate_template'] ?? null;
		if ( is_array( $old ) && array_key_exists( 4, $old ) ) {
			return self::is_zero( $old[4] );
		}
		return false;
	}

	/**
	 * The introduction: QSM's default text becomes empty, and any other
	 * %VARIABLE% is removed with an info line.
	 *
	 * @param string $html QSM's text before the quiz.
	 * @param array  $info Info lines, added to.
	 * @return string
	 */
	public static function intro( $html, array &$info ) {
		$text = self::plain( $html );
		if ( 0 === strcasecmp( trim( $text ), self::DEFAULT_INTRO ) ) {
			return '';
		}
		if ( preg_match_all( '/%[A-Z0-9_]+%/', $text, $found ) ) {
			$vars   = array_values( array_unique( $found[0] ) );
			$info[] = 'Removed from the introduction: ' . implode( ', ', $vars );
			$text   = preg_replace( '/%[A-Z0-9_]+%/', '', $text );
			$text   = self::tidy( (string) $text );
		}
		if ( mb_strlen( $text, 'UTF-8' ) > 1000 ) {
			$info[] = 'Introduction cut to 1000 characters';
		}
		return $text;
	}

	/* ---------------------------------------------------------------------
	 * Questions
	 * ------------------------------------------------------------------- */

	/**
	 * One multiple choice question. Notes are worded to follow "Question N".
	 *
	 * @param array $q     Question row.
	 * @param array $notes Notes, added to.
	 * @return array { body, options, correct }
	 */
	public static function choice_question( array $q, array &$notes ) {
		if ( ! empty( $q['unreadable'] ) ) {
			$notes[] = "couldn't be read from QSM.";
		}
		$settings = self::q_settings( $q );
		$body     = self::strip_number( self::question_text( $q ) );
		if ( self::has_media( $q ) ) {
			$notes[] = 'had a picture.';
		}

		$options = array();
		$flags   = array();
		$points  = array();
		$long    = false;
		foreach ( self::answers( $q ) as $a ) {
			$text = self::answer_text( $a, $settings );
			if ( '' === $text ) {
				continue; // QSM skips empty answers too.
			}
			if ( mb_strlen( $text, 'UTF-8' ) > 300 ) {
				$long = true;
			}
			$options[] = $text;
			$flags[]   = self::is_one( $a[2] ?? 0 );
			$points[]  = is_numeric( $a[1] ?? null ) ? (float) $a[1] : 0.0;
		}

		$correct = null;
		$marked  = array_keys( array_filter( $flags ) );
		if ( 1 === count( $marked ) ) {
			$correct = $marked[0];
		} elseif ( count( $marked ) > 1 ) {
			$notes[] = 'has more than one correct answer.';
		} elseif ( $options ) {
			// Graded by points: the one answer with the most points above 0.
			$top = max( $points );
			$at  = array_keys( $points, $top, true );
			if ( $top > 0 && 1 === count( $at ) ) {
				$correct = $at[0];
			} else {
				$notes[] = 'has no correct answer.';
			}
		}

		if ( count( $options ) < 2 ) {
			$notes[] = 'has fewer than 2 answers.';
		} elseif ( count( $options ) > 6 ) {
			$notes[] = sprintf( 'has %d answers; Test Maker takes up to 6.', count( $options ) );
		}
		if ( $long ) {
			$notes[] = 'has an answer longer than 300 characters.';
		}
		if ( mb_strlen( $body, 'UTF-8' ) > 2000 ) {
			$notes[] = 'is longer than 2000 characters.';
		}

		return array(
			'body'    => $body,
			'options' => $options,
			'correct' => $correct,
		);
	}

	/**
	 * One fill-in-the-blank question.
	 *
	 * @param array $q     Question row.
	 * @param array $notes Notes, added to.
	 * @return array { body }
	 */
	public static function gap_question( array $q, array &$notes ) {
		if ( ! empty( $q['unreadable'] ) ) {
			$notes[] = "couldn't be read from QSM.";
		}
		$settings = self::q_settings( $q );
		if ( self::has_media( $q ) ) {
			$notes[] = 'had a picture.';
		}

		$answers = array();
		foreach ( self::answers( $q ) as $a ) {
			$answers[] = self::line( self::plain( (string) ( $a[0] ?? '' ) ) );
		}

		$text = self::plain( (string) ( $q['question_name'] ?? '' ) );
		$made = self::gap_body( $text, $answers );
		if ( '' !== $made['note'] ) {
			$notes[] = $made['note'];
		}

		$title = self::line( self::plain( (string) ( $settings['question_title'] ?? '' ) ) );
		$body  = $made['body'];
		if ( '' !== $title && $title !== self::line( $text ) ) {
			if ( preg_match( '/[\[\]]/', $title ) ) {
				$notes[] = 'has square brackets in its text.';
				$title   = strtr( $title, '[]', '()' );
			}
			$body = $title . "\n" . $body;
		}

		$body = self::strip_number( $body );

		if ( self::is_one( $settings['case_sensitive'] ?? 0 ) ) {
			$notes[] = ": QSM checked capital letters here; Test Maker doesn't.";
		}
		if ( mb_strlen( $body, 'UTF-8' ) > 6000 ) {
			$notes[] = 'is longer than 6000 characters.';
		}
		return array( 'body' => $body );
	}

	/**
	 * Build a gap body from QSM's text and answers. Each %BLANK% becomes
	 * [answers], in order:
	 *   - as many answers as blanks: one answer per blank;
	 *   - one blank, several answers: every answer is accepted.
	 * An answer's comma-separated parts are all accepted, as in QSM. An
	 * answer that is only a dash becomes -|x|0, as the 0.9.0 importer does.
	 *
	 * `note` is the first problem found, worded to follow "Question N", or ''.
	 *
	 * @param string   $text    Plain question text with %BLANK% in it.
	 * @param string[] $answers Plain answers, in QSM's order.
	 * @return array{body:string, note:string}
	 */
	public static function gap_body( $text, array $answers ) {
		$notes  = array();
		$text   = (string) $text;
		$blanks = substr_count( $text, '%BLANK%' );

		// Square brackets in the text itself would turn into gaps.
		if ( preg_match( '/[\[\]]/', str_replace( '%BLANK%', '', $text ) ) ) {
			$notes[] = 'has square brackets in its text.';
			$text    = strtr( $text, '[]', '()' );
		}

		// Each answer as its list of accepted forms.
		$lists = array();
		foreach ( $answers as $answer ) {
			$answer = trim( (string) $answer );
			if ( '' === $answer ) {
				continue;
			}
			if ( preg_match( '/[\[\]|]/', $answer ) ) {
				$notes[] = 'has an answer with [, ] or |.';
				$answer  = trim( (string) preg_replace( '/[\[\]|]+/', ' ', $answer ) );
			}
			$forms = array();
			foreach ( explode( ',', $answer ) as $part ) {
				$part = trim( (string) preg_replace( '/\s+/u', ' ', $part ) );
				if ( '' === $part ) {
					continue;
				}
				if ( preg_match( '/^[\-\x{2013}\x{2014}]$/u', $part ) ) {
					array_push( $forms, '-', 'x', '0' );
					continue;
				}
				if ( mb_strlen( $part, 'UTF-8' ) > 100 ) {
					$notes[] = 'has an answer longer than 100 characters.';
				}
				$forms[] = $part;
			}
			$forms = array_values( array_unique( $forms ) );
			if ( $forms ) {
				$lists[] = $forms;
			}
		}

		if ( 0 === $blanks ) {
			array_unshift( $notes, 'has no %BLANK% in its text.' );
			return array(
				'body' => $text,
				'note' => $notes[0],
			);
		}

		$gaps = array();
		if ( count( $lists ) === $blanks ) {
			$gaps = $lists;
		} elseif ( 1 === $blanks && count( $lists ) > 1 ) {
			$all = array();
			foreach ( $lists as $forms ) {
				$all = array_merge( $all, $forms );
			}
			$gaps = array( array_values( array_unique( $all ) ) );
		} else {
			array_unshift(
				$notes,
				sprintf(
					"has %d %s and %d %s, which don't match.",
					$blanks,
					1 === $blanks ? 'blank' : 'blanks',
					count( $lists ),
					1 === count( $lists ) ? 'answer' : 'answers'
				)
			);
			// Fill what can be filled, in order; the rest stay empty.
			for ( $i = 0; $i < $blanks; $i++ ) {
				$gaps[] = $lists[ $i ] ?? array();
			}
		}

		foreach ( $gaps as $forms ) {
			if ( count( $forms ) > 6 ) {
				$notes[] = 'has more than 6 accepted answers in one gap.';
				break;
			}
		}

		$i    = 0;
		$body = preg_replace_callback(
			'/%BLANK%/',
			static function () use ( $gaps, &$i ) {
				$forms = $gaps[ $i ] ?? array();
				$i++;
				return '[' . implode( '|', $forms ) . ']';
			},
			$text
		);

		return array(
			'body' => (string) $body,
			'note' => $notes ? $notes[0] : '',
		);
	}

	/**
	 * A question body without the number a QSM author typed at its start
	 * ("1. ", "12) "): Test Maker numbers questions itself, so it would show
	 * twice. Only one number, only at the very start, and only when a "." or
	 * ")" and a space follow it, so "1990 was a good year." stays as it is.
	 *
	 * @param string $body Plain question body.
	 * @return string
	 */
	public static function strip_number( $body ) {
		return (string) preg_replace( '/^\s*\d{1,3}\s*[.)]\s+/u', '', (string) $body, 1 );
	}

	/**
	 * A question's text as QSM shows it: the title, then the text under it.
	 *
	 * @param array $q Question row.
	 * @return string
	 */
	public static function question_text( array $q ) {
		$settings = self::q_settings( $q );
		$title    = self::line( self::plain( (string) ( $settings['question_title'] ?? '' ) ) );
		$text     = self::plain( (string) ( $q['question_name'] ?? '' ) );
		if ( '' === $title ) {
			return $text;
		}
		if ( '' === $text || self::line( $text ) === $title ) {
			return $title;
		}
		return $title . "\n" . $text;
	}

	/**
	 * A question's answers as [text, points, correct, caption?] lists. When
	 * answer_array holds nothing, QSM's columns from before answer_array:
	 * answer_one … answer_six, with correct_answer counting from 1.
	 *
	 * @param array $q Question row.
	 * @return array[]
	 */
	public static function answers( array $q ) {
		$list = $q['answer_array'] ?? array();
		if ( is_array( $list ) && $list ) {
			$out = array();
			foreach ( $list as $a ) {
				if ( is_array( $a ) ) {
					$out[] = array_values( $a );
				}
			}
			return $out;
		}
		$out   = array();
		$words = array( 'one', 'two', 'three', 'four', 'five', 'six' );
		foreach ( $words as $k => $word ) {
			if ( ! isset( $q[ 'answer_' . $word ] ) ) {
				continue;
			}
			$out[] = array(
				(string) $q[ 'answer_' . $word ],
				$q[ 'answer_' . $word . '_points' ] ?? 0,
				(int) ( $q['correct_answer'] ?? 0 ) === $k + 1 ? 1 : 0,
			);
		}
		return $out;
	}

	/**
	 * Whether a question shows a picture or other media: in its title, text
	 * or answers, a featured image, picture answers, or a YouTube link (QSM
	 * turns one into a video).
	 *
	 * @param array $q Question row.
	 * @return bool
	 */
	public static function has_media( array $q ) {
		$settings = self::q_settings( $q );
		if ( ! empty( $settings['featureImageID'] ) || ! empty( $settings['featureImageSrc'] ) ) {
			return true;
		}
		if ( 'image' === ( $settings['answerEditor'] ?? '' ) ) {
			return true;
		}
		$all = (string) ( $q['question_name'] ?? '' ) . ' ' . ( is_scalar( $settings['question_title'] ?? '' ) ? (string) ( $settings['question_title'] ?? '' ) : '' );
		foreach ( self::answers( $q ) as $a ) {
			$all .= ' ' . ( is_scalar( $a[0] ?? '' ) ? (string) ( $a[0] ?? '' ) : '' );
		}
		$all = htmlspecialchars_decode( htmlspecialchars_decode( $all, ENT_QUOTES ), ENT_QUOTES );
		return (bool) preg_match( '/<\s*(img|iframe|audio|video|object|embed)\b|\[(audio|video|embed|playlist)\b|youtube\.com\/watch|youtu\.be\//i', $all );
	}

	/* ---------------------------------------------------------------------
	 * Where quizzes are used
	 * ------------------------------------------------------------------- */

	/**
	 * The QSM quiz IDs a post's content embeds: [qsm quiz=N],
	 * [mlw_quizmaster quiz=N], [qsm_link id=N] and the QSM block.
	 *
	 * @param string $content Post content.
	 * @return int[] Distinct IDs.
	 */
	public static function embedded_ids( $content ) {
		$content = html_entity_decode( (string) $content, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$ids     = array();
		$quote   = '["\'\x{201C}\x{201D}\x{2033}]?';
		if ( preg_match_all( '/\[(?:qsm|mlw_quizmaster)\s[^\]]*?\bquiz\s*=\s*' . $quote . '\s*(\d+)/iu', $content, $m ) ) {
			$ids = array_merge( $ids, $m[1] );
		}
		if ( preg_match_all( '/\[qsm_link\s[^\]]*?\bid\s*=\s*' . $quote . '\s*(\d+)/iu', $content, $m ) ) {
			$ids = array_merge( $ids, $m[1] );
		}
		if ( preg_match_all( '/<!--\s*wp:qsm\/quiz\s[^>]*?"quizID"\s*:\s*"?(\d+)/i', $content, $m ) ) {
			$ids = array_merge( $ids, $m[1] );
		}
		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/* ---------------------------------------------------------------------
	 * Text
	 * ------------------------------------------------------------------- */

	/**
	 * HTML as plain text: tags removed, <br> and the ends of paragraphs,
	 * divs, list items and headings turned into line breaks, entities
	 * decoded, white space collapsed. QSM stores text through
	 * htmlspecialchars(), so that is undone first.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function plain( $html ) {
		$s = htmlspecialchars_decode( (string) $html, ENT_QUOTES );
		$s = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $s );
		$s = (string) preg_replace( '#<br\s*/?>#i', "\n", $s );
		$s = (string) preg_replace( '#</(p|div|li|h[1-6]|tr|blockquote)\s*>#i', "\n", $s );
		$s = (string) preg_replace( '/<[^>]*>/', '', $s );
		$s = (string) preg_replace( '#\[/?(audio|video|embed|caption|playlist)\b[^\]]*\]#i', '', $s );
		$s = html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return self::tidy( $s );
	}

	/**
	 * Collapse white space: runs of spaces and tabs become one space, every
	 * line is trimmed, and runs of line breaks become one.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function tidy( $s ) {
		$s = str_replace( array( "\r\n", "\r" ), "\n", (string) $s );
		$s = (string) preg_replace( '/[ \t\x{00A0}\x{2007}\x{202F}]+/u', ' ', $s );
		$s = (string) preg_replace( '/ *\n */', "\n", $s );
		$s = (string) preg_replace( '/\n{2,}/', "\n", $s );
		return trim( $s );
	}

	/**
	 * Text on one line.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function line( $s ) {
		return trim( (string) preg_replace( '/\s+/u', ' ', (string) $s ) );
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------- */

	/**
	 * A question's type as QSM stores it: question_type_new, or the old
	 * numeric question_type when that is empty.
	 *
	 * @param array $q Question row.
	 * @return string
	 */
	public static function type_of( array $q ) {
		$new = isset( $q['question_type_new'] ) ? trim( (string) $q['question_type_new'] ) : '';
		return '' !== $new ? $new : (string) (int) ( $q['question_type'] ?? 0 );
	}

	/**
	 * A QSM type's name, for notes.
	 *
	 * @param string $type Type.
	 * @return string
	 */
	public static function type_name( $type ) {
		return self::TYPE_NAMES[ (string) $type ] ?? 'QSM type ' . $type;
	}

	/**
	 * Whether QSM hides a question (isPublished = 0).
	 *
	 * @param array $q Question row.
	 * @return bool
	 */
	public static function hidden( array $q ) {
		$settings = self::q_settings( $q );
		return array_key_exists( 'isPublished', $settings ) && '' !== (string) $settings['isPublished'] && self::is_zero( $settings['isPublished'] );
	}

	/**
	 * The text of one multiple choice answer. A picture answer has an image
	 * address for its text: its caption is used when it has one.
	 *
	 * @param array $a        Answer.
	 * @param array $settings Question settings.
	 * @return string
	 */
	private static function answer_text( array $a, array $settings ) {
		$text = is_scalar( $a[0] ?? '' ) ? (string) ( $a[0] ?? '' ) : '';
		if ( 'image' === ( $settings['answerEditor'] ?? '' ) && isset( $a[3] ) && is_scalar( $a[3] ) && '' !== trim( (string) $a[3] ) ) {
			$text = (string) $a[3];
		}
		return self::line( self::plain( $text ) );
	}

	/**
	 * A question's settings as an array.
	 *
	 * @param array $q Question row.
	 * @return array
	 */
	private static function q_settings( array $q ) {
		return isset( $q['question_settings'] ) && is_array( $q['question_settings'] ) ? $q['question_settings'] : array();
	}

	/** Whether a stored flag is 1 (int, float or string). */
	private static function is_one( $value ) {
		return is_scalar( $value ) && '1' === trim( (string) $value );
	}

	/** Whether a stored flag is 0 (int or string). */
	private static function is_zero( $value ) {
		return is_scalar( $value ) && '0' === trim( (string) $value );
	}
}
