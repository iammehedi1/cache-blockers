/**
 * Cache Blockers report panel.
 *
 * One renderer for wp-admin (Tools > Cache Blockers), the front-end toolbar dialog and the
 * GitHub Pages demo. It builds DOM nodes with textContent only, so report values (header lines,
 * callback names) are never parsed as HTML.
 */
( function () {
	'use strict';

	var i18n = window.wp && window.wp.i18n;
	var DOMAIN = 'cache-blockers';

	function __( text ) {
		return i18n ? i18n.__( text, DOMAIN ) : text;
	}

	function _n( single, plural, number ) {
		return i18n ? i18n._n( single, plural, number, DOMAIN ) : ( 1 === number ? single : plural );
	}

	function sprintf( format ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		if ( i18n ) {
			return i18n.sprintf.apply( null, [ format ].concat( args ) );
		}
		var i = 0;
		return format.replace( /%(\d+\$)?[sd]/g, function ( match, pos ) {
			return String( pos ? args[ parseInt( pos, 10 ) - 1 ] : args[ i++ ] );
		} );
	}

	function h( tag, attrs ) {
		var el = document.createElement( tag );
		var children = Array.prototype.slice.call( arguments, 2 );
		Object.keys( attrs || {} ).forEach( function ( key ) {
			var value = attrs[ key ];
			if ( null === value || undefined === value || false === value ) {
				return;
			}
			if ( 'class' === key ) {
				el.className = value;
			} else {
				el.setAttribute( key, true === value ? '' : value );
			}
		} );
		append( el, children );
		return el;
	}

	function append( el, children ) {
		children.forEach( function ( child ) {
			if ( null === child || undefined === child || false === child ) {
				return;
			}
			if ( Array.isArray( child ) ) {
				append( el, child );
			} else if ( 'object' === typeof child ) {
				el.appendChild( child );
			} else {
				el.appendChild( document.createTextNode( String( child ) ) );
			}
		} );
	}

	var SVG_NS = 'http://www.w3.org/2000/svg';

	function icon( paths, size ) {
		var svg = document.createElementNS( SVG_NS, 'svg' );
		svg.setAttribute( 'width', size || 14 );
		svg.setAttribute( 'height', size || 14 );
		svg.setAttribute( 'viewBox', '0 0 16 16' );
		svg.setAttribute( 'fill', 'none' );
		svg.setAttribute( 'stroke', 'currentColor' );
		svg.setAttribute( 'stroke-width', '1.75' );
		svg.setAttribute( 'stroke-linecap', 'round' );
		svg.setAttribute( 'stroke-linejoin', 'round' );
		svg.setAttribute( 'aria-hidden', 'true' );
		svg.setAttribute( 'focusable', 'false' );
		paths.forEach( function ( d ) {
			var p = document.createElementNS( SVG_NS, 'path' );
			p.setAttribute( 'd', d );
			svg.appendChild( p );
		} );
		return svg;
	}

	var ICONS = {
		check: [ 'M3.5 8.5l3 3 6-7' ],
		dash: [ 'M4 8h8' ],
		ring: [ 'M8 2.5a5.5 5.5 0 1 1 0 11 5.5 5.5 0 0 1 0-11z' ],
		chevron: [ 'M4 6l4 4 4-4' ],
		close: [ 'M4 4l8 8M12 4l-8 8' ],
	};

	var VERDICT = {
		blocked: { stamp: __( 'Held' ), sub: __( 'not cacheable' ) },
		warnings: { stamp: __( 'Inspect' ), sub: __( 'cacheable' ) },
		cacheable: { stamp: __( 'Cleared' ), sub: __( 'cacheable' ) },
		cached: { stamp: __( 'Cleared' ), sub: __( 'from cache' ) },
		error: { stamp: __( 'Failed' ), sub: __( 'no result' ) },
	};

	var SEVERITY = {
		blocker: __( 'Held' ),
		warning: __( 'Inspect' ),
		info: __( 'Note' ),
	};

	var TYPES = {
		plugin: __( 'Plugin' ),
		'mu-plugin': __( 'Must-use plugin' ),
		theme: __( 'Theme' ),
		core: __( 'WordPress core' ),
		dropin: __( 'Drop-in' ),
		config: __( 'wp-config or PHP settings' ),
		server: __( 'After PHP' ),
		self: __( 'Cache Blockers' ),
		other: __( 'wp-content file' ),
		unknown: __( 'Unknown file' ),
	};

	var BASIS_SHORT = {
		backtrace: __( 'backtrace' ),
		callback: __( 'one callback' ),
		shortcode: __( 'shortcode render' ),
		block: __( 'block render' ),
		load: __( 'plugin file load' ),
		'theme-setup': __( 'theme setup' ),
		template: __( 'template file' ),
		wp_headers: __( 'wp_headers filter' ),
		hook: __( 'hook window' ),
		core: __( 'core code' ),
		'pre-trace': __( 'before tracing' ),
		end: __( 'end of request' ),
		server: __( 'added after PHP' ),
		'response-only': __( 'response only' ),
		unknown: __( 'unknown window' ),
	};

	var BASIS_LONG = {
		backtrace: __( 'A backtrace captured at the moment of the call names the caller.' ),
		callback: __( 'The change appeared between the checkpoints just before and just after one hook callback.' ),
		shortcode: __( 'The change appeared while one shortcode callback rendered.' ),
		block: __( 'The change appeared while one dynamic block rendered.' ),
		load: __( 'The change appeared while one plugin\'s main file was being included, before its hooks ran.' ),
		'theme-setup': __( 'The change appeared while the theme\'s functions.php was being included.' ),
		template: __( 'The change appeared in template code, outside any hook.' ),
		wp_headers: __( 'One callback on the wp_headers filter added this header; WordPress then sent it.' ),
		hook: __( 'The change appeared during a hook; any of its callbacks could be responsible.' ),
		core: __( 'The change appeared in WordPress core code between hooks.' ),
		'pre-trace': __( 'Already present when tracing started: set by a must-use plugin, a plugin loaded earlier, a drop-in or wp-config.php.' ),
		end: __( 'The change appeared at the very end of the request.' ),
		server: __( 'PHP did not send this; it was added by the web server, a proxy or the CDN.' ),
		'response-only': __( 'No trace was recorded, so only the response headers were analysed.' ),
		unknown: __( 'The window could not be matched to a callback.' ),
	};

	var LAYERS = [
		[ 'cloudflare', 'Cloudflare' ],
		[ 'nginx', 'nginx' ],
		[ 'litespeed', 'LiteSpeed' ],
		[ 'varnish', 'Varnish' ],
	];

	function componentLabel( c ) {
		if ( ! c ) {
			return '';
		}
		return c.name || c.slug || TYPES[ c.type ] || '';
	}

	function seal( attribution ) {
		var confidence = attribution ? attribution.confidence : 'unknown';
		var labels = {
			exact: __( 'Exact' ),
			inferred: __( 'Inferred' ),
			unknown: __( 'Unknown' ),
		};
		var paths = 'exact' === confidence ? ICONS.check : ( 'inferred' === confidence ? ICONS.ring : ICONS.dash );
		return h( 'span', { class: 'cbp-seal cbp-seal--' + confidence }, icon( paths, 13 ), labels[ confidence ] || confidence );
	}

	function basisShort( a ) {
		if ( ! a ) {
			return '';
		}
		if ( 'hook' === a.basis && a.candidates && a.candidates.length > 1 ) {
			return sprintf( _n( '%d candidate', '%d candidates', a.candidates.length ), a.candidates.length );
		}
		return BASIS_SHORT[ a.basis ] || a.basis;
	}

	function who( a ) {
		if ( ! a ) {
			return h( 'span', { class: 'cbp-who-type' }, __( 'Not attributed' ) );
		}
		if ( a.component ) {
			return [
				h( 'span', { class: 'cbp-who' }, componentLabel( a.component ) ),
				h( 'span', { class: 'cbp-who-type' }, TYPES[ a.component.type ] || a.component.type ),
			];
		}
		if ( a.candidates && a.candidates.length ) {
			return [
				h( 'span', { class: 'cbp-who' }, sprintf( _n( '%d candidate', '%d candidates', a.candidates.length ), a.candidates.length ) ),
				h( 'span', { class: 'cbp-who-type' }, __( 'See the line detail' ) ),
			];
		}
		return h( 'span', { class: 'cbp-who-type' }, __( 'Not attributed' ) );
	}

	function sourceBlock( finding ) {
		var a = finding.attribution;
		var rows = [];
		var out = [ h( 'h4', null, __( 'Source' ) ) ];
		if ( finding.detail ) {
			out.push( h( 'p', null, finding.detail ) );
		}
		if ( a ) {
			if ( a.component ) {
				rows.push( [ __( 'Declared by' ), componentLabel( a.component ) + ' (' + ( TYPES[ a.component.type ] || a.component.type ) + ')' ] );
			}
			rows.push( [ __( 'Confidence' ), h( 'span', null, seal( a ), ' ', BASIS_LONG[ a.basis ] || '' ) ] );
			if ( a.hook ) {
				rows.push( [ __( 'Hook' ), h( 'code', null, a.hook ) ] );
			}
			if ( a.shortcode ) {
				rows.push( [ __( 'Shortcode' ), h( 'code', null, '[' + a.shortcode + ']' ) ] );
			}
			if ( a.block ) {
				rows.push( [ __( 'Block' ), h( 'code', null, a.block ) ] );
			}
			if ( a.call_site && a.call_site.file ) {
				rows.push( [ __( 'Call site' ), h( 'code', null, a.call_site.file + ':' + a.call_site.line ) ] );
				rows.push( [ __( 'Call' ), h( 'code', null, a.call_site.calls + ( a.call_site.inside ? ' ' + sprintf( __( 'inside %s' ), a.call_site.inside ) : '' ) ) ] );
			}
			if ( a.via ) {
				rows.push( [ __( 'Via' ), h( 'code', null, a.via ) ] );
			}
			if ( a.note ) {
				rows.push( [ __( 'Note' ), a.note ] );
			}
		}
		if ( finding.seen_in && finding.seen_in.length ) {
			rows.push( [ __( 'Seen in' ), finding.seen_in.map( function ( w ) {
				return 'php' === w ? __( 'headers PHP sent' ) : __( 'HTTP response' );
			} ).join( ', ' ) ] );
		}
		out.push( h( 'dl', null, rows.map( function ( r ) {
			return [ h( 'dt', null, r[ 0 ] ), h( 'dd', null, r[ 1 ] ) ];
		} ) ) );

		if ( a && a.candidates && a.candidates.length && ! a.call_site ) {
			out.push( h( 'h4', null, 1 === a.candidates.length ? __( 'Callback' ) : __( 'Candidates' ) ) );
			out.push( h( 'ul', { class: 'cbp-candidates' }, a.candidates.map( function ( c ) {
				var where = c.component && c.component.file ? c.component.file + ( c.line ? ':' + c.line : '' ) : '';
				return h( 'li', null,
					h( 'code', null, c.name ),
					h( 'span', { class: 'cbp-who-type' }, componentLabel( c.component ) + ( undefined !== c.priority ? ' · ' + sprintf( __( 'priority %s' ), c.priority ) : '' ) ),
					where ? h( 'span', { class: 'cbp-item-evidence cbp-mono' }, where ) : null
				);
			} ) ) );
		}
		if ( finding.evidence && finding.evidence.length ) {
			out.push( h( 'h4', null, __( 'Evidence' ) ) );
			out.push( h( 'pre', { class: 'cbp-pre', tabindex: '0' }, finding.evidence.join( '\n' ) ) );
		}
		if ( a && a.frames && a.frames.length ) {
			out.push( h( 'h4', null, __( 'Backtrace' ) ) );
			out.push( h( 'pre', { class: 'cbp-pre', tabindex: '0' }, a.frames.map( function ( f, i ) {
				return '#' + i + ' ' + f.call + '  ' + f.file + ':' + f.line;
			} ).join( '\n' ) ) );
		}
		return h( 'div', null, out );
	}

	function remedyBlock( finding ) {
		var kb = finding.kb;
		if ( ! kb ) {
			return h( 'div', null, h( 'h4', null, __( 'Remedy' ) ), h( 'p', null, __( 'No knowledge base entry for this finding.' ) ) );
		}
		var layers = LAYERS.filter( function ( l ) {
			return kb.cdn && kb.cdn[ l[ 0 ] ];
		} );
		return h( 'div', null,
			h( 'h4', null, kb.title + ( kb.owner ? ' · ' + kb.owner : '' ) ),
			h( 'p', null, kb.why ),
			h( 'h4', null, __( 'Fix' ) ),
			h( 'p', null, kb.fix ),
			layers.length ? h( 'div', { class: 'cbp-layers' },
				h( 'h4', null, __( 'At the cache layer' ) ),
				h( 'dl', null, layers.map( function ( l ) {
					return [ h( 'dt', null, l[ 1 ] ), h( 'dd', null, kb.cdn[ l[ 0 ] ] ) ];
				} ) )
			) : null,
			kb.refs && kb.refs.length ? h( 'p', null, kb.refs.map( function ( ref, i ) {
				return [ i ? ' · ' : '', h( 'a', { href: ref, rel: 'noopener noreferrer', target: '_blank' }, ref.replace( /^https:\/\//, '' ).replace( /\/$/, '' ) ) ];
			} ) ) : null
		);
	}

	function line( finding, index ) {
		var a = finding.attribution;
		var evidence = finding.evidence && finding.evidence[ 0 ];
		return h( 'li', { class: 'cbp-row' },
			h( 'details', { class: 'cbp-line', 'data-finding': finding.id, open: index < 0 ? true : null },
				h( 'summary', null,
					h( 'span', null, h( 'span', { class: 'cbp-tag cbp-tag--' + finding.severity }, SEVERITY[ finding.severity ] ) ),
					h( 'span', null,
						h( 'span', { class: 'cbp-item-title' }, finding.title ),
						evidence ? h( 'code', { class: 'cbp-item-evidence' }, evidence ) : null
					),
					h( 'span', null, h( 'span', { class: 'cbp-sr' }, __( 'Declared by' ) + ': ' ), who( a ) ),
					h( 'span', null, a ? [ seal( a ), h( 'span', { class: 'cbp-basis' }, basisShort( a ) ) ] : null ),
					h( 'span', { class: 'cbp-chevron' }, icon( ICONS.chevron, 16 ) )
				),
				h( 'div', { class: 'cbp-detail' }, sourceBlock( finding ), remedyBlock( finding ) )
			)
		);
	}

	function headline( report ) {
		var c = report.counts;
		switch ( report.verdict ) {
			case 'blocked':
				return sprintf( _n( 'Caches will not store this page: %d blocker', 'Caches will not store this page: %d blockers', c.blocker ), c.blocker );
			case 'warnings':
				return sprintf( _n( 'Cacheable, with %d warning', 'Cacheable, with %d warnings', c.warning ), c.warning );
			case 'cached':
				return __( 'Served from a cache layer: WordPress did not run' );
			case 'error':
				return __( 'The check could not fetch the page' );
			default:
				return __( 'No cache blockers found for an anonymous visitor' );
		}
	}

	function fields( report ) {
		var t = report.trace || {};
		var rows = [
			[ __( 'HTTP status' ), report.response.status ? String( report.response.status ) : '–' ],
			[ __( 'Response time' ), sprintf( __( '%d ms' ), report.response.ms ) ],
			[ __( 'Trace' ), t.captured ? sprintf( __( '%1$d ms, %2$d hooks' ), t.duration_ms, t.stats.hooks ) : __( 'not captured' ) ],
		];
		if ( t.captured ) {
			rows.push( [ __( 'Callbacks bracketed' ), String( t.stats.sentinels ) ] );
		}
		if ( report.versions ) {
			rows.push( [ __( 'WordPress / PHP' ), report.versions.wordpress + ' / ' + report.versions.php ] );
		}
		return h( 'dl', { class: 'cbp-fields' }, rows.map( function ( r ) {
			return h( 'div', null, h( 'dt', null, r[ 0 ] ), h( 'dd', null, r[ 1 ] ) );
		} ) );
	}

	function headerList( pairs ) {
		return pairs.length ? pairs.join( '\n' ) : __( '(none)' );
	}

	function render( host, report, options ) {
		options = options || {};
		var verdict = VERDICT[ report.verdict ] || VERDICT.error;
		var findings = report.findings || [];
		var headingId = 'cbp-h-' + Math.random().toString( 36 ).slice( 2, 8 );

		var band = h( 'div', { class: 'cbp-band' },
			h( 'div', { class: 'cbp-stamp cbp-stamp--' + report.verdict, 'aria-hidden': 'true' }, verdict.stamp, h( 'small', null, verdict.sub ) ),
			h( 'div', null,
				h( options.headingTag || 'h2', { class: 'cbp-headline', id: headingId, tabindex: '-1' },
					h( 'span', { class: 'cbp-sr' }, verdict.stamp + ': ' ), headline( report ) ),
				h( 'span', { class: 'cbp-url' }, report.url ),
				fields( report ),
				report.redirects && report.redirects.length ? h( 'ul', { class: 'cbp-redirects' }, report.redirects.map( function ( r ) {
					return h( 'li', null, sprintf( __( 'Followed %1$d redirect from %2$s' ), r.status, r.url ) );
				} ) ) : null
			)
		);

		var manifest;
		if ( findings.length ) {
			manifest = h( 'section', { class: 'cbp-section', 'aria-labelledby': headingId + '-m' },
				h( 'h3', { class: 'cbp-h', id: headingId + '-m' }, __( 'Manifest' ) ),
				h( 'div', { class: 'cbp-cols', 'aria-hidden': 'true' },
					h( 'span', null, __( 'Disposition' ) ),
					h( 'span', null, __( 'Item' ) ),
					h( 'span', null, __( 'Declared by' ) ),
					h( 'span', null, __( 'Confidence' ) ),
					h( 'span', null )
				),
				h( 'ul', { class: 'cbp-manifest' }, findings.map( function ( f, i ) {
					return line( f, options.openFirst && 0 === i ? -1 : i );
				} ) )
			);
		} else {
			manifest = h( 'section', { class: 'cbp-section' },
				h( 'div', { class: 'cbp-empty' },
					h( 'strong', null, __( 'Nothing held' ) ),
					__( 'No cookies, no-cache headers, sessions, DONOTCACHEPAGE or fragmenting Vary on this response. A page cache or CDN may store it for anonymous visitors.' )
				)
			);
		}

		var php = ( report.trace && report.trace.php_headers ) || [];
		var resp = ( report.response.headers || [] ).map( function ( p ) {
			return p[ 0 ] + ': ' + p[ 1 ];
		} );
		var headers = h( 'section', { class: 'cbp-section' },
			h( 'details', null,
				h( 'summary', { class: 'cbp-h' }, sprintf( __( 'Headers: %1$d in the response, %2$d sent by PHP' ), resp.length, php.length ) ),
				h( 'div', { class: 'cbp-headers' },
					h( 'div', null, h( 'h4', null, __( 'HTTP response' ) ), h( 'pre', { class: 'cbp-pre', tabindex: '0' }, headerList( resp ) ) ),
					h( 'div', null, h( 'h4', null, __( 'Sent by PHP (headers_list)' ) ), h( 'pre', { class: 'cbp-pre', tabindex: '0' }, report.trace && report.trace.captured ? headerList( php ) : __( 'No trace for this request.' ) ) )
				)
			)
		);

		var legend = h( 'section', { class: 'cbp-section' },
			h( 'h3', { class: 'cbp-h' }, __( 'How to read confidence' ) ),
			h( 'dl', { class: 'cbp-legend' },
				h( 'dt', null, seal( { confidence: 'exact' } ) ),
				h( 'dd', null, __( 'A backtrace named the caller: nocache_headers(), wp_get_nocache_headers() or the LiteSpeed no-cache action.' ) ),
				h( 'dt', null, seal( { confidence: 'inferred' } ) ),
				h( 'dd', null, __( 'header(), setcookie(), session_start() and define() have no hook. The tracer compared headers_list() before and after every callback, plugin file, theme setup, shortcode and block; the window says how narrow the evidence is.' ) )
			)
		);

		var root = h( 'div', { class: 'cbp', 'data-verdict': report.verdict },
			h( 'p', { class: 'cbp-sr', role: 'status', 'aria-atomic': 'true' }, verdict.stamp + '. ' + headline( report ) ),
			band, manifest, headers, legend
		);
		host.replaceChildren( root );
		return root;
	}

	function loading( host, url ) {
		host.replaceChildren(
			h( 'div', { class: 'cbp', 'aria-busy': 'true' },
				h( 'div', { class: 'cbp-loading' },
					h( 'p', { role: 'status' }, sprintf( __( 'Fetching %s as an anonymous visitor and tracing the request…' ), url ) ),
					h( 'div', { class: 'cbp-skel' } ), h( 'div', { class: 'cbp-skel' } ), h( 'div', { class: 'cbp-skel' } )
				)
			)
		);
	}

	function error( host, message ) {
		host.replaceChildren(
			h( 'div', { class: 'cbp' },
				h( 'div', { class: 'cbp-error', role: 'alert' },
					h( 'strong', null, __( 'The check did not run' ) ),
					h( 'p', null, message )
				)
			)
		);
	}

	window.CacheBlockersPanel = { render: render, loading: loading, error: error };

	/* WordPress glue: the Tools page form and the toolbar node. Inactive on the demo page. */

	var config = window.cacheBlockers;
	if ( ! config ) {
		return;
	}

	function check( url, bust ) {
		return window.fetch( config.endpoint, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
			body: JSON.stringify( { url: url, bust: !! bust } ),
		} ).then( function ( res ) {
			return res.json().catch( function () {
				return { message: sprintf( __( 'HTTP %d from the REST API.' ), res.status ) };
			} ).then( function ( body ) {
				if ( ! res.ok ) {
					throw new Error( body && body.message ? body.message : sprintf( __( 'HTTP %d from the REST API.' ), res.status ) );
				}
				return body;
			} );
		} );
	}

	function run( host, url, bust, button ) {
		var label = button ? button.textContent : '';
		if ( button ) {
			button.disabled = true;
			button.textContent = __( 'Checking…' );
		}
		loading( host, url );
		return check( url, bust ).then( function ( report ) {
			render( host, report, { openFirst: true } );
		} ).catch( function ( e ) {
			error( host, e.message || String( e ) );
		} ).then( function () {
			if ( button ) {
				button.disabled = false;
				button.textContent = label;
			}
		} );
	}

	function initForm() {
		var form = document.querySelector( '[data-cb-form]' );
		var host = document.querySelector( '[data-cb-panel]' );
		if ( ! form || ! host ) {
			return;
		}
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			run( host, form.elements.url.value, form.elements.bust.checked, form.querySelector( '[type=submit]' ) );
		} );
	}

	var dialog = null;

	function openDialog() {
		if ( ! dialog ) {
			var host = h( 'div', { class: 'cbp-dialog-host' } );
			var close = h( 'button', { type: 'button', class: 'cbp-close', 'aria-label': __( 'Close cache check' ) }, icon( ICONS.close, 18 ) );
			dialog = h( 'dialog', { class: 'cbp-dialog', 'aria-labelledby': 'cbp-dialog-title' },
				h( 'div', { class: 'cbp-dialog-inner' },
					h( 'div', { class: 'cbp-dialog-bar' }, h( 'span', { id: 'cbp-dialog-title' }, __( 'Cache check for this page' ) ), close ),
					host
				)
			);
			close.addEventListener( 'click', function () {
				dialog.close();
			} );
			dialog.addEventListener( 'click', function ( event ) {
				if ( event.target === dialog ) {
					dialog.close();
				}
			} );
			dialog.host = host;
			document.body.appendChild( dialog );
		}
		dialog.showModal();
		var url = window.location.href.split( '#' )[ 0 ];
		run( dialog.host, url, false, null ).then( function () {
			var heading = dialog.host.querySelector( '.cbp-headline' );
			if ( heading ) {
				heading.focus();
			}
		} );
	}

	function initToolbar() {
		var link = document.querySelector( '#wp-admin-bar-cache-blockers > a' );
		if ( ! link || ! window.HTMLDialogElement ) {
			return;
		}
		link.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			openDialog();
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			initForm();
			initToolbar();
		} );
	} else {
		initForm();
		initToolbar();
	}
}() );
