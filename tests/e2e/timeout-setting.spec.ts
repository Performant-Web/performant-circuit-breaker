import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';

// The F13 setting, main flow (SPEC F13, §12): tick the box, set 3 seconds, save, reload, both are kept.
test.describe( 'Shortened timeout setting', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
	} );

	test.afterAll( () => {
		testsCli( 'wp option delete perfbreaker_mode 2>/dev/null || true' );
	} );

	test( 'the box and the seconds are saved and kept after a reload', async ( { page } ) => {
		await page.goto( OUR_SCREEN ?? '' );
		const box = page.getByLabel( 'Shorten the timeout for a host that is starting to fail' );
		await expect( box ).not.toBeChecked();
		await box.check();
		await page.getByLabel( 'Shortened timeout (seconds)' ).fill( '3' );
		await page.getByRole( 'button', { name: 'Save timeout' } ).click();
		await expect( page.locator( '#perfbreaker-timeout-notice .notice-success' ) ).toBeVisible();

		await page.reload();
		await expect( page.getByLabel( 'Shorten the timeout for a host that is starting to fail' ) ).toBeChecked();
		await expect( page.getByLabel( 'Shortened timeout (seconds)' ) ).toHaveValue( '3' );
	} );
} );
