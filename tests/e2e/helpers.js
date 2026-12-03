/**
 * Shared helpers for the browser tests.
 */
'use strict';

const path = require( 'node:path' );
const { AUTH_DIR } = require( './global-setup' );

const API_KEY = 'ak_e2e_000000000000000000000000';
const LESSON_VIDEO_ID = 'vid_e2elesson00001';
const PLAYER_ORIGIN = 'https://play.transcodely.test';
const STORAGE_ORIGIN = 'https://storage.transcodely.test';

function authFile( name ) {
	return path.join( AUTH_DIR, name + '.json' );
}

/** Reset the API stand-in; `replay` is `stored` or `gate` (see tests/e2e/mu-plugin). */
async function resetStandIn( page, replay ) {
	return page.evaluate(
		( r ) => window.wp.apiFetch( { path: '/transcodely-e2e/v1/state', method: 'POST', data: { replay: r } } ),
		replay || 'stored'
	);
}

/** What the API stand-in saw. */
async function standIn( page ) {
	return page.evaluate( () => window.wp.apiFetch( { path: '/transcodely-e2e/v1/state' } ) );
}

/** Every frame's HTML, to look for secrets. */
async function allHtml( page ) {
	const parts = [];
	for ( const frame of page.frames() ) {
		try {
			parts.push( await frame.content() );
		} catch ( e ) {
			// A cross-origin or detached frame: its content is not ours.
		}
	}
	return parts.join( '\n' );
}

/** Answer the storage host: CORS preflight, then the PUT. Returns the recorded PUTs. */
async function fakeStorage( page ) {
	const puts = [];
	const cors = {
		'Access-Control-Allow-Origin': '*',
		'Access-Control-Allow-Methods': 'PUT, OPTIONS',
		'Access-Control-Allow-Headers': 'Content-Type',
	};
	await page.route( STORAGE_ORIGIN + '/**', async ( route ) => {
		const request = route.request();
		if ( request.method() === 'OPTIONS' ) {
			await route.fulfill( { status: 204, headers: cors } );
			return;
		}
		puts.push( { method: request.method(), url: request.url(), contentType: request.headers()[ 'content-type' ] } );
		await route.fulfill( { status: 200, headers: cors, body: '' } );
	} );
	return puts;
}

/**
 * Answer the player host: a stand-in player page, and a player.v1.js whose player reports
 * `completed` shortly after the page subscribes to it.
 */
async function fakePlayer( page ) {
	await page.route( PLAYER_ORIGIN + '/**', async ( route ) => {
		const url = new URL( route.request().url() );
		if ( url.pathname === '/player.v1.js' ) {
			await route.fulfill( {
				status: 200,
				contentType: 'text/javascript',
				body: [
					'window.Transcodely = { Player: function ( iframe ) {',
					'  this.on = function ( name, cb ) {',
					'    if ( name === "completed" ) { setTimeout( function () { cb( { previously: false } ); }, 300 ); }',
					'  };',
					'} };',
				].join( '\n' ),
			} );
			return;
		}
		await route.fulfill( { status: 200, contentType: 'text/html', body: '<!doctype html><title>Player</title><p>stand-in player</p>' } );
	} );
}

module.exports = {
	API_KEY,
	LESSON_VIDEO_ID,
	PLAYER_ORIGIN,
	STORAGE_ORIGIN,
	authFile,
	resetStandIn,
	standIn,
	allHtml,
	fakeStorage,
	fakePlayer,
};
