/**
 * Playwright end-to-end tests: a real browser against the running stack.
 *
 *   make e2e                      run headless in the Playwright container
 *   npx playwright show-report    open the HTML report after a run
 *
 * Tests share one database, so they run one at a time and each test creates the
 * data it changes (unique titles), instead of relying on seeded tickets staying put.
 */
import { defineConfig, devices } from '@playwright/test';

const isCI = !! process.env.CI;

export default defineConfig( {
	testDir: './tests/e2e',
	fullyParallel: false,
	workers: 1,
	forbidOnly: isCI, // A forgotten test.only() must not silently skip the rest in CI.
	retries: isCI ? 1 : 0,
	reporter: isCI
		? [ [ 'list' ], [ 'html', { open: 'never' } ], [ 'github' ] ]
		: [ [ 'list' ], [ 'html', { open: 'never' } ] ],
	use: {
		baseURL: process.env.E2E_BASE_URL ?? 'http://localhost:8080',
		trace: 'on-first-retry', // A step-by-step recording of failures, viewable in the report.
		screenshot: 'only-on-failure',
		video: 'retain-on-failure',
	},
	projects: [
		// Logs in once per user and saves the cookies; the other tests reuse them.
		{ name: 'setup', testMatch: /auth\.setup\.ts/ },
		{
			name: 'chromium',
			use: { ...devices[ 'Desktop Chrome' ] },
			dependencies: [ 'setup' ],
		},
	],
} );
