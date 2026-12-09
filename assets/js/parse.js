/**
 * TBT Test Maker — the question importer's reader.
 *
 * parseTable() and readRows() from the approved prototype. Loads in the
 * browser (window.TBTTMParse) and under Node (module.exports), so
 * tests/test-parse.js runs it without a browser.
 *
 * The test's kind decides the layout.
 *
 * Multiple choice: one question per row; columns question, answer_a …
 * answer_f, correct. `correct` is a letter a–f, a number 1–6, or the text of
 * the right answer.
 *
 * Fill in the gaps, either of two layouts: the question column only, with
 * each answer in square brackets; or ___ where each gap is and the answers
 * in the next columns, in order. gaps() and gapIssue() are the browser's
 * copy of TBTTM_Gaps::parse() and ::issue(); the builder uses them too.
 */
( function ( root ) {
	'use strict';

	var LETTERS = 'abcdef';

	// A blank: a run of two or more underscores.
	var BLANK = /_{2,}/g;
	// An answer cell that says "no word here".
	var NO_WORD = /^[-–—]$/;
	var MAX_OPTIONS = 6;

	// One gap: brackets with no bracket inside. As TBTTM_Gaps::PATTERN.
	var GAP = /\[([^\[\]]*)\]/g;
	var GAPS_MAX = 60;
	var ACCEPTED_MAX = 6;
	var ANSWER_MAX = 100;

	/**
	 * The gaps of a text, in order: each a list of accepted answers, trimmed,
	 * empty ones dropped. A gap with nothing in it is an empty list.
	 *
	 * @param {string} text
	 * @return {string[][]}
	 */
	function gaps( text ) {
		var out = [];
		String( text || '' ).replace( GAP, function ( all, inside ) {
			out.push( inside.split( '|' ).map( function ( a ) {
				return a.replace( /\s+/g, ' ' ).trim().slice( 0, ANSWER_MAX ).trim();
			} ).filter( Boolean ).slice( 0, ACCEPTED_MAX ) );
			return all;
		} );
		return out;
	}

	/**
	 * What keeps a gap text from being published, as a code, or ''. In this
	 * order: 'empty' (no text), 'none' (no gap yet), 'hollow' (a gap is
	 * empty), 'open' (a bracket is not closed), 'many' (too many gaps).
	 *
	 * @param {string} text
	 * @return {string}
	 */
	function gapIssue( text ) {
		text = String( text || '' );
		if ( ! text.trim() ) {
			return 'empty';
		}
		var found = gaps( text );
		if ( ! found.length ) {
			return 'none';
		}
		if ( found.some( function ( a ) { return ! a.length; } ) ) {
			return 'hollow';
		}
		if ( /[\[\]]/.test( text.replace( GAP, '' ) ) ) {
			return 'open';
		}
		return found.length > GAPS_MAX ? 'many' : '';
	}

	// The same problems as the validator's, worded as the importer words its own.
	var GAP_PROBLEMS = {
		empty: 'No text',
		none: 'No gap yet',
		hollow: 'A gap is empty',
		open: 'A bracket is not closed',
		many: 'Too many gaps',
	};

	function hasGap( text ) {
		return gaps( text ).length > 0;
	}

	/**
	 * Read comma-, semicolon- or tab-separated text into rows of cells.
	 *
	 * The delimiter comes from the first line: a tab wins; then a semicolon
	 * if it outnumbers commas (Polish Excel exports semicolons). Quoted cells
	 * may hold the delimiter, doubled quotes and line breaks. A BOM is
	 * stripped. Rows with nothing in them are dropped.
	 *
	 * @param {string} text
	 * @return {string[][]}
	 */
	function parseTable( text ) {
		return split( text ).rows;
	}

	/** parseTable(), with the delimiter it chose. */
	function split( text ) {
		text = String( text || '' ).replace( /^﻿/, '' ).replace( /\r\n?/g, '\n' );
		var head = firstLine( text );
		var count = function ( ch ) { return head.split( ch ).length - 1; };
		var d = count( '\t' ) ? '\t' : ( count( ';' ) > count( ',' ) ? ';' : ',' );

		var out = [];
		var row = [];
		var cell = '';
		var quoted = false;
		for ( var i = 0; i < text.length; i++ ) {
			var ch = text[ i ];
			if ( quoted ) {
				if ( ch === '"' ) {
					if ( text[ i + 1 ] === '"' ) {
						cell += '"';
						i++;
					} else {
						quoted = false;
					}
				} else {
					cell += ch;
				}
			} else if ( ch === '"' && cell === '' ) {
				quoted = true;
				// Remembered on the row: a quoted row's cells are the
				// teacher's, so its commas are never read back into one cell.
				row.quoted = true;
			} else if ( ch === d ) {
				row.push( cell );
				cell = '';
			} else if ( ch === '\n' ) {
				row.push( cell );
				out.push( row );
				row = [];
				cell = '';
			} else {
				cell += ch;
			}
		}
		if ( cell !== '' || row.length ) {
			row.push( cell );
			out.push( row );
		}
		return {
			d: d,
			rows: out.filter( function ( r ) {
				return r.some( function ( c ) { return c.trim() !== ''; } );
			} ),
		};
	}

	/**
	 * The first row of the text, up to the first line break outside quotes.
	 * The prototype took the first physical line, which is wrong when the
	 * first row is a dialogue: a quoted cell with line breaks holds no
	 * delimiter on its first line, and the tab was never seen.
	 *
	 * @param {string} text Normalised text.
	 * @return {string}
	 */
	function firstLine( text ) {
		var quoted = false;
		for ( var i = 0; i < text.length; i++ ) {
			if ( text[ i ] === '"' ) {
				quoted = ! quoted;
			} else if ( text[ i ] === '\n' && ! quoted ) {
				return text.slice( 0, i );
			}
		}
		return text;
	}

	/**
	 * Turn table text into checked question rows for a test of one kind.
	 *
	 * A header row whose first cell is "question" is skipped. `row` is the
	 * line number the teacher sees in Excel, and `problem` '' or the first
	 * thing wrong.
	 *
	 * kind 'choice' (the default): each row gives { row, type: 'choice', text,
	 * opts, key, problem }, `key` being the zero-based index of the right
	 * answer in `opts`, or null. A row with only a `[…]` sentence is a fill in
	 * the gaps row, and says so. The answer letters follow the columns, so a
	 * gap in the answers (answer_b left empty) never shifts which answer the
	 * letter in `correct` means.
	 *
	 * kind 'gap': each row gives { row, type: 'gap', text, gaps, problem }.
	 * `text` is the body in bracket form, ready to store; a row with a
	 * problem keeps its text as typed.
	 *
	 * @param {string} text
	 * @param {string} [kind] 'choice' or 'gap'; anything else is 'choice'.
	 * @return {Array<Object>}
	 */
	function readRows( text, kind ) {
		var table = split( text );
		var rows = table.rows;
		var offset = 1;
		if ( rows.length && rows[ 0 ][ 0 ].trim().toLowerCase() === 'question' ) {
			rows = rows.slice( 1 );
			offset = 2;
		}
		var read = kind === 'gap' ? gapLine : choiceLine;
		return rows.map( function ( r, i ) {
			return read( r, i + offset, table.d );
		} );
	}

	/** One multiple choice row. */
	function choiceLine( r, row ) {
		var cells = r.map( function ( c ) { return c.trim(); } );
		var qtext = cells[ 0 ] || '';

		if ( hasGap( qtext ) && cells.slice( 1 ).every( function ( c ) { return c === ''; } ) ) {
			return { row: row, type: 'choice', text: qtext, opts: [], key: null, problem: 'A fill-in-the-gaps row. This test is multiple choice.' };
		}

		var c = cells.length > 1 ? cells[ cells.length - 1 ].toLowerCase() : '';
		var slots = cells.slice( 1, cells.length - 1 ).slice( 0, MAX_OPTIONS );

		// Position in the columns (a–f) of the answer `correct` names.
		var slot = null;
		if ( /^[a-f]$/.test( c ) ) {
			slot = LETTERS.indexOf( c );
		} else if ( /^[1-6]$/.test( c ) ) {
			slot = +c - 1;
		} else if ( c ) {
			var m = slots.findIndex( function ( o ) { return o !== '' && o.toLowerCase() === c; } );
			if ( m >= 0 ) {
				slot = m;
			}
		}

		var opts = [];
		var key = null;
		slots.forEach( function ( o, k ) {
			if ( o === '' ) {
				return;
			}
			if ( k === slot ) {
				key = opts.length;
			}
			opts.push( o );
		} );

		var problem = '';
		if ( ! qtext ) {
			problem = 'No question text';
		} else if ( opts.length < 2 ) {
			problem = 'Needs at least two answers';
		} else if ( slot === null ) {
			problem = 'Correct answer missing';
		} else if ( key === null ) {
			problem = 'Correct letter has no answer';
		}
		return { row: row, type: 'choice', text: qtext, opts: opts, key: key, problem: problem };
	}

	/**
	 * One fill in the gaps row, in either layout.
	 *
	 * Sentences typed or pasted as plain lines have no columns, but they do
	 * have commas, and a comma is also how a CSV file separates its cells. So
	 * an unquoted comma- or semicolon-separated row with no blanks, whose
	 * cells joined back hold a gap, is taken whole, as one sentence. Quoted
	 * cells and tabs from Excel need no such help.
	 */
	function gapLine( r, row, d ) {
		var cells = r.map( function ( c ) { return c.trim(); } );
		var qtext = cells[ 0 ] || '';
		var rest = cells.slice( 1 );
		while ( rest.length && rest[ rest.length - 1 ] === '' ) {
			rest.pop();
		}
		var blanks = ( qtext.match( BLANK ) || [] ).length;
		var bracketed = hasGap( qtext );
		var bad = function ( problem ) {
			return { row: row, type: 'gap', text: qtext, gaps: [], problem: problem };
		};

		if ( blanks && bracketed ) {
			return bad( 'Use brackets or blanks, not both' );
		}

		if ( blanks ) {
			var filled = rest.filter( function ( a ) { return a !== ''; } ).length;
			if ( filled !== blanks || rest.length !== blanks ) {
				return bad( plural( blanks, 'blank', 'blanks' ) + ', ' + plural( filled, 'answer', 'answers' ) );
			}
			if ( rest.some( function ( a ) { return /[\[\]]/.test( a ); } ) ) {
				return bad( 'An answer has a bracket' );
			}
			var k = 0;
			var body = qtext.replace( BLANK, function () {
				return '[' + answerGap( rest[ k++ ] ) + ']';
			} );
			return gapRow( row, body );
		}

		if ( ! rest.length ) {
			return gapRow( row, qtext );
		}

		var whole = d === '\t' || r.quoted ? '' : r.join( d ).trim();
		if ( whole && ! /_{2,}/.test( whole ) && hasGap( whole ) ) {
			return gapRow( row, whole );
		}
		return bad( bracketed ? 'Only the question column, please' : 'No gap yet' );
	}

	/** An answer cell as the inside of a gap: "a | an" → "a|an", "-" → "-|x|0". */
	function answerGap( cell ) {
		cell = cell.trim();
		if ( NO_WORD.test( cell ) ) {
			return '-|x|0';
		}
		return cell.split( '|' ).map( function ( a ) { return a.trim(); } ).filter( Boolean ).join( '|' );
	}

	function plural( n, one, many ) {
		return n + ' ' + ( n === 1 ? one : many );
	}

	function gapRow( row, text ) {
		return { row: row, type: 'gap', text: text, gaps: gaps( text ), problem: GAP_PROBLEMS[ gapIssue( text ) ] || '' };
	}

	var api = { parseTable: parseTable, readRows: readRows, gaps: gaps, gapIssue: gapIssue, LETTERS: LETTERS };

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	} else {
		root.TBTTMParse = api;
	}
}( typeof self !== 'undefined' ? self : this ) );
