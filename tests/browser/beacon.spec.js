// Acceptance 9 / V18 / V1: the beacon on a page served from a full-page cache (Cache Enabler).
const { test, expect } = require( '@playwright/test' );
const { execFileSync } = require( 'node:child_process' );
const path = require( 'node:path' );

const ROOT = path.resolve( __dirname, '../..' );
// A normal desktop browser: HeadlessChrome would match the bot pattern and never count (V7).
const BROWSER_UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
// Playwright sets navigator.webdriver; a real visitor does not.
const NOT_WEBDRIVER = () => Object.defineProperty( Navigator.prototype, 'webdriver', { get: () => false } );

function compose( ...args ) {
	return execFileSync( 'docker', [ 'compose', '--profile', 'browser', ...args ], { cwd: ROOT, encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } ).trim();
}

function sql( query ) {
	return compose( 'exec', '-T', 'mysql', 'mysql', '-uroot', '-proot', '-N', '-B', 'wordpress_e2e', '-e', query );
}

function views( postId ) {
	return Number( sql( `SELECT COALESCE(SUM(views), 0) FROM wp_lite_view_counts WHERE post_id = ${ postId }` ) || 0 );
}

/** Published posts, created in one wp-cli run; returns [{ id, url }]. */
function createPosts( count ) {
	const script = `for ( $i = 0; $i < ${ count }; $i++ ) { $id = wp_insert_post( array( 'post_title' => 'lvc e2e ' . uniqid(), 'post_status' => 'publish' ) ); echo $id, ' ', get_permalink( $id ), "\\n"; }`;
	return compose( 'run', '--rm', '-T', 'wpcli', 'wp', 'eval', script )
		.split( '\n' )
		.filter( ( line ) => /^\d+ http/.test( line ) )
		.map( ( line ) => {
			const [ id, url ] = line.split( ' ' );
			return { id: Number( id ), url };
		} );
}

/** Load the page once anonymously so the next load comes from the page cache. */
async function warmCache( request, url ) {
	const headers = { 'User-Agent': BROWSER_UA, Accept: 'text/html' };
	await request.get( url, { headers } );
	const cached = await request.get( url, { headers } );
	expect( cached.headers()[ 'x-cache-handler' ] ).toBe( 'cache-enabler-engine' );
}

function beaconRequests( context, postId ) {
	const seen = [];
	context.on( 'request', ( req ) => {
		if ( req.method() === 'POST' && req.url().endsWith( `/wp-json/lvc/v1/views/${ postId }` ) ) {
			seen.push( req );
		}
	} );
	return seen;
}

async function openCached( page, url ) {
	const response = await page.goto( url );
	expect( response.headers()[ 'x-cache-handler' ], 'page must come from the page cache' ).toBe( 'cache-enabler-engine' );
	const html = await response.text();
	expect( html ).toContain( 'Cache Enabler by KeyCDN' );
	expect( html ).toContain( 'id="lvc-beacon"' );
}

async function settle( page ) {
	await page.waitForLoadState( 'networkidle' );
	await page.waitForTimeout( 300 );
}

let posts;

test.beforeAll( () => {
	posts = createPosts( 4 );
	expect( posts ).toHaveLength( 4 );
} );

test( 'fires once per tab on a cached page; a new tab fires again', async ( { browser, request } ) => {
	const { id, url } = posts[ 0 ];
	await warmCache( request, url );

	const context = await browser.newContext( { userAgent: BROWSER_UA } );
	await context.addInitScript( NOT_WEBDRIVER );
	const sent = beaconRequests( context, id );

	const tab = await context.newPage();
	const first = tab.waitForResponse( ( r ) => r.url().endsWith( `/views/${ id }` ) && r.request().method() === 'POST' );
	await openCached( tab, url );
	expect( ( await first ).status() ).toBe( 204 );
	await settle( tab );
	expect( sent ).toHaveLength( 1 );
	expect( views( id ) ).toBe( 1 );

	await tab.reload();
	await settle( tab );
	await openCached( tab, url );
	await settle( tab );
	expect( sent, 'reload and revisit in the same tab send nothing' ).toHaveLength( 1 );
	expect( views( id ) ).toBe( 1 );

	const other = await context.newPage();
	await openCached( other, url );
	await settle( other );
	expect( sent, 'a new tab counts again' ).toHaveLength( 2 );
	expect( views( id ) ).toBe( 2 );

	await context.close();
} );

test( 'navigator.webdriver sends nothing', async ( { browser, request } ) => {
	const { id, url } = posts[ 1 ];
	await warmCache( request, url );

	const context = await browser.newContext( { userAgent: BROWSER_UA } );
	const sent = beaconRequests( context, id );
	const page = await context.newPage();
	await openCached( page, url );
	await settle( page );

	expect( await page.evaluate( () => navigator.webdriver ) ).toBe( true );
	expect( sent ).toHaveLength( 0 );
	expect( views( id ) ).toBe( 0 );
	await context.close();
} );

// V1 (B1): sendBeacon carries same-origin cookies by browser design; the fetch fallback sends none.
// Neither path gets a cookie back.
for ( const [ name, index, init, sendsCookie ] of [
	[ 'sendBeacon', 2, () => {}, true ],
	[ 'fetch fallback', 3, () => { delete Navigator.prototype.sendBeacon; }, false ],
] ) {
	test( `cookies: ${ name }`, async ( { browser, request } ) => {
		const { id, url } = posts[ index ];
		await warmCache( request, url );

		const context = await browser.newContext( { userAgent: BROWSER_UA } );
		await context.addCookies( [ { name: 'lvc_probe', value: '1', url: 'http://localhost:8089/' } ] );
		await context.addInitScript( NOT_WEBDRIVER );
		await context.addInitScript( init );
		const sent = beaconRequests( context, id );
		const page = await context.newPage();
		const response = page.waitForResponse( ( r ) => r.url().endsWith( `/views/${ id }` ) && r.request().method() === 'POST' );
		await openCached( page, url );
		const answer = await response;
		await settle( page );

		expect( sent ).toHaveLength( 1 );
		const cookie = ( await sent[ 0 ].allHeaders() ).cookie;
		if ( sendsCookie ) {
			expect( cookie ).toBe( 'lvc_probe=1' );
		} else {
			expect( cookie ).toBeUndefined();
		}
		expect( answer.status() ).toBe( 204 );
		expect( ( await answer.allHeaders() )[ 'set-cookie' ] ).toBeUndefined();
		expect( views( id ) ).toBe( 1 );
		await context.close();
	} );
}
