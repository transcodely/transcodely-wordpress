/**
 * A LifterLMS lesson with a Transcodely video, seen by the enrolled student: the embed,
 * the completion script (assets/js/player-bridge.js) and the server's verified completion.
 */
'use strict';

const { test, expect } = require( '@playwright/test' );
const { API_KEY, LESSON_VIDEO_ID, PLAYER_ORIGIN, authFile, allHtml, fakePlayer } = require( '../helpers' );

test.use( { storageState: authFile( 'student' ) } );

test( 'the player reports completed and the lesson is marked complete', async ( { page, browser, baseURL } ) => {
	await fakePlayer( page );
	const completion = page.waitForResponse(
		( response ) => decodeURIComponent( response.url() ).includes( '/transcodely/v1/completion' ) && response.request().method() === 'POST'
	);

	await page.goto( '/?lesson=e2e-lesson' );

	const iframe = page.locator( 'iframe[data-transcodely-video="' + LESSON_VIDEO_ID + '"]' );
	await expect( iframe ).toHaveCount( 1 );
	expect( await iframe.getAttribute( 'src' ) ).toMatch( new RegExp( '^' + PLAYER_ORIGIN + '/v/' + LESSON_VIDEO_ID ) );

	const response = await completion;
	expect( response.status() ).toBe( 200 );
	expect( await response.json() ).toEqual( { completed: true, marked: true, reason: 'marked' } );
	const request = response.request();
	expect( request.headers()[ 'x-wp-nonce' ] ).toBeTruthy();
	expect( JSON.parse( request.postData() ).video_id ).toBe( LESSON_VIDEO_ID );

	// Nothing secret is printed into the lesson page.
	expect( await allHtml( page ) ).not.toContain( API_KEY );

	// LifterLMS itself now says the lesson is complete (asked as the admin).
	const admin = await browser.newContext( { storageState: authFile( 'admin' ), baseURL } );
	try {
		const nonce = ( await ( await admin.request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' ) ).text() ).trim();
		const answer = await admin.request.get( '/?rest_route=/transcodely-e2e/v1/lesson-complete&user=student', { headers: { 'X-WP-Nonce': nonce } } );
		expect( answer.status() ).toBe( 200 );
		const result = await answer.json();
		expect( result.lesson_id ).toBeGreaterThan( 0 );
		expect( result.complete ).toBe( true );
	} finally {
		await admin.close();
	}
} );
