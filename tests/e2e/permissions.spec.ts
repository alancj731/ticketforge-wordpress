/**
 * Roles are enforced in the browser too, not just in the API.
 */
import { test, expect } from '@playwright/test';
import { createTicket, storageFile, uniqueTitle } from './helpers';

test.use( { storageState: storageFile( 'jordan' ) } );

test( 'a reporter can create tickets but not move them', async ( { page } ) => {
	await createTicket( page, uniqueTitle( 'E2E reporter' ) );

	await expect(
		page
			.locator( '.tf-details' )
			.getByRole( 'button', { name: 'In Progress' } )
	).toHaveCount( 0 );
} );

test( 'a reporter cannot open the settings page', async ( { page } ) => {
	const response = await page.goto(
		'/wp/wp-admin/options-general.php?page=ticketforge-settings'
	);
	expect( response?.status() ).toBe( 403 );
} );
