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

// I.admin Period (v1.1): the list ranked by views in a Month range and in a Day range across a month edge.
test( 'View counts page: period list, Month range and Day range across a month edge', async ( { page }, testInfo ) => {
	const tag = randomBytes( 3 ).toString( 'hex' );
	const title = ( n ) => `lvc period ${ tag } ${ n }`;
	const script = `$days = array( 1 => array( '2026-11-28' => 1, '2026-11-30' => 2, '2026-12-01' => 4 ), 2 => array( '2026-12-03' => 10, '2026-12-04' => 100 ), 3 => array() );`
		+ ` foreach ( $days as $n => $rows ) { $id = wp_insert_post( array( 'post_title' => 'lvc period ${ tag } ' . $n, 'post_status' => 'publish' ) ); $tally = new LVC\\Tally(); foreach ( $rows as $day => $views ) { $tally->add( $id, LVC\\Day::from_sql( $day ), $views ); } LVC\\counts_writer()->write( $tally ); }`;
	wp( 'eval', script );
	wp( 'user', 'update', 'admin', `--user_pass=${ PASSWORD }` );

	await page.setViewportSize( { width: 1280, height: 900 } );
	await page.goto( '/wp-login.php' );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', PASSWORD );
	await page.click( '#wp-submit' );

	const search = encodeURIComponent( `lvc period ${ tag }` );
	const titles = () => page.locator( 'table.wp-list-table tbody .row-title' ).allTextContents();
	const cells = () => page.locator( 'table.wp-list-table tbody td.column-period' ).allTextContents();
	const shot = async ( name ) => {
		await page.screenshot( { path: testInfo.outputPath( name ), fullPage: true } );
		await page.screenshot( { path: `test-results/${ name }`, fullPage: true } );
	};

	await page.goto( `/wp-admin/index.php?page=lvc-views&lvc_period=month&lvc_from=2026-09&lvc_to=2026-12&s=${ search }` );
	await expect( page.locator( 'th#period' ) ).toContainText( 'Views · Sep–Dec 2026' );
	expect( await titles() ).toEqual( [ title( 2 ), title( 1 ), title( 3 ) ] );
	expect( await cells() ).toEqual( [ '110', '7', '0' ] );
	await expect( page.locator( 'th#imported' ) ).toHaveCount( 0 );
	await expect( page.locator( '.lvc-footer' ) ).toContainText( 'Views · Sep–Dec 2026 = views counted 1 Sep 2026 – ' );
	await shot( 'view-counts-month.png' );

	await page.goto( `/wp-admin/index.php?page=lvc-views&lvc_period=day&lvc_from=2026-11-28&lvc_to=2026-12-03&s=${ search }` );
	await expect( page.locator( 'th#period' ) ).toContainText( 'Views · 28 Nov – 3 Dec 2026' );
	expect( await titles() ).toEqual( [ title( 2 ), title( 1 ), title( 3 ) ] );
	expect( await cells() ).toEqual( [ '10', '7', '0' ] );
	await shot( 'view-counts-day.png' );

	await page.locator( 'ul.subsubsub a', { hasText: 'No views in' } ).click();
	await expect( page ).toHaveURL( /lvc_has=none/ );
	await expect( page ).toHaveURL( /lvc_period=day/ );

	await page.goto( `/wp-admin/index.php?page=lvc-views&lvc_period=day&lvc_from=2026-11-28&lvc_to=2026-12-03&s=${ search }` );
	await page.locator( 'a[aria-label^="Next"]' ).click();
	await expect( page ).toHaveURL( /lvc_from=2026-12-04&lvc_to=2026-12-09/ );
	await expect( page.locator( 'th#period' ) ).toContainText( 'Views · 4–9 Dec 2026' );
	await page.locator( '.lvc-units a', { hasText: 'Month' } ).click();
	await expect( page.locator( 'select#lvc-lvc_from' ) ).toHaveValue( '2026-12' );
	await expect( page.locator( 'select#lvc-lvc_from option:checked' ) ).toHaveText( 'December 2026' );
	await page.locator( 'select#lvc-lvc_from' ).selectOption( '2026-09' );
	await page.locator( 'select#lvc-lvc_to' ).selectOption( '2026-12' );
	await page.locator( '.lvc-range button' ).click();
	await expect( page ).toHaveURL( /lvc_period=month.*lvc_from=2026-09.*lvc_to=2026-12/ );
	await expect( page.locator( '.lvc-footer' ) ).toContainText( 'Views · Sep–Dec 2026 = views counted 1 Sep 2026 – ' );
	await expect( page.locator( '.lvc-footer' ) ).toContainText( ' time.' );
	await page.locator( '.lvc-units a', { hasText: 'Year' } ).click();
	await expect( page.locator( 'select#lvc-lvc_to' ) ).toHaveValue( '2026' );
	await expect( page.locator( '.lvc-footer' ) ).toContainText( 'Views · 2026 = views counted 1 Jan 2026 – ' );
	await shot( 'view-counts-year.png' );
	await page.locator( '.lvc-units a', { hasText: 'All time' } ).click();
	await expect( page.locator( 'th#imported' ) ).toHaveCount( 1 );
} );

// I.history: open History from a Month-period list, change tab and range, go Back: the list is as it was left.
test( 'History page: greyed pre-history rows, tabs, 366-day cap, Back restores the list range', async ( { page }, testInfo ) => {
	const tag = randomBytes( 3 ).toString( 'hex' );
	const title = `lvc history ${ tag }`;
	wp( 'eval', `$id = wp_insert_post( array( 'post_title' => '${ title }', 'post_status' => 'publish' ) ); $tally = new LVC\\Tally(); foreach ( array( '2026-11-28' => 4, '2026-12-01' => 10, '2026-12-03' => 1 ) as $day => $views ) { $tally->add( $id, LVC\\Day::from_sql( $day ), $views ); } LVC\\counts_writer()->write( $tally ); global $wpdb; $wpdb->query( $wpdb->prepare( 'UPDATE ' . LVC\\schema()->table() . ' SET initial_value = %d WHERE post_id = %d', 120, $id ) );` );
	wp( 'user', 'update', 'admin', `--user_pass=${ PASSWORD }` );

	await page.setViewportSize( { width: 1280, height: 1000 } );
	await page.goto( '/wp-login.php' );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', PASSWORD );
	await page.click( '#wp-submit' );
	const shot = async ( name ) => {
		await page.screenshot( { path: testInfo.outputPath( name ), fullPage: true } );
		await page.screenshot( { path: `test-results/${ name }`, fullPage: true } );
	};
	const listUrl = `lvc_period=month&lvc_from=2026-09&lvc_to=2026-12&lvc_has=with&s=${ encodeURIComponent( tag ) }`;

	await page.goto( `/wp-admin/index.php?page=lvc-views&${ listUrl }` );
	const row = page.locator( 'table.wp-list-table tbody tr', { hasText: title } );
	await row.hover();
	await row.getByRole( 'link', { name: 'History', exact: true } ).click();

	await expect( page ).toHaveURL( /lvc_view=monthly&lvc_from=2026-09&lvc_to=2026-12/ );
	await expect( page.locator( 'h1' ) ).toHaveText( title );
	await expect( page.locator( 'a.nav-tab-active' ) ).toHaveText( 'Monthly' );
	await expect( page.locator( 'table.lvc-history tbody tr' ) ).toHaveCount( 4 );
	await expect( page.locator( '.lvc-hist-total' ) ).toContainText( '135 total views = 120 imported + 15 counted' );
	await shot( 'history-monthly.png' );

	await page.locator( 'a.nav-tab', { hasText: 'Daily' } ).click();
	await expect( page.locator( 'a.nav-tab-active' ) ).toHaveText( 'Daily' );
	await page.fill( '#lvc-lvc_from', '2026-11-20' );
	await page.fill( '#lvc-lvc_to', '2026-12-05' );
	await page.locator( '.lvc-range button' ).click();
	await expect( page.locator( 'table.lvc-history tbody tr' ) ).toHaveCount( 16 );
	const grey = page.locator( 'table.lvc-history tr.lvc-nohistory' );
	expect( await grey.count() ).toBeGreaterThan( 0 );
	await expect( grey.first().locator( 'td' ) ).toHaveText( 'no history' );
	await expect( page.locator( 'table.lvc-history tbody tr', { hasText: 'Tue 1 Dec 2026' } ) ).toContainText( '10' );
	await shot( 'history-daily.png' );

	await page.goto( page.url().replace( /lvc_from=[^&]*&lvc_to=[^&]*/, 'lvc_from=2025-01-01&lvc_to=2026-12-05' ) );
	await expect( page.locator( '.lvc-cap' ) ).toContainText( '366 days' );
	await expect( page.locator( 'table.lvc-history tbody tr' ) ).toHaveCount( 366 );
	await shot( 'history-capped.png' );

	await page.locator( 'a.nav-tab', { hasText: 'Yearly' } ).click();
	await expect( page.locator( 'a.nav-tab-active' ) ).toHaveText( 'Yearly' );
	await page.locator( 'a.lvc-back' ).click();

	await expect( page.locator( 'h1' ) ).toHaveText( 'View counts' );
	await expect( page ).toHaveURL( /lvc_period=month/ );
	await expect( page ).toHaveURL( /lvc_from=2026-09&lvc_to=2026-12/ );
	await expect( page ).toHaveURL( /lvc_has=with/ );
	await expect( page.locator( 'select#lvc-lvc_from' ) ).toHaveValue( '2026-09' );
	await expect( page.locator( 'select#lvc-lvc_to' ) ).toHaveValue( '2026-12' );
	await expect( page.locator( 'th#period' ) ).toContainText( 'Views · Sep–Dec 2026' );
	await expect( page.locator( 'table.wp-list-table tbody .row-title' ) ).toHaveText( [ title ] );
} );
