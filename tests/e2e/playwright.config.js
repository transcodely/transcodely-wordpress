/**
 * Browser tests against a wp-env site (see .wp-env.json and tests/e2e/README.md).
 * The Transcodely API is answered inside WordPress by tests/e2e/mu-plugin; the player and
 * storage hosts are answered by page.route() in the specs. No request leaves the machine.
 */
'use strict';

const path = require( 'node:path' );
const { defineConfig, devices } = require( '@playwright/test' );

const baseURL = process.env.WP_BASE_URL || 'http://localhost:' + ( process.env.WP_ENV_PORT || '8888' );

module.exports = defineConfig( {
	testDir: path.join( __dirname, 'specs' ),
	globalSetup: require.resolve( './global-setup.js' ),
	// The API stand-in keeps one shared state: run the specs one at a time.
	workers: 1,
	fullyParallel: false,
	retries: 0,
	timeout: 60000,
	expect: { timeout: 15000 },
	forbidOnly: !! process.env.CI,
	reporter: process.env.CI ? [ [ 'list' ], [ 'html', { open: 'never', outputFolder: path.join( __dirname, '../../playwright-report' ) } ] ] : 'list',
	outputDir: path.join( __dirname, '../../test-results' ),
	use: {
		baseURL,
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
	projects: [ { name: 'chromium', use: { ...devices[ 'Desktop Chrome' ], baseURL } } ],
} );
