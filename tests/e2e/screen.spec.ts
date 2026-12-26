import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { fakeHost, testsCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';

// The hosts screen's main flow (SPEC F5, §12): an open host in mode `all` is listed with its status,
// error and calling plugin, and "Try now" closes it in place. tests/e2e/fixtures/fake-host.php
// answers calls to *.example.test with a 200, so the trial call succeeds without leaving the site.
const HOST = 'api.example.test';

function wpEval( code: string ): string {
	return testsCli( `wp eval '${ code }'` ).trim();
}

test.describe( 'Hosts screen', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		fakeHost( 'on' );
		wpEval( '(new Performant\\CircuitBreaker\\Policy\\Mode())->update("all");' );
		wpEval(
			`Performant\\CircuitBreaker\\Plugin::store()->put("${ HOST }", array_merge(` +
				'Performant\\CircuitBreaker\\State\\Store::fresh_record(), array("state" => "open", "pause" => 300, "next_trial_at" => time() + 300, ' +
				'"failures" => array(time() - 3, time() - 2, time() - 1), "last_error" => "cURL error 28: Operation timed out", "last_error_at" => time() - 60, "plugin" => "acme-shop")));'
		);
	} );

	test.afterAll( () => {
		wpEval( `Performant\\CircuitBreaker\\Plugin::store()->forget("${ HOST }");` );
		testsCli( 'wp option delete perfbreaker_mode 2>/dev/null || true' );
		fakeHost( 'off' );
	} );

	test( 'Try now closes a paused host without a reload', async ( { page } ) => {
		await page.goto( OUR_SCREEN ?? '' );
		const row = page.locator( `tr[data-host="${ HOST }"]` );

		await expect( row.locator( '.column-host' ) ).toContainText( HOST );
		await expect( row.locator( '.perfbreaker-status' ) ).toContainText( 'Paused until' );
		await expect( row.locator( '.column-last_error' ) ).toContainText( 'cURL error 28' );
		await expect( row.locator( '.column-plugin' ) ).toHaveText( 'acme-shop' );

		await page.evaluate( () => ( window as unknown as { marker: boolean } ).marker = true );
		await row.getByRole( 'button', { name: 'Try now' } ).click();

		await expect( row.locator( '.perfbreaker-status' ) ).toHaveText( 'Watching' );
		expect( await page.evaluate( () => ( window as unknown as { marker?: boolean } ).marker ), 'no reload' ).toBe( true );
	} );
} );
