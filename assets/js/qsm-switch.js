/**
 * TBT Test Maker: the Switch lessons tab of Import from QSM (wp-admin).
 *
 * Lists the posts that use QSM and swaps their imported quizzes for Test
 * Maker tests. "Switch all" calls switch once per post, in turn, so no
 * request can time out and one failure never stops the rest. Every piece of
 * post or quiz text is set with textContent, never as HTML.
 */
( function () {
	'use strict';

	var cfg = window.tbttmQsm || {};
	var app = document.getElementById( 'tbttm-qsm-switch' );
	if ( ! app || ! cfg.root ) {
		return;
	}

	var TYPES = { post: 'Post', page: 'Page', et_pb_layout: 'Divi layout' };
	var STATUS = { publish: 'published', draft: 'draft' };
	var STATE = {
		ignored: 'ignored',
		cant: 'can’t import',
		other: 'not imported',
		gone: 'no longer in QSM'
	};

	var state = {
		rows: [],
		busy: {},
		errors: {},
		bulk: null,
		undoingAll: false,
		message: ''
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

	function api( path, method ) {
		return fetch( cfg.root + path, {
			method: method || 'GET',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce }
		} ).then( function ( res ) {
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
		var c = { ready: 0, nothing: 0, switched: 0, backups: 0 };
		state.rows.forEach( function ( row ) {
			c[ row.state ]++;
			if ( row.swapped ) {
				c.backups++;
			}
		} );
		return c;
	}

	function replaceRow( fresh, id ) {
		state.rows = state.rows.map( function ( row ) {
			return row.id === id ? fresh : row;
		} ).filter( Boolean );
	}

	/* ---------- Actions ---------- */

	function act( row, path ) {
		state.busy[ row.id ] = true;
		delete state.errors[ row.id ];
		render();
		return api( 'switch/posts/' + row.id + path, 'POST' ).then( function ( data ) {
			replaceRow( data.post, row.id );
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

	function switchAll() {
		var list = state.rows.filter( function ( row ) {
			return row.state === 'ready';
		} );
		if ( ! list.length ) {
			return;
		}
		if ( ! window.confirm( 'Swap QSM quizzes in ' + plural( list.length, 'post', 'posts' ) + ' for the new tests? Each post can be undone.' ) ) {
			return;
		}
		state.message = '';
		state.bulk = { list: list, done: 0, failed: 0, stop: false, finished: false };
		render();
		var next = function () {
			var bulk = state.bulk;
			if ( bulk.stop || bulk.done >= bulk.list.length ) {
				bulk.finished = true;
				render();
				return;
			}
			act( bulk.list[ bulk.done ], '' ).then( function ( ok ) {
				bulk.done++;
				if ( ! ok ) {
					bulk.failed++;
				}
				next();
			} );
		};
		next();
	}

	function undoAll() {
		var n = counts().backups;
		if ( ! n || ! window.confirm( 'Undo the switch in ' + plural( n, 'post', 'posts' ) + '? Their QSM quizzes come back exactly as they were.' ) ) {
			return;
		}
		state.undoingAll = true;
		state.bulk = null;
		render();
		api( 'switch/undo-all', 'POST' ).then( function ( data ) {
			state.rows = data.posts || [];
			state.errors = {};
			state.message = 'Undone in ' + plural( data.undone, 'post', 'posts' ) + '.' +
				( data.failed && data.failed.length ? ' ' + plural( data.failed.length, 'post', 'posts' ) + ' could not be undone: ' + data.failed.join( ', ' ) + '.' : '' );
		} ).catch( function ( err ) {
			state.message = err.message;
		} ).then( function () {
			state.undoingAll = false;
			render();
		} );
	}

	/* ---------- Rendering ---------- */

	function render() {
		var c = counts();
		var running = ( state.bulk && ! state.bulk.finished ) || state.undoingAll;

		app.textContent = '';
		app.appendChild( el( 'p', { className: 'tbttm-qsm__summary', text:
			plural( state.rows.length, 'post uses', 'posts use' ) + ' QSM: ' +
			c.ready + ' can switch · ' + c.nothing + ' only ' + ( c.nothing === 1 ? 'has' : 'have' ) + ' ignored or can’t-import quizzes · ' +
			c.switched + ' switched.' } ) );

		var bar = el( 'div', { className: 'tbttm-qsm__bulk' } );
		if ( state.bulk && ! state.bulk.finished ) {
			bar.appendChild( el( 'span', { className: 'tbttm-qsm__progress', role: 'status', text:
				( state.bulk.stop ? 'Stopping after this post… ' : '' ) +
				'Switching ' + Math.min( state.bulk.done + 1, state.bulk.list.length ) + ' of ' + state.bulk.list.length + '…' +
				( state.bulk.failed ? ' (' + state.bulk.failed + ' failed)' : '' ) } ) );
			bar.appendChild( el( 'button', {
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
			bar.appendChild( el( 'button', {
				type: 'button',
				className: 'button button-primary',
				disabled: running || c.ready === 0,
				text: 'Switch all (' + c.ready + ')',
				onclick: switchAll
			} ) );
			bar.appendChild( el( 'button', {
				type: 'button',
				className: 'button',
				disabled: running || c.backups === 0,
				text: state.undoingAll ? 'Undoing…' : 'Undo all',
				onclick: undoAll
			} ) );
			var line = '';
			if ( state.bulk && state.bulk.finished ) {
				var b = state.bulk;
				line = ( b.done < b.list.length ? 'Stopped after ' + b.done + ' of ' + b.list.length + '.' : 'Switched ' + ( b.done - b.failed ) + ' of ' + b.list.length + '.' ) +
					( b.failed ? ' ' + plural( b.failed, 'post', 'posts' ) + ' failed; see their rows.' : '' );
			} else if ( state.message ) {
				line = state.message;
			}
			if ( line ) {
				bar.appendChild( el( 'span', { className: 'tbttm-qsm__progress', role: 'status', text: line } ) );
			}
		}
		app.appendChild( bar );

		var body = el( 'tbody' );
		if ( ! state.rows.length ) {
			body.appendChild( el( 'tr', {}, [ el( 'td', { colspan: '4', text: 'No post uses QSM.' } ) ] ) );
		}
		state.rows.forEach( function ( row ) {
			body.appendChild( postRow( row, running ) );
		} );
		var head = el( 'tr', {}, [ 'Post', 'Quizzes', 'Status', 'Actions' ].map( function ( label ) {
			return el( 'th', { scope: 'col', text: label } );
		} ) );
		app.appendChild( el( 'table', { className: 'widefat striped tbttm-qsm__table tbttm-qsm__switch' }, [ el( 'thead', {}, [ head ] ), body ] ) );
	}

	function postRow( row, running ) {
		var busy = !! state.busy[ row.id ];
		var title = row.view_link
			? el( 'a', { href: row.view_link, target: '_blank', rel: 'noopener', text: row.title } )
			: document.createTextNode( row.title );

		var quizzes = el( 'ul', { className: 'tbttm-qsm__quizzes' } );
		row.quizzes.forEach( function ( q ) {
			var name = ( q.title ? q.title + ' ' : 'QSM quiz ' ) + '(' + q.id + ')';
			var item = el( 'li', { className: 'is-' + q.state }, [ name + ' ' ] );
			if ( q.state === 'imported' ) {
				item.appendChild( document.createTextNode( '→ test ' ) );
				item.appendChild( el( 'em', { text: q.test_slug } ) );
			} else {
				item.appendChild( el( 'span', { className: 'tbttm-qsm__info', text: STATE[ q.state ] || q.state } ) );
			}
			quizzes.appendChild( item );
		} );

		var label = busy ? 'Working…' : { ready: 'Ready', switched: 'Switched', nothing: 'Nothing to switch' }[ row.state ];
		var status = [ el( 'span', { className: 'tbttm-qsm__status', text: label } ) ];
		if ( row.state === 'ready' && row.swapped ) {
			status.push( el( 'span', { className: 'tbttm-qsm__line', text: 'Partly switched; more quizzes were imported since' } ) );
		}
		if ( state.errors[ row.id ] ) {
			status.push( el( 'span', { className: 'tbttm-qsm__error', role: 'alert', text: state.errors[ row.id ] } ) );
		}

		var actions = [];
		var disabled = busy || running;
		if ( row.state === 'ready' ) {
			actions.push( el( 'button', { type: 'button', className: 'button button-small button-primary', disabled: disabled, text: 'Switch', onclick: function () {
				act( row, '' );
			} } ) );
		}
		if ( row.swapped ) {
			actions.push( el( 'button', { type: 'button', className: 'button button-small', disabled: disabled, text: 'Undo', onclick: function () {
				if ( window.confirm( 'Undo the switch in “' + row.title + '”? Its QSM quizzes come back exactly as they were.' ) ) {
					act( row, '/undo' );
				}
			} } ) );
		}
		if ( row.edit_link ) {
			actions.push( el( 'a', { href: row.edit_link, className: 'button button-small', target: '_blank', rel: 'noopener', text: 'Edit' } ) );
		}

		return el( 'tr', { className: 'is-' + row.state }, [
			el( 'td', {}, [
				el( 'strong', {}, [ title ] ),
				el( 'span', { className: 'tbttm-qsm__line', text: ( TYPES[ row.type ] || row.type ) + ' · ' + ( STATUS[ row.status ] || row.status ) } )
			] ),
			el( 'td', {}, [ quizzes ] ),
			el( 'td', {}, status ),
			el( 'td', { className: 'tbttm-qsm__actions' }, actions )
		] );
	}

	/* ---------- Start ---------- */

	api( 'switch/posts' ).then( function ( data ) {
		state.rows = data.posts || [];
		render();
	} ).catch( function ( err ) {
		app.textContent = '';
		app.appendChild( el( 'div', { className: 'notice notice-error inline' }, [ el( 'p', { text: err.message } ) ] ) );
	} );
}() );
