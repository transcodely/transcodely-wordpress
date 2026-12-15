/**
 * Transcodely browser-direct upload helper.
 *
 * 1. POST /transcodely/v1/uploads   -> { video_id, upload_url, content_type }
 * 2. PUT the file to upload_url straight from the browser (XHR, with progress).
 *    The WordPress host never receives the file.
 * 3. POST /transcodely/v1/uploads/{id}/complete
 *
 * Exposes window.transcodelyUpload.upload( file, options ) -> Promise<{ videoId, status }>.
 * options: { title, visibility, onProgress( percent ), onStage( stage ) }
 *
 * Step 1 carries an idempotency key. Every try of one upload (the same file with the same
 * title and visibility, until it succeeds) sends the same key, and failed network or
 * server answers are retried with it, so a lost answer never creates a second video.
 *
 * Plain ES5 on purpose: no build step, readable source.
 */
( function ( window, wp ) {
	'use strict';

	var __ = wp.i18n.__;
	var config = window.transcodelyUploadConfig || {};

	// Retries of the create call after a network failure, an unreadable (gateway) answer, or an
	// upstream 502/503/504 the site marks retryable, and their delays.
	var CREATE_RETRY_DELAYS_MS = [ 1000, 3000 ];

	// Idempotency key per upload attempt, kept until that upload succeeds.
	var attemptKeys = {};

	function randomKey() {
		var bytes = new Uint8Array( 16 );
		var hex = '';
		var i;
		if ( window.crypto && window.crypto.getRandomValues ) {
			window.crypto.getRandomValues( bytes );
		} else {
			for ( i = 0; i < bytes.length; i++ ) {
				bytes[ i ] = Math.floor( Math.random() * 256 );
			}
		}
		for ( i = 0; i < bytes.length; i++ ) {
			hex += ( bytes[ i ] < 16 ? '0' : '' ) + bytes[ i ].toString( 16 );
		}
		return hex;
	}

	function attemptId( file, data ) {
		return [ file.name, file.size, file.lastModified || 0, data.content_type, data.title, data.visibility ].join( '\n' );
	}

	function keyFor( id ) {
		if ( ! attemptKeys[ id ] ) {
			attemptKeys[ id ] = randomKey();
		}
		return attemptKeys[ id ];
	}

	function isRetryable( error ) {
		if ( ! error ) {
			return false;
		}
		// No answer, or a gateway's HTML error page instead of JSON: the key makes a retry safe.
		if ( error.code === 'fetch_error' || error.code === 'invalid_json' ) {
			return true;
		}
		// The site says whether Transcodely's own failure is worth retrying (network, 502-504).
		return !! ( error.data && error.data.retryable === true );
	}

	function wait( ms ) {
		return new Promise( function ( resolve ) {
			window.setTimeout( resolve, ms );
		} );
	}

	// POST /uploads, retried with the same key; one fresh start if the site lost the answer.
	function createUpload( id, data ) {
		var retries = 0;
		var restarted = false;

		function attempt() {
			data.idempotency_key = keyFor( id );
			return wp.apiFetch( { path: '/transcodely/v1/uploads', method: 'POST', data: data } ).catch( function ( error ) {
				if ( error && error.code === 'transcodely_upload_replay_lost' && ! restarted ) {
					restarted = true;
					delete attemptKeys[ id ];
					return attempt();
				}
				if ( isRetryable( error ) && retries < CREATE_RETRY_DELAYS_MS.length ) {
					return wait( CREATE_RETRY_DELAYS_MS[ retries++ ] ).then( attempt );
				}
				throw error;
			} );
		}

		return attempt();
	}

	function putFile( url, file, contentType, onProgress ) {
		return new Promise( function ( resolve, reject ) {
			var xhr = new XMLHttpRequest();
			xhr.open( 'PUT', url, true );
			// Must equal the content type the upload URL was signed for.
			xhr.setRequestHeader( 'Content-Type', contentType );
			xhr.upload.onprogress = function ( event ) {
				if ( event.lengthComputable && onProgress ) {
					onProgress( Math.round( ( event.loaded / event.total ) * 100 ) );
				}
			};
			xhr.onload = function () {
				if ( xhr.status >= 200 && xhr.status < 300 ) {
					resolve();
				} else {
					var refused = new Error( __( 'The upload was refused by storage (HTTP ', 'transcodely-video' ) + xhr.status + ').' );
					refused.storageRefused = true;
					reject( refused );
				}
			};
			xhr.onerror = function () {
				reject( new Error( __( 'The upload failed. Check your connection and try again.', 'transcodely-video' ) ) );
			};
			xhr.onabort = function () {
				reject( new Error( __( 'The upload was cancelled.', 'transcodely-video' ) ) );
			};
			xhr.send( file );
		} );
	}

	function errorMessage( error ) {
		if ( error && error.message ) {
			return error.message;
		}
		return __( 'Something went wrong.', 'transcodely-video' );
	}

	function upload( file, options ) {
		options = options || {};
		var stage = options.onStage || function () {};

		if ( ! file ) {
			return Promise.reject( new Error( __( 'Choose a file first.', 'transcodely-video' ) ) );
		}
		if ( config.maxBytes && file.size > config.maxBytes ) {
			return Promise.reject( new Error( __( 'The file is larger than 5 GB.', 'transcodely-video' ) ) );
		}

		var contentType = file.type && file.type.indexOf( 'video/' ) === 0 ? file.type : 'application/octet-stream';
		var videoId = null;
		var data = {
			filename: file.name,
			content_type: contentType,
			size_bytes: file.size,
			title: options.title || '',
			visibility: options.visibility || config.defaultVisibility || ''
		};
		var id = attemptId( file, data );

		stage( 'creating' );
		return createUpload( id, data )
			.then( function ( created ) {
				videoId = created.video_id;
				stage( 'uploading' );
				return putFile( created.upload_url, file, created.content_type || contentType, options.onProgress );
			} )
			.then( function () {
				stage( 'completing' );
				return wp.apiFetch( {
					path: '/transcodely/v1/uploads/' + encodeURIComponent( videoId ) + '/complete',
					method: 'POST'
				} );
			} )
			.then( function ( completed ) {
				// Done: choosing the same file again is a new upload.
				delete attemptKeys[ id ];
				stage( 'done' );
				return { videoId: videoId, status: completed.status };
			} )
			.catch( function ( error ) {
				if ( error && error.storageRefused ) {
					// The upload address was refused (it may have expired): the next try gets a new one.
					delete attemptKeys[ id ];
				}
				throw new Error( errorMessage( error ) );
			} );
	}

	window.transcodelyUpload = { upload: upload };
}( window, window.wp ) );
