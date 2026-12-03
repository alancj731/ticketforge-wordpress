/**
 * The workspace is private: visitors see the landing page and must log in for the rest.
 */
import { test, expect } from '@playwright/test';

test.describe( 'anonymous visitor', () => {
	test( 'sees the public landing page', async ( { page } ) => {
		await page.goto( '/' );
		await expect(
			page.getByRole( 'link', { name: /log in/i } ).first()
		).toBeVisible();
	} );

	test( 'is sent to the login form from the ticket list', async ( {
		page,
	} ) => {
		await page.goto( '/tickets/' );
		await expect( page ).toHaveURL( /wp-login\.php\?redirect_to=/ );
	} );

	test( 'cannot tell whether a ticket exists', async ( { page } ) => {
		// Same response for a real key and a made-up one: no information leaks.
		await page.goto( '/tickets/WEB-1/' );
		const real = page.url().replace( /WEB-1/g, 'KEY' );
		await page.goto( '/tickets/WEB-999999/' );
		const fake = page.url().replace( /WEB-999999/g, 'KEY' );
		expect( fake ).toBe( real );
	} );
} );
