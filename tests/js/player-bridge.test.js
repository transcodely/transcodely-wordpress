/**
 * player-bridge.js in a fake browser (node:test + vm, no dependencies).
 * Run: node --test tests/js/*.test.js
 */
'use strict';

const test = require( 'node:test' );
const assert = require( 'node:assert' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );

const SOURCE = fs.readFileSync( path.join( __dirname, '../../assets/js/player-bridge.js' ), 'utf8' );

function makeIframe( attrs ) {
	const a = Object.assign( {}, attrs );
	return {
		events: [],
		getAttribute: ( k ) => ( k in a ? a[ k ] : null ),
		setAttribute: ( k, v ) => { a[ k ] = String( v ); },
		dispatchEvent( e ) { this.events.push( e ); },
	};
}

function setup( { frames, answers, bridge } ) {
	const players = [];
	const requests = [];
	const timers = [];
	const queue = answers.slice();
	function Player( el ) {
		this.el = el;
		this.handlers = {};
		players.push( this );
	}
	Player.prototype.on = function ( name, cb ) {
		this.handlers[ name ] = cb;
	};
	const window = {
		Transcodely: { Player },
		transcodelyBridge: bridge === undefined ? { completionUrl: 'https://site.test/wp-json/transcodely/v1/completion', nonce: 'n0nce' } : bridge,
		fetch( url, init ) {
			requests.push( { url, init } );
			const next = queue.shift() || { status: 200, body: { completed: true, marked: true, reason: 'marked' } };
			if ( next.network ) {
				return Promise.reject( new Error( 'offline' ) );
			}
			return Promise.resolve( { status: next.status, json: () => Promise.resolve( next.body ) } );
		},
		setTimeout( fn, ms ) { timers.push( { fn, ms } ); },
		CustomEvent: function ( type, init ) { this.type = type; this.detail = init.detail; },
	};
	const document = {
		readyState: 'complete',
		querySelectorAll: ( sel ) => {
			assert.strictEqual( sel, 'iframe[data-transcodely-video][data-transcodely-post]' );
			return frames;
		},
		addEventListener() {},
	};
	vm.runInNewContext( SOURCE, { window, document, JSON, Promise, parseInt } );
	return { players, requests, timers };
}

const flush = () => new Promise( ( r ) => setImmediate( r ) );

test( 'creates one player per bridged iframe and posts video_id + post_id with the nonce', async () => {
	const f = makeIframe( { 'data-transcodely-video': 'vid_abc', 'data-transcodely-post': '42' } );
	const { players, requests } = setup( { frames: [ f ], answers: [] } );
	assert.strictEqual( players.length, 1 );
	assert.strictEqual( players[ 0 ].el, f );
	players[ 0 ].handlers.completed( { percent: 0.91, threshold: 0.9, previously: false } );
	players[ 0 ].handlers.completed( {} ); // Second event in the same page: ignored.
	await flush();
	assert.strictEqual( requests.length, 1 );
	assert.strictEqual( requests[ 0 ].url, 'https://site.test/wp-json/transcodely/v1/completion' );
	assert.strictEqual( requests[ 0 ].init.method, 'POST' );
	assert.strictEqual( requests[ 0 ].init.headers[ 'X-WP-Nonce' ], 'n0nce' );
	assert.deepStrictEqual( JSON.parse( requests[ 0 ].init.body ), { video_id: 'vid_abc', post_id: 42 } );
	assert.strictEqual( f.events[ 0 ].type, 'transcodely:completion' );
	assert.strictEqual( f.events[ 0 ].detail.reason, 'marked' );
} );

test( 'retries once later when the server has not recorded completion yet', async () => {
	const f = makeIframe( { 'data-transcodely-video': 'vid_abc', 'data-transcodely-post': '42' } );
	const { players, requests, timers } = setup( {
		frames: [ f ],
		answers: [
			{ status: 200, body: { completed: false, marked: false, reason: 'not_completed' } },
			{ status: 200, body: { completed: false, marked: false, reason: 'not_completed' } },
		],
	} );
	players[ 0 ].handlers.completed( {} );
	await flush();
	assert.strictEqual( requests.length, 1 );
	assert.strictEqual( timers.length, 1 );
	assert.ok( timers[ 0 ].ms >= 10000, 'waits past the ~10 s progress write interval' );
	timers[ 0 ].fn();
	await flush();
	assert.strictEqual( requests.length, 2 );
	assert.strictEqual( timers.length, 1, 'only one retry' );
	assert.strictEqual( f.events[ 0 ].detail.reason, 'not_completed' );
} );

test( 'retries once on a 503 or network failure, not on a final answer', async () => {
	const f = makeIframe( { 'data-transcodely-video': 'vid_abc', 'data-transcodely-post': '42' } );
	const s = setup( { frames: [ f ], answers: [ { status: 503, body: { code: 'transcodely_progress_unavailable' } } ] } );
	s.players[ 0 ].handlers.completed( {} );
	await flush();
	assert.strictEqual( s.timers.length, 1 );

	const g = makeIframe( { 'data-transcodely-video': 'vid_abc', 'data-transcodely-post': '42' } );
	const t = setup( { frames: [ g ], answers: [ { status: 200, body: { completed: false, marked: false, reason: 'no_access' } } ] } );
	t.players[ 0 ].handlers.completed( {} );
	await flush();
	assert.strictEqual( t.timers.length, 0 );
	assert.strictEqual( g.events[ 0 ].detail.reason, 'no_access' );

	const h = makeIframe( { 'data-transcodely-video': 'vid_abc', 'data-transcodely-post': '42' } );
	const u = setup( { frames: [ h ], answers: [ { network: true } ] } );
	u.players[ 0 ].handlers.completed( {} );
	await flush();
	assert.strictEqual( u.timers.length, 1 );
} );

test( 'does nothing without the localized config or the player script', () => {
	const f = makeIframe( { 'data-transcodely-video': 'vid_abc', 'data-transcodely-post': '42' } );
	assert.strictEqual( setup( { frames: [ f ], answers: [], bridge: null } ).players.length, 0 );
} );

test( 'skips iframes missing an attribute', () => {
	const f = makeIframe( { 'data-transcodely-video': 'vid_abc' } );
	assert.strictEqual( setup( { frames: [ f ], answers: [] } ).players.length, 0 );
} );
