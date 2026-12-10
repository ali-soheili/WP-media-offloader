/* WP Media Offloader — settings page */
( function ( $ ) {
	'use strict';

	var t = WPMO.i18n;

	/** Tiny sprintf for "%s" and "%1$s" placeholders. */
	function fmt( str ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return str.replace( /%(\d+\$)?s/g, function ( m, pos ) {
			return String( pos ? args[ parseInt( pos, 10 ) - 1 ] : args[ i++ ] );
		} ).replace( /%%/g, '%' );
	}

	function num( n ) {
		try {
			return Number( n ).toLocaleString( document.documentElement.lang || undefined );
		} catch ( e ) {
			return String( n );
		}
	}

	/* ---------------- Settings form helpers ---------------- */

	function toggleCustom() {
		$( '.wpmo-custom-pattern' ).toggle( $( '#wpmo-pattern' ).val() === 'custom' );
	}
	$( '#wpmo-pattern' ).on( 'change', toggleCustom );
	toggleCustom();

	$( '#wpmo-protocol' ).on( 'change', function () {
		var $port = $( '[data-conn="port"]' );
		var v = $port.val();
		if ( v === '' || v === '21' || v === '22' ) {
			$port.val( this.value === 'sftp' ? 22 : 21 );
		}
	} );

	/** Current (possibly unsaved) connection values from the form. */
	function connValues() {
		var conn = {};
		$( '[data-conn]' ).each( function () {
			var $el = $( this );
			var key = $el.data( 'conn' );
			conn[ key ] = $el.is( ':checkbox' ) ? ( $el.is( ':checked' ) ? 1 : 0 ) : $el.val();
		} );
		return conn;
	}

	function showSteps( steps ) {
		var $r = $( '#wpmo-test-result' ).empty();
		steps.forEach( function ( s ) {
			$( '<p>' )
				.addClass( s.ok ? 'wpmo-ok' : 'wpmo-no' )
				.text( ( s.ok ? '✔ ' : '✘ ' ) + s.msg )
				.appendTo( $r );
		} );
	}

	function simpleAjax( action, $btn ) {
		$btn.prop( 'disabled', true );
		$( '#wpmo-test-result' ).html( '<p>' + t.working + '</p>' );
		$.post( WPMO.ajax, { action: action, nonce: WPMO.testNonce, conn: connValues() } )
			.done( function ( r ) {
				showSteps( r && r.data ? r.data : [ { ok: false, msg: t.unexpected } ] );
			} )
			.fail( function ( x ) {
				showSteps( [ { ok: false, msg: fmt( t.requestFailed, x.status ) } ] );
			} )
			.always( function () {
				$btn.prop( 'disabled', false );
			} );
	}

	$( '#wpmo-test' ).on( 'click', function () {
		simpleAjax( 'wpmo_test', $( this ) );
	} );
	$( '#wpmo-htaccess' ).on( 'click', function () {
		simpleAjax( 'wpmo_htaccess', $( this ) );
	} );

	/* ---------------- Folder browser ---------------- */

	var $browser = $( '#wpmo-browser' );

	function browse( path ) {
		$browser.prop( 'hidden', false ).html( '<p>' + t.working + '</p>' );
		$.post( WPMO.ajax, { action: 'wpmo_browse', nonce: WPMO.testNonce, conn: connValues(), path: path } )
			.done( function ( r ) {
				if ( ! r || ! r.success ) {
					$browser.html( $( '<p class="wpmo-no">' ).text( '✘ ' + ( r && r.data ? r.data : t.unexpected ) ) );
					return;
				}
				renderBrowser( r.data );
			} )
			.fail( function ( x ) {
				$browser.html( $( '<p class="wpmo-no">' ).text( fmt( t.requestFailed, x.status ) ) );
			} );
	}

	function renderBrowser( d ) {
		$browser.empty();
		var full = d.home.replace( /\/$/, '' ) + ( d.path ? '/' + d.path : '' );
		$( '<p class="wpmo-browser-path ltr">' ).append(
			$( '<span class="dashicons dashicons-category">' ),
			document.createTextNode( ' ' + full )
		).appendTo( $browser );

		if ( d.note ) {
			$( '<p class="notice notice-info inline">' ).text( d.note ).appendTo( $browser );
		}
		if ( d.path === '' ) {
			$( '<p class="description">' ).text( t.loginFolder + ': ' + d.home ).appendTo( $browser );
		}

		var $list = $( '<ul class="wpmo-browser-list">' ).appendTo( $browser );
		if ( d.path !== '' ) {
			var parent = d.path.split( '/' ).slice( 0, -1 ).join( '/' );
			$( '<li>' ).append(
				$( '<a href="#">' ).text( '↑ ' + t.up ).on( 'click', function ( e ) {
					e.preventDefault();
					browse( parent );
				} )
			).appendTo( $list );
		}
		if ( ! d.dirs.length ) {
			$( '<li class="description">' ).text( t.noSubfolders ).appendTo( $list );
		}
		d.dirs.forEach( function ( name ) {
			var next = d.path ? d.path + '/' + name : name;
			$( '<li>' ).append(
				$( '<a href="#" class="ltr">' ).text( '📁 ' + name ).on( 'click', function ( e ) {
					e.preventDefault();
					browse( next );
				} )
			).appendTo( $list );
		} );

		// A folder that does not exist yet: it is created by "Test connection".
		var $new = $( '<p class="wpmo-browser-new">' ).appendTo( $browser );
		var $name = $( '<input type="text" class="regular-text ltr">' ).attr( 'placeholder', t.newFolder ).appendTo( $new );
		$new.append( ' ' );
		$( '<button type="button" class="button">' ).text( t.useNew ).on( 'click', function () {
			var name = $.trim( $name.val() ).replace( /^\/+|\/+$/g, '' ).replace( /\.\./g, '' );
			if ( ! name ) {
				$name.trigger( 'focus' );
				return;
			}
			$( '#wpmo-root' ).val( d.path ? d.path + '/' + name : name ).trigger( 'change' );
			$browser.prop( 'hidden', true ).empty();
		} ).appendTo( $new );

		var $actions = $( '<p>' ).appendTo( $browser );
		if ( d.path !== '' ) {
			$( '<button type="button" class="button button-primary">' ).text( t.useFolder + ': ' + d.path ).on( 'click', function () {
				$( '#wpmo-root' ).val( d.path ).trigger( 'change' );
				$browser.prop( 'hidden', true ).empty();
			} ).appendTo( $actions );
			$actions.append( ' ' );
		}
		$( '<button type="button" class="button">' ).text( t.close ).on( 'click', function () {
			$browser.prop( 'hidden', true ).empty();
		} ).appendTo( $actions );
	}

	$( '#wpmo-browse' ).on( 'click', function () {
		var current = $.trim( $( '#wpmo-root' ).val() || '' );
		// Start in the current relative folder, or in the login folder.
		browse( current && current.charAt( 0 ) !== '/' ? current.replace( /^\/+|\/+$/g, '' ) : '' );
	} );

	/* ---------------- Batch jobs (Existing media tab) ---------------- */

	var running = false;
	var stopRequested = false;

	function statsText( s ) {
		return fmt( t.stats, num( s.total ), num( s.offloaded ), num( s.remaining ), num( s.pending ), num( s.failed ) );
	}

	function runJob( job ) {
		if ( running ) {
			return;
		}
		if ( job === 'delete_local' && ! window.confirm( t.confirmDelete ) ) {
			return;
		}
		if ( job === 'mark' && ! window.confirm( t.confirmMark ) ) {
			return;
		}
		running = true;
		stopRequested = false;

		var $p = $( '#wpmo-progress' ).prop( 'hidden', false );
		var $bar = $p.find( '.wpmo-bar span' ).css( 'width', '0%' );
		var $txt = $p.find( '.wpmo-progress-text' );
		var $errs = $p.find( '.wpmo-errors' ).text( '' );
		var $errCount = $p.find( '.wpmo-err-count' ).text( '0' );
		var processed = 0, ok = 0, errors = 0, retries = 0;
		var startTotal = null;
		$( '.wpmo-job' ).prop( 'disabled', true );

		var verify = $( '#wpmo-verify' ).is( ':checked' ) ? 1 : 0;
		var delAfter = $( '#wpmo-delete-after-mark' ).is( ':checked' ) ? 1 : 0;
		var batch = job === 'delete_local' ? 100 : ( job === 'mark' ? ( verify ? 25 : 200 ) : 10 );

		function finish( word ) {
			running = false;
			$( '.wpmo-job' ).prop( 'disabled', false );
			$txt.text( fmt( t.summary, word, num( processed ), num( ok ), num( errors ) ) );
		}

		function step( cursor ) {
			if ( stopRequested ) {
				finish( t.stopped );
				return;
			}
			$.post( WPMO.ajax, {
				action: 'wpmo_bulk',
				nonce: WPMO.bulkNonce,
				job: job,
				cursor: cursor,
				batch: batch,
				verify: verify,
				delete_after_mark: delAfter
			} ).done( function ( r ) {
				if ( ! r || ! r.success ) {
					finish( t.serverError );
					return;
				}
				retries = 0;
				var d = r.data;
				processed += d.processed;
				ok += d.ok;
				errors += d.errors.length;
				if ( d.errors.length ) {
					$errs.append( document.createTextNode( d.errors.join( '\n' ) + '\n' ) );
					$errCount.text( num( errors ) );
				}
				$( '#wpmo-stats' ).text( statsText( d.stats ) );

				if ( startTotal === null ) {
					startTotal = job === 'delete_local' ? d.stats.offloaded
						: ( job === 'retry' ? d.stats.pending + d.stats.failed + d.processed : d.stats.remaining + d.processed );
				}
				var pct = startTotal ? Math.min( 100, Math.round( processed / startTotal * 100 ) ) : 100;
				$bar.css( 'width', pct + '%' );
				$txt.text( fmt( t.progress, num( processed ), num( startTotal ), num( pct ) ) );

				if ( d.finished ) {
					$bar.css( 'width', '100%' );
					finish( t.finished );
				} else {
					step( d.cursor );
				}
			} ).fail( function ( x ) {
				// Temporary server hiccup: wait and try the same batch again (max 5 times).
				if ( retries++ < 5 ) {
					$txt.text( fmt( t.retrying, x.status ) );
					setTimeout( function () { step( cursor ); }, 10000 );
				} else {
					finish( fmt( t.gaveUp, x.status ) );
				}
			} );
		}
		step( 0 );
	}

	$( '.wpmo-job' ).on( 'click', function () {
		runJob( $( this ).data( 'job' ) );
	} );
	$( '#wpmo-stop' ).on( 'click', function () {
		stopRequested = true;
	} );
	$( window ).on( 'beforeunload', function () {
		if ( running ) {
			return t.stillRunning;
		}
	} );
}( jQuery ) );
