import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';

// Plugin rules, main flow (SPEC F14, §12): pick a rule for a plugin listed from a host record, save, reload, it is kept.
// The rule's effect on calls is proven by PluginRulesTest.
const HOST = 'rules.example.test';

function wpEval( code: string ): string {
	return testsCli( `wp eval '${ code }'` ).trim();
}

test.describe( 'Plugin rules', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		wpEval(
			`Performant\\CircuitBreaker\\Plugin::store()->put("${ HOST }", array_merge(` +
				'Performant\\CircuitBreaker\\State\\Store::fresh_record(), array("plugin" => "rules-plugin")));'
		);
	} );

	test.afterAll( () => {
		wpEval( `Performant\\CircuitBreaker\\Plugin::store()->forget("${ HOST }");` );
		testsCli( 'wp option delete perfbreaker_mode 2>/dev/null || true' );
	} );

	test( 'a chosen rule is saved and kept after a reload', async ( { page } ) => {
		await page.goto( OUR_SCREEN ?? '' );
		const select = page.getByLabel( 'rules-plugin', { exact: true } );
		await select.selectOption( 'pause' );
		await page.getByRole( 'button', { name: 'Save plugin rules' } ).click();
		await expect( page.locator( '#perfbreaker-rules-notice .notice-success' ) ).toContainText( 'Plugin rules saved.' );

		await page.reload();
		await expect( page.getByLabel( 'rules-plugin', { exact: true } ) ).toHaveValue( 'pause' );
	} );
} );
