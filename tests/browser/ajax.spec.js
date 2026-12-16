// Acceptance 8 / I.ajax: with `ajax` mode and anonymous REST blocked, counting still works behind the page cache.
// The e2e mu-plugin (tests/browser/mu-plugins/lvc-e2e.php) switches both on while option lvc_e2e_ajax is set.
const { test, expect } = require( '@playwright/test' );
const { execFileSync } = require( 'node:child_process' );
const path = require( 'node:path' );

const ROOT = path.resolve( __dirname, '../..' );
const BROWSER_UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
const NOT_WEBDRIVER = () => Object.defineProperty( Navigator.prototype, 'webdriver', { get: () => false } );

function compose( ...args ) {
	return execFileSync( 'docker', [ 'compose', '--profile', 'browser', ...args ], { cwd: ROOT, encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } ).trim();
}

function wp( ...args ) {
	return compose( 'run', '--rm', '-T', 'wpcli', 'wp', ...args );
}

function views( postId ) {
	return Number( compose( 'exec', '-T', 'mysql', 'mysql', '-uroot', '-proot', '-N', '-B', 'wordpress_e2e', '-e',
		`SELECT COALESCE(SUM(views), 0) FROM wp_lite_view_counts WHERE post_id = ${ postId }` ) || 0 );
}

const isAjaxView = ( url, id ) => url.endsWith( `/wp-admin/admin-ajax.php?action=lvc_view&id=${ id }` );

let post;

test.beforeAll( () => {
	wp( 'option', 'update', 'lvc_e2e_ajax', '1' );
	// A fresh post: pages cached earlier carry the REST URL.
	const line = wp( 'eval', `$id = wp_insert_post( array( 'post_title' => 'lvc e2e ajax ' . uniqid(), 'post_status' => 'publish' ) ); echo $id, ' ', get_permalink( $id );` );
	const [ id, url ] = line.split( '\n' ).pop().split( ' ' );
	post = { id: Number( id ), url };
	expect( post.id ).toBeGreaterThan( 0 );
} );

test.afterAll( () => {
	wp( 'option', 'delete', 'lvc_e2e_ajax' );
} );

test( 'ajax mode counts when anonymous REST is blocked', async ( { browser, request } ) => {
	const { id, url } = post;

	// The block is real: the REST endpoint refuses anonymous POSTs and counts nothing.
	const rest = await request.post( `/wp-json/lvc/v1/views/${ id }`, { headers: { 'User-Agent': BROWSER_UA } } );
	expect( rest.status() ).toBe( 401 );
	expect( views( id ) ).toBe( 0 );

	// Warm the page cache, then serve the page from it.
	const headers = { 'User-Agent': BROWSER_UA, Accept: 'text/html' };
	await request.get( url, { headers } );
	const cached = await request.get( url, { headers } );
	expect( cached.headers()[ 'x-cache-handler' ] ).toBe( 'cache-enabler-engine' );

	const context = await browser.newContext( { userAgent: BROWSER_UA } );
	await context.addInitScript( NOT_WEBDRIVER );
	const sent = [];
	context.on( 'request', ( req ) => {
		if ( req.method() === 'POST' && ( isAjaxView( req.url(), id ) || req.url().includes( '/wp-json/lvc/' ) ) ) {
			sent.push( req );
		}
	} );

	const page = await context.newPage();
	const answer = page.waitForResponse( ( r ) => isAjaxView( r.url(), id ) && r.request().method() === 'POST' );
	const response = await page.goto( url );
	expect( response.headers()[ 'x-cache-handler' ], 'page must come from the page cache' ).toBe( 'cache-enabler-engine' );
	const html = await response.text();
	expect( html ).toContain( 'id="lvc-beacon"' );
	expect( html ).not.toContain( '/wp-json/lvc/' );

	const ajax = await answer;
	expect( ajax.status() ).toBe( 204 );
	expect( await ajax.text() ).toBe( '' );
	expect( ( await ajax.allHeaders() )[ 'set-cookie' ] ).toBeUndefined();
	await page.waitForLoadState( 'networkidle' );
	await page.waitForTimeout( 300 );
	expect( sent ).toHaveLength( 1 );
	expect( isAjaxView( sent[ 0 ].url(), id ) ).toBe( true );
	expect( views( id ) ).toBe( 1 );

	await page.reload();
	await page.waitForLoadState( 'networkidle' );
	await page.waitForTimeout( 300 );
	expect( sent, 'reload in the same tab sends nothing' ).toHaveLength( 1 );
	expect( views( id ) ).toBe( 1 );

	await context.close();
} );
