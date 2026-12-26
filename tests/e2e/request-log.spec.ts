import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { fakeHost, testsCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';

// The request log's main flow (SPEC F12, §12): a call to a host is listed on Tools → Circuit Breaker →
// Request log with its duration and result. tests/e2e/fixtures/fake-host.php answers *.example.test with a 200.
const HOST = 'api.example.test';

test.describe( 'Request log', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		fakeHost( 'on' );
		testsCli( `wp eval 'wp_remote_get( "https://${ HOST }/ping" );'` );
	} );

	test.afterAll( () => {
		testsCli( 'wp db query "DELETE FROM $(wp db prefix)perfbreaker_requests" 2>/dev/null || true' );
		fakeHost( 'off' );
	} );

	test( 'lists the call with its host, duration and result', async ( { page } ) => {
		await page.goto( `${ OUR_SCREEN }&tab=requests` );
		const row = page.locator( 'table.wp-list-table tbody tr', { hasText: HOST } ).first();

		await expect( row.locator( '.column-host' ) ).toContainText( HOST );
		await expect( row.locator( '.column-duration' ) ).toContainText( /\d+ ms/ );
		await expect( row.locator( '.column-result' ) ).toHaveText( 'HTTP 200' );
	} );
} );
