// I.clicks_admin: Dashboard > Downloads & links as the e2e admin.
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

// Three targets under a unique host tag: two links and one file, clicked on 30 Nov and 1 Dec 2026.
function seedTargets() {
	const tag = randomBytes( 3 ).toString( 'hex' );
	const script = `global $wpdb; $s = LVC\\schema(); $rows = array(
		array( 'https://top-${ tag }.example/read/more', 2, array( '2026-11-30' => 30, '2026-12-01' => 12 ) ),
		array( 'https://low-${ tag }.example/', 2, array( '2026-12-01' => 3 ) ),
		array( home_url( '/wp-content/uploads/2026/12/lvc-${ tag }.pdf' ), 1, array( '2026-11-30' => 9 ) ),
	);
	foreach ( $rows as $row ) {
		$hash = md5( $row[0], true );
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . $s->targets_table() . ' (target, kind, url, clicks) VALUES (%s, %d, %s, %d)', $hash, $row[1], $row[0], array_sum( $row[2] ) ) );
		foreach ( $row[2] as $day => $n ) {
			$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . $s->click_days_table() . ' (target, post_id, day, clicks) VALUES (%s, 0, %s, %d)', $hash, $day, $n ) );
			$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . $s->click_months_table() . ' (target, post_id, month, clicks) VALUES (%s, 0, %s, %d) ON DUPLICATE KEY UPDATE clicks = clicks + VALUES(clicks)', $hash, substr( $day, 0, 7 ) . '-01', $n ) );
		}
	}`;
	wp( 'eval', script );
	return { tag, top: `top-${ tag }.example/read/more`, low: `low-${ tag }.example/`, file: `lvc-${ tag }.pdf` };
}

async function login( page ) {
	wp( 'user', 'update', 'admin', `--user_pass=${ PASSWORD }` );
	await page.goto( '/wp-login.php' );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', PASSWORD );
	await page.click( '#wp-submit' );
}

test( 'Downloads & links page: sort, kind filter, period range, screenshot', async ( { page }, testInfo ) => {
	const targets = seedTargets();
	await login( page );

	await page.goto( '/wp-admin/index.php?page=lvc-clicks&s=' + encodeURIComponent( targets.tag ) );
	await expect( page.locator( 'h1' ) ).toHaveText( 'Downloads & links' );
	const names = () => page.locator( 'table.wp-list-table tbody .row-title' ).allTextContents();
	expect( await names() ).toEqual( [ targets.top, targets.file, targets.low ] );

	await page.locator( 'th#clicks a' ).click();
	await expect( page ).toHaveURL( /orderby=clicks&order=asc/ );
	expect( await names() ).toEqual( [ targets.low, targets.file, targets.top ] );

	await page.locator( 'ul.subsubsub a', { hasText: 'Links' } ).click();
	await expect( page ).toHaveURL( /lvc_kind=link/ );
	await page.fill( '#lvc-search', targets.tag );
	await page.locator( 'p.search-box input[type=submit]' ).click();
	// A kind link keeps the period only, like the View counts filter links: the sort is back to clicks, most first.
	expect( await names() ).toEqual( [ targets.top, targets.low ] );

	await page.goto( `/wp-admin/index.php?page=lvc-clicks&lvc_period=day&lvc_from=2026-11-30&lvc_to=2026-12-01&s=${ encodeURIComponent( targets.tag ) }` );
	await expect( page.locator( 'th#period' ) ).toContainText( '30 Nov – 1 Dec 2026' );
	expect( await names() ).toEqual( [ targets.top, targets.file, targets.low ] );
	await expect( page.locator( 'table.wp-list-table tbody tr' ).first().locator( 'td.column-period' ) ).toHaveText( '42' );

	await page.screenshot( { path: testInfo.outputPath( 'downloads-links.png' ), fullPage: true } );
	await page.screenshot( { path: 'test-results/downloads-links.png', fullPage: true } );
} );
