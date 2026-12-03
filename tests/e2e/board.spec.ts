/**
 * The Kanban board: drag-and-drop and the keyboard-friendly "Move to" menu.
 * Both call the REST API from the browser, then re-render the board from the server.
 */
import { test, expect, type Page } from '@playwright/test';
import { createTicket, E2E_PROJECT, storageFile, uniqueTitle } from './helpers';

test.use( { storageState: storageFile( 'alex' ) } );

const column = ( page: Page, status: string ) =>
	page.locator( `.tf-board__column--${ status }` );

/**
 * Drag a card onto a column's header. Playwright aims at the middle of the target by
 * default, and a long column's middle can be off-screen: a page can't scroll during a
 * native drag, so the drop would miss. The header is always in view.
 *
 * @param page   Page.
 * @param key    Card's ticket key.
 * @param status Target column.
 */
const dragCard = ( page: Page, key: string, status: string ) =>
	card( page, key ).dragTo(
		column( page, status ).locator( '.tf-board__heading' )
	);

const card = ( page: Page, key: string ) =>
	page.locator( `.tf-card[data-wp-key="${ key }"]` );

/**
 * Open the board and wait until its JavaScript is running. The HTML arrives first and the
 * script module loads after it, so dragging too early would hit cards with no handlers.
 *
 * @param page Logged-in page.
 */
async function openBoard( page: Page ) {
	await page.goto( `/projects/${ E2E_PROJECT.toLowerCase() }/` );
	await expect( page.locator( '.tf-board.is-hydrated' ) ).toBeVisible();
}

test( 'drag a card to another column', async ( { page } ) => {
	const key = await createTicket( page, uniqueTitle( 'E2E drag' ) );
	await openBoard( page );
	await expect(
		column( page, 'todo' ).locator( card( page, key ) )
	).toBeVisible();

	await dragCard( page, key, 'in_progress' );

	await expect(
		column( page, 'in_progress' ).locator( card( page, key ) )
	).toBeVisible();
	// It was saved on the server, not just moved on screen.
	await page.reload();
	await expect(
		column( page, 'in_progress' ).locator( card( page, key ) )
	).toBeVisible();
} );

test( 'move a card with its menu', async ( { page } ) => {
	const key = await createTicket( page, uniqueTitle( 'E2E menu' ) );
	await openBoard( page );

	await card( page, key )
		.getByRole( 'combobox' )
		.selectOption( 'in_progress' );

	await expect(
		column( page, 'in_progress' ).locator( card( page, key ) )
	).toBeVisible();
} );

test( 'an illegal move is refused', async ( { page } ) => {
	const key = await createTicket( page, uniqueTitle( 'E2E illegal' ) );
	await openBoard( page );

	// The workflow does not allow To Do → Done; the drop is rejected and the card stays.
	await dragCard( page, key, 'done' );

	await expect(
		column( page, 'todo' ).locator( card( page, key ) )
	).toBeVisible();
	await expect(
		column( page, 'done' ).locator( card( page, key ) )
	).toHaveCount( 0 );
} );
