/**
 * upload.js in a fake browser (node:test + vm, no dependencies).
 * Run: node --test tests/js/*.test.js
 *
 * The create call carries an idempotency key: a retry of the same upload reuses it, so a
 * lost answer never leaves a second, orphaned video behind.
 */
'use strict';

const test = require( 'node:test' );
const assert = require( 'node:assert' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );

const SOURCE = fs.readFileSync( path.join( __dirname, '../../assets/js/upload.js' ), 'utf8' );

const CREATED = { video_id: 'vid_abc', upload_url: 'https://storage.test/put', content_type: 'video/mp4' };

/**
 * @param {object} opts
 * @param {Array} opts.creates Answers to POST /uploads, in order: { ok: body } or { error: apiFetchError }.
 * @param {Array} [opts.puts]  Answers to the storage PUT: { status } or { network: true }.
 */
function setup( { creates, puts } ) {
	const createQueue = creates.slice();
	const putQueue = ( puts || [] ).slice();
	const calls = [];
	const delays = [];

	function FakeXhr() {
		this.upload = {};
		this.headers = {};
	}
	FakeXhr.prototype.open = function ( method, url ) {
		this.method = method;
		this.url = url;
	};
	FakeXhr.prototype.setRequestHeader = function ( k, v ) {
		this.headers[ k ] = v;
	};
	FakeXhr.prototype.send = function () {
		const next = putQueue.shift() || { status: 200 };
		calls.push( { kind: 'put', url: this.url } );
		Promise.resolve().then( () => {
			if ( next.network ) {
				this.onerror();
				return;
			}
			this.status = next.status;
			this.onload();
		} );
	};

	let counter = 0;
	const window = {
		transcodelyUploadConfig: { maxBytes: 5368709120, defaultVisibility: 'private' },
		setTimeout( fn, ms ) {
			delays.push( ms );
			Promise.resolve().then( fn );
		},
		crypto: {
			getRandomValues( arr ) {
				counter++;
				for ( let i = 0; i < arr.length; i++ ) {
					arr[ i ] = ( counter * 31 + i ) % 256;
				}
				return arr;
			},
		},
	};
	const wp = {
		i18n: { __: ( s ) => s },
		apiFetch( options ) {
			if ( /\/complete$/.test( options.path ) ) {
				calls.push( { kind: 'complete', path: options.path } );
				return Promise.resolve( { video_id: 'vid_abc', status: 'processing' } );
			}
			// A copy: the script may reuse its data object between tries.
			calls.push( { kind: 'create', data: Object.assign( {}, options.data ) } );
			const next = createQueue.shift() || { ok: CREATED };
			return next.error ? Promise.reject( next.error ) : Promise.resolve( next.ok );
		},
	};
	window.wp = wp;
	vm.runInNewContext( SOURCE, { window, XMLHttpRequest: FakeXhr, Promise, Math, Error, Object, String, Uint8Array, encodeURIComponent } );
	const creates_ = () => calls.filter( ( c ) => c.kind === 'create' );
	return { upload: window.transcodelyUpload.upload, calls, creates: creates_, delays };
}

function file( name, size ) {
	return { name: name || 'lesson.mp4', size: size || 1000, type: 'video/mp4', lastModified: 1700000000000 };
}

test( 'the create call carries a random idempotency key', async () => {
	const t = setup( { creates: [ { ok: CREATED } ] } );
	const result = await t.upload( file(), { title: 'Lesson' } );
	assert.strictEqual( result.videoId, 'vid_abc' );
	assert.match( t.creates()[ 0 ].data.idempotency_key, /^[0-9a-f]{32}$/ );
} );

test( 'a create that fails on the network is retried with the same key', async () => {
	const t = setup( {
		creates: [ { error: { code: 'fetch_error', message: 'You are probably offline.' } }, { ok: CREATED } ],
	} );
	const result = await t.upload( file(), {} );
	assert.strictEqual( result.videoId, 'vid_abc' );
	assert.strictEqual( t.creates().length, 2 );
	assert.strictEqual( t.creates()[ 0 ].data.idempotency_key, t.creates()[ 1 ].data.idempotency_key );
} );

test( 'a create that fails upstream (502, 503, 504) is retried with the same key, at most twice', async () => {
	const upstream = { error: { code: 'transcodely_unavailable', message: 'down', data: { status: 502, upstream_status: 503, retryable: true } } };
	const t = setup( { creates: [ upstream, upstream, upstream ] } );
	await assert.rejects( t.upload( file(), {} ), /down/ );
	assert.strictEqual( t.creates().length, 3 );
	const keys = new Set( t.creates().map( ( c ) => c.data.idempotency_key ) );
	assert.strictEqual( keys.size, 1 );
	assert.ok( t.delays.length === 2 && t.delays[ 0 ] > 0 && t.delays[ 1 ] > t.delays[ 0 ], 'backs off' );
} );

test( 'a create answered by a gateway HTML page (invalid_json) is retried with the same key', async () => {
	const t = setup( { creates: [ { error: { code: 'invalid_json', message: 'The response is not a valid JSON response.' } }, { ok: CREATED } ] } );
	const result = await t.upload( file(), {} );
	assert.strictEqual( result.videoId, 'vid_abc' );
	assert.strictEqual( t.creates().length, 2 );
	assert.strictEqual( t.creates()[ 0 ].data.idempotency_key, t.creates()[ 1 ].data.idempotency_key );
} );

test( 'an upstream failure the site marks as not retryable (401, 403, 500 behind a 502) is not retried', async () => {
	const t = setup( { creates: [ { error: { code: 'transcodely_internal', message: 'boom', data: { status: 502, upstream_status: 500, retryable: false } } } ] } );
	await assert.rejects( t.upload( file(), {} ), /boom/ );
	assert.strictEqual( t.creates().length, 1 );
} );

test( 'a refused create (4xx) is not retried', async () => {
	const t = setup( { creates: [ { error: { code: 'transcodely_invalid_argument', message: 'bad', data: { status: 400 } } } ] } );
	await assert.rejects( t.upload( file(), {} ), /bad/ );
	assert.strictEqual( t.creates().length, 1 );
} );

test( 'trying the same file again after a failed upload reuses the key', async () => {
	const t = setup( { creates: [ { ok: CREATED }, { ok: CREATED } ], puts: [ { network: true }, { status: 200 } ] } );
	const f = file();
	await assert.rejects( t.upload( f, { title: 'Lesson' } ) );
	await t.upload( f, { title: 'Lesson' } );
	assert.strictEqual( t.creates().length, 2 );
	assert.match( t.creates()[ 0 ].data.idempotency_key, /^[0-9a-f]{32}$/ );
	assert.strictEqual( t.creates()[ 0 ].data.idempotency_key, t.creates()[ 1 ].data.idempotency_key );
} );

test( 'a storage refusal (expired address) starts the next try with a fresh key', async () => {
	const t = setup( { creates: [ { ok: CREATED }, { ok: CREATED } ], puts: [ { status: 403 }, { status: 200 } ] } );
	const f = file();
	await assert.rejects( t.upload( f, {} ), /refused by storage/ );
	await t.upload( f, {} );
	assert.notStrictEqual( t.creates()[ 0 ].data.idempotency_key, t.creates()[ 1 ].data.idempotency_key );
} );

test( 'uploading the same file again after a success is a new upload with a new key', async () => {
	const t = setup( { creates: [ { ok: CREATED }, { ok: CREATED } ] } );
	const f = file();
	await t.upload( f, {} );
	await t.upload( f, {} );
	assert.notStrictEqual( t.creates()[ 0 ].data.idempotency_key, t.creates()[ 1 ].data.idempotency_key );
} );

test( 'another file, or other details, get another key', async () => {
	const t = setup( { creates: [ { ok: CREATED }, { ok: CREATED } ], puts: [ { network: true }, { network: true }, { network: true } ] } );
	await assert.rejects( t.upload( file( 'a.mp4' ), { title: 'A' } ) );
	await assert.rejects( t.upload( file( 'b.mp4' ), { title: 'A' } ) );
	await assert.rejects( t.upload( file( 'a.mp4' ), { title: 'Other title' } ) );
	const keys = new Set( t.creates().map( ( c ) => c.data.idempotency_key ) );
	assert.strictEqual( keys.size, 3 );
} );

test( 'a replay the site cannot answer starts over once with a fresh key', async () => {
	const lost = { error: { code: 'transcodely_upload_replay_lost', message: 'lost', data: { status: 409 } } };
	const t = setup( { creates: [ lost, { ok: CREATED } ] } );
	const result = await t.upload( file(), {} );
	assert.strictEqual( result.videoId, 'vid_abc' );
	assert.strictEqual( t.creates().length, 2 );
	assert.notStrictEqual( t.creates()[ 0 ].data.idempotency_key, t.creates()[ 1 ].data.idempotency_key );
} );
