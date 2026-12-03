<?php
/**
 * A "walking skeleton" test: proves the test runner, autoloader and CI pipeline
 * are wired up before there is any real code to test.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ToolchainTest extends TestCase {

	public function test_runs_on_a_supported_php_version(): void {
		$this->assertGreaterThanOrEqual( 80300, PHP_VERSION_ID, 'Ticketforge requires PHP 8.3 or newer.' );
	}

	public function test_composer_autoloader_is_available(): void {
		$this->assertTrue( class_exists( \Roots\WPConfig\Config::class ) );
	}
}
