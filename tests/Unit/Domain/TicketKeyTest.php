<?php
/**
 * Ticket and project key tests.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Unit\Domain;

use PHPUnit\Framework\TestCase;
use Ticketforge\Domain\Exception\ValidationFailed;
use Ticketforge\Domain\ProjectKey;
use Ticketforge\Domain\TicketKey;

final class TicketKeyTest extends TestCase {

	public function test_parses_and_normalises_case(): void {
		$key = TicketKey::parse( ' web-42 ' );

		$this->assertSame( 'WEB', $key->project_key );
		$this->assertSame( 42, $key->number );
		$this->assertSame( 'WEB-42', (string) $key );
	}

	/**
	 * Strings that must never parse.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function invalid_keys(): iterable {
		yield 'no number' => [ 'WEB' ];
		yield 'zero' => [ 'WEB-0' ];
		yield 'leading zero' => [ 'WEB-007' ];
		yield 'starts with digit' => [ '1WEB-3' ];
		yield 'single letter project' => [ 'W-3' ];
		yield 'sql injection attempt' => [ "WEB-1' OR 1=1" ];
		yield 'empty' => [ '' ];
	}

	/**
	 * Invalid strings throw.
	 *
	 * @dataProvider invalid_keys
	 *
	 * @param string $raw Input.
	 */
	public function test_rejects_invalid_keys( string $raw ): void {
		$this->assertNull( TicketKey::try_parse( $raw ) );

		$this->expectException( ValidationFailed::class );
		TicketKey::parse( $raw );
	}

	public function test_value_equality(): void {
		$this->assertTrue( TicketKey::parse( 'WEB-1' )->equals( new TicketKey( 'WEB', 1 ) ) );
		$this->assertFalse( TicketKey::parse( 'WEB-1' )->equals( new TicketKey( 'API', 1 ) ) );
	}

	public function test_constructor_validates(): void {
		$this->expectException( ValidationFailed::class );
		new TicketKey( 'web', 1 );
	}

	/**
	 * Key suggestions.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function names(): iterable {
		yield 'two words' => [ 'Web Platform', 'WP' ];
		yield 'one word' => [ 'Billing', 'BILL' ];
		yield 'punctuation' => [ 'mobile-app (iOS)', 'MAI' ];
		yield 'starts with a digit' => [ '3D Printer', 'P3P' ];
		yield 'empty' => [ '', 'PRJ' ];
	}

	/**
	 * Suggested keys are always valid.
	 *
	 * @dataProvider names
	 *
	 * @param string $name     Project name.
	 * @param string $expected Suggested key.
	 */
	public function test_suggests_valid_project_keys( string $name, string $expected ): void {
		$suggested = ProjectKey::suggest( $name );

		$this->assertSame( $expected, $suggested );
		$this->assertTrue( ProjectKey::is_valid( $suggested ) );
	}
}
