/**
 * Media > Transcodely page: wires the form to window.transcodelyUpload.
 * Plain ES5, no build step.
 */
( function ( window, document, wp ) {
	'use strict';

	var __ = wp.i18n.__;

	function byId( id ) {
		return document.getElementById( id );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		var form = byId( 'transcodely-upload-form' );
		if ( ! form || ! window.transcodelyUpload ) {
			return;
		}
		var fileInput = byId( 'transcodely-upload-file' );
		var titleInput = byId( 'transcodely-upload-title' );
		var visibility = byId( 'transcodely-upload-visibility' );
		var submit = byId( 'transcodely-upload-submit' );
		var progress = byId( 'transcodely-upload-progress' );
		var status = byId( 'transcodely-upload-status' );
		var result = byId( 'transcodely-upload-result' );
		var shortcode = byId( 'transcodely-upload-shortcode' );

		var stageText = {
			creating: __( 'Preparing the upload…', 'transcodely-video' ),
			uploading: __( 'Uploading…', 'transcodely-video' ),
			completing: __( 'Finishing…', 'transcodely-video' ),
			done: __( 'Uploaded. Transcodely is processing the video; it can be embedded now and plays once processing is done.', 'transcodely-video' )
		};

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			var file = fileInput.files && fileInput.files[ 0 ];
			if ( ! file ) {
				status.textContent = __( 'Choose a file first.', 'transcodely-video' );
				return;
			}
			submit.disabled = true;
			result.hidden = true;
			progress.hidden = false;
			progress.value = 0;

			window.transcodelyUpload.upload( file, {
				title: titleInput.value || file.name.replace( /\.[^.]+$/, '' ),
				visibility: visibility.value,
				onProgress: function ( percent ) {
					progress.value = percent;
					status.textContent = stageText.uploading + ' ' + percent + '%';
				},
				onStage: function ( stage ) {
					status.textContent = stageText[ stage ] || '';
				}
			} ).then( function ( uploaded ) {
				form.reset();
				shortcode.value = '[transcodely id="' + uploaded.videoId + '"]';
				result.hidden = false;
				status.textContent = stageText.done;
			} ).catch( function ( error ) {
				status.textContent = error.message;
			} ).then( function () {
				submit.disabled = false;
			} );
		} );
	} );
}( window, document, window.wp ) );
