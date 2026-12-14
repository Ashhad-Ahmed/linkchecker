/**
 * LinkPulse admin screen.
 *
 * Drives the scan in small batches (one AJAX request per batch) and handles
 * the row actions: edit URL, update to final URL, unlink, recheck, hide.
 */
( function () {
	'use strict';

	var data = window.LinkPulseData;
	if ( ! data ) {
		return;
	}

	var i18n = data.i18n;
	var scanButton = document.getElementById( 'lp-scan' );
	var progress = document.getElementById( 'lp-progress' );
	var progressLabel = document.getElementById( 'lp-progress-label' );
	var barFill = document.getElementById( 'lp-bar-fill' );
	var stopButton = document.getElementById( 'lp-stop' );
	var stopped = false;

	/**
	 * POSTs to admin-ajax.php and returns the parsed JSON.
	 *
	 * @param {string} action Action name without the "linkpulse_" prefix.
	 * @param {Object} fields Extra fields.
	 * @return {Promise<Object>} Response data, rejected with a message on error.
	 */
	function request( action, fields ) {
		var body = new FormData();
		body.append( 'action', 'linkpulse_' + action );
		body.append( 'nonce', data.nonce );
		Object.keys( fields || {} ).forEach( function ( key ) {
			body.append( key, fields[ key ] );
		} );

		return fetch( data.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body,
		} )
			.then( function ( response ) {
				return response.json().catch( function () {
					throw new Error( i18n.error );
				} );
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error(
						json && json.data && json.data.message ? json.data.message : i18n.error
					);
				}
				return json.data;
			} );
	}

	/* ------------------------------------------------------------------
	 * Scan
	 * ---------------------------------------------------------------- */

	function setScanning( isScanning ) {
		if ( scanButton ) {
			scanButton.disabled = isScanning;
			scanButton.textContent = isScanning ? i18n.scanning : i18n.scanNow;
		}
		document.querySelectorAll( '[data-lp-start]' ).forEach( function ( button ) {
			button.disabled = isScanning;
		} );
		if ( progress ) {
			progress.hidden = ! isScanning;
		}
	}

	function updateCounts( counts ) {
		if ( ! counts ) {
			return;
		}
		document.querySelectorAll( '[data-lp-count]' ).forEach( function ( el ) {
			var key = el.getAttribute( 'data-lp-count' );
			if ( typeof counts[ key ] !== 'undefined' ) {
				el.textContent = Number( counts[ key ] ).toLocaleString();
			}
		} );
	}

	function updateProgress( scan ) {
		if ( ! progress ) {
			return;
		}
		if ( scan.label ) {
			progressLabel.textContent = scan.label;
		}
		barFill.style.width = scan.percent + '%';
		barFill.parentNode.setAttribute( 'aria-valuenow', scan.percent );
		updateCounts( scan.counts );
	}

	function finishScan( message ) {
		progressLabel.textContent = message;
		barFill.style.width = '100%';
		window.setTimeout( function () {
			window.location.reload();
		}, 900 );
	}

	function runBatch() {
		if ( stopped ) {
			return;
		}
		request( 'process' )
			.then( function ( scan ) {
				updateProgress( scan );
				if ( scan.busy ) {
					// Another batch (probably WP-Cron) is running. Try again shortly.
					window.setTimeout( runBatch, 2500 );
				} else if ( scan.running ) {
					window.setTimeout( runBatch, 250 );
				} else {
					finishScan( 'stopped' === scan.phase ? i18n.stopped : i18n.complete );
				}
			} )
			.catch( function ( error ) {
				// Network hiccup or PHP timeout: wait and continue, the scan state is on the server.
				progressLabel.textContent = error.message;
				window.setTimeout( runBatch, 5000 );
			} );
	}

	function startScan() {
		stopped = false;
		setScanning( true );
		progressLabel.textContent = i18n.starting;
		barFill.style.width = '0%';

		request( 'start' )
			.then( function ( scan ) {
				updateProgress( scan );
				if ( scan.running ) {
					runBatch();
				} else {
					finishScan( i18n.complete );
				}
			} )
			.catch( function ( error ) {
				setScanning( false );
				progress.hidden = false;
				progressLabel.textContent = error.message;
			} );
	}

	if ( scanButton ) {
		scanButton.addEventListener( 'click', startScan );
	}
	document.querySelectorAll( '[data-lp-start]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			if ( ! progress ) {
				return;
			}
			button.closest( '.lp-welcome' ).hidden = true;
			startScan();
		} );
	} );

	if ( stopButton ) {
		stopButton.addEventListener( 'click', function () {
			stopped = true;
			stopButton.disabled = true;
			request( 'stop' ).then( function () {
				finishScan( i18n.stopped );
			} );
		} );
	}

	// A scan was already running when the page loaded: show it and keep it going.
	if ( data.scan && data.scan.running ) {
		setScanning( true );
		updateProgress( data.scan );
		runBatch();
	}

	/* ------------------------------------------------------------------
	 * Row actions
	 * ---------------------------------------------------------------- */

	function rowMessage( row, text, isError ) {
		var msg = row.querySelector( '.lp-row-msg' );
		if ( msg ) {
			msg.textContent = text || '';
			msg.classList.toggle( 'is-error', !! isError );
		}
	}

	function showPanel( row, name ) {
		row.querySelectorAll( '.lp-panel' ).forEach( function ( panel ) {
			panel.hidden = ! panel.classList.contains( name );
		} );
		row.classList.toggle( 'lp-row--open', !! name );
	}

	function replaceRow( row, html ) {
		if ( ! html ) {
			removeRow( row );
			return;
		}
		var tbody = document.createElement( 'tbody' );
		tbody.innerHTML = html.trim();
		var newRow = tbody.firstElementChild;
		newRow.classList.add( 'lp-row--updated' );
		row.parentNode.replaceChild( newRow, row );
		return newRow;
	}

	function removeRow( row ) {
		row.classList.add( 'lp-row--removing' );
		window.setTimeout( function () {
			row.remove();
		}, 350 );
	}

	function setBusy( row, busy ) {
		row.classList.toggle( 'lp-row--busy', busy );
		row.querySelectorAll( 'button' ).forEach( function ( button ) {
			button.disabled = busy;
		} );
	}

	function saveUrl( row, url ) {
		if ( ! url ) {
			rowMessage( row, i18n.emptyUrl, true );
			return;
		}
		setBusy( row, true );
		rowMessage( row, i18n.saving );
		request( 'edit', { id: row.dataset.id, url: url } )
			.then( function ( result ) {
				updateCounts( result.counts );
				var newRow = replaceRow( row, result.row );
				if ( newRow ) {
					rowMessage( newRow, result.message );
				}
			} )
			.catch( function ( error ) {
				setBusy( row, false );
				rowMessage( row, error.message, true );
			} );
	}

	var handlers = {
		edit: function ( row ) {
			showPanel( row, 'lp-edit' );
			var input = row.querySelector( '.lp-edit-input' );
			input.focus();
			input.select();
		},
		'use-final': function ( row ) {
			saveUrl( row, row.dataset.final );
		},
		'save-edit': function ( row ) {
			saveUrl( row, row.querySelector( '.lp-edit-input' ).value.trim() );
		},
		unlink: function ( row ) {
			showPanel( row, 'lp-confirm' );
		},
		cancel: function ( row ) {
			showPanel( row, '' );
			rowMessage( row, '' );
		},
		'confirm-unlink': function ( row ) {
			setBusy( row, true );
			request( 'unlink', { id: row.dataset.id } )
				.then( function ( result ) {
					updateCounts( result.counts );
					showPanel( row, '' );
					rowMessage( row, i18n.unlinked );
					removeRow( row );
				} )
				.catch( function ( error ) {
					setBusy( row, false );
					rowMessage( row, error.message, true );
				} );
		},
		recheck: function ( row ) {
			setBusy( row, true );
			var status = row.querySelector( 'td.column-status' );
			if ( status ) {
				status.innerHTML = '<span class="lp-status lp-status--pending">' + i18n.checking + '</span>';
			}
			request( 'recheck', { id: row.dataset.id } )
				.then( function ( result ) {
					updateCounts( result.counts );
					replaceRow( row, result.row );
				} )
				.catch( function ( error ) {
					setBusy( row, false );
					rowMessage( row, error.message, true );
				} );
		},
		dismiss: function ( row ) {
			toggleHidden( row, true );
		},
		restore: function ( row ) {
			toggleHidden( row, false );
		},
	};

	function toggleHidden( row, hide ) {
		setBusy( row, true );
		request( 'dismiss', { id: row.dataset.id, dismiss: hide ? 1 : 0 } )
			.then( function ( result ) {
				updateCounts( result.counts );
				removeRow( row );
			} )
			.catch( function ( error ) {
				setBusy( row, false );
				rowMessage( row, error.message, true );
			} );
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-lp-action]' );
		if ( ! button ) {
			return;
		}
		var row = button.closest( 'tr.lp-row' );
		var handler = handlers[ button.getAttribute( 'data-lp-action' ) ];
		if ( row && handler ) {
			event.preventDefault();
			handler( row );
		}
	} );

	// Enter saves, Escape cancels inside the edit box.
	document.addEventListener( 'keydown', function ( event ) {
		if ( ! event.target.classList || ! event.target.classList.contains( 'lp-edit-input' ) ) {
			return;
		}
		var row = event.target.closest( 'tr.lp-row' );
		if ( event.key === 'Enter' ) {
			event.preventDefault();
			handlers[ 'save-edit' ]( row );
		} else if ( event.key === 'Escape' ) {
			handlers.cancel( row );
		}
	} );
} )();
