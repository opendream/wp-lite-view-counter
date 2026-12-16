// Browser tests (C17): run with `composer test:browser`, which starts the e2e site first.
const { defineConfig } = require( '@playwright/test' );

module.exports = defineConfig( {
	testDir: 'tests/browser',
	workers: 1,
	retries: 0,
	reporter: 'list',
	use: {
		baseURL: 'http://localhost:8089',
		browserName: 'chromium',
	},
} );
