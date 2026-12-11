<?php
/**
 * Standalone tests for TBTTM_QSM_Switch::find() and swap(): which QSM
 * embeds are found, and what each becomes.
 *
 * Run: php tests/test-qsm-switch.php
 */
error_reporting( E_ALL );
define( 'ABSPATH', __DIR__ . '/' );

require __DIR__ . '/../includes/class-tbttm-qsm-switch.php';

$pass = 0;
$fail = 0;
function same( $actual, $expected, $label ) {
	global $pass, $fail;
	if ( $actual === $expected ) {
		$pass++;
		return;
	}
	$fail++;
	echo "FAIL: {$label}\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true ) . "\n";
}
function ids( $content ) {
	return array_map(
		function ( $h ) {
			return $h['form'] . ':' . $h['quiz_id'];
		},
		TBTTM_QSM_Switch::find( $content )
	);
}

$map = array(
	1  => array( 'slugs' => array( 'culture_clash' ), 'urls' => array( 'https://example.com/test/?test=culture_clash' ) ),
	12 => array( 'slugs' => array( 'idioms_one' ), 'urls' => array( 'https://example.com/test/?test=idioms_one' ) ),
	17 => array( 'slugs' => array( 'happy_mc', 'happy_gaps' ), 'urls' => array( 'https://example.com/test/?test=happy_mc', 'https://example.com/test/?test=happy_gaps' ) ),
);

/* ---------- Every form, quoted and unquoted ---------- */

same( ids( '[qsm quiz=1]' ), array( 'qsm:1' ), 'qsm unquoted' );
same( ids( '[qsm quiz="1"]' ), array( 'qsm:1' ), 'qsm double quotes' );
same( ids( "[qsm quiz='1']" ), array( 'qsm:1' ), 'qsm single quotes' );
same( ids( '[qsm quiz=&#8221;1&#8243;]' ), array( 'qsm:1' ), 'qsm curly quotes as the editor stores them' );
same( ids( '[qsm question_amount=5 quiz=1]' ), array( 'qsm:1' ), 'qsm with another attribute first' );
same( ids( '[mlw_quizmaster quiz=12]' ), array( 'mlw_quizmaster:12' ), 'mlw_quizmaster' );
same( ids( '[mlw_quizmaster quiz="12"]' ), array( 'mlw_quizmaster:12' ), 'mlw_quizmaster quoted' );
same( ids( '[qsm_link id=1]Take the quiz[/qsm_link]' ), array( 'qsm_link:1' ), 'qsm_link' );
same( ids( '[qsm_link id="1" class="x"]Go[/qsm_link]' ), array( 'qsm_link:1' ), 'qsm_link quoted, with a class' );
same( ids( '<!-- wp:qsm/quiz {"quizID":12} /-->' ), array( 'block:12' ), 'block, self-closing' );
same( ids( "<!-- wp:qsm/quiz {\"quizID\":12,\"quizAttr\":{\"a\":1}} -->\n<!-- wp:qsm/quiz-page {\"pageID\":1} /-->\n<!-- /wp:qsm/quiz -->" ), array( 'block:12' ), 'block wrapping its inner blocks' );

/* ---------- Look-alikes are left alone ---------- */

same( ids( '[qsm_result id=5] [qsmx quiz=1] [qsm] [qsm quiz=abc] quiz=1 [qsm_recent_quizzes]' ), array(), 'look-alikes: qsm_result, qsmx, no quiz, a bare quiz=' );
$r = TBTTM_QSM_Switch::swap( 'A [qsm quiz=12] B', $map );
same( $r['content'], 'A [tbt_test test="idioms_one"] B', 'quiz=12 is 12, not 1' );
$r = TBTTM_QSM_Switch::swap( 'A [qsm quiz=1] B', $map );
same( $r['content'], 'A [tbt_test test="culture_clash"] B', 'quiz=1 is 1, not 12' );
$r = TBTTM_QSM_Switch::swap( '[qsm quiz=123]', $map );
same( array( $r['content'], $r['left'] ), array( '[qsm quiz=123]', array( 123 ) ), 'quiz=123 is neither 1 nor 12' );

/* ---------- Swapping ---------- */

$r = TBTTM_QSM_Switch::swap( 'Before [qsm quiz=1] after', $map );
same( $r, array( 'content' => 'Before [tbt_test test="culture_clash"] after', 'swapped' => array( 1 ), 'left' => array() ), 'an imported quiz is swapped' );

$r = TBTTM_QSM_Switch::swap( 'Before [qsm quiz=5] after', $map );
same( $r, array( 'content' => 'Before [qsm quiz=5] after', 'swapped' => array(), 'left' => array( 5 ) ), 'an ignored quiz is left' );

$r = TBTTM_QSM_Switch::swap( "[et_pb_code][qsm quiz=\"1\"][/et_pb_code]\n[et_pb_text]<p>[qsm quiz=12]</p>[/et_pb_text] [qsm quiz=5]", $map );
same( $r['content'], "[et_pb_code][tbt_test test=\"culture_clash\"][/et_pb_code]\n[et_pb_text]<p>[tbt_test test=\"idioms_one\"]</p>[/et_pb_text] [qsm quiz=5]", 'two quizzes in one post, inside Divi modules, a third left' );
same( array( $r['swapped'], $r['left'] ), array( array( 1, 12 ), array( 5 ) ), 'two quizzes: swapped and left lists' );

$r = TBTTM_QSM_Switch::swap( '[qsm quiz=17]', $map );
same( $r['content'], "[tbt_test test=\"happy_mc\"]\n[tbt_test test=\"happy_gaps\"]", 'a split quiz becomes two shortcodes' );

$r = TBTTM_QSM_Switch::swap( 'See [qsm_link id=1]the quiz[/qsm_link].', $map );
same( $r['content'], 'See <a href="https://example.com/test/?test=culture_clash">the quiz</a>.', 'qsm_link becomes a link with its text' );
$r = TBTTM_QSM_Switch::swap( 'See [qsm_link id=1]the quiz[/qsm_link].', array( 1 => array( 'slugs' => array( 'culture_clash' ), 'urls' => array( '' ) ) ) );
same( array( $r['content'], $r['left'] ), array( 'See [qsm_link id=1]the quiz[/qsm_link].', array( 1 ) ), 'qsm_link without a student page is left' );

$r = TBTTM_QSM_Switch::swap( "<p>x</p>\n<!-- wp:qsm/quiz {\"quizID\":12} -->\n<!-- wp:qsm/quiz-page /-->\n<!-- /wp:qsm/quiz -->\n<p>y</p>", $map );
same( $r['content'], "<p>x</p>\n<!-- wp:shortcode -->\n[tbt_test test=\"idioms_one\"]\n<!-- /wp:shortcode -->\n<p>y</p>", 'a block becomes a Shortcode block' );
$r = TBTTM_QSM_Switch::swap( '<!-- wp:qsm/quiz {"quizID":1} /-->', $map );
same( $r['content'], "<!-- wp:shortcode -->\n[tbt_test test=\"culture_clash\"]\n<!-- /wp:shortcode -->", 'a self-closing block' );

$r = TBTTM_QSM_Switch::swap( '[qsm quiz=1] and [qsm quiz=1]', $map );
same( array( $r['content'], $r['swapped'] ), array( '[tbt_test test="culture_clash"] and [tbt_test test="culture_clash"]', array( 1 ) ), 'the same quiz twice' );
$r = TBTTM_QSM_Switch::swap( 'No quiz here.', $map );
same( $r, array( 'content' => 'No quiz here.', 'swapped' => array(), 'left' => array() ), 'nothing to swap' );
same( TBTTM_QSM_Switch::swap( 'Zażółć [qsm quiz=1] gęślą', $map )['content'], 'Zażółć [tbt_test test="culture_clash"] gęślą', 'multibyte text around the swap is kept' );

echo "\n{$pass} passed, {$fail} failed\n";
exit( $fail ? 1 : 0 );
