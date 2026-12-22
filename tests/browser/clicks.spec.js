// T24 / V35: the click script on a page served from a full-page cache (Cache Enabler), against the direct backend.
const { test, expect } = require( '@playwright/test' );
const { execFileSync } = require( 'node:child_process' );
const path = require( 'node:path' );

const ROOT = path.resolve( __dirname, '../..' );
// A normal desktop browser: HeadlessChrome would match the bot pattern and never count (V7).
const BROWSER_UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
// Playwright sets navigator.webdriver; a real visitor does not.
const NOT_WEBDRIVER = () => Object.defineProperty( Navigator.prototype, 'webdriver', { get: () => false } );
const CLICK_ENDPOINT = '/wp-json/lvc/v1/clicks';

function compose( ...args ) {
	return execFileSync( 'docker', [ 'compose', '--profile', 'browser', ...args ], { cwd: ROOT, encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } ).trim();
}

function sql( query ) {
	return compose( 'exec', '-T', 'mysql', 'mysql', '-uroot', '-proot', '-N', '-B', 'wordpress_e2e', '-e', query );
}

/** [kind, url, post_id, clicks] rows of the click tables for the targets whose URL contains `needle`. */
function clickRows( needle ) {
	const out = sql(
		'SELECT t.kind, t.url, d.post_id, d.clicks FROM wp_lite_view_counts_targets t JOIN wp_lite_view_counts_click_days d ON d.target = t.target '
		+ `WHERE t.url LIKE '%${ needle }%' ORDER BY t.url`
	);
	return out ? out.split( '\n' ).map( ( line ) => line.split( '\t' ) ) : [];
}

/** Creates a PDF in uploads and a published post linking to it and to two external pages; returns the details. */
function createFixture() {
	const tag = Date.now().toString( 36 );
	const script = `
		$up = wp_upload_dir();
		wp_mkdir_p( $up['path'] );
		file_put_contents( $up['path'] . '/lvc-e2e-${ tag }.pdf', "%PDF-1.4\\n" );
		$pdf = $up['url'] . '/lvc-e2e-${ tag }.pdf';
		$content = '<p><a id="pdf" href="' . $pdf . '">pdf</a> <a id="one" href="http://ext-one-${ tag }.example.test/page?x=1&amp;y=2">one</a> <a id="two" href="http://ext-two-${ tag }.example.test/page">two</a></p>';
		$id = wp_insert_post( array( 'post_title' => 'lvc clicks ${ tag }', 'post_status' => 'publish', 'post_content' => $content ) );
		echo $id, ' ', get_permalink( $id ), ' ', $pdf, "\\n";`;
	const line = compose( 'run', '--rm', '-T', 'wpcli', 'wp', 'eval', script ).split( '\n' ).find( ( l ) => /^\d+ http/.test( l ) );
	const [ id, url, pdf ] = line.split( ' ' );
	return { id: Number( id ), url, pdf, tag };
}

async function warmCache( request, url ) {
	const headers = { 'User-Agent': BROWSER_UA, Accept: 'text/html' };
	await request.get( url, { headers } );
	const cached = await request.get( url, { headers } );
	expect( cached.headers()[ 'x-cache-handler' ] ).toBe( 'cache-enabler-engine' );
}

let fx;

test.beforeAll( () => {
	fx = createFixture();
} );

test( 'file, link and middle clicks count once per tab from a cached page without blocking navigation', async ( { browser, request } ) => {
	await warmCache( request, fx.url );

	const context = await browser.newContext( { userAgent: BROWSER_UA } );
	await context.addInitScript( NOT_WEBDRIVER );
	// External hosts never leave the machine; the PDF is answered as a download so the page stays put.
	await context.route( /ext-(one|two)-.*\.example\.test/, ( route ) => route.fulfill( { status: 200, contentType: 'text/html', body: '<title>external</title>' } ) );
	await context.route( /lvc-e2e-.*\.pdf/, ( route ) => route.fulfill( { status: 200, headers: { 'content-type': 'application/pdf', 'content-disposition': 'attachment; filename=x.pdf' }, body: '%PDF-1.4' } ) );

	const sent = [];
	context.on( 'request', ( req ) => {
		if ( req.method() === 'POST' && req.url().endsWith( CLICK_ENDPOINT ) ) {
			sent.push( req );
		}
	} );
	const answered = ( href ) => ( r ) => r.url().endsWith( CLICK_ENDPOINT ) && r.request().method() === 'POST' && r.request().postData().includes( encodeURIComponent( href ) );

	const page = await context.newPage();
	const response = await page.goto( fx.url );
	expect( response.headers()[ 'x-cache-handler' ], 'page must come from the page cache' ).toBe( 'cache-enabler-engine' );
	expect( await response.text() ).toContain( 'id="lvc-clicks"' );

	// File click: one POST, 204, and a second click in the same tab sends nothing.
	const pdfAnswer = context.waitForEvent( 'response', answered( fx.pdf ) );
	await page.click( '#pdf' );
	const pdfResponse = await pdfAnswer;
	expect( pdfResponse.status() ).toBe( 204 );
	expect( await pdfResponse.text() ).toBe( '' );
	expect( ( await pdfResponse.allHeaders() )[ 'set-cookie' ] ).toBeUndefined();
	expect( sent[ 0 ].postData() ).toBe( `u=${ encodeURIComponent( fx.pdf ) }&p=${ fx.id }` );
	await page.click( '#pdf' );
	await page.waitForTimeout( 400 );
	expect( sent ).toHaveLength( 1 );

	// Link click: the navigation happens and the beacon still arrives.
	const oneHref = `http://ext-one-${ fx.tag }.example.test/page?x=1&y=2`;
	// The page is gone before its answer arrives, so the browser reports no response: assert the request and the row.
	await page.click( '#one' );
	await page.waitForURL( /ext-one-/ );
	await expect.poll( () => sent.length ).toBe( 2 );
	expect( sent[ 1 ].postData() ).toBe( `u=${ encodeURIComponent( oneHref ) }&p=${ fx.id }` );
	await expect.poll( () => clickRows( `ext-one-${ fx.tag }` ).length ).toBe( 1 );

	// Back to the cached page: the same link in the same tab sends nothing (sessionStorage).
	await page.goBack();
	await page.waitForSelector( '#one' );
	await page.click( '#one' );
	await page.waitForURL( /ext-one-/ );
	await page.waitForTimeout( 400 );
	expect( sent, 'a repeat click on the same target in the same tab is not sent' ).toHaveLength( 2 );
	await page.goBack();
	await page.waitForSelector( '#two' );

	// Middle click (auxclick) counts and opens a new tab.
	const twoHref = `http://ext-two-${ fx.tag }.example.test/page`;
	const twoAnswer = context.waitForEvent( 'response', answered( twoHref ) );
	const popup = context.waitForEvent( 'page' );
	await page.click( '#two', { button: 'middle' } );
	expect( ( await twoAnswer ).status() ).toBe( 204 );
	await ( await popup ).close();
	expect( sent ).toHaveLength( 3 );

	// Rows: kind 1 file (query-less URL), kind 2 links, each from this post (direct backend: written at once).
	expect( clickRows( `lvc-e2e-${ fx.tag }.pdf` ) ).toEqual( [ [ '1', fx.pdf, String( fx.id ), '1' ] ] );
	expect( clickRows( `ext-one-${ fx.tag }` ) ).toEqual( [ [ '2', oneHref, String( fx.id ), '1' ] ] );
	expect( clickRows( `ext-two-${ fx.tag }` ) ).toEqual( [ [ '2', twoHref, String( fx.id ), '1' ] ] );

	await context.close();
} );

test( 'navigator.webdriver sends nothing', async ( { browser, request } ) => {
	await warmCache( request, fx.url );
	const context = await browser.newContext( { userAgent: BROWSER_UA } );
	await context.route( /ext-(one|two)-.*\.example\.test/, ( route ) => route.fulfill( { status: 200, contentType: 'text/html', body: 'x' } ) );
	const sent = [];
	context.on( 'request', ( req ) => req.url().endsWith( CLICK_ENDPOINT ) && sent.push( req ) );

	const page = await context.newPage();
	await page.goto( fx.url );
	expect( await page.evaluate( () => navigator.webdriver ) ).toBe( true );
	await page.click( '#two' );
	await page.waitForURL( /ext-two-/ );
	await page.waitForTimeout( 400 );

	expect( sent ).toHaveLength( 0 );
	await context.close();
} );
