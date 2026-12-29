// What a site owner does with HONeill Visitor Country Detection, from its readme: enter the MaxMind details, take them
// out again, see visitors located, look into a problem, and keep country pages out of page caches. This file is this
// plugin's own; the other specs are shared. It runs before them, so the screens they check have something on them.
//
// No MaxMind database is used, or fetched: the test site answers every download with an error, and countries come from
// Cloudflare's header, on a request that came through Cloudflare.
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { test, expect, plugin, dir, url, wp, signIn } = require( '../support/site' );

const screen = '/wp-admin/options-general.php?page=honeill-visitor-country-detection';
const rest = '/index.php?rest_route=/honeill-visitor-country-detection/v1/country';
const key = 'e2eOnly_NotARealKey_0123456789_last';

/** The headers of a visitor Cloudflare sends on: their address, then Cloudflare's own, which the server passes along. */
const visitor = ( country ) => ( { 'X-Forwarded-For': '81.2.69.160, 104.16.1.1', 'CF-IPCountry': country } );

/** The value beside a label in one of the Settings tab's two tables. */
const row = ( page, label ) => page.locator( '.honeill-vcd-status tr' ).filter( { has: page.getByRole( 'rowheader', { name: label, exact: true } ) } ).locator( 'td' );

/** What the plugin says after a form is sent. Its question about usage statistics is a notice too, so go by the words. */
const notice = ( page, kind, text ) => page.locator( '.notice-' + kind, { hasText: text } );

/** Puts a file where the database belongs, as a restore that went wrong would, and returns where that is. */
function damagedDatabase() {
	const file = wp( 'eval', 'echo honeill_vcd_db_path();' );
	fs.writeFileSync( file, 'not a database' );
	return file;
}

/**
 * Stands in for a theme that shows the visitor's country, read through the name themes have used since before 1.10.0,
 * and says whether page caches were told to leave the page alone. It also asks in its main file, while WordPress is
 * still loading plugins: too early for an answer, and no reason to fail.
 */
function siteThatReadsTheCountry() {
	fs.writeFileSync(
		path.join( dir, 'site/wp-content/plugins/zz-e2e-reader.php' ),
		`<?php
/* Plugin Name: E2E Reader */
add_filter( 'doing_it_wrong_trigger_error', function ( $trigger, $function ) {
	$GLOBALS['e2e_told'] = ! empty( $GLOBALS['e2e_told'] ) || $function === 'honeill_vcd_visitor';
	return $trigger && $function !== 'honeill_vcd_visitor';
}, 10, 2 );
$GLOBALS['e2e_early'] = apply_filters( 'honeill_visitor_country_detection_country_code', '' );
add_filter( 'honeill_vcd_help_sections', function ( $sections ) {
	$sections['developers']['html'] .= '<h3>E2E add-on</h3>';
	return $sections;
} );
add_action( 'template_redirect', function () {
	$GLOBALS['e2e_now'] = apply_filters( 'honeill_visitor_country_detection_country_code', '' );
} );
add_action( 'wp_footer', function () {
	printf( '<p id="e2e-country">early "%s"%s, now "%s"</p>', esc_html( $GLOBALS['e2e_early'] ), empty( $GLOBALS['e2e_told'] ) ? '' : ' with a notice', esc_html( $GLOBALS['e2e_now'] ) );
	echo defined( 'DONOTCACHEPAGE' ) ? '<p>e2e: not for page caches</p>' : '';
} );
`
	);
	wp( 'plugin', 'activate', 'zz-e2e-reader', '--quiet' );
}

test.beforeEach( async ( { page } ) => {
	await signIn( page, 'administrator' );
} );

test( 'switching the plugin off, or removing the licence key, deletes the database, as MaxMind\'s licence requires', async ( { page } ) => {
	wp( 'option', 'update', 'honeill_vcd_license_key', key );
	const database = damagedDatabase();
	wp( 'plugin', 'deactivate', plugin.slug );
	expect( fs.existsSync( database ), 'switched off: ' + database ).toBe( false );
	wp( 'plugin', 'activate', plugin.slug );

	damagedDatabase();
	await page.goto( screen );
	await expect( row( page, 'Licence key' ) ).toHaveText( 'Set' );
	await expect( row( page, 'Database' ) ).toContainText( 'Installed' );
	page.once( 'dialog', ( dialog ) => dialog.accept() );
	await page.getByRole( 'button', { name: 'Remove key and delete the database' } ).click();
	await expect( notice( page, 'info', 'Licence key removed. The downloaded database was deleted too' ) ).toBeVisible();

	await page.goto( screen );
	await expect( row( page, 'Licence key' ) ).toHaveText( 'Not set' );
	await expect( row( page, 'Database' ) ).toHaveText( 'Not downloaded yet' );
	expect( fs.existsSync( database ), 'key removed: ' + database ).toBe( false );
} );

test( 'without the page\'s script, removing the licence key asks on a page of its own', async ( { browser } ) => {
	wp( 'option', 'update', 'honeill_vcd_license_key', key );
	const database = damagedDatabase();
	const page = await browser.newPage( { baseURL: url, javaScriptEnabled: false } );
	await signIn( page, 'administrator' );
	for ( const answer of [ 'Cancel', 'Yes, go ahead' ] ) {
		await page.goto( screen );
		await expect( row( page, 'Licence key' ) ).toHaveText( 'Set' );
		await page.getByRole( 'button', { name: 'Remove key and delete the database' } ).click();
		await expect( page.locator( 'body' ) ).toContainText( 'Remove the licence key? The downloaded database is deleted too' );
		expect( fs.existsSync( database ), 'still there while it asks' ).toBe( true );
		await page.getByText( answer, { exact: true } ).click();
	}
	await expect( notice( page, 'info', 'Licence key removed.' ) ).toBeVisible();
	expect( fs.existsSync( database ), 'key removed: ' + database ).toBe( false );
	await page.close();
} );

test( 'the MaxMind details are kept, a failed download says why, and the licence key is never shown again', async ( { page } ) => {
	await page.goto( screen );
	await expect( row( page, 'Account ID' ) ).toHaveText( 'Not set' );
	await page.getByRole( 'button', { name: 'Save & download database' } ).click();
	expect( await page.getByLabel( 'MaxMind licence key' ).evaluate( ( field ) => field.validity.valueMissing ), 'an empty form is stopped at the licence key' ).toBe( true );
	await page.getByLabel( 'MaxMind account ID' ).fill( '123456' );
	await page.getByLabel( 'MaxMind licence key' ).fill( key );
	await page.getByRole( 'button', { name: 'Save & download database' } ).click();
	await expect( notice( page, 'error', 'MaxMind returned HTTP 503. Try again later.' ) ).toBeVisible();

	// A password a browser filled in is neither saved nor sent on, and the key stays.
	await page.getByLabel( 'MaxMind licence key' ).fill( 'Summer!2024#pass' );
	await page.getByRole( 'button', { name: 'Save & download database' } ).click();
	await expect( notice( page, 'error', 'That doesn\'t look like a MaxMind account ID and licence key' ) ).toBeVisible();

	await page.goto( screen );
	await expect( page.locator( 'body' ) ).toHaveClass( /(^| )settings_page_honeill-visitor-country-detection( |$)/ );
	await expect( page.getByLabel( 'MaxMind account ID' ) ).toHaveValue( '123456' );
	await expect( page.getByLabel( 'MaxMind licence key' ) ).toHaveValue( '' );
	await expect( page.getByLabel( 'MaxMind licence key' ) ).toHaveAttribute( 'placeholder', '••••••••' + key.slice( -4 ) );
	await expect( row( page, 'Last update failed' ) ).toContainText( 'MaxMind returned HTTP 503' );
	expect( wp( 'option', 'get', 'honeill_vcd_license_key' ) ).toBe( key );
	expect( wp( 'honeill-country', 'status' ) ).toMatch( /licence key\s+set[\s\S]+database\s+not installed[\s\S]+last error\s+MaxMind returned HTTP 503/ );

	// The screen hints at the key with its last four characters, so look for the rest of it.
	for ( const tab of [ '', '&tab=logs', '&tab=help' ] ) {
		await page.goto( screen + tab );
		expect( await page.content(), 'the page at ' + ( tab || 'the Settings tab' ) ).not.toContain( key.slice( 0, -4 ) );
	}
} );

test( 'a visitor\'s country reaches the site and its REST route, and a visitor cannot make one up', async ( { page, request, browser } ) => {
	siteThatReadsTheCountry();
	for ( const [ country, inEu ] of [ [ 'GB', false ], [ 'FR', true ] ] ) {
		const context = await browser.newContext( { baseURL: url, extraHTTPHeaders: visitor( country ) } );
		const home = await context.newPage();
		expect( ( await home.goto( '/' ) ).status() ).toBe( 200 );
		await expect( home.locator( '#e2e-country' ) ).toHaveText( `early "" with a notice, now "${ country }"` );
		await context.close();

		const response = await request.get( rest, { headers: visitor( country ) } );
		expect( await response.json() ).toEqual( { country, continent: '', in_eu: inEu } );
		expect( response.headers()[ 'cache-control' ] ).toContain( 'no-cache' );
	}
	const unknown = { country: '', continent: '', in_eu: false };
	expect( await ( await request.get( rest, { headers: { 'X-Forwarded-For': '81.2.69.160', 'CF-IPCountry': 'FR' } } ) ).json(), 'Cloudflare\'s header on a request that did not come through it' ).toEqual( unknown );
	expect( await ( await request.get( rest ) ).json(), 'a private address' ).toEqual( unknown );

	// The owner sees the same under "Check it works".
	await page.setExtraHTTPHeaders( visitor( 'FR' ) );
	await page.goto( screen );
	await expect( row( page, 'Your country' ) ).toHaveText( 'FR (from Cloudflare)' );
	await expect( row( page, 'In the EU' ) ).toHaveText( 'Yes' );
	await page.getByLabel( 'Look up any IP address' ).fill( '81.2.69.160' );
	await page.getByRole( 'button', { name: 'Look up' } ).click();
	await expect( notice( page, 'warning', 'No usable database is installed, so nothing can be looked up yet.' ) ).toBeVisible();
} );

test( 'with everything recorded, the log says what happened but not who, where or in which file, and can be copied', async ( { page, context, request } ) => {
	await page.goto( screen + '&tab=logs' );
	await page.getByLabel( 'What to record' ).selectOption( { label: 'Everything (debug, switches off after 24 hours)' } );
	await page.locator( '#honeill-vcd-log-save' ).click();
	await expect( notice( page, 'success', 'Logging level saved.' ) ).toBeVisible();

	const database = damagedDatabase();
	expect( await ( await request.get( rest, { headers: visitor( 'FR' ) } ) ).json() ).toMatchObject( { country: 'FR' } );

	await page.goto( screen + '&tab=logs' );
	await expect( page.getByLabel( 'What to record' ) ).toHaveValue( '4' );
	const lookup = page.locator( 'table.widefat tbody tr' ).filter( { hasText: 'Visitor looked up in the database.' } ).first();
	await lookup.getByText( 'Details' ).click();
	await expect( lookup.locator( 'pre' ) ).toHaveText( /^\{\s*"found": false\s*\}$/ );

	const text = await page.locator( '#honeill-vcd-log-export' ).inputValue();
	expect( text ).toMatch( /^HONeill Visitor Country Detection \d+\.\d+\.\d+, WordPress .+, PHP .+\n/ );
	expect( text ).toContain( 'Error opening database file ([redacted]).' );
	for ( const secret of [ '81.2.69.160', '"FR"', path.basename( database ), path.basename( path.dirname( database ) ), key ] ) {
		expect( text, 'the text under "Copy for support"' ).not.toContain( secret );
	}
	await context.grantPermissions( [ 'clipboard-read', 'clipboard-write' ] );
	await page.getByRole( 'button', { name: 'Copy to clipboard' } ).click();
	await expect( page.locator( '#honeill-vcd-log-copy + [role="status"]' ) ).toHaveText( 'Copied.' );
	expect( await page.evaluate( () => navigator.clipboard.readText() ) ).toBe( text );
} );

test( 'pages that read the country are kept out of page caches only while the switch on the Help tab is on', async ( { page, request } ) => {
	siteThatReadsTheCountry();
	wp( 'option', 'update', 'honeill_vcd_no_page_cache', '' );
	const box = page.getByLabel( 'Stop pages that read the country in PHP from being page-cached' );
	/** Whether a visitor's page asks not to be kept: in the header a CDN reads, and with the constant page cache plugins do. */
	const asked = async () => {
		const response = await request.get( '/', { headers: visitor( 'GB' ) } );
		return { header: ( response.headers()[ 'cache-control' ] || '' ).includes( 'no-cache' ), constant: ( await response.text() ).includes( 'e2e: not for page caches' ) };
	};
	expect( await asked() ).toEqual( { header: false, constant: false } );

	for ( const on of [ true, false ] ) {
		await page.goto( screen + '&tab=help' );
		await expect( page.locator( '#honeill-vcd-help-developers h3' ).last(), 'the heading over the switch, below what an add-on adds' ).toHaveText( 'Page caches' );
		await box.setChecked( on );
		await page.locator( '#honeill-vcd-help-developers' ).getByRole( 'button', { name: 'Save' } ).click();
		await expect( notice( page, 'success', 'Settings saved.' ) ).toBeVisible();
		await page.goto( screen + '&tab=help' );
		await expect( box ).toBeChecked( { checked: on } );
		expect( await asked(), 'the switch ' + ( on ? 'on' : 'off' ) ).toEqual( { header: on, constant: on } );
	}
} );
