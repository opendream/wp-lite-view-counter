// I.admin: Dashboard > View counts as the e2e admin.
const { test, expect } = require( '@playwright/test' );
const { execFileSync } = require( 'node:child_process' );
const { randomBytes } = require( 'node:crypto' );
const path = require( 'node:path' );

const ROOT = path.resolve( __dirname, '../..' );
const PASSWORD = randomBytes( 12 ).toString( 'hex' );

function compose( ...args ) {
	return execFileSync( 'docker', [ 'compose', '--profile', 'browser', ...args ], { cwd: ROOT, encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } ).trim();
}

function wp( ...args ) {
	return compose( 'run', '--rm', '-T', 'wpcli', 'wp', ...args );
}

function seedPosts() {
	const tag = randomBytes( 3 ).toString( 'hex' );
	const script = `foreach ( array( 5, 40, 0 ) as $n ) { $id = wp_insert_post( array( 'post_title' => 'lvc admin ${ tag } ' . $n, 'post_status' => 'publish' ) ); if ( $n ) { global $wpdb; $wpdb->query( $wpdb->prepare( 'INSERT INTO ' . LVC\\schema()->table() . ' (post_id, views) VALUES (%d, %d)', $id, $n ) ); } }`;
	wp( 'eval', script );
	return { tag, low: `lvc admin ${ tag } 5`, high: `lvc admin ${ tag } 40`, none: `lvc admin ${ tag } 0` };
}

test( 'View counts page: sort by Total, filter, screenshot', async ( { page }, testInfo ) => {
	const posts = seedPosts();
	wp( 'user', 'update', 'admin', `--user_pass=${ PASSWORD }` );

	await page.goto( '/wp-login.php' );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', PASSWORD );
	await page.click( '#wp-submit' );

	await page.goto( '/wp-admin/index.php?page=lvc-views&s=' + encodeURIComponent( `lvc admin ${ posts.tag }` ) );
	await expect( page.locator( 'h1' ) ).toHaveText( 'View counts' );
	const titles = () => page.locator( 'table.wp-list-table tbody .row-title' ).allTextContents();
	expect( await titles() ).toEqual( [ posts.high, posts.low, posts.none ] );

	await page.locator( 'th#total a' ).click();
	await expect( page ).toHaveURL( /orderby=total&order=asc/ );
	expect( await titles() ).toEqual( [ posts.none, posts.low, posts.high ] );

	await page.locator( 'ul.subsubsub a', { hasText: 'No views yet' } ).click();
	await expect( page ).toHaveURL( /lvc_has=none/ );
	await page.fill( '#lvc-search', posts.tag );
	await page.locator( 'p.search-box input[type=submit]' ).click();
	expect( await titles() ).toEqual( [ posts.none ] );

	await page.screenshot( { path: testInfo.outputPath( 'view-counts.png' ), fullPage: true } );
	await page.screenshot( { path: 'test-results/view-counts.png', fullPage: true } );
} );

test( 'View counts page: search from page 2 returns to page 1, one toggle button per row', async ( { page } ) => {
	const tag = randomBytes( 3 ).toString( 'hex' );
	wp( 'eval', `for ( $i = 1; $i <= 22; $i++ ) { wp_insert_post( array( 'post_title' => 'lvc page ${ tag } ' . $i, 'post_status' => 'publish' ) ); }` );
	wp( 'user', 'update', 'admin', `--user_pass=${ PASSWORD }` );

	await page.goto( '/wp-login.php' );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', PASSWORD );
	await page.click( '#wp-submit' );

	await page.goto( '/wp-admin/index.php?page=lvc-views&paged=2&s=' + encodeURIComponent( `lvc page ${ tag }` ) );
	await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( 2 );
	await expect( page.locator( 'table.wp-list-table tbody .toggle-row' ) ).toHaveCount( 2 );

	await page.fill( '#lvc-search', `lvc page ${ tag } 1` );
	await page.locator( 'p.search-box input[type=submit]' ).click();
	await expect( page ).not.toHaveURL( /paged=/ );
	await expect( page.locator( 'table.wp-list-table tbody tr' ) ).not.toHaveCount( 0 );

	await page.goto( '/wp-admin/index.php?page=lvc-views&s=' + encodeURIComponent( `lvc page ${ tag }` ) );
	await page.fill( '#current-page-selector', '2' );
	await page.press( '#current-page-selector', 'Enter' );
	await expect( page ).toHaveURL( /paged=2/ );
	await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( 2 );
} );
