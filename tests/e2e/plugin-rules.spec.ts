import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { OUR_SCREEN, setPluginStatus } from './utils/main-flow';

// Plugin rules, main flow (SPEC F14, §12): pick a rule for a plugin listed from a host record, save, reload, it is kept.
// The rule's effect on calls is proven by PluginRulesTest.
const HOST = 'rules.example.test';
const OTHER_HOST = 'rules-other.example.test';

function wpEval( code: string ): string {
	return testsCli( `wp eval '${ code }'` ).trim();
}

function isRulesSave( url: URL ): boolean {
	return url.href.includes( 'performant-circuit-breaker' ) && url.href.includes( 'settings' );
}

test.describe( 'Plugin rules', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		wpEval(
			`Performant\\CircuitBreaker\\Plugin::store()->put("${ HOST }", array_merge(` +
				'Performant\\CircuitBreaker\\State\\Store::fresh_record(), array("plugin" => "rules-plugin")));'
		);
		wpEval(
			`Performant\\CircuitBreaker\\Plugin::store()->put("${ OTHER_HOST }", array_merge(` +
				'Performant\\CircuitBreaker\\State\\Store::fresh_record(), array("plugin" => "rules-other-plugin")));'
		);
	} );

	test.afterAll( () => {
		wpEval( `Performant\\CircuitBreaker\\Plugin::store()->forget("${ HOST }");` );
		wpEval( `Performant\\CircuitBreaker\\Plugin::store()->forget("${ OTHER_HOST }");` );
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

	test( 'a save sends only the plugins that have a rule, not the "No rule" ones', async ( { page } ) => {
		await page.goto( OUR_SCREEN ?? '' );
		await page.getByLabel( 'rules-plugin', { exact: true } ).selectOption( 'never' );
		const request = page.waitForRequest( ( req ) => req.method() === 'POST' && isRulesSave( new URL( req.url() ) ) );
		await page.getByRole( 'button', { name: 'Save plugin rules' } ).click();

		const body = ( await request ).postDataJSON();
		expect( body.plugin_rules ).toEqual( { 'rules-plugin': 'never' } );
		await expect( page.locator( '#perfbreaker-rules-notice .notice-success' ) ).toContainText( 'Plugin rules saved.' );
	} );

	test( 'a refused save shows the error and keeps the choices', async ( { page } ) => {
		await page.goto( OUR_SCREEN ?? '' );
		await page.route( isRulesSave, ( route ) =>
			route.fulfill( {
				status: 400,
				contentType: 'application/json',
				body: JSON.stringify( {
					code: 'perfbreaker_invalid_plugin_rules',
					message: '"rules-plugin" is not a valid plugin rule.',
				} ),
			} )
		);
		const select = page.getByLabel( 'rules-plugin', { exact: true } );
		await select.selectOption( 'pause' );
		await page.getByRole( 'button', { name: 'Save plugin rules' } ).click();

		await expect( page.locator( '#perfbreaker-rules-notice .notice-error' ) ).toContainText(
			'"rules-plugin" is not a valid plugin rule.'
		);
		await expect( select ).toHaveValue( 'pause' );
		await page.unroute( isRulesSave );
	} );
} );
