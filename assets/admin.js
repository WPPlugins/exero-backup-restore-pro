/* Exero Backup & Restore PRO: panel. */
( function () {
	'use strict';

	var cfg = window.ExeroBKR;
	if ( ! cfg ) {
		return;
	}
	var t = cfg.i18n;

	function $( id ) {
		return document.getElementById( id );
	}

	function show( el, visible ) {
		if ( el ) {
			el.hidden = ! visible;
		}
	}

	function formatBytes( bytes ) {
		if ( bytes < 1048576 ) {
			return ( bytes / 1024 ).toFixed( 0 ) + ' KB';
		}
		if ( bytes < 1073741824 ) {
			return ( bytes / 1048576 ).toFixed( 1 ) + ' MB';
		}
		return ( bytes / 1073741824 ).toFixed( 2 ) + ' GB';
	}

	function wait( ms ) {
		return new Promise( function ( resolve ) {
			setTimeout( resolve, ms );
		} );
	}

	/* ---------------------------------------------------------------
	 * Backup download.
	 * ------------------------------------------------------------- */
	( function () {
		var form = $( 'exero-backup-form' );
		if ( ! form ) {
			return;
		}
		var button = $( 'exero-backup-button' );
		var token = $( 'exero-backup-token' );
		var box = $( 'exero-backup-status' );
		var text = $( 'exero-backup-text' );
		var hint = $( 'exero-backup-hint' );
		var timer = null;

		function elapsed( seconds ) {
			var s = seconds % 60;
			return Math.floor( seconds / 60 ) + ':' + ( s < 10 ? '0' : '' ) + s;
		}
		function cookieName() {
			return 'exero_bkr_' + token.value;
		}
		function hasCookie() {
			return document.cookie.split( ';' ).some( function ( part ) {
				return part.trim().indexOf( cookieName() + '=' ) === 0;
			} );
		}
		function finish() {
			clearInterval( timer );
			document.cookie = cookieName() + '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=' + cfg.path;
			box.classList.add( 'is-done' );
			text.textContent = t.started;
			hint.textContent = '';
			setTimeout( function () {
				button.disabled = false;
			}, 4000 );
		}

		form.addEventListener( 'submit', function ( event ) {
			if ( button.disabled ) {
				event.preventDefault();
				return;
			}
			token.value = Math.random().toString( 36 ).slice( 2 ) + Date.now().toString( 36 );
			var start = Date.now();
			show( box, true );
			box.classList.remove( 'is-done' );
			text.textContent = t.preparing.replace( '%s', '0:00' );
			hint.textContent = t.hint;
			setTimeout( function () {
				button.disabled = true;
			}, 0 );
			clearInterval( timer );
			timer = setInterval( function () {
				if ( hasCookie() ) {
					finish();
					return;
				}
				var seconds = Math.round( ( Date.now() - start ) / 1000 );
				text.textContent = t.preparing.replace( '%s', elapsed( seconds ) );
				if ( seconds >= 60 ) {
					hint.textContent = t.slow;
				}
			}, 500 );
		} );
	}() );

	/* ---------------------------------------------------------------
	 * Restore.
	 * ------------------------------------------------------------- */
	if ( ! $( 'exero-restore' ) ) {
		return;
	}

	var busy = false;
	var current = '';
	var word = '';

	window.addEventListener( 'beforeunload', function ( event ) {
		if ( busy ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );

	/**
	 * POST to admin-ajax. Resolves with data, rejects with a message.
	 * Network failures are retried a few times.
	 */
	function post( action, fields, retries ) {
		var body = new FormData();
		body.append( 'action', 'exero_bkr_' + action );
		body.append( 'nonce', cfg.nonce );
		Object.keys( fields || {} ).forEach( function ( key ) {
			body.append( key, fields[ key ] );
		} );
		retries = undefined === retries ? 3 : retries;
		return fetch( cfg.ajax, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.text().then( function ( raw ) {
					var json = null;
					try {
						json = JSON.parse( raw );
					} catch ( e ) {
						json = null;
					}
					if ( ! json ) {
						var error = new Error( t.network );
						error.retry = response.status >= 500 || 0 === response.status || -1 !== [ 408, 429 ].indexOf( response.status );
						throw error;
					}
					if ( ! json.success ) {
						var fail = new Error( json.data && json.data.message ? json.data.message : t.network );
						fail.retry = false;
						throw fail;
					}
					return json.data || {};
				} );
			} )
			.catch( function ( error ) {
				if ( false !== error.retry && retries > 0 ) {
					return wait( 2500 ).then( function () {
						return post( action, fields, retries - 1 );
					} );
				}
				throw error;
			} );
	}

	function showError( message ) {
		var box = $( 'exero-error' );
		box.textContent = t.failed + ' ' + message;
		show( box, true );
	}

	function clearError() {
		show( $( 'exero-error' ), false );
	}

	function screen( name ) {
		show( $( 'exero-choose' ), 'choose' === name );
		show( $( 'exero-review' ), 'review' === name );
		show( $( 'exero-running' ), 'running' === name );
		show( $( 'exero-done' ), 'done' === name );
		show( $( 'exero-pending' ), false );
	}

	/* Upload from the computer, in pieces. */
	var uploadText = $( 'exero-upload-text' );
	var uploadBar = $( 'exero-upload-progress' );

	function uploadProgress( done, total ) {
		var pct = total ? Math.floor( ( done / total ) * 100 ) : 0;
		show( uploadBar, true );
		uploadBar.firstElementChild.style.width = pct + '%';
		uploadText.textContent = t.uploading.replace( '%1$s', pct ).replace( '%2$s', formatBytes( done ) ).replace( '%3$s', formatBytes( total ) ).replace( '%%', '%' );
	}

	$( 'exero-upload-button' ).addEventListener( 'click', function () {
		var input = $( 'exero-file' );
		var file = input.files && input.files[ 0 ];
		clearError();
		if ( ! file ) {
			uploadText.textContent = t.choose;
			return;
		}
		if ( ! /\.exero$/i.test( file.name ) ) {
			uploadText.textContent = t.wrongType;
			return;
		}
		var button = this;
		button.disabled = true;
		busy = true;
		var name = '';
		var chunk = 0;

		function send( offset ) {
			uploadProgress( offset, file.size );
			if ( offset >= file.size ) {
				return Promise.resolve();
			}
			var piece = file.slice( offset, Math.min( file.size, offset + chunk ) );
			return post( 'upload_chunk', { name: name, offset: offset, size: file.size, chunk: piece }, 5 ).then( function ( data ) {
				if ( data.complete ) {
					uploadProgress( file.size, file.size );
					return null;
				}
				return send( data.received );
			} );
		}

		post( 'upload_start', { filename: file.name, size: file.size } )
			.then( function ( data ) {
				name = data.name;
				chunk = data.chunk;
				return send( 0 );
			} )
			.then( function () {
				busy = false;
				button.disabled = false;
				input.value = '';
				uploadText.textContent = t.checking;
				return inspect( name );
			} )
			.catch( function ( error ) {
				busy = false;
				button.disabled = false;
				uploadText.textContent = '';
				show( uploadBar, false );
				if ( name ) {
					post( 'upload_abort', { name: name }, 0 ).catch( function () {} );
				}
				showError( error.message );
			} );
	} );

	/* Check a backup and show what it holds. */
	function row( label, value ) {
		var tr = document.createElement( 'tr' );
		var th = document.createElement( 'th' );
		var td = document.createElement( 'td' );
		th.textContent = label;
		td.textContent = value;
		tr.appendChild( th );
		tr.appendChild( td );
		return tr;
	}

	function inspect( name ) {
		clearError();
		return post( 'inspect', { name: name } )
			.then( function ( info ) {
				current = name;
				word = String( info.word || 'RESTORE' ).toUpperCase();
				var table = $( 'exero-summary' );
				table.innerHTML = '';
				if ( info.name ) {
					table.appendChild( row( t.site, info.name ) );
				}
				table.appendChild( row( t.address, info.home ) );
				table.appendChild( row( t.date, info.created ) );
				table.appendChild( row( t.content, t.contentFmt.replace( '%1$s', info.tables ).replace( '%2$s', info.files ) ) );
				table.appendChild( row( t.size, info.size ) );
				if ( info.wordpress ) {
					table.appendChild( row( t.wordpress, info.wordpress ) );
				}
				var list = $( 'exero-warnings' );
				list.innerHTML = '';
				( info.warnings || [] ).concat( info.blocking ? [ info.blocking ] : [] ).forEach( function ( text ) {
					var li = document.createElement( 'li' );
					li.textContent = text;
					list.appendChild( li );
				} );
				$( 'exero-confirm' ).value = '';
				$( 'exero-confirm' ).disabled = !! info.blocking;
				$( 'exero-restore-button' ).disabled = true;
				uploadText.textContent = '';
				show( uploadBar, false );
				screen( 'review' );
				$( 'exero-review' ).scrollIntoView( { behavior: 'smooth', block: 'start' } );
			} )
			.catch( function ( error ) {
				uploadText.textContent = '';
				showError( error.message );
			} );
	}

	Array.prototype.forEach.call( document.querySelectorAll( '.exero-inspect' ), function ( button ) {
		button.addEventListener( 'click', function () {
			inspect( button.getAttribute( 'data-name' ) );
		} );
	} );

	Array.prototype.forEach.call( document.querySelectorAll( '.exero-delete' ), function ( button ) {
		button.addEventListener( 'click', function () {
			if ( ! window.confirm( t.confirmDel ) ) {
				return;
			}
			post( 'delete', { name: button.getAttribute( 'data-name' ) } )
				.then( function () {
					var tr = button.closest( 'tr' );
					if ( tr ) {
						tr.parentNode.removeChild( tr );
					}
				} )
				.catch( function ( error ) {
					showError( error.message );
				} );
		} );
	} );

	$( 'exero-confirm' ).addEventListener( 'input', function () {
		$( 'exero-restore-button' ).disabled = this.value.trim().toUpperCase() !== word;
	} );

	$( 'exero-review-cancel' ).addEventListener( 'click', function () {
		clearError();
		screen( 'choose' );
	} );

	/* Restore in steps. */
	function setProgress( data ) {
		$( 'exero-run-bar' ).style.width = ( data.percent || 0 ) + '%';
		$( 'exero-run-text' ).textContent = data.message || '';
	}

	function finished( data ) {
		busy = false;
		screen( 'done' );
		$( 'exero-done-report' ).textContent = data.report || '';
		if ( data.login ) {
			$( 'exero-login' ).href = data.login;
		}
	}

	function loop() {
		return post( 'step', {}, 6 ).then( function ( data ) {
			if ( data.busy ) {
				return wait( 1500 ).then( loop );
			}
			setProgress( data );
			if ( data.done ) {
				finished( data );
				return null;
			}
			return loop();
		} );
	}

	function run( promise ) {
		busy = true;
		clearError();
		screen( 'running' );
		$( 'exero-run-cancel' ).disabled = false;
		setProgress( { percent: 0, message: t.starting } );
		return promise.then( loop ).catch( function ( error ) {
			busy = false;
			screen( 'choose' );
			showError( error.message );
		} );
	}

	$( 'exero-restore-button' ).addEventListener( 'click', function () {
		var button = this;
		button.disabled = true;
		run( post( 'start', { name: current, confirm: $( 'exero-confirm' ).value }, 0 ).then( function ( data ) {
			setProgress( data );
		} ) );
	} );

	function cancelRestore() {
		if ( ! window.confirm( t.confirmStop ) ) {
			return;
		}
		busy = false;
		$( 'exero-run-cancel' ).disabled = true;
		post( 'cancel', {} ).then( function () {
			window.location.reload();
		} ).catch( function ( error ) {
			showError( error.message );
		} );
	}

	$( 'exero-run-cancel' ).addEventListener( 'click', cancelRestore );

	/* A restore that did not finish (tab closed, connection lost…). */
	if ( cfg.pending ) {
		show( $( 'exero-pending' ), true );
		$( 'exero-pending-continue' ).addEventListener( 'click', function () {
			run( Promise.resolve() );
		} );
		$( 'exero-pending-cancel' ).addEventListener( 'click', cancelRestore );
	}
}() );
