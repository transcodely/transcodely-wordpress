/**
 * The block editor: the Transcodely video block, its picker, its settings panel and the
 * browser-direct upload (assets/js/upload.js).
 */
'use strict';

const { test, expect } = require( '@playwright/test' );
const { API_KEY, LESSON_VIDEO_ID, authFile, resetStandIn, standIn, allHtml, fakeStorage } = require( '../helpers' );

test.use( { storageState: authFile( 'admin' ) } );

/**
 * Open a new post with one Transcodely video block, and return the block's locator in
 * whichever document holds the canvas (an iframe in recent editors, the page otherwise).
 */
async function newPostWithBlock( page ) {
	await page.goto( '/wp-admin/post-new.php' );
	await page.waitForFunction(
		() => window.wp && wp.blocks && wp.data && wp.blocks.getBlockType( 'transcodely/video' ) && wp.data.select( 'core/block-editor' )
	);
	await page.evaluate( () => {
		try {
			wp.data.dispatch( 'core/preferences' ).set( 'core/edit-post', 'welcomeGuide', false );
		} catch ( e ) {
			// Older editors keep this preference elsewhere; the guide does not block the test.
		}
		wp.data.dispatch( 'core/block-editor' ).insertBlocks( wp.blocks.createBlock( 'transcodely/video' ) );
		try {
			// Show the block's settings panel (the sidebar can start closed).
			( wp.data.dispatch( 'core/editor' ).openGeneralSidebar || wp.data.dispatch( 'core/edit-post' ).openGeneralSidebar )( 'edit-post/block' );
		} catch ( e ) {
			// The panel assertions below report it if the sidebar stays closed.
		}
	} );
	await page.locator( 'iframe[name="editor-canvas"], .editor-styles-wrapper' ).first().waitFor();
	const iframed = ( await page.locator( 'iframe[name="editor-canvas"]' ).count() ) > 0;
	const canvas = iframed ? page.frameLocator( 'iframe[name="editor-canvas"]' ) : page;
	const block = canvas.locator( '.wp-block-transcodely-video' ).first();
	await expect( block ).toBeVisible();
	return block;
}

/**
 * The block's file input (hidden behind the "Upload to Transcodely" button). After a
 * successful upload the block switches to its preview, which shows the new video id.
 */
function fileInput( block ) {
	return block.locator( 'input[type="file"][id^="transcodely-upload-"]' );
}

function video( name ) {
	return { name, mimeType: 'video/mp4', buffer: Buffer.alloc( 4096, 7 ) };
}

test( 'the picker lists the app videos and picking one fills the block', async ( { page } ) => {
	const block = await newPostWithBlock( page );
	await resetStandIn( page );

	const item = block.getByRole( 'button', { name: /E2E lesson video/ } );
	await expect( item ).toBeVisible();
	await expect( block.getByRole( 'button', { name: /E2E second video/ } ) ).toBeVisible();
	await item.click();

	await expect( block.getByText( LESSON_VIDEO_ID ) ).toBeVisible();
	const inspector = page.locator( '.block-editor-block-inspector' );
	await expect( inspector.getByLabel( 'Video id', { exact: true } ) ).toHaveValue( LESSON_VIDEO_ID );

	// The settings panel: who can watch.
	const access = inspector.getByLabel( 'Access', { exact: true } );
	await expect( access ).toBeVisible();
	await access.selectOption( 'logged_in' );
	const attrs = await page.evaluate( () => wp.data.select( 'core/block-editor' ).getBlocks()[ 0 ].attributes );
	expect( attrs.videoId ).toBe( LESSON_VIDEO_ID );
	expect( attrs.access ).toBe( 'logged_in' );

	// The API key never reaches the editor.
	expect( await allHtml( page ) ).not.toContain( API_KEY );
} );

test( 'upload sends the file straight to storage and fills the block', async ( { page } ) => {
	const puts = await fakeStorage( page );
	const block = await newPostWithBlock( page );
	await resetStandIn( page );

	await fileInput( block ).setInputFiles( video( 'lesson-two.mp4' ) );

	await expect( block.getByText( 'vid_e2eupload00001' ) ).toBeVisible();

	expect( puts ).toHaveLength( 1 );
	expect( puts[ 0 ].method ).toBe( 'PUT' );
	expect( puts[ 0 ].url ).toBe( 'https://storage.transcodely.test/put/vid_e2eupload00001' );
	expect( puts[ 0 ].contentType ).toBe( 'video/mp4' );

	const state = await standIn( page );
	const creates = state.calls.filter( ( c ) => c.rpc === 'VideoService/CreateUpload' );
	expect( creates ).toHaveLength( 1 );
	expect( creates[ 0 ].idempotency_key ).toMatch( /^wpup_[0-9a-f]{40}$/ );
	expect( creates[ 0 ].title ).toBe( 'lesson-two' );
	expect( state.calls.filter( ( c ) => c.rpc === 'VideoService/CompleteUpload' ) ).toHaveLength( 1 );
	expect( state.created ).toBe( 1 );
} );

test( 'a lost create answer is retried with the same key and leaves one video', async ( { page } ) => {
	await fakeStorage( page );
	const block = await newPostWithBlock( page );
	await resetStandIn( page, 'stored' );

	// The stand-in creates the video, then loses its answer once.
	await fileInput( block ).setInputFiles( video( 'flaky-lesson.mp4' ) );
	await expect( block.getByText( 'vid_e2eupload00001' ) ).toBeVisible();

	const state = await standIn( page );
	const creates = state.calls.filter( ( c ) => c.rpc === 'VideoService/CreateUpload' );
	expect( creates ).toHaveLength( 2 );
	expect( creates[ 1 ].idempotency_key ).toBe( creates[ 0 ].idempotency_key );
	expect( state.created ).toBe( 1 );
} );

test( 'against an API that does not replay answers, a lost create still finishes the upload', async ( { page } ) => {
	await fakeStorage( page );
	const block = await newPostWithBlock( page );
	await resetStandIn( page, 'gate' );

	await fileInput( block ).setInputFiles( video( 'flaky-again.mp4' ) );
	await expect( block.getByText( 'vid_e2eupload00002' ) ).toBeVisible();

	// The first video stays behind in "uploading": the API refused to replay its answer and
	// the site never received its upload address. The browser started over with a new key.
	const state = await standIn( page );
	const creates = state.calls.filter( ( c ) => c.rpc === 'VideoService/CreateUpload' );
	expect( creates ).toHaveLength( 3 );
	expect( creates[ 1 ].idempotency_key ).toBe( creates[ 0 ].idempotency_key );
	expect( creates[ 2 ].idempotency_key ).not.toBe( creates[ 0 ].idempotency_key );
	expect( state.created ).toBe( 2 );
} );
