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
 * Plain ES5 on purpose: no build step, readable source.
 */
( function ( window, wp ) {
	'use strict';

	var __ = wp.i18n.__;
	var config = window.transcodelyUploadConfig || {};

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
					reject( new Error( __( 'The upload was refused by storage (HTTP ', 'transcodely' ) + xhr.status + ').' ) );
				}
			};
			xhr.onerror = function () {
				reject( new Error( __( 'The upload failed. Check your connection and try again.', 'transcodely' ) ) );
			};
			xhr.onabort = function () {
				reject( new Error( __( 'The upload was cancelled.', 'transcodely' ) ) );
			};
			xhr.send( file );
		} );
	}

	function errorMessage( error ) {
		if ( error && error.message ) {
			return error.message;
		}
		return __( 'Something went wrong.', 'transcodely' );
	}

	function upload( file, options ) {
		options = options || {};
		var stage = options.onStage || function () {};

		if ( ! file ) {
			return Promise.reject( new Error( __( 'Choose a file first.', 'transcodely' ) ) );
		}
		if ( config.maxBytes && file.size > config.maxBytes ) {
			return Promise.reject( new Error( __( 'The file is larger than 5 GB.', 'transcodely' ) ) );
		}

		var contentType = file.type && file.type.indexOf( 'video/' ) === 0 ? file.type : 'application/octet-stream';
		var videoId = null;

		stage( 'creating' );
		return wp.apiFetch( {
			path: '/transcodely/v1/uploads',
			method: 'POST',
			data: {
				filename: file.name,
				content_type: contentType,
				size_bytes: file.size,
				title: options.title || '',
				visibility: options.visibility || config.defaultVisibility || ''
			}
		} )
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
				stage( 'done' );
				return { videoId: videoId, status: completed.status };
			} )
			.catch( function ( error ) {
				throw new Error( errorMessage( error ) );
			} );
	}

	window.transcodelyUpload = { upload: upload };
}( window, window.wp ) );
