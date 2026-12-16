/* Demo page: lists CI-captured reports and renders them with the plugin's own panel renderer. */
( function () {
	'use strict';
	var list = document.getElementById( 'scenario-list' );
	var panel = document.getElementById( 'panel' );
	var story = document.getElementById( 'story' );

	function el( tag, cls, text ) {
		var e = document.createElement( tag );
		if ( cls ) {
			e.className = cls;
		}
		if ( undefined !== text ) {
			e.textContent = text;
		}
		return e;
	}

	function show( data, index, focus ) {
		var s = data.scenarios[ index ];
		Array.prototype.forEach.call( list.querySelectorAll( 'button' ), function ( b, i ) {
			b.setAttribute( 'aria-pressed', i === index ? 'true' : 'false' );
		} );
		story.textContent = s.story + ' Checked path: ' + s.path;
		window.CacheBlockersPanel.render( panel, s.report, { openFirst: true, headingTag: 'h3' } );
		if ( focus ) {
			document.getElementById( 'report' ).focus();
		}
		history.replaceState( null, '', '#' + s.id );
	}

	function matrix( data ) {
		var table = document.getElementById( 'matrix' );
		var head = el( 'tr' );
		head.appendChild( el( 'th', null, 'Scenario' ) );
		data.cells.forEach( function ( c ) {
			var th = el( 'th', null, c.name.replace( '-', ' / ' ) );
			th.title = c.wordpress + ' · ' + c.php;
			head.appendChild( th );
		} );
		var thead = el( 'thead' );
		thead.appendChild( head );
		table.appendChild( thead );
		var body = el( 'tbody' );
		data.scenarios.forEach( function ( s ) {
			var tr = el( 'tr' );
			tr.appendChild( el( 'th', null, s.title ) );
			data.cells.forEach( function ( c ) {
				var r = c.results.filter( function ( x ) {
					return x.id === s.id;
				} )[ 0 ];
				var td = el( 'td', r ? ( r.pass ? 'pass' : 'fail' ) : 'none', r ? ( r.pass ? 'pass' : 'fail' ) : 'not run' );
				if ( r && ! r.pass ) {
					td.title = r.errors.join( '; ' );
				}
				tr.appendChild( td );
			} );
			body.appendChild( tr );
		} );
		table.appendChild( body );

		var sec = document.getElementById( 'security' );
		var primary = data.cells.filter( function ( c ) {
			return c.name === data.primary;
		} )[ 0 ];
		( primary ? primary.security : [] ).forEach( function ( line ) {
			if ( /^(PASS|FAIL) /.test( line ) ) {
				var li = el( 'li', /^PASS/.test( line ) ? 'pass' : 'fail' );
				li.appendChild( el( 'span', 'mark', line.slice( 0, 4 ).toLowerCase() ) );
				li.appendChild( document.createTextNode( ' ' + line.slice( 5 ) ) );
				sec.appendChild( li );
			}
		} );
		if ( primary && primary.overhead ) {
			var li = el( 'li', 'info' );
			li.appendChild( el( 'span', 'mark', 'note' ) );
			li.appendChild( document.createTextNode( ' Median response time for /clean/ on the CI runner: ' + primary.overhead.visitor.median_ms + ' ms as a visitor, ' + primary.overhead.traced.median_ms + ' ms with tracing (15 samples each, PHP built-in server).' ) );
			sec.appendChild( li );
		}
	}

	fetch( 'data/reports.json' ).then( function ( r ) {
		if ( ! r.ok ) {
			throw new Error( 'HTTP ' + r.status );
		}
		return r.json();
	} ).then( function ( data ) {
		list.textContent = '';
		if ( ! data.scenarios.length ) {
			list.appendChild( el( 'li', 'muted', 'This build has no captured reports: the WordPress job did not produce any.' ) );
		}
		data.scenarios.forEach( function ( s, i ) {
			var li = el( 'li' );
			var b = el( 'button', 'scen' );
			b.type = 'button';
			b.appendChild( el( 'span', 'scen-title', s.title ) );
			b.appendChild( el( 'span', 'scen-verdict v-' + s.report.verdict, s.report.verdict ) );
			b.addEventListener( 'click', function () {
				show( data, i, true );
			} );
			li.appendChild( b );
			list.appendChild( li );
		} );
		document.getElementById( 'commit' ).textContent = data.commit.slice( 0, 7 );
		document.getElementById( 'built' ).textContent = 'Captured ' + data.built_at + ' on ' + ( data.primary || 'n/a' ) + '.';
		if ( data.run_url ) {
			document.getElementById( 'run-link' ).href = data.run_url;
		}
		matrix( data );
		var start = 0;
		data.scenarios.forEach( function ( s, i ) {
			if ( '#' + s.id === location.hash ) {
				start = i;
			}
		} );
		if ( data.scenarios.length ) {
			show( data, start > 0 ? start : ( data.scenarios.length > 1 ? 1 : 0 ), false );
		}
	} ).catch( function ( e ) {
		window.CacheBlockersPanel.error( panel, 'Could not load the captured reports (' + e.message + ').' );
	} );
}() );
