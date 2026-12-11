<?php
/**
 * Standalone tests for TBTTM_QSM_Convert: how a QSM quiz becomes a Test
 * Maker test.
 *
 * The fixtures copy QSM's own storage: text through htmlspecialchars(),
 * answers as [text, points, correct], settings by their real keys. WordPress
 * is not loaded; the converter uses none of it.
 *
 * Run: php tests/test-qsm.php
 */
error_reporting( E_ALL );
define( 'ABSPATH', __DIR__ . '/' );

require __DIR__ . '/../includes/class-tbttm-qsm-convert.php';
require __DIR__ . '/../includes/class-tbttm-qsm.php';

$pass = 0;
$fail = 0;
function ok( $cond, $label ) {
	global $pass, $fail;
	if ( $cond ) {
		$pass++;
	} else {
		$fail++;
		echo "FAIL: {$label}\n";
	}
}
function same( $actual, $expected, $label ) {
	ok( $actual === $expected, $label . ( $actual === $expected ? '' : "\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true ) ) );
}
function has( array $list, $needle, $label ) {
	$found = false;
	foreach ( $list as $line ) {
		if ( false !== strpos( $line, $needle ) ) {
			$found = true;
		}
	}
	ok( $found, $label . ( $found ? '' : "\n  looking for: {$needle}\n  in: " . var_export( $list, true ) ) );
}

/* ---------- Fixtures in QSM's storage format ---------- */

$next_id = 1000;
/** A question row. $answers: list of [text, points, correct]. */
function q( $type, $text, array $answers = array(), array $settings = array() ) {
	global $next_id;
	$next_id++;
	$list = array();
	foreach ( $answers as $a ) {
		$row = array( htmlspecialchars( $a[0], ENT_QUOTES ), (float) $a[1], (int) $a[2] );
		if ( isset( $a[3] ) ) {
			$row[] = $a[3];
		}
		$list[] = $row;
	}
	return array(
		'question_id'       => $next_id,
		'quiz_id'           => 1,
		'question_name'     => htmlspecialchars( $text, ENT_QUOTES ),
		'answer_array'      => $list,
		'question_order'    => $next_id,
		'question_type_new' => (string) $type,
		'question_settings' => array_merge( array( 'required' => 1, 'question_title' => '' ), $settings ),
		'deleted'           => 0,
	);
}
function quiz( array $options = array(), array $extra = array() ) {
	return array_merge(
		array(
			'quiz_id'        => 7,
			'quiz_name'      => 'Present Simple',
			'message_before' => '',
			'require_log_in' => 0,
			'settings'       => array(
				'quiz_options' => $options,
				'quiz_text'    => array( 'message_before' => 'Welcome to your %QUIZ_NAME%' ),
			),
			'certificate_template' => null,
		),
		$extra
	);
}
function mc( $text, array $answers, array $settings = array() ) {
	return q( 0, $text, $answers, $settings );
}
function two() {
	return array( array( 'yes', 0, 1 ), array( 'no', 0, 0 ) );
}

/* ---------- Text ---------- */

same( TBTTM_QSM_Convert::plain( htmlspecialchars( '<p>Tom&amp;Jerry don&#8217;t <b>run</b>.<br>Next line</p>', ENT_QUOTES ) ), "Tom&Jerry don\u{2019}t run.\nNext line", 'plain: tags gone, entities decoded, <br> is a line break' );
same( TBTTM_QSM_Convert::plain( "  a   b \n\n\n  c  " ), "a b\nc", 'plain: white space collapsed' );
same( TBTTM_QSM_Convert::plain( '<p>One</p><p>Two</p>' ), "One\nTwo", 'plain: paragraphs become lines' );

/* ---------- Multiple choice ---------- */

$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( '<p>Choose &amp; tick: don&#8217;t<br>stop</p>', array( array( 'cat', 0, 0 ), array( '<b>dog</b>', 0, 1 ) ) ) ) );
same( $r['importable'], true, 'mc: importable' );
same( $r['kind'], 'choice', 'mc: kind choice' );
same( $r['payload']['kind'], 'choice', 'mc: payload kind' );
same( $r['payload']['questions'][0]['body'], "Choose & tick: don\u{2019}t\nstop", 'mc: clean body' );
same( $r['payload']['questions'][0]['options'], array( 'cat', 'dog' ), 'mc: clean options' );
same( $r['payload']['questions'][0]['correct'], 1, 'mc: correct index' );
same( $r['notes'], array(), 'mc: no notes' );

$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Q', array( array( 'a', 0, 0 ), array( 'b', 0, 0 ) ) ) ) );
has( $r['notes'], 'Question 1 has no correct answer.', 'mc: no correct answer' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Q', array( array( 'a', 0, 1 ), array( 'b', 0, 1 ) ) ) ) );
has( $r['notes'], 'Question 1 has more than one correct answer.', 'mc: two correct answers' );
$seven = array();
for ( $i = 1; $i <= 7; $i++ ) {
	$seven[] = array( "a$i", 0, 1 === $i ? 1 : 0 );
}
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Q', $seven ) ) );
has( $r['notes'], 'Question 1 has 7 answers; Test Maker takes up to 6.', 'mc: 7 answers' );
$nine = array();
for ( $i = 1; $i <= 9; $i++ ) {
	$nine[] = array( "a$i", 0, 1 === $i ? 1 : 0 );
}
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'First', two() ), mc( 'Q', $nine ) ) );
has( $r['notes'], 'Question 2 has 9 answers; Test Maker takes up to 6.', 'mc: 9 answers' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Q', array( array( 'a', 0, 1 ) ) ) ) );
has( $r['notes'], 'Question 1 has fewer than 2 answers.', 'mc: one answer' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Q', array( array( str_repeat( 'x', 301 ), 0, 1 ), array( 'b', 0, 0 ) ) ) ) );
has( $r['notes'], 'longer than 300 characters', 'mc: long answer' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Q', array( array( 'a', 0, 1 ), array( '', 0, 0 ), array( 'b', 0, 0 ) ) ) ) );
same( $r['payload']['questions'][0]['options'], array( 'a', 'b' ), 'mc: empty answers skipped, as QSM does' );

// Title and text: QSM shows both.
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Pick the right word.', two(), array( 'question_title' => 'Word order' ) ) ) );
same( $r['payload']['questions'][0]['body'], "Word order\nPick the right word.", 'mc: title, then text' );

// Points.
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Q', array( array( 'a', 0, 0 ), array( 'b', 2, 0 ), array( 'c', 1, 0 ) ) ) ) );
same( $r['payload']['questions'][0]['correct'], 1, 'points: highest points is correct' );
same( $r['notes'], array(), 'points: no note' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Q', array( array( 'a', 2, 0 ), array( 'b', 2, 0 ) ) ) ) );
has( $r['notes'], 'Question 1 has no correct answer.', 'points: a tie needs a look' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Q', array( array( 'a', 0, 0 ), array( 'b', 0, 0 ) ) ) ) );
same( $r['payload']['questions'][0]['correct'], null, 'points: none above 0, no answer' );

// Old answer columns.
$old = mc( 'Q', array() );
$old['answer_array'] = array();
$old += array( 'answer_one' => 'x', 'answer_one_points' => 0, 'answer_two' => 'y', 'answer_two_points' => 0, 'answer_three' => '', 'answer_three_points' => 0, 'correct_answer' => 2 );
$r = TBTTM_QSM_Convert::convert( quiz(), array( $old ) );
same( array( $r['payload']['questions'][0]['options'], $r['payload']['questions'][0]['correct'] ), array( array( 'x', 'y' ), 1 ), 'old columns: answers and correct_answer' );

/* ---------- Pictures and media ---------- */

$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Look <img src="a.jpg"> here', two() ) ) );
has( $r['notes'], 'Question 1 had a picture.', 'media: <img in the text' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Q', array( array( 'http://x/a.jpg', 0, 1, 'A cat' ), array( 'http://x/b.jpg', 0, 0, 'A dog' ) ), array( 'answerEditor' => 'image' ) ) ) );
has( $r['notes'], 'had a picture', 'media: picture answers' );
same( $r['payload']['questions'][0]['options'], array( 'A cat', 'A dog' ), 'media: picture answers use their captions' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Q', two(), array( 'featureImageID' => '55' ) ) ) );
has( $r['notes'], 'had a picture', 'media: featured image' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Watch https://www.youtube.com/watch?v=abc', two() ) ) );
has( $r['notes'], 'had a picture', 'media: a YouTube link' );

/* ---------- Fill in the blank ---------- */

$g = TBTTM_QSM_Convert::gap_body( 'Colour: %BLANK%.', array( 'red', 'blue', 'green' ) );
same( $g['body'], 'Colour: [red|blue|green].', 'gap: one blank, three answers' );
same( $g['note'], '', 'gap: one blank, three answers, no note' );
$g = TBTTM_QSM_Convert::gap_body( 'I %BLANK% to the %BLANK%.', array( 'went', 'shop' ) );
same( $g['body'], 'I [went] to the [shop].', 'gap: two blanks, two answers, in order' );
$g = TBTTM_QSM_Convert::gap_body( 'I %BLANK% to the %BLANK%.', array( 'a', 'b', 'c' ) );
same( $g['note'], "has 2 blanks and 3 answers, which don't match.", 'gap: two blanks, three answers' );
$g = TBTTM_QSM_Convert::gap_body( 'I know it by %BLANK% heart.', array( "\u{2013}" ) );
same( $g['body'], 'I know it by [-|x|0] heart.', 'gap: a dash becomes -|x|0' );
$g = TBTTM_QSM_Convert::gap_body( 'I know it by %BLANK% heart.', array( '-' ) );
same( $g['body'], 'I know it by [-|x|0] heart.', 'gap: a hyphen becomes -|x|0' );
$g = TBTTM_QSM_Convert::gap_body( 'A %BLANK% b', array( 'x|y' ) );
same( $g['note'], 'has an answer with [, ] or |.', 'gap: an answer with |' );
$g = TBTTM_QSM_Convert::gap_body( 'The %BLANK% is red.', array( 'colour, color' ) );
same( $g['body'], 'The [colour|color] is red.', 'gap: comma-separated alternatives are all accepted' );
$g = TBTTM_QSM_Convert::gap_body( 'No blank here', array( 'x' ) );
same( $g['note'], 'has no %BLANK% in its text.', 'gap: no %BLANK%' );
$g = TBTTM_QSM_Convert::gap_body( 'A %BLANK% b', array( 'a,b,c,d', 'e,f,g' ) );
same( $g['note'], 'has more than 6 accepted answers in one gap.', 'gap: more than 6 accepted' );
$g = TBTTM_QSM_Convert::gap_body( 'A %BLANK% b', array( str_repeat( 'x', 101 ) ) );
same( $g['note'], 'has an answer longer than 100 characters.', 'gap: long answer' );
$g = TBTTM_QSM_Convert::gap_body( 'See [1]: %BLANK%', array( 'x' ) );
same( array( $g['body'], $g['note'] ), array( 'See (1): [x]', 'has square brackets in its text.' ), 'gap: brackets in the text never become gaps' );

$r = TBTTM_QSM_Convert::convert( quiz(), array( q( 14, 'I %BLANK% home.', array( array( 'went', 1, 1 ) ) ), q( 'fill-in-the-blank', 'She %BLANK% it.', array( array( 'did', 1, 1 ) ) ) ) );
same( $r['kind'], 'gap', 'gap quiz: kind gap (type 14 and fill-in-the-blank)' );
same( $r['payload']['questions'][1]['body'], 'She [did] it.', 'gap quiz: the old type name converts the same way' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( q( 14, 'I %BLANK% home.', array( array( 'went', 1, 1 ) ), array( 'case_sensitive' => 1 ) ) ) );
has( $r['notes'], "Question 1: QSM checked capital letters here; Test Maker doesn't.", 'gap: case-sensitive' );

/* ---------- Information blocks and other types ---------- */

$r = TBTTM_QSM_Convert::convert( quiz(), array( q( 6, 'Read this first.' ), mc( 'Q', two() ) ) );
same( $r['notes'], array(), 'info block: not a note' );
has( $r['info'], '1 information block left out', 'info block: an info line' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Q', two() ), q( 4, 'Pick two', two() ) ) );
has( $r['notes'], "Question 2 is a type Test Maker doesn't have (Multiple response).", 'other type: note with its name' );
same( count( $r['payload']['questions'] ), 1, 'other type: left out' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Q', two() ), q( 42, 'Odd' ) ) );
has( $r['notes'], '(QSM type 42)', 'unknown type: note with its number' );

/* ---------- Not a test ---------- */

$r = TBTTM_QSM_Convert::convert( quiz(), array( q( 6, 'Only info' ), q( 6, 'More info' ) ) );
same( array( $r['importable'], $r['reason'] ), array( false, 'empty' ), 'only information blocks: no questions' );
$r = TBTTM_QSM_Convert::convert( quiz(), array() );
same( array( $r['importable'], $r['reason'] ), array( false, 'empty' ), 'no questions at all' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( q( 13, 'Rate it' ), q( 15, 'Match' ), q( 18, 'Card' ) ) );
same( array( $r['importable'], $r['reason'] ), array( false, 'other' ), 'polar, matching, flashcard: not a test' );

/* ---------- Mixed quizzes ---------- */

$list = array( mc( 'Q', two() ) );
for ( $i = 0; $i < 12; $i++ ) {
	$list[] = q( 14, "Gap %BLANK% $i", array( array( 'x', 1, 1 ) ) );
}
$r = TBTTM_QSM_Convert::convert( quiz(), $list );
same( array( $r['kind'], $r['split'], $r['payload']['kind'], count( $r['payloads'] ) ), array( 'mixed', false, 'gap', 1 ), 'mixed 1 + 12: one gap test' );
same( $r['notes'], array(), 'mixed 1 + 12: no note' );
has( $r['info'], 'Question 1, multiple choice, left out', 'mixed 1 + 12: an info line' );

$list = array();
for ( $i = 0; $i < 99; $i++ ) {
	$list[] = mc( "Q $i", two() );
}
for ( $i = 0; $i < 74; $i++ ) {
	$list[] = q( 14, "Gap %BLANK% $i", array( array( 'x', 1, 1 ) ) );
}
$r = TBTTM_QSM_Convert::convert( quiz( array(), array( 'quiz_name' => 'how to be happy in English' ) ), $list );
same( array( $r['split'], count( $r['payloads'] ) ), array( true, 2 ), '99 + 74: two payloads' );
same( array( $r['payloads'][0]['title'], $r['payloads'][1]['title'] ), array( 'how to be happy in English (multiple choice)', 'how to be happy in English (fill in the gaps)' ), '99 + 74: titles' );
same( array( count( $r['payloads'][0]['questions'] ), count( $r['payloads'][1]['questions'] ) ), array( 99, 74 ), '99 + 74: questions' );

$list = array( mc( 'A', two() ), mc( 'B', two() ), mc( 'C', two() ), mc( 'D', two() ), mc( 'E', two() ), mc( 'F', two() ) );
for ( $i = 0; $i < 7; $i++ ) {
	$list[] = q( 14, "Gap %BLANK% $i", array( array( 'x', 1, 1 ) ) );
}
$r = TBTTM_QSM_Convert::convert( quiz(), $list );
same( array( $r['split'], count( $r['payloads'] ) ), array( true, 2 ), '6 + 7: the smaller kind has more than 5, so two tests' );
$list = array_slice( $list, 1 );
$r = TBTTM_QSM_Convert::convert( quiz(), $list );
same( array( $r['split'], $r['payload']['kind'] ), array( false, 'gap' ), '5 + 7: one gap test' );

/* ---------- Page order ---------- */

$a = mc( 'A', two() );
$b = mc( 'B', two() );
$c = mc( 'C', two() );
$d = mc( 'D', two() );
$pages = array( array( (string) $c['question_id'], $a['question_id'] ), array( $b['question_id'] ) );
$order = TBTTM_QSM_Convert::order( array( $a, $b, $c, $d ), $pages );
same( array_map( function ( $q ) { return $q['question_name']; }, $order ), array( 'C', 'A', 'B' ), 'pages: page order, and a question on no page is left out' );
$a['question_order'] = 3;
$b['question_order'] = 1;
$c['question_order'] = 2;
$order = TBTTM_QSM_Convert::order( array( $a, $b, $c ), null );
same( array_map( function ( $q ) { return $q['question_name']; }, $order ), array( 'B', 'C', 'A' ), 'no pages: question_order decides' );
$hidden = mc( 'H', two(), array( 'isPublished' => 0 ) );
$gone   = mc( 'G', two() );
$gone['deleted'] = 1;
$order = TBTTM_QSM_Convert::order( array( $a, $hidden, $gone ), array( array( $hidden['question_id'], $a['question_id'], $gone['question_id'], 999999 ) ) );
same( array_map( function ( $q ) { return $q['question_name']; }, $order ), array( 'A' ), 'pages: hidden, deleted and missing questions are skipped' );

/* ---------- Settings ---------- */

$info = array();
$s = TBTTM_QSM_Convert::settings( quiz(), $info );
same( $s['intro'], '', 'intro: QSM default becomes empty' );
same( $s['pass_mark'], null, 'pass mark: QSM has none' );
same( $s['access'], 'open', 'access: open by default' );
same( $s['feedback'], 'now', 'feedback: QSM treats a missing setting as on' );
same( $s['certificate'], false, 'certificate: off without the add-on setting' );
same( $s['bulls'], null, 'bulls: null, filled in by the import' );

$info = array();
$s = TBTTM_QSM_Convert::settings( quiz( array( 'require_log_in' => '1', 'enable_quick_result_mc' => '0' ) ), $info );
same( array( $s['access'], $s['feedback'] ), array( 'login', 'end' ), 'login required, no answer after each question' );
$info = array();
$s = TBTTM_QSM_Convert::settings( quiz( array( 'enable_quick_result_mc' => 1 ) ), $info );
same( $s['feedback'], 'now', 'answer after each question: now' );

$info = array();
$s = TBTTM_QSM_Convert::settings( quiz( array(), array( 'settings' => array( 'quiz_text' => array( 'message_before' => '<p>Hi %USER_NAME%, ready for %QUIZ_NAME%?</p>' ) ) ) ), $info );
same( $s['intro'], 'Hi , ready for ?', 'intro: other variables removed' );
has( $info, 'Removed from the introduction: %USER_NAME%, %QUIZ_NAME%', 'intro: an info line' );

$info = array();
$s = TBTTM_QSM_Convert::settings( array( 'quiz_id' => 3, 'quiz_name' => '', 'message_before' => 'Old intro', 'require_log_in' => 1, 'settings' => array() ), $info );
same( array( $s['title'], $s['intro'], $s['access'] ), array( 'QSM quiz 3', 'Old intro', 'login' ), 'old columns: intro and login; a quiz with no name gets one' );

$info = array();
$s = TBTTM_QSM_Convert::settings( quiz( array(), array( 'settings' => array( 'certificate_settings' => array( 'enabled' => 0 ) ) ) ), $info );
same( $s['certificate'], true, 'certificate: enabled 0 is "Yes" in the add-on' );
$s = TBTTM_QSM_Convert::settings( quiz( array(), array( 'settings' => array( 'certificate_settings' => array( 'enabled' => '1' ) ) ) ), $info );
same( $s['certificate'], false, 'certificate: enabled 1 is "No"' );
$s = TBTTM_QSM_Convert::settings( quiz( array(), array( 'certificate_template' => array( 'T', 'C', '', '', '0' ) ) ), $info );
same( $s['certificate'], true, 'certificate: the old column, index 4 = 0' );

/* ---------- Where quizzes are used ---------- */

same( TBTTM_QSM_Convert::embedded_ids( 'a [qsm quiz=12] b [qsm quiz="3"] [mlw_quizmaster quiz=5] [qsm_link id=7]Go[/qsm_link] <!-- wp:qsm/quiz {"quizID":9} /--> [qsm quiz=12]' ), array( 12, 3, 5, 7, 9 ), 'embeds: every form, each once' );
same( TBTTM_QSM_Convert::embedded_ids( '[qsm quiz=&#8221;21&#8243;] quiz=4 [qsmx quiz=8]' ), array( 21 ), 'embeds: curly quotes from the editor; nothing that is not an embed' );

/* ---------- 0.10.1: a typed question number is removed ---------- */

same( TBTTM_QSM_Convert::strip_number( '1. I can hear my neighbours.' ), 'I can hear my neighbours.', 'number: "1. "' );
same( TBTTM_QSM_Convert::strip_number( "12) Steve couldn't [contain] his anger." ), "Steve couldn't [contain] his anger.", 'number: "12) "' );
same( TBTTM_QSM_Convert::strip_number( ' 3 . Three' ), 'Three', 'number: " 3 . "' );
same( TBTTM_QSM_Convert::strip_number( '1990 was a good year.' ), '1990 was a good year.', 'number: "1990 was" stays' );
same( TBTTM_QSM_Convert::strip_number( '3.5 is a number. 2. Not this' ), '3.5 is a number. 2. Not this', 'number: a decimal stays, and only the start counts' );
same( TBTTM_QSM_Convert::strip_number( '1. 2. Twice' ), '2. Twice', 'number: only one number is removed' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( '<p>1. I can hear my neighbours.</p>', two() ) ) );
same( $r['payload']['questions'][0]['body'], 'I can hear my neighbours.', 'number: multiple choice body' );
same( $r['payload']['questions'][0]['options'], array( 'yes', 'no' ), 'number: answers untouched' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( mc( 'Pick', array( array( '1. one', 0, 1 ), array( '2. two', 0, 0 ) ) ) ) );
same( $r['payload']['questions'][0]['options'], array( '1. one', '2. two' ), 'number: never in answers' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( q( 14, "12) Steve couldn't %BLANK% his anger.", array( array( 'contain', 1, 1 ) ) ) ) );
same( $r['payload']['questions'][0]['body'], "Steve couldn't [contain] his anger.", 'number: gap body' );
$r = TBTTM_QSM_Convert::convert( quiz(), array( q( 14, '4. %BLANK% is the capital of France.', array( array( 'Paris', 1, 1 ) ) ) ) );
same( $r['payload']['questions'][0]['body'], '[Paris] is the capital of France.', 'number: gap body whose number is followed by a gap' );

/* ---------- 0.10.1: a test deleted in Test Maker ---------- */

$map = array(
	3  => array( 'test_id' => 8, 'imported_at' => '2026-12-11 08:00:00', 'status' => 'imported', 'qsm_url' => '/quiz/a/' ),
	17 => array( 'test_ids' => array( 20, 21 ), 'imported_at' => '2026-12-11 08:00:00', 'status' => 'imported', 'qsm_url' => '' ),
	18 => array( 'test_ids' => array( 30, 31 ), 'imported_at' => '2026-12-11 08:00:00', 'status' => 'imported', 'qsm_url' => '' ),
	9  => array( 'test_id' => 0, 'imported_at' => '2026-12-11 08:00:00', 'status' => 'ignored', 'qsm_url' => '' ),
	31 => array( 'test_id' => 5, 'imported_at' => '2026-12-11 08:00:00', 'status' => 'imported', 'qsm_url' => '' ),
);
$pruned = TBTTM_QSM::prune( $map, array( 5, 21 ) );
same( array_keys( $pruned ), array( 17, 9, 31 ), 'deleted test: its entry goes; a split with one test left stays; ignored and live entries stay' );
same( TBTTM_QSM::prune( $map, array( 5, 8, 20, 21, 30, 31 ) ), $map, 'deleted test: nothing removed while every test exists' );

echo "\n{$pass} passed, {$fail} failed\n";
exit( $fail ? 1 : 0 );
