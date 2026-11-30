/**
 * Transcodely lesson-completion bridge (browser side).
 *
 * CONTRACT FILE: everything that depends on the player script API
 * (the player contract) lives here and nowhere else in the browser code.
 *
 * For each embed iframe carrying data-transcodely-video and data-transcodely-post it
 * creates a player object from player.v1.js and, when the player reports `completed`,
 * asks this site to record the lesson. The site does not trust this request: it
 * re-checks the completion with the Transcodely API before marking anything.
 *
 * Expects a localized object (wp_localize_script / wp_add_inline_script):
 *   window.transcodelyBridge = { completionUrl: ".../wp-json/transcodely/v1/completion", nonce: "<wp_rest nonce>" }
 *
 * After each answer it dispatches a DOM event `transcodely:completion` on the iframe
 * (detail = the JSON answer) so a theme can update its "lesson complete" UI.
 *
 * No build step: plain ES5, readable on purpose.
 */
( function () {
	'use strict';

	// The server rate-limits progress writes to about one per 10 s per viewer and video,
	// so the record can trail the browser's `completed` event. Ask again once after this.
	var RETRY_DELAY_MS = 12000;

	// Answers (reason codes from includes/class-completion.php) worth one later retry.
	var RETRY_REASONS = { not_completed: true, no_progress: true, below_threshold: true };

	function config() {
		var c = window.transcodelyBridge;
		if ( ! c || ! c.completionUrl || ! c.nonce ) {
			return null;
		}
		return c;
	}

	function emit( iframe, detail ) {
		var event;
		try {
			event = new window.CustomEvent( 'transcodely:completion', { detail: detail, bubbles: true } );
		} catch ( e ) {
			event = document.createEvent( 'CustomEvent' );
			event.initCustomEvent( 'transcodely:completion', true, false, detail );
		}
		iframe.dispatchEvent( event );
	}

	/**
	 * POST { video_id, post_id } to the completion route.
	 * Calls done( status, body ) with the HTTP status (0 on network failure) and parsed JSON (or null).
	 */
	function postCompletion( cfg, videoId, postId, done ) {
		window.fetch( cfg.completionUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': cfg.nonce
			},
			body: JSON.stringify( { video_id: videoId, post_id: parseInt( postId, 10 ) } )
		} ).then( function ( response ) {
			return response.json().then(
				function ( body ) { done( response.status, body ); },
				function () { done( response.status, null ); }
			);
		}, function () {
			done( 0, null );
		} );
	}

	function shouldRetry( status, body ) {
		if ( status === 0 || status === 503 ) {
			return true;
		}
		return status === 200 && body && RETRY_REASONS[ body.reason ] === true;
	}

	function report( cfg, iframe, videoId, postId ) {
		var attempts = 0;

		function attempt() {
			attempts++;
			postCompletion( cfg, videoId, postId, function ( status, body ) {
				if ( attempts === 1 && shouldRetry( status, body ) ) {
					window.setTimeout( attempt, RETRY_DELAY_MS );
					return;
				}
				emit( iframe, body || { completed: false, marked: false, reason: 'request_failed' } );
			} );
		}

		attempt();
	}

	function attach( cfg, iframe ) {
		var videoId = iframe.getAttribute( 'data-transcodely-video' );
		var postId = iframe.getAttribute( 'data-transcodely-post' );
		var reported = false;
		var player;

		if ( ! videoId || ! postId || iframe.getAttribute( 'data-transcodely-bridged' ) ) {
			return;
		}
		iframe.setAttribute( 'data-transcodely-bridged', '1' );

		// CONTRACT-ASSUMPTION: player.v1.js defines the global `Transcodely.Player` constructor
		// taking the player <iframe> element.
		player = new window.Transcodely.Player( iframe );

		// CONTRACT-ASSUMPTION: event name `completed`, fired once per page load when the played
		// share crosses the embed's threshold, or right after `ready` with `previously: true`
		// when the viewer completed it on an earlier visit.
		// Both cases are reported: the server answers `already_complete` if nothing is left to do.
		player.on( 'completed', function () {
			if ( reported ) {
				return;
			}
			reported = true;
			report( cfg, iframe, videoId, postId );
		} );
	}

	function init() {
		var cfg = config();
		var frames, i;

		// CONTRACT-ASSUMPTION: the classic script exposes `window.Transcodely.Player`.
		if ( ! cfg || ! window.Transcodely || typeof window.Transcodely.Player !== 'function' || ! window.fetch ) {
			return;
		}
		frames = document.querySelectorAll( 'iframe[data-transcodely-video][data-transcodely-post]' );
		for ( i = 0; i < frames.length; i++ ) {
			attach( cfg, frames[ i ] );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
