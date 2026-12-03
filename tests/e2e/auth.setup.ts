/**
 * Log in through the real wp-login.php form once per demo user and save the session
 * cookies. Tests then start already logged in: faster, and login is tested once here.
 */
import { test as setup, expect } from '@playwright/test';
import { USERS, storageFile } from './helpers';

for ( const [ name, password ] of Object.entries( USERS ) ) {
	setup( `log in as ${ name }`, async ( { page } ) => {
		await page.goto( '/wp/wp-login.php' );
		// wp-login.php focuses and selects the username field ~200 ms after load. Typing
		// before that lands the password in the username box, so wait for the focus.
		const username = page.getByLabel( 'Username or Email Address' );
		await expect( username ).toBeFocused();
		await username.fill( name );
		await page.getByLabel( 'Password', { exact: true } ).fill( password );
		await page.getByRole( 'button', { name: 'Log In' } ).click();

		await expect( page ).toHaveURL( /wp-admin/ );
		await page.context().storageState( { path: storageFile( name ) } );
	} );
}
