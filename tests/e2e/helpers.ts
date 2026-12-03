/**
 * Shared bits for the end-to-end tests.
 */
import { expect, type Page } from '@playwright/test';

/** Demo accounts created by `wp ticketforge seed` (login => password). */
export const USERS = {
	alex: 'password', // Manager.
	jordan: 'password', // Reporter: can create and comment, cannot move others' tickets.
} as const;

export const storageFile = ( user: keyof typeof USERS | string ) =>
	`tests/e2e/.auth/${ user }.json`;

/** Project the tests work in (bin/e2e-setup.sh creates and empties it). */
export const E2E_PROJECT = 'E2E';

/**
 * A title no other test run uses, so assertions never match stale data.
 * @param prefix
 */
export const uniqueTitle = ( prefix: string ) =>
	`${ prefix } ${ Date.now().toString( 36 ) }`;

/**
 * Create a ticket through the front-end form and return its key (e.g. "WEB-42").
 *
 * @param page    Logged-in page.
 * @param title   Ticket title.
 * @param project Project key.
 */
export async function createTicket(
	page: Page,
	title: string,
	project = E2E_PROJECT
): Promise< string > {
	await page.goto( `/projects/${ project.toLowerCase() }/` );
	await page.getByText( '+ New ticket' ).click();

	const form = page.locator( '.tf-create__form' );
	await form.getByLabel( 'Title' ).fill( title );
	await form
		.getByLabel( 'Description' )
		.fill( 'Created by an end-to-end test.' );
	await form.getByRole( 'button', { name: 'Create ticket' } ).click();

	// Post/Redirect/Get: the form redirects to /tickets/WEB-42/.
	await expect( page ).toHaveURL( /\/tickets\/[A-Z][A-Z0-9]*-\d+\/$/ );
	await expect( page.getByRole( 'heading', { name: title } ) ).toBeVisible();
	return page.url().match( /\/tickets\/([A-Z][A-Z0-9]*-\d+)\// )![ 1 ];
}
