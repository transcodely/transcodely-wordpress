/**
 * Log in once as the admin and as the enrolled student, and keep both sessions.
 */
'use strict';

const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { chromium } = require( '@playwright/test' );

const AUTH_DIR = path.join( __dirname, '.auth' );

const USERS = [
	{ login: 'admin', password: 'password', file: 'admin.json' },
	{ login: 'student', password: 'password', file: 'student.json' },
];

module.exports = async function globalSetup( config ) {
	const baseURL = config.projects[ 0 ].use.baseURL;
	fs.mkdirSync( AUTH_DIR, { recursive: true } );
	const browser = await chromium.launch();
	try {
		for ( const user of USERS ) {
			const context = await browser.newContext( { baseURL } );
			const page = await context.newPage();
			await page.goto( '/wp-login.php' );
			await page.fill( '#user_login', user.login );
			await page.fill( '#user_pass', user.password );
			await Promise.all( [
				page.waitForURL( ( url ) => ! url.pathname.endsWith( '/wp-login.php' ) ),
				page.click( '#wp-submit' ),
			] );
			await context.storageState( { path: path.join( AUTH_DIR, user.file ) } );
			await context.close();
		}
	} finally {
		await browser.close();
	}
};

module.exports.AUTH_DIR = AUTH_DIR;
