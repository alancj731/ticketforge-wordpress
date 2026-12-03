/**
 * Creating tickets, commenting and filtering, as a logged-in manager.
 */
import { test, expect } from '@playwright/test';
import { createTicket, storageFile, uniqueTitle } from './helpers';

test.use( { storageState: storageFile( 'alex' ) } );

test( 'create a ticket from the project page', async ( { page } ) => {
	const title = uniqueTitle( 'E2E create' );
	const key = await createTicket( page, title );

	const details = page.locator( '.tf-details' );
	await expect( details.getByText( key ) ).toBeVisible();
	await expect( details.getByText( 'To Do' ) ).toBeVisible();
} );

test( 'comment on a ticket', async ( { page } ) => {
	await createTicket( page, uniqueTitle( 'E2E comment' ) );
	const text = `Looks good ${ Date.now() }`;

	await page.getByPlaceholder( 'Add a comment…' ).fill( text );
	await page.getByRole( 'button', { name: 'Comment' } ).click();

	await expect( page ).toHaveURL( /#activity$/ );
	await expect(
		page.locator( '.tf-activity' ).getByText( text )
	).toBeVisible();
	// Commenting made Alex a watcher (Alex also reported it).
	await expect(
		page.getByRole( 'button', { name: /Watching/ } )
	).toBeVisible();
} );

test( 'search the ticket list', async ( { page } ) => {
	const title = uniqueTitle( 'E2E search' );
	await createTicket( page, title );

	await page.goto( '/tickets/' );
	await page.getByRole( 'searchbox', { name: 'Search' } ).fill( title );
	await page.getByRole( 'button', { name: 'Filter' } ).click();

	// Filters live in the URL, so a filtered list can be bookmarked or shared.
	await expect( page ).toHaveURL( /[?&]q=/ );
	await expect(
		page.locator( 'table' ).getByRole( 'link', { name: title } )
	).toBeVisible();
} );

test( 'move a ticket with the details buttons', async ( { page } ) => {
	await createTicket( page, uniqueTitle( 'E2E move' ) );

	await page
		.locator( '.tf-details' )
		.getByRole( 'button', { name: 'In Progress' } )
		.click();

	await expect( page.locator( '.tf-details .tf-badge' ) ).toHaveText(
		'In Progress'
	);
} );
