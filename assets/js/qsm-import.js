/**
 * TBT Test Maker: the Import from QSM screen (wp-admin, administrators).
 *
 * Reads the list from tbttm/v1/qsm/quizzes and acts on one quiz at a time.
 * "Import all ready" calls import once per quiz, in turn, so no request can
 * time out and one failure never stops the rest. Every piece of QSM text is
 * set with textContent, never as HTML.
 */
( function () {
	'use strict';

	var cfg = window.tbttmQsm || {};
	var app = document.getElementById( 'tbttm-qsm-app' );
	if ( ! app || ! cfg.root ) {
		return;
	}

	var KIND = { choice: 'multiple choice', gap: 'fill in the gaps', mixed: 'mixed' };
	var FILTERS = [
		[ 'all', 'All' ],
		[ 'ready', 'Ready' ],
		[ 'look', 'Needs a look' ],
		[ 'imported', 'Imported' ],
		[ 'ignored', 'Ignored' ],
		[ 'cant', 'Can’t import' ]
	];

	var state = {
		rows: [],
		filter: 'all',
		search: '',
		busy: {},      // id → true while a request for it runs
		errors: {},    // id → message from the last failed action
		open: {},      // id → preview data, or 'loading', or { error }
		bulk: null     // { list, done, failed, stop } while importing all
	};

	/* ---------- Helpers ---------- */

	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		attrs = attrs || {};
		Object.keys( attrs ).forEach( function ( key ) {
			var value = attrs[ key ];
			if ( value === null || value === undefined || value === false ) {
				return;
			}
			if ( key === 'text' ) {
				node.textContent = value;
			} else if ( key === 'className' ) {
				node.className = value;
			} else if ( key.indexOf( 'on' ) === 0 ) {
				node.addEventListener( key.slice( 2 ), value );
			} else {
				node.setAttribute( key, value === true ? '' : value );
			}
		} );
		( children || [] ).forEach( function ( child ) {
			if ( child === null || child === undefined || child === false ) {
				return;
			}
			node.appendChild( typeof child === 'string' ? document.createTextNode( child ) : child );
		} );
		return node;
	}

	function api( path, method, body ) {
		var opts = {
			method: method || 'GET',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce }
		};
		if ( body !== undefined ) {
			opts.headers[ 'Content-Type' ] = 'application/json';
			opts.body = JSON.stringify( body );
		}
		return fetch( cfg.root + path, opts ).then( function ( res ) {
			return res.json().catch( function () {
				return {};
			} ).then( function ( data ) {
				if ( ! res.ok ) {
					throw new Error( data && data.message ? data.message : 'The request failed (' + res.status + '). Try again.' );
				}
				return data;
			} );
		} );
	}

	function plural( n, one, many ) {
		return n + ' ' + ( n === 1 ? one : many );
	}

	function counts() {
		var c = { all: 0, ready: 0, look: 0, imported: 0, ignored: 0, cant: 0 };
		state.rows.forEach( function ( row ) {
			c[ row.status ]++;
			if ( row.status !== 'cant' ) {
				c.all++;
			}
		} );
		return c;
	}

	function visible() {
		var q = state.search.trim().toLowerCase();
		return state.rows.filter( function ( row ) {
			if ( state.filter === 'all' ? row.status === 'cant' : row.status !== state.filter ) {
				return false;
			}
			return ! q || row.title.toLowerCase().indexOf( q ) !== -1 || String( row.id ) === q;
		} );
	}

	function replaceRow( fresh ) {
		if ( ! fresh ) {
			return;
		}
		state.rows = state.rows.map( function ( row ) {
			if ( row.id !== fresh.id ) {
				return row;
			}
			fresh.used_in = row.used_in;
			return fresh;
		} );
	}

	/* ---------- Actions ---------- */

	function act( row, action, body ) {
		state.busy[ row.id ] = true;
		delete state.errors[ row.id ];
		render();
		return api( 'quizzes/' + row.id + '/' + action, 'POST', body ).then( function ( data ) {
			replaceRow( data.quiz );
			delete state.open[ row.id ];
			return true;
		} ).catch( function ( err ) {
			state.errors[ row.id ] = err.message;
			return false;
		} ).then( function ( ok ) {
			delete state.busy[ row.id ];
			render();
			return ok;
		} );
	}

	function undo( row ) {
		var msg = row.tests.length > 1
			? 'Undo the import of “' + row.title + '”? Both of its tests are deleted from Test Maker.'
			: 'Undo the import of “' + row.title + '”? Its test is deleted from Test Maker.';
		if ( window.confirm( msg ) ) {
			act( row, 'undo' );
		}
	}

	function togglePreview( row ) {
		if ( state.open[ row.id ] ) {
			delete state.open[ row.id ];
			render();
			return;
		}
		state.open[ row.id ] = 'loading';
		render();
		api( 'quizzes/' + row.id + '/preview' ).then( function ( data ) {
			state.open[ row.id ] = data;
		} ).catch( function ( err ) {
			state.open[ row.id ] = { error: err.message };
		} ).then( render );
	}

	function importAll() {
		var list = state.rows.filter( function ( row ) {
			return row.status === 'ready';
		} );
		if ( ! list.length ) {
			return;
		}
		var n = list.length;
		if ( ! window.confirm( 'Import ' + plural( n, 'quiz', 'quizzes' ) + ' as published tests? Nothing changes in your lessons until the next step.' ) ) {
			return;
		}
		state.bulk = { list: list, done: 0, failed: 0, stop: false, finished: false };
		render();

		var next = function () {
			var bulk = state.bulk;
			if ( bulk.stop || bulk.done >= bulk.list.length ) {
				bulk.finished = true;
				render();
				return;
			}
			var row = bulk.list[ bulk.done ];
			act( row, 'import' ).then( function ( ok ) {
				bulk.done++;
				if ( ! ok ) {
					bulk.failed++;
				}
				next();
			} );
		};
		next();
	}

	/* ---------- Rendering ---------- */

	function render() {
		var c = counts();
		var total = state.rows.length;
		var running = state.bulk && ! state.bulk.finished;

		var summary = el( 'p', { className: 'tbttm-qsm__summary', text:
			plural( total, 'QSM quiz', 'QSM quizzes' ) + ': ' +
			c.ready + ' ready · ' + c.look + ' need a look · ' + c.imported + ' imported · ' +
			c.ignored + ' ignored · ' + c.cant + ' can’t import.' } );

		var filters = el( 'ul', { className: 'subsubsub' } );
		FILTERS.forEach( function ( f, i ) {
			var current = state.filter === f[ 0 ];
			var link = el( 'a', {
				href: '#',
				className: current ? 'current' : null,
				'aria-current': current ? 'page' : null,
				onclick: function ( e ) {
					e.preventDefault();
					state.filter = f[ 0 ];
					render();
				}
			}, [ f[ 1 ] + ' ', el( 'span', { className: 'count', text: '(' + c[ f[ 0 ] ] + ')' } ) ] );
			filters.appendChild( el( 'li', {}, [ link, i < FILTERS.length - 1 ? ' |' : null ] ) );
		} );

		var search = el( 'p', { className: 'search-box' }, [
			el( 'label', { className: 'screen-reader-text', for: 'tbttm-qsm-search', text: 'Search QSM quizzes' } ),
			el( 'input', {
				type: 'search',
				id: 'tbttm-qsm-search',
				value: state.search,
				placeholder: 'Search by title',
				oninput: function ( e ) {
					state.search = e.target.value;
					renderTable();
				}
			} )
		] );

		var bulkBar = el( 'div', { className: 'tbttm-qsm__bulk' } );
		if ( running ) {
			bulkBar.appendChild( el( 'span', { className: 'tbttm-qsm__progress', role: 'status', text:
				( state.bulk.stop ? 'Stopping after this quiz… ' : '' ) +
				'Importing ' + Math.min( state.bulk.done + 1, state.bulk.list.length ) + ' of ' + state.bulk.list.length + '…' +
				( state.bulk.failed ? ' (' + state.bulk.failed + ' failed)' : '' ) } ) );
			bulkBar.appendChild( el( 'button', {
				type: 'button',
				className: 'button',
				disabled: state.bulk.stop,
				text: 'Stop',
				onclick: function () {
					state.bulk.stop = true;
					render();
				}
			} ) );
		} else {
			bulkBar.appendChild( el( 'button', {
				type: 'button',
				className: 'button button-primary',
				disabled: c.ready === 0,
				text: 'Import all ready (' + c.ready + ')',
				onclick: importAll
			} ) );
			if ( state.bulk && state.bulk.finished ) {
				var b = state.bulk;
				bulkBar.appendChild( el( 'span', { className: 'tbttm-qsm__progress', role: 'status', text:
					( b.done < b.list.length ? 'Stopped after ' + b.done + ' of ' + b.list.length + '.' : 'Imported ' + ( b.done - b.failed ) + ' of ' + b.list.length + '.' ) +
					( b.failed ? ' ' + plural( b.failed, 'quiz', 'quizzes' ) + ' failed; see their rows.' : '' ) } ) );
			}
		}

		app.textContent = '';
		app.appendChild( summary );
		app.appendChild( el( 'div', { className: 'tbttm-qsm__bar' }, [ filters, search ] ) );
		app.appendChild( bulkBar );
		app.appendChild( el( 'div', { id: 'tbttm-qsm-table' } ) );
		renderTable();
	}

	function renderTable() {
		var holder = document.getElementById( 'tbttm-qsm-table' );
		if ( ! holder ) {
			return;
		}
		var rows = visible();
		var body = el( 'tbody' );
		if ( ! rows.length ) {
			body.appendChild( el( 'tr', {}, [ el( 'td', { colspan: '6', text: 'No quizzes here.' } ) ] ) );
		}
		rows.forEach( function ( row ) {
			body.appendChild( quizRow( row ) );
			if ( state.open[ row.id ] ) {
				body.appendChild( previewRow( row, state.open[ row.id ] ) );
			}
		} );

		var head = el( 'tr', {}, [ 'QSM ID', 'Title', 'Questions', 'Used in', 'Status', 'Actions' ].map( function ( label ) {
			return el( 'th', { scope: 'col', text: label } );
		} ) );
		holder.textContent = '';
		holder.appendChild( el( 'table', { className: 'widefat striped tbttm-qsm__table' }, [ el( 'thead', {}, [ head ] ), body ] ) );
	}

	function quizRow( row ) {
		var busy = !! state.busy[ row.id ];
		var running = state.bulk && ! state.bulk.finished;
		var kind = row.status === 'cant' ? '' : KIND[ row.kind ];
		var questions = row.questions + ( kind ? ' · ' + kind : '' );
		var used = row.used_in ? plural( row.used_in, 'lesson', 'lessons' ) : '—';

		return el( 'tr', { className: 'tbttm-qsm__row is-' + row.status }, [
			el( 'td', { text: String( row.id ) } ),
			el( 'td', {}, [ el( 'strong', { text: row.title || '(no title)' } ) ] ),
			el( 'td', { text: questions } ),
			el( 'td', { text: used } ),
			el( 'td', {}, statusCell( row, busy ) ),
			el( 'td', { className: 'tbttm-qsm__actions' }, actions( row, busy || running ) )
		] );
	}

	function statusCell( row, busy ) {
		var out = [];
		var label;
		if ( busy ) {
			label = 'Working…';
		} else if ( row.status === 'ready' ) {
			label = 'Ready';
		} else if ( row.status === 'look' ) {
			label = 'Needs a look';
		} else if ( row.status === 'imported' ) {
			if ( ! row.tests.length ) {
				label = 'Imported; the test was deleted in Test Maker';
			} else {
				label = 'Imported, ' + ( row.tests.every( function ( t ) {
					return t.status === 'published';
				} ) ? 'published' : ( row.tests.length > 1 && row.tests.some( function ( t ) {
					return t.status === 'published';
				} ) ? 'published and draft' : 'draft' ) );
			}
		} else if ( row.status === 'ignored' ) {
			label = 'Ignored';
		} else {
			label = 'Can’t import: ' + row.reason;
		}
		out.push( el( 'span', { className: 'tbttm-qsm__status', text: label } ) );

		if ( row.split && row.status !== 'imported' && row.status !== 'cant' ) {
			out.push( el( 'span', { className: 'tbttm-qsm__line', text: 'Imports as 2 tests' } ) );
		}
		if ( row.status === 'imported' ) {
			row.tests.forEach( function ( t ) {
				if ( t.url ) {
					out.push( el( 'span', { className: 'tbttm-qsm__line' }, [
						el( 'a', { href: t.url, target: '_blank', rel: 'noopener', text: row.tests.length > 1 ? 'Open “' + t.title + '” in Test Maker' : 'Open in Test Maker' } )
					] ) );
				}
			} );
		}
		if ( row.status === 'look' || row.status === 'imported' ) {
			row.notes.forEach( function ( note ) {
				out.push( el( 'span', { className: 'tbttm-qsm__note', text: note } ) );
			} );
		}
		if ( row.status === 'ready' || row.status === 'look' ) {
			row.info.forEach( function ( line ) {
				out.push( el( 'span', { className: 'tbttm-qsm__info', text: line } ) );
			} );
		}
		if ( state.errors[ row.id ] ) {
			out.push( el( 'span', { className: 'tbttm-qsm__error', role: 'alert', text: state.errors[ row.id ] } ) );
		}
		return out;
	}

	function actions( row, disabled ) {
		var buttons = [];
		var add = function ( text, onclick, primary ) {
			buttons.push( el( 'button', {
				type: 'button',
				className: 'button button-small' + ( primary ? ' button-primary' : '' ),
				disabled: disabled,
				text: text,
				onclick: function () {
					onclick( row );
				}
			} ) );
		};
		var preview = state.open[ row.id ] ? 'Hide preview' : 'Preview';
		if ( row.status === 'ready' ) {
			add( preview, togglePreview );
			add( 'Import', function () {
				act( row, 'import' );
			}, true );
			add( 'Ignore', function () {
				act( row, 'ignore', { on: true } );
			} );
		} else if ( row.status === 'look' ) {
			add( preview, togglePreview );
			add( 'Import as draft', function () {
				act( row, 'import' );
			} );
			add( 'Ignore', function () {
				act( row, 'ignore', { on: true } );
			} );
		} else if ( row.status === 'imported' ) {
			add( 'Undo', undo );
		} else if ( row.status === 'ignored' ) {
			add( 'Show again', function () {
				act( row, 'ignore', { on: false } );
			} );
		}
		return buttons;
	}

	/* ---------- Preview ---------- */

	function previewRow( row, data ) {
		var cell = el( 'td', { colspan: '6', className: 'tbttm-qsm__preview' } );
		if ( data === 'loading' ) {
			cell.appendChild( el( 'p', { text: 'Loading the preview…' } ) );
		} else if ( data.error ) {
			cell.appendChild( el( 'p', { className: 'tbttm-qsm__error', text: data.error } ) );
		} else if ( ! data.importable ) {
			cell.appendChild( el( 'p', { text: 'Can’t import: ' + data.reason } ) );
		} else {
			data.tests.forEach( function ( test ) {
				cell.appendChild( testPreview( test, data.tests.length > 1 ) );
			} );
			var lines = el( 'div', { className: 'tbttm-qsm__lines' } );
			data.info.forEach( function ( line ) {
				lines.appendChild( el( 'p', { className: 'tbttm-qsm__info', text: line } ) );
			} );
			data.notes.forEach( function ( note ) {
				lines.appendChild( el( 'p', { className: 'tbttm-qsm__note', text: note } ) );
			} );
			if ( lines.childNodes.length ) {
				cell.appendChild( lines );
			}
		}
		return el( 'tr', { className: 'tbttm-qsm__preview-row' }, [ cell ] );
	}

	function testPreview( test, showTitle ) {
		var settings = [
			KIND[ test.kind ].charAt( 0 ).toUpperCase() + KIND[ test.kind ].slice( 1 ),
			test.pass_mark ? 'pass mark ' + test.pass_mark + '%' : 'no pass mark',
			test.access === 'login' ? 'logged-in students' : 'anyone with the link',
			test.certificate ? 'certificate on' : 'certificate off',
			test.feedback === 'now' ? 'answers after each question' : 'answers at the end'
		].join( ' · ' );

		var wrap = el( 'div', { className: 'tbttm-qsm__test' } );
		if ( showTitle ) {
			wrap.appendChild( el( 'h3', { text: test.title } ) );
		}
		wrap.appendChild( el( 'p', { className: 'tbttm-qsm__settings', text: settings } ) );
		if ( test.intro ) {
			wrap.appendChild( el( 'p', { className: 'tbttm-qsm__intro', text: test.intro } ) );
		}
		var list = el( 'ol', { className: 'tbttm-qsm__questions' } );
		test.questions.forEach( function ( q ) {
			list.appendChild( q.type === 'gap' ? gapItem( q ) : choiceItem( q ) );
		} );
		wrap.appendChild( list );
		return wrap;
	}

	function choiceItem( q ) {
		var options = el( 'ul', { className: 'tbttm-qsm__options' } );
		q.options.forEach( function ( text, i ) {
			var right = i === q.correct;
			options.appendChild( el( 'li', { className: right ? 'is-correct' : null }, [
				right ? el( 'span', { className: 'tbttm-qsm__tick', 'aria-label': 'Correct answer', text: '✓ ' } ) : null,
				right ? el( 'strong', { text: text } ) : text
			] ) );
		} );
		return el( 'li', {}, [ el( 'p', { className: 'tbttm-qsm__body', text: q.body } ), options ] );
	}

	/** A gap body as text with each [a|b] shown as a chip, as in the builder's answer key. */
	function gapItem( q ) {
		var p = el( 'p', { className: 'tbttm-qsm__key' } );
		var re = /\[([^\[\]]*)\]/g;
		var last = 0;
		var m;
		while ( ( m = re.exec( q.body ) ) !== null ) {
			if ( m.index > last ) {
				p.appendChild( document.createTextNode( q.body.slice( last, m.index ) ) );
			}
			var accepted = m[ 1 ].split( '|' ).map( function ( s ) {
				return s.trim();
			} ).filter( Boolean );
			var chip = el( 'span', { className: 'tbttm-qsm__chip' } );
			if ( ! accepted.length ) {
				chip.textContent = '?';
			}
			accepted.forEach( function ( word, i ) {
				if ( i ) {
					chip.appendChild( el( 'i', { text: ' or ' } ) );
				}
				chip.appendChild( document.createTextNode( word ) );
			} );
			p.appendChild( chip );
			last = re.lastIndex;
		}
		if ( last < q.body.length ) {
			p.appendChild( document.createTextNode( q.body.slice( last ) ) );
		}
		return el( 'li', {}, [ p ] );
	}

	/* ---------- Start ---------- */

	api( 'quizzes' ).then( function ( data ) {
		if ( ! data.available ) {
			app.textContent = '';
			app.appendChild( el( 'div', { className: 'notice notice-info inline' }, [ el( 'p', { text: 'There are no QSM tables in this database, so there is nothing to import.' } ) ] ) );
			return;
		}
		state.rows = data.quizzes || [];
		render();
	} ).catch( function ( err ) {
		app.textContent = '';
		app.appendChild( el( 'div', { className: 'notice notice-error inline' }, [ el( 'p', { text: err.message } ) ] ) );
	} );
}() );
