#!/usr/bin/env node
/**
 * Browser end-to-end tests (Playwright, Chromium) against the site from bin/test-env.sh.
 *
 *   node tests/e2e/run.js /tmp/sc-wp            # serves on http://localhost:8899 (PORT=…)
 *
 * Plain Node with require('playwright') and a tiny runner, so no test framework is needed.
 * Test data comes from tests/e2e/seed.php. Screenshots of failed tests go to
 * tests/e2e/artifacts/ (ignored by git). HEADED=1 shows the browser, SLOWMO=ms slows it down.
 */
'use strict';

const fs = require( 'fs' );
const os = require( 'os' );
const path = require( 'path' );
const { spawn, execFileSync } = require( 'child_process' );
const { chromium } = require( 'playwright' );

const DIR = process.argv[ 2 ];
if ( ! DIR || ! fs.existsSync( path.join( DIR, 'core', 'wp-load.php' ) ) ) {
	console.error( 'usage: node tests/e2e/run.js <dir from bin/test-env.sh>' );
	process.exit( 2 );
}
const PORT = process.env.PORT || '8899';
const BASE = `http://localhost:${ PORT }`;
const ROOT = path.resolve( __dirname, '..', '..' );
const FIX = path.join( ROOT, 'tests', 'fixtures' );
const ARTIFACTS = path.join( __dirname, 'artifacts' );
const WORK = fs.mkdtempSync( path.join( os.tmpdir(), 'sc-e2e-' ) );
const SERVER_LOG = path.join( WORK, 'server.log' );

// ---------------------------------------------------------------------------
// Mini runner
// ---------------------------------------------------------------------------

const results = [];
let currentSection = '';
let activePage = null; // Screenshot target when a test fails.

function section( name ) {
	currentSection = name;
	console.log( `\n${ name }` );
}

const ONLY = process.env.ONLY ? new RegExp( process.env.ONLY, 'i' ) : null; // e.g. ONLY='knowledge base'

async function test( name, fn ) {
	if ( ONLY && ! ONLY.test( `${ currentSection } ${ name }` ) ) {
		return;
	}
	const started = Date.now();
	try {
		await fn();
		results.push( { name, ok: true } );
		console.log( `  ✓ ${ name } (${ Date.now() - started } ms)` );
	} catch ( err ) {
		results.push( { name, ok: false } );
		console.log( `  ✗ ${ name }\n      ${ String( err && err.message ? err.message : err ).split( '\n' ).join( '\n      ' ) }` );
		if ( activePage && ! activePage.isClosed() ) {
			fs.mkdirSync( ARTIFACTS, { recursive: true } );
			const file = path.join( ARTIFACTS, `${ currentSection }-${ name }`.toLowerCase().replace( /[^a-z0-9]+/g, '-' ).slice( 0, 100 ) + '.png' );
			await activePage.screenshot( { path: file, fullPage: true } ).catch( () => {} );
			console.log( `      screenshot: ${ path.relative( ROOT, file ) } (${ activePage.url() })` );
		}
	}
}

function ok( cond, msg ) {
	if ( ! cond ) {
		throw new Error( msg || 'assertion failed' );
	}
}

function eq( expected, actual, msg ) {
	ok( expected === actual, `${ msg ? msg + ': ' : '' }expected ${ JSON.stringify( expected ) }, got ${ JSON.stringify( actual ) }` );
}

// ---------------------------------------------------------------------------
// Site, server and browser
// ---------------------------------------------------------------------------

fs.writeFileSync(
	path.join( DIR, 'e2e-router.php' ),
	`<?php
$f = __DIR__ . '/core' . parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( is_dir( $f ) && is_file( rtrim( $f, '/' ) . '/index.php' ) ) {
	$f = rtrim( $f, '/' ) . '/index.php';
	$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = substr( $f, strlen( __DIR__ . '/core' ) );
	$_SERVER['SCRIPT_FILENAME'] = $f;
	chdir( dirname( $f ) );
	require $f;
	return;
}
if ( is_file( $f ) && ! str_ends_with( $f, '.php' ) ) { return false; }
if ( is_file( $f ) ) { require $f; return; }
$_SERVER['SCRIPT_NAME'] = '/index.php';
require __DIR__ . '/core/index.php';
`
);

const seed = JSON.parse( execFileSync( 'php', [ path.join( __dirname, 'seed.php' ), DIR ], { encoding: 'utf8' } ).trim().split( '\n' ).pop() );

/** JS errors (console.error and uncaught exceptions) per page URL. */
const consoleErrors = [];
/** PHP notices, warnings and fatal errors printed into HTML responses. */
const phpIssues = [];
const PHP_ISSUE = /<b>(?:Warning|Notice|Deprecated|Fatal error|Parse error)<\/b>:[^\n]*/i;

/** Browser messages that are not errors of the plugin (environment noise). */
function ignoredConsole( text ) {
	return /favicon\.ico/.test( text );
}

function watch( page, label ) {
	page.on( 'console', ( msg ) => {
		if ( 'error' === msg.type() && ! ignoredConsole( msg.text() ) ) {
			const loc = msg.location();
			consoleErrors.push( `[${ label }] ${ page.url() }: ${ msg.text() }${ loc && loc.url ? ` (${ loc.url }:${ loc.lineNumber })` : '' }` );
		}
	} );
	page.on( 'pageerror', ( err ) => consoleErrors.push( `[${ label }] ${ page.url() }: uncaught ${ err.message }` ) );
	page.on( 'response', async ( res ) => {
		const type = res.headers()[ 'content-type' ] || '';
		if ( ! type.includes( 'text/html' ) || res.status() >= 300 && res.status() < 400 ) {
			return;
		}
		try {
			const body = await res.text();
			const m = body.match( PHP_ISSUE );
			if ( m ) {
				phpIssues.push( `${ res.url() }: ${ m[ 0 ].replace( /<[^>]+>/g, '' ) }` );
			}
		} catch ( e ) {
			// Body not available (navigation replaced it); nothing to check.
		}
	} );
	return page;
}

async function startServer() {
	const log = fs.openSync( SERVER_LOG, 'a' );
	const server = spawn( 'php', [ '-S', `localhost:${ PORT }`, '-t', '.', '../e2e-router.php' ], {
		cwd: path.join( DIR, 'core' ),
		stdio: [ 'ignore', log, log ],
		env: { ...process.env, PHP_CLI_SERVER_WORKERS: '4' },
	} );
	for ( let i = 0; i < 100; i++ ) {
		try {
			const res = await fetch( `${ BASE }/wp-login.php` );
			if ( res.ok ) {
				return server;
			}
		} catch ( e ) {
			// Not up yet.
		}
		await new Promise( ( r ) => setTimeout( r, 100 ) );
	}
	server.kill();
	throw new Error( `PHP server did not start on ${ BASE }` );
}

/** Lightweight accessibility checks: labelled form fields and unique IDs. */
function a11yIssues( page ) {
	return page.evaluate( () => {
		const issues = [];
		const fields = document.querySelectorAll( 'input:not([type=hidden]):not([type=submit]):not([type=button]):not([type=reset]), select, textarea' );
		fields.forEach( ( f ) => {
			const named = ( f.labels && f.labels.length ) || f.getAttribute( 'aria-label' ) || f.getAttribute( 'aria-labelledby' ) || f.getAttribute( 'title' );
			if ( ! named ) {
				issues.push( `field without label: <${ f.tagName.toLowerCase() } name="${ f.name }" id="${ f.id }">` );
			}
		} );
		const seen = {};
		document.querySelectorAll( '[id]' ).forEach( ( n ) => {
			seen[ n.id ] = ( seen[ n.id ] || 0 ) + 1;
		} );
		Object.keys( seen ).filter( ( id ) => seen[ id ] > 1 ).forEach( ( id ) => issues.push( `duplicate id "${ id }" (${ seen[ id ] }×)` ) );
		document.querySelectorAll( '[aria-describedby], [aria-controls], [aria-labelledby]' ).forEach( ( n ) => {
			[ 'aria-describedby', 'aria-controls', 'aria-labelledby' ].forEach( ( attr ) => {
				( n.getAttribute( attr ) || '' ).split( /\s+/ ).filter( Boolean ).forEach( ( id ) => {
					if ( ! document.getElementById( id ) ) {
						issues.push( `${ attr } points to missing id "${ id }"` );
					}
				} );
			} );
		} );
		return issues;
	} );
}

async function waitSeconds( since, seconds ) {
	const left = since + seconds * 1000 - Date.now();
	if ( left > 0 ) {
		await new Promise( ( r ) => setTimeout( r, left ) );
	}
}

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

( async () => {
	const server = await startServer();
	const browser = await chromium.launch( { headless: ! process.env.HEADED, slowMo: Number( process.env.SLOWMO || 0 ) } );
	const adminContext = await browser.newContext( { baseURL: BASE } );
	const guestContext = await browser.newContext( { baseURL: BASE } );
	adminContext.setDefaultTimeout( 15000 );
	guestContext.setDefaultTimeout( 15000 );
	const admin = watch( await adminContext.newPage(), 'admin' );
	const guest = watch( await guestContext.newPage(), 'guest' );
	const visited = {}; // Portal/KB URLs for the accessibility checks.

	console.log( `Support Captain browser tests (${ BASE })` );

	// 1. Agent workflow ------------------------------------------------------
	section( 'Agent' );
	activePage = admin;

	await test( 'admin login', async () => {
		// Straight to a plugin screen: the core dashboard's activity widget raises notices for
		// leftover comments of unregistered post types from the importer integration tests.
		await admin.goto( '/wp-login.php?redirect_to=' + encodeURIComponent( `${ BASE }/wp-admin/admin.php?page=support-captain-settings` ) );
		await admin.fill( '#user_login', 'admin' );
		await admin.fill( '#user_pass', 'password' );
		await Promise.all( [ admin.waitForURL( /\/wp-admin\// ), admin.click( '#wp-submit' ) ] );
		ok( await admin.locator( '#wpadminbar' ).isVisible(), 'admin bar visible' );
	} );

	await test( 'menu Support Captain opens the dashboard', async () => {
		await admin.click( '#toplevel_page_support-captain > a' );
		await admin.waitForURL( /page=support-captain(&|$)/ );
		eq( 'Support Captain', ( await admin.locator( '.wrap h1' ).first().textContent() ).trim(), 'heading' );
	} );

	await test( 'tickets list shows the seeded ticket', async () => {
		await admin.click( '#toplevel_page_support-captain a[href$="page=support-captain-tickets"]' );
		await admin.waitForURL( /page=support-captain-tickets/ );
		await admin.getByRole( 'link', { name: seed.ticket_subject } ).first().waitFor();
	} );

	await test( 'open the ticket', async () => {
		await admin.getByRole( 'link', { name: seed.ticket_subject } ).first().click();
		await admin.waitForURL( new RegExp( `ticket=${ seed.ticket_id }` ) );
		ok( ( await admin.locator( 'h1' ).textContent() ).includes( seed.ticket_subject ), 'subject in heading' );
		ok( await admin.locator( '.sc-conversation' ).getByText( 'My printer does not print.' ).isVisible(), 'customer message visible' );
	} );

	await test( 'saved reply is inserted at the cursor', async () => {
		await admin.fill( '#sc-reply', 'Hello,' );
		await admin.locator( '#sc-reply' ).press( 'End' );
		await admin.selectOption( '#sc-saved-reply', { label: 'E2E greeting' } );
		eq( 'Hello,\nThank you for your patience, we are on it.', await admin.inputValue( '#sc-reply' ), 'reply text' );
		eq( '', await admin.inputValue( '#sc-saved-reply' ), 'picker reset' );
		eq( 'sc-reply', await admin.evaluate( () => document.activeElement.id ), 'focus back in the reply box' );
	} );

	await test( 'reply with attachment and status change is sent', async () => {
		await admin.setInputFiles( '#sc-reply-files', path.join( FIX, 'pixel.png' ) );
		await admin.selectOption( '#sc-reply-status', 'in_progress' );
		await Promise.all( [ admin.waitForURL( /sc_msg=replied/ ), admin.getByRole( 'button', { name: 'Send reply' } ).click() ] );
		ok( await admin.locator( '.notice-success' ).getByText( 'Reply sent.' ).isVisible(), 'success notice' );
		const last = admin.locator( '.sc-conversation .sc-message--agent' ).last();
		ok( ( await last.textContent() ).includes( 'Thank you for your patience' ), 'reply in conversation' );
		await last.getByRole( 'link', { name: 'pixel.png' } ).waitFor();
		eq( 'in_progress', await admin.inputValue( '#sc-status' ), 'status after reply' );
		eq( '', await admin.inputValue( '#sc-reply' ), 'reply box empty after sending' );
	} );

	await test( 'attachment link downloads the file', async () => {
		const href = await admin.locator( '.sc-conversation a', { hasText: 'pixel.png' } ).last().getAttribute( 'href' );
		const res = await admin.request.get( href );
		eq( 200, res.status(), 'download status' );
		ok( ( await res.body() ).equals( fs.readFileSync( path.join( FIX, 'pixel.png' ) ) ), 'same bytes' );
	} );

	await test( 'status and priority change in the details box', async () => {
		await admin.selectOption( '#sc-status', 'closed' );
		await admin.selectOption( '#sc-priority', 'high' );
		await Promise.all( [ admin.waitForURL( /sc_msg=updated/ ), admin.locator( '.sc-ticket-side' ).getByRole( 'button', { name: 'Update' } ).click() ] );
		ok( await admin.getByText( 'Ticket updated.' ).isVisible(), 'notice' );
		eq( 'closed', await admin.inputValue( '#sc-status' ), 'status' );
		eq( 'high', await admin.inputValue( '#sc-priority' ), 'priority' );
	} );

	await test( 'empty reply shows an error', async () => {
		await admin.fill( '#sc-reply', '   ' );
		await Promise.all( [ admin.waitForURL( /sc_msg=error/ ), admin.getByRole( 'button', { name: 'Send reply' } ).click() ] );
		ok( await admin.locator( '.notice-error' ).getByText( 'Please enter a message.' ).isVisible(), 'error notice' );
	} );

	await test( 'rejected reply keeps the draft and names the reason', async () => {
		await admin.fill( '#sc-reply', 'Draft that must survive.' );
		await admin.setInputFiles( '#sc-reply-files', { name: 'evil.php', mimeType: 'application/x-php', buffer: fs.readFileSync( path.join( FIX, 'script.php.txt' ) ) } );
		await Promise.all( [ admin.waitForURL( /sc_msg=error/ ), admin.getByRole( 'button', { name: 'Send reply' } ).click() ] );
		ok( ( await admin.locator( '.notice-error' ).textContent() ).includes( 'evil.php' ), 'error names the file' );
		eq( 'Draft that must survive.', await admin.inputValue( '#sc-reply' ), 'draft kept' );
		await admin.reload();
		eq( '', await admin.inputValue( '#sc-reply' ), 'draft is shown only once' );
	} );

	// 2. Block editor ----------------------------------------------------------
	section( 'Block editor' );
	let blockPageUrl = '';
	const editorErrorsBefore = consoleErrors.length;

	async function insertBlock( search, title ) {
		const toggle = admin.locator( 'button.editor-document-tools__inserter-toggle' );
		if ( 'true' !== await toggle.getAttribute( 'aria-pressed' ) && 'true' !== await toggle.getAttribute( 'aria-expanded' ) ) {
			await toggle.click();
		}
		const box = admin.getByRole( 'searchbox', { name: /search/i } ).first();
		await box.fill( search );
		await admin.locator( '.block-editor-block-types-list__item' ).filter( { has: admin.getByText( title, { exact: true } ) } ).first().click();
	}

	await test( 'new page: insert "Ticket portal" and "Knowledge base" through the inserter', async () => {
		await admin.goto( '/wp-admin/post-new.php?post_type=page' );
		await admin.waitForFunction( () => window.wp && wp.data && wp.data.select( 'core/editor' ) && wp.data.select( 'core/editor' ).getCurrentPostId() );
		await admin.locator( 'button.editor-document-tools__inserter-toggle' ).waitFor();
		const modal = admin.locator( '.components-modal__frame' );
		if ( await modal.count() ) {
			await admin.keyboard.press( 'Escape' );
		}
		await admin.evaluate( () => wp.data.dispatch( 'core/editor' ).editPost( { title: 'E2E help center' } ) );
		await insertBlock( 'Ticket portal', 'Ticket portal' );
		await insertBlock( 'Knowledge base', 'Knowledge base' );
		const names = await admin.evaluate( () => wp.data.select( 'core/block-editor' ).getBlocks().map( ( b ) => b.name ) );
		ok( names.includes( 'support-captain/portal' ), `portal block inserted (${ names.join( ', ' ) })` );
		ok( names.includes( 'support-captain/kb' ), 'knowledge base block inserted' );
	} );

	await test( 'block previews render in the editor', async () => {
		const canvas = admin.frameLocator( 'iframe[name="editor-canvas"]' );
		await canvas.locator( '.sc-block-placeholder' ).getByText( 'Ticket portal' ).waitFor();
		await canvas.locator( '.wp-block-support-captain-kb' ).getByText( 'E2E Konto' ).first().waitFor();
	} );

	await test( 'publish the page', async () => {
		await admin.locator( '.editor-header__settings' ).getByRole( 'button', { name: 'Publish', exact: true } ).click();
		await admin.locator( '.editor-post-publish-panel' ).getByRole( 'button', { name: 'Publish', exact: true } ).click();
		await admin.waitForFunction( () => wp.data.select( 'core/editor' ).isCurrentPostPublished() );
		blockPageUrl = await admin.evaluate( () => wp.data.select( 'core/editor' ).getPermalink() );
		ok( blockPageUrl.startsWith( BASE ), `permalink ${ blockPageUrl }` );
	} );

	await test( 'editor console without errors', async () => {
		const errors = consoleErrors.slice( editorErrorsBefore );
		ok( 0 === errors.length, errors.join( '\n' ) );
	} );

	await test( 'frontend of the page shows portal and knowledge base', async () => {
		activePage = guest;
		await guest.goto( blockPageUrl );
		await guest.locator( '.sc-portal--new form' ).waitFor();
		await guest.locator( '.sc-kb-search' ).first().waitFor();
		ok( await guest.getByRole( 'link', { name: /E2E Konto/ } ).first().isVisible(), 'category link' );
		visited.blockPage = blockPageUrl;
	} );

	// 3. Customer portal as guest -------------------------------------------
	section( 'Portal (guest)' );
	activePage = guest;
	let ticketUrl = '';

	await test( 'ticket form suggests articles while typing the subject', async () => {
		await guest.goto( '/support/' );
		visited.form = guest.url();
		const subject = guest.locator( '#sc-subject' );
		eq( 'sc-subject-suggest', await subject.getAttribute( 'aria-describedby' ), 'aria-describedby' );
		const box = guest.locator( '#sc-subject-suggest' );
		eq( 'polite', await box.getAttribute( 'aria-live' ), 'aria-live' );
		ok( await box.isHidden(), 'hidden before typing' );
		await subject.pressSequentially( 'Password', { delay: 30 } );
		await box.getByRole( 'link' ).first().waitFor();
		const links = await box.getByRole( 'link' ).allTextContents();
		ok( links.some( ( t ) => /Password/.test( t ) ), `suggestions: ${ links.join( ' | ' ) }` );
		ok( links.length <= 4, 'at most four suggestions' );
	} );

	await test( 'suggestions are reachable with the keyboard', async () => {
		await guest.locator( '#sc-subject' ).focus();
		await guest.keyboard.press( 'Tab' );
		const focused = await guest.evaluate( () => ( { inBox: !! document.activeElement.closest( '#sc-subject-suggest' ), tag: document.activeElement.tagName, target: document.activeElement.target } ) );
		ok( focused.inBox && 'A' === focused.tag, 'Tab moves to the first suggestion' );
		eq( '_blank', focused.target, 'suggestion opens in a new tab (form stays filled)' );
		await guest.keyboard.press( 'Shift+Tab' );
		eq( 'sc-subject', await guest.evaluate( () => document.activeElement.id ), 'Shift+Tab back to the subject' );
	} );

	await test( 'submitting too fast stores nothing (minimum time)', async () => {
		const page = watch( await guestContext.newPage(), 'guest' );
		try {
			await page.goto( '/support/' );
			await page.fill( '#sc-email', 'fast@example.com' );
			await page.fill( '#sc-subject', 'Too fast' );
			await page.fill( '#sc-message', 'Bot-like speed.' );
			await Promise.all( [ page.waitForURL( /sc_notice=created/ ), page.getByRole( 'button', { name: 'Send ticket' } ).click() ] );
			ok( ! /sc_ticket=/.test( page.url() ), 'no ticket link' );
		} finally {
			await page.close();
		}
	} );

	await test( 'filled honeypot stores nothing', async () => {
		const page = watch( await guestContext.newPage(), 'guest' );
		try {
			const start = Date.now();
			await page.goto( '/support/' );
			await page.fill( '#sc-email', 'bot@example.com' );
			await page.fill( '#sc-subject', 'Spam' );
			await page.fill( '#sc-message', 'Spam' );
			await page.locator( 'input[name="sc_website"]' ).evaluate( ( n ) => ( n.value = 'http://spam.example' ) );
			await waitSeconds( start, 3.5 );
			await Promise.all( [ page.waitForURL( /sc_notice=created/ ), page.getByRole( 'button', { name: 'Send ticket' } ).click() ] );
			ok( ! /sc_ticket=/.test( page.url() ), 'no ticket link' );
		} finally {
			await page.close();
		}
	} );

	await test( 'guest opens a ticket with attachment and lands on the magic link', async () => {
		const start = Date.now();
		await guest.goto( '/support/' );
		await guest.fill( '#sc-name', 'E2E Guest' );
		await guest.fill( '#sc-email', 'e2e-guest@example.com' );
		await guest.fill( '#sc-subject', 'E2E guest ticket' );
		await guest.selectOption( '#sc-priority', 'high' );
		await guest.fill( '#sc-message', 'The invoice PDF does not open.' );
		await guest.locator( '.sc-portal--new input[type=file]' ).setInputFiles( path.join( FIX, 'doc.pdf' ) );
		await waitSeconds( start, 3.5 ); // Portal::MIN_SECONDS.
		await Promise.all( [ guest.waitForURL( /sc_key=/ ), guest.getByRole( 'button', { name: 'Send ticket' } ).click() ] );
		ticketUrl = guest.url();
		ok( /sc_ticket=\d+/.test( ticketUrl ) && /sc_notice=created/.test( ticketUrl ), ticketUrl );
		ok( ( await guest.locator( '.sc-ticket__header h2' ).textContent() ).includes( 'E2E guest ticket' ), 'subject' );
		await guest.locator( '.sc-conversation' ).getByRole( 'link', { name: /doc\.pdf/ } ).waitFor();
		eq( 'same-origin', await guest.locator( 'meta[name=referrer]' ).getAttribute( 'content' ), 'referrer policy' );
		visited.ticket = ticketUrl.replace( /&sc_notice=[a-z_]+/, '' );
	} );

	await test( 'guest answers the ticket', async () => {
		await guest.fill( '#sc-reply', 'Here is more detail from the guest.' );
		await Promise.all( [ guest.waitForURL( /sc_notice=replied/ ), guest.getByRole( 'button', { name: 'Send answer' } ).click() ] );
		ok( /sc_key=/.test( guest.url() ), 'still on the magic link' );
		ok( ( await guest.locator( '.sc-conversation .sc-message--customer' ).last().textContent() ).includes( 'more detail from the guest' ), 'answer shown' );
	} );

	await test( 'empty guest answer keeps the form and shows an error', async () => {
		await guest.fill( '#sc-reply', '   ' );
		await guest.getByRole( 'button', { name: 'Send answer' } ).click();
		await guest.locator( '.sc-notice--error' ).waitFor();
		ok( await guest.locator( '#sc-reply' ).isVisible(), 'reply form still there' );
	} );

	await test( 'guest closes the ticket', async () => {
		await Promise.all( [ guest.waitForURL( /sc_notice=closed/ ), guest.getByRole( 'button', { name: /close ticket/ } ).click() ] );
		eq( 'Closed', ( await guest.locator( '.sc-ticket__meta .sc-status' ).textContent() ).trim(), 'status' );
		eq( 0, await guest.getByRole( 'button', { name: /close ticket/ } ).count(), 'no close button any more' );
	} );

	await test( 'lookup view loads', async () => {
		await guest.goto( '/support/?sc_view=lookup' );
		await guest.locator( 'input[type=email]' ).waitFor();
		visited.lookup = guest.url();
	} );

	// 4. Knowledge base -------------------------------------------------------
	section( 'Knowledge base' );
	activePage = guest;

	await test( 'live search on the archive with arrow keys and Enter', async () => {
		await guest.goto( '/knowledgebase/' );
		visited.archive = guest.url();
		await guest.locator( '.sc-kb--archive' ).waitFor();
		const input = guest.locator( '.sc-kb--archive input[type=search]' ).first();
		eq( 'combobox', await input.getAttribute( 'role' ), 'role' );
		eq( 'false', await input.getAttribute( 'aria-expanded' ), 'collapsed' );
		const listId = await input.getAttribute( 'aria-controls' );
		const list = guest.locator( `#${ listId }` );
		eq( 'listbox', await list.getAttribute( 'role' ), 'listbox role' );
		await input.pressSequentially( 'Password', { delay: 30 } );
		await list.locator( '[role=option]' ).first().waitFor();
		eq( 'true', await input.getAttribute( 'aria-expanded' ), 'expanded' );
		const options = list.locator( '[role=option]' );
		ok( await options.count() >= 3, 'three password articles' );
		await input.press( 'ArrowDown' );
		const first = await options.nth( 0 ).getAttribute( 'id' );
		eq( first, await input.getAttribute( 'aria-activedescendant' ), 'first option active' );
		eq( 'true', await options.nth( 0 ).getAttribute( 'aria-selected' ), 'aria-selected' );
		await input.press( 'ArrowDown' );
		await input.press( 'ArrowUp' );
		eq( first, await input.getAttribute( 'aria-activedescendant' ), 'back to the first option' );
		ok( ( await guest.locator( '.sc-kb-search__status' ).first().textContent() ).match( /\d+ articles found/ ), 'status message for screen readers' );
		await input.press( 'Escape' );
		ok( await list.isHidden(), 'Escape closes the list' );
		eq( 'false', await input.getAttribute( 'aria-expanded' ), 'collapsed again' );
		eq( 'Password', await input.inputValue(), 'Escape keeps the typed text' );
		await input.press( 'End' );
		await input.press( 'Space' );
		await list.locator( '[role=option]' ).first().waitFor();
		await input.press( 'ArrowDown' );
		const href = await options.nth( 0 ).locator( 'a' ).getAttribute( 'href' );
		await Promise.all( [ guest.waitForURL( href ), input.press( 'Enter' ) ] );
	} );

	await test( 'article page with breadcrumbs and structured data', async () => {
		visited.article = guest.url();
		ok( /Password/.test( await guest.locator( 'h1' ).first().textContent() ), 'article title' );
		ok( ( await guest.locator( 'script[type="application/ld+json"]' ).allTextContents() ).some( ( t ) => t.includes( 'TechArticle' ) ), 'JSON-LD' );
		await guest.getByRole( 'link', { name: 'E2E Konto' } ).first().waitFor();
	} );

	await test( 'category page lists its articles', async () => {
		await guest.getByRole( 'link', { name: 'E2E Konto' } ).first().click();
		await guest.waitForURL( new RegExp( `/category/${ seed.category_slug }/` ) );
		visited.category = guest.url();
		await guest.locator( '.sc-kb--category' ).waitFor();
		for ( const title of [ 'Password reset guide', 'Password change in the account', 'Password security tips' ] ) {
			ok( await guest.getByRole( 'link', { name: title } ).first().isVisible(), title );
		}
		await Promise.all( [ guest.waitForURL( /e2e-passwort-sicher/ ), guest.getByRole( 'link', { name: 'Password security tips' } ).first().click() ] );
	} );

	await test( 'search results page (no JavaScript path)', async () => {
		await guest.goto( '/?post_type=captain_kb&s=Password' );
		ok( await guest.locator( '.sc-kb-result' ).count() >= 3, 'results listed' );
	} );

	// 5. Settings and import ---------------------------------------------------
	section( 'Settings' );
	activePage = admin;

	await test( 'switch tabs, save, value is kept', async () => {
		await admin.goto( '/wp-admin/admin.php?page=support-captain-settings' );
		await admin.locator( '.nav-tab-wrapper' ).getByRole( 'link', { name: 'Knowledge base' } ).click();
		await admin.waitForURL( /tab=kb/ );
		eq( 'Knowledge base', ( await admin.locator( '.nav-tab-active' ).textContent() ).trim(), 'active tab' );
		const before = await admin.inputValue( '#sc-kb_per_page' );
		const counts = await admin.isChecked( '#sc-kb_show_counts' );
		await admin.fill( '#sc-kb_per_page', '7' );
		await admin.getByLabel( 'Show the number of articles per category' ).setChecked( ! counts );
		await Promise.all( [ admin.waitForURL( /updated=1/ ), admin.click( '#submit' ) ] );
		ok( await admin.getByText( 'Settings saved.' ).isVisible(), 'notice' );
		ok( /tab=kb/.test( admin.url() ), 'stays on the tab' );
		await admin.reload();
		eq( '7', await admin.inputValue( '#sc-kb_per_page' ), 'number kept' );
		eq( ! counts, await admin.isChecked( '#sc-kb_show_counts' ), 'checkbox kept' );
		// Restore.
		await admin.fill( '#sc-kb_per_page', before );
		await admin.getByLabel( 'Show the number of articles per category' ).setChecked( counts );
		await Promise.all( [ admin.waitForURL( /updated=1/ ), admin.click( '#submit' ) ] );
	} );

	await test( 'out-of-range value is clamped', async () => {
		await admin.goto( '/wp-admin/admin.php?page=support-captain-settings&tab=tickets' );
		await admin.fill( '#sc-guest_rate_limit', '5000' );
		await Promise.all( [ admin.waitForURL( /updated=1/ ), admin.click( '#submit' ) ] );
		eq( '100', await admin.inputValue( '#sc-guest_rate_limit' ), 'clamped to 100' );
	} );

	await test( 'all settings tabs load', async () => {
		for ( const tab of [ 'tickets', 'mail', 'kb', 'forms', 'general' ] ) {
			await admin.goto( `/wp-admin/admin.php?page=support-captain-settings&tab=${ tab }` );
			await admin.locator( '.nav-tab-active' ).waitFor();
		}
	} );

	await test( 'import page loads', async () => {
		await admin.goto( '/wp-admin/admin.php?page=support-captain-import' );
		eq( 'Import', ( await admin.locator( '.wrap h1' ).textContent() ).trim(), 'heading' );
		ok( await admin.locator( '.sc-panel' ).count() >= 2, 'ticket and article panels' );
	} );

	await test( 'saved replies screen loads', async () => {
		await admin.goto( '/wp-admin/edit.php?post_type=sc_saved_reply' );
		await admin.getByRole( 'link', { name: 'E2E greeting' } ).first().waitFor();
	} );

	// 6. Accessibility (light) -------------------------------------------------
	section( 'Accessibility' );
	activePage = guest;
	for ( const [ name, url ] of Object.entries( visited ) ) {
		await test( `labels, unique IDs and ARIA references: ${ name }`, async () => {
			await guest.goto( url );
			const issues = await a11yIssues( guest );
			ok( 0 === issues.length, issues.join( '\n' ) );
		} );
	}
	await test( 'labels, unique IDs and ARIA references: admin ticket screen', async () => {
		activePage = admin;
		await admin.goto( `/wp-admin/admin.php?page=support-captain-tickets&ticket=${ seed.ticket_id }` );
		// Hidden nonce fields share the id "_wpnonce" on every multi-form admin screen (core).
		const issues = ( await a11yIssues( admin ) ).filter( ( i ) => ! /"_wpnonce"/.test( i ) );
		ok( 0 === issues.length, issues.join( '\n' ) );
	} );

	// 7. Console and server log -------------------------------------------------
	section( 'Errors' );
	activePage = null;

	await test( 'no JavaScript errors on all visited pages', async () => {
		ok( 0 === consoleErrors.length, consoleErrors.join( '\n' ) );
	} );

	await test( 'no PHP notices in the pages', async () => {
		ok( 0 === phpIssues.length, phpIssues.join( '\n' ) );
	} );

	await test( 'no PHP errors in the server log', async () => {
		const lines = fs.readFileSync( SERVER_LOG, 'utf8' ).split( '\n' ).filter( ( l ) => /php (fatal|warning|notice|deprecated)/i.test( l ) );
		ok( 0 === lines.length, lines.slice( 0, 10 ).join( '\n' ) );
	} );

	await browser.close();
	server.kill();

	const failed = results.filter( ( r ) => ! r.ok );
	console.log( `\n${ results.length - failed.length } passed, ${ failed.length } failed.` );
	if ( failed.length ) {
		console.log( '--- server log (tail) ---\n' + fs.readFileSync( SERVER_LOG, 'utf8' ).split( '\n' ).slice( -20 ).join( '\n' ) );
	}
	fs.rmSync( WORK, { recursive: true, force: true } );
	process.exit( failed.length ? 1 : 0 );
} )().catch( ( err ) => {
	console.error( err );
	process.exit( 1 );
} );
