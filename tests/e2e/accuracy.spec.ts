import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { fakeHost, testsCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';

// Accuracy (QUALITY §9, #113): seed a known state, then compare what the Hosts screen and the Request log
// tab show with the stored data, read through WP-CLI (`circuit-breaker list`, SQL on the requests table),
// not with the rendered HTML. tests/e2e/fixtures/fake-host.php answers *.example.test with a 200.
// api.wordpress.org cannot be answered by the fake host, so its "Never blocked" row is seeded as a stored
// record: no network call is made.
const HEALTHY = 'ok.example.test';
const WATCHED = 'watch.example.test';
const TRIPPED = 'trip.example.test';
const NEVER = 'api.wordpress.org';
const HOSTS = [ HEALTHY, WATCHED, TRIPPED, NEVER ];

type CliHost = { host: string; status: string; failures: number; last_error: string; next_trial_at: number; plugin: string };
type LogRow = { time: number; host: string; plugin: string; duration: string; result: string };

const STORE = 'Performant\\CircuitBreaker\\Plugin::store()';
const FRESH = 'Performant\\CircuitBreaker\\State\\Store::fresh_record()';

function wpEval( code: string ): string {
	return testsCli( `wp eval '${ code }'` ).trim();
}

function put( host: string, fields: string ): void {
	wpEval( `${ STORE }->put("${ host }", array_merge(${ FRESH }, ${ fields }));` );
}

function hostsFromCli(): CliHost[] {
	return JSON.parse( testsCli( 'wp circuit-breaker list --format=json' ) ) as CliHost[];
}

/** The stored log rows, newest first (the order the tab documents), with the time as a Unix stamp. */
function logRows(): LogRow[] {
	const out = testsCli(
		'wp db query "SELECT UNIX_TIMESTAMP(CONVERT_TZ(recorded_at, \'+00:00\', @@session.time_zone)), host, plugin, IFNULL(duration_ms, \'-\'), result FROM $(wp db prefix)perfbreaker_requests ORDER BY id DESC" --skip-column-names'
	);
	return out
		.split( '\n' )
		.filter( ( line ) => line.trim() )
		.map( ( line ) => {
			const [ time, host, plugin, duration, result ] = line.split( '\t' );
			return { time: Number( time ), host, plugin, duration, result };
		} );
}

function formatted( format: 'time_format' | 'date_format', stamp: number, withDate = false ): string {
	const pattern = withDate ? 'get_option("date_format")." ".get_option("time_format")' : `get_option("${ format }")`;
	return wpEval( `echo wp_date(${ pattern }, ${ stamp });` );
}

const STATUS_LABELS: Record< string, string > = {
	watching: 'Watching',
	would_pause: 'Would be paused',
	never_blocked: 'Never blocked',
};

const RESULT_LABELS: Record< string, string > = {
	blocked: 'Blocked, no network call',
	timeout: 'Timed out',
};

test.describe( 'Accuracy: screens match the store', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		fakeHost( 'on' );
		wpEval( '(new Performant\\CircuitBreaker\\Policy\\Mode())->update("all");' );
		testsCli( 'wp db query "DELETE FROM $(wp db prefix)perfbreaker_requests"' );

		const now = 'time()';
		put( HEALTHY, 'array("plugin" => "")' );
		put( WATCHED, `array("failures" => array(${ now } - 20, ${ now } - 10), "last_error" => "cURL error 28: Operation timed out", "last_error_at" => ${ now } - 10, "plugin" => "acme-shop")` );
		put(
			TRIPPED,
			`array("state" => "open", "pause" => 300, "next_trial_at" => ${ now } + 300, "failures" => array(${ now } - 50, ${ now } - 40, ${ now } - 30, ${ now } - 20, ${ now } - 10), "last_error" => "HTTP 503", "last_error_at" => ${ now } - 10, "plugin" => "acme-shop")`
		);
		put( NEVER, 'array()' );

		wpEval(
			'$log = new Performant\\CircuitBreaker\\Log\\Requests();' +
				`$log->add("${ HEALTHY }", "", 123, "200");` +
				`$log->add("${ WATCHED }", "acme-shop", 3001, "timeout");` +
				`$log->add("${ WATCHED }", "acme-shop", 87, "503");` +
				`$log->add("${ TRIPPED }", "acme-shop", null, "blocked");` +
				'$log->flush();'
		);
	} );

	test.afterAll( () => {
		for ( const host of HOSTS ) {
			wpEval( `${ STORE }->forget("${ host }");` );
		}
		testsCli( 'wp db query "DELETE FROM $(wp db prefix)perfbreaker_requests" 2>/dev/null' );
		testsCli( 'wp option delete perfbreaker_mode 2>/dev/null || true' );
		fakeHost( 'off' );
	} );

	test( 'the Hosts screen shows each stored host, status, error and plugin', async ( { page } ) => {
		const stored = hostsFromCli();
		expect( stored.map( ( h ) => h.host ).sort() ).toEqual( [ ...HOSTS ].sort() );
		expect( stored.find( ( h ) => h.host === TRIPPED )?.status ).toBe( 'paused' );

		await page.goto( OUR_SCREEN ?? '' );
		await expect( page.locator( 'tbody tr[data-host]' ) ).toHaveCount( stored.length );
		await expect( page.locator( '.tablenav.top .displaying-num' ) ).toHaveText( `${ stored.length } items` );

		for ( const host of stored ) {
			const row = page.locator( `tr[data-host="${ host.host }"]` );
			const label =
				'paused' === host.status
					? `Paused until ${ formatted( 'time_format', host.next_trial_at ) }`
					: STATUS_LABELS[ host.status ];
			await expect( row.locator( '.column-host strong' ) ).toHaveText( host.host );
			await expect( row.locator( '.perfbreaker-status' ) ).toHaveText( label );
			await expect( row.locator( '.column-last_error' ) ).toContainText( host.last_error || 'None' );
			await expect( row.locator( '.column-plugin' ) ).toHaveText( host.plugin || 'unknown' );
			if ( 'paused' === host.status ) {
				await expect( row.locator( '.perfbreaker-cause' ) ).toContainText( `failed ${ host.failures } times` );
			}
		}
	} );

	test( 'the Request log shows each stored row, newest first', async ( { page } ) => {
		const stored = logRows();
		expect( stored ).toHaveLength( 4 );

		await page.goto( `${ OUR_SCREEN }&tab=requests` );
		const rows = page.locator( 'table.wp-list-table tbody tr' );
		await expect( rows ).toHaveCount( stored.length );

		for ( const [ index, expected ] of stored.entries() ) {
			const row = rows.nth( index );
			await expect( row.locator( '.column-host strong' ) ).toHaveText( expected.host );
			await expect( row.locator( '.column-plugin' ) ).toHaveText( expected.plugin || 'unknown' );
			await expect( row.locator( '.column-time' ) ).toHaveText( formatted( 'date_format', expected.time, true ) );
			await expect( row.locator( '.column-duration' ) ).toHaveText( '-' === expected.duration ? '–' : `${ expected.duration } ms` );
			const result = /^\d+$/.test( expected.result ) ? `HTTP ${ expected.result }` : RESULT_LABELS[ expected.result ];
			await expect( row.locator( '.column-result' ) ).toHaveText( result );
		}
	} );
} );
