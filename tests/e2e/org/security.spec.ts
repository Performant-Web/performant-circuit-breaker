import { test, expect, type APIRequestContext, type Browser, type BrowserContext } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe, testsCli } from '../utils/debug-log';
import { submitLoginForm } from '../utils/login';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
const BASE_URL = process.env.WP_BASE_URL || 'http://localhost:8889';
const NAMESPACE = '/performant-circuit-breaker/v1';
const HOST = 'api.example.test';
const SUBSCRIBER = 'perfbreaker-subscriber';

// The probe's answer: the namespace index (core registers it with our first route), then our routes
// in registration order (src/Rest/Routes.php).
const REST: string[] = [
	NAMESPACE,
	`${ NAMESPACE }/hosts/(?P<host>[^/]+)/try`,
	`${ NAMESPACE }/hosts/(?P<host>[^/]+)/reset`,
	`${ NAMESPACE }/settings`,
	`${ NAMESPACE }/requests`,
	`${ NAMESPACE }/loader/install`,
	`${ NAMESPACE }/loader/remove`,
];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [];

// Our POST routes, with a body to send. /settings must be refused before it saves mode `all`.
const POSTS = [
	{ path: `${ NAMESPACE }/hosts/${ HOST }/try`, body: {} },
	{ path: `${ NAMESPACE }/hosts/${ HOST }/reset`, body: {} },
	{ path: `${ NAMESPACE }/settings`, body: { mode: 'all' } },
	{ path: `${ NAMESPACE }/loader/install`, body: {} },
	{ path: `${ NAMESPACE }/loader/remove`, body: {} },
];

// Our GET routes: read-only, but still for administrators with a nonce.
const GETS = [ `${ NAMESPACE }/requests` ];

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

/** A PHP snippet run through WP-CLI on the tests site. The snippet must contain no single quotes. */
function wpEval( code: string ): string {
	return testsCli( `wp eval '${ code }'` ).trim();
}

function mode(): string {
	return wpEval( 'echo (new Performant\\CircuitBreaker\\Policy\\Mode())->current();' );
}

function hostState(): string {
	return wpEval( `echo Performant\\CircuitBreaker\\Plugin::store()->get("${ HOST }")["state"];` );
}

/** A host the plugin has seen and that is open, as Recorder leaves it after tripping. */
function seedOpenHost(): void {
	wpEval(
		`Performant\\CircuitBreaker\\Plugin::store()->put("${ HOST }", array_merge(` +
			'Performant\\CircuitBreaker\\State\\Store::fresh_record(), array("state" => "open", "pause" => 300, "next_trial_at" => time() + 300)));'
	);
}

async function anonymousContext( browser: Browser ): Promise< BrowserContext > {
	return browser.newContext( { baseURL: BASE_URL, storageState: { cookies: [], origins: [] } } );
}

async function loggedInContext( browser: Browser, login: string, password: string ): Promise< BrowserContext > {
	const context = await anonymousContext( browser );
	await submitLoginForm( await context.newPage(), login, password );
	return context;
}

/** The request URL for a route, with the plain `rest_route` form, which works without pretty permalinks. */
function restUrl( path: string ): string {
	return `/index.php?rest_route=${ path }`;
}

/** The subscriber's own valid `wp_rest` nonce, from the probe, as the subscriber's browser sees it. */
async function subscriberNonce( request: APIRequestContext ): Promise< string > {
	const response = await request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=wp_rest' );
	expect( response.status(), 'the probe answers the subscriber' ).toBe( 200 );
	return ( ( await response.json() ) as Probe ).nonce;
}

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		testsCli( 'wp option delete perfbreaker_mode 2>/dev/null || true' );
		testsCli( `wp user delete ${ SUBSCRIBER } --yes 2>/dev/null || true` );
		testsCli( `wp user create ${ SUBSCRIBER } ${ SUBSCRIBER }@example.test --role=subscriber --user_pass=password` );
		securityProbe( 'on' );
		seedOpenHost();
	} );

	test.afterAll( () => {
		wpEval( `Performant\\CircuitBreaker\\Plugin::store()->forget("${ HOST }");` );
		testsCli( `wp user delete ${ SUBSCRIBER } --yes 2>/dev/null || true` );
		securityProbe( 'off' );
	} );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	test( 'refuse anonymous, subscriber and administrator without a valid nonce, and change nothing', async ( { browser, page } ) => {
		const anonymous = await anonymousContext( browser );
		const subscriber = await loggedInContext( browser, SUBSCRIBER, 'password' );
		const nonce = await subscriberNonce( subscriber.request );
		const modeBefore = mode();
		const stateBefore = hostState();
		expect( modeBefore, 'the mode starts off' ).toBe( 'off' );
		expect( stateBefore, 'the seeded host starts open' ).toBe( 'open' );

		for ( const { path, body } of POSTS ) {
			const anon = await anonymous.request.post( restUrl( path ), { data: body } );
			expect( anon.status(), `anonymous, ${ path }` ).toBe( 401 );

			const sub = await subscriber.request.post( restUrl( path ), { data: body, headers: { 'X-WP-Nonce': nonce } } );
			expect( sub.status(), `subscriber with a valid nonce, ${ path }` ).toBe( 403 );

			const noNonce = await page.request.post( restUrl( path ), { data: body } );
			expect( noNonce.status(), `administrator without a nonce, ${ path }` ).toBe( 401 );

			const wrong = await page.request.post( restUrl( path ), { data: body, headers: { 'X-WP-Nonce': 'not-a-nonce' } } );
			expect( wrong.status(), `administrator with a wrong nonce, ${ path }` ).toBe( 403 );
			expect( ( await wrong.json() ).code, `administrator with a wrong nonce, ${ path }` ).toBe( 'rest_cookie_invalid_nonce' );
		}

		for ( const path of GETS ) {
			const anon = await anonymous.request.get( restUrl( path ) );
			expect( anon.status(), `anonymous, ${ path }` ).toBe( 401 );

			const sub = await subscriber.request.get( restUrl( path ), { headers: { 'X-WP-Nonce': nonce } } );
			expect( sub.status(), `subscriber with a valid nonce, ${ path }` ).toBe( 403 );

			const noNonce = await page.request.get( restUrl( path ) );
			expect( noNonce.status(), `administrator without a nonce, ${ path }` ).toBe( 401 );

			const wrong = await page.request.get( restUrl( path ), { headers: { 'X-WP-Nonce': 'not-a-nonce' } } );
			expect( wrong.status(), `administrator with a wrong nonce, ${ path }` ).toBe( 403 );
		}

		expect( mode(), 'refused calls leave the mode alone' ).toBe( modeBefore );
		expect( hostState(), 'refused calls leave the host open' ).toBe( stateBefore );
		await anonymous.close();
		await subscriber.close();
	} );
} );
