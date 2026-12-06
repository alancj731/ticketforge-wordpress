<?php
/**
 * Login limit (web/app/mu-plugins/ticketforge-login-limit.php) integration tests.
 *
 * @package Ticketforge\Tests
 */

declare(strict_types=1);

namespace Ticketforge\Tests\Integration;

use Ticketforge\Site\LoginLimit;
use WP_Error;
use WP_User;

final class LoginLimitTest extends TestCase {

	private const PASSWORD = 'correct horse battery staple';

	private static string $previous_addr;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 2 ) . '/web/app/mu-plugins/ticketforge-login-limit.php';
		self::$previous_addr = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
	}

	public function set_up(): void {
		parent::set_up();
		// The test framework restores hooks after every test, so attach them again each time.
		LoginLimit\register();
		self::factory()->user->create(
			[
				'user_login' => 'alice',
				'user_pass'  => self::PASSWORD,
			]
		);
		$this->from( '203.0.113.10' );
		LoginLimit\reset();
	}

	public function tear_down(): void {
		LoginLimit\reset();
		$_SERVER['REMOTE_ADDR'] = self::$previous_addr;
		parent::tear_down();
	}

	public function test_four_failures_do_not_lock(): void {
		$this->fail_logins( LoginLimit\MAX_FAILURES - 1 );

		$this->assertInstanceOf( WP_User::class, $this->login( self::PASSWORD ) );
	}

	public function test_fifth_failure_locks_even_the_correct_password(): void {
		$this->fail_logins( LoginLimit\MAX_FAILURES );

		$result = $this->login( self::PASSWORD );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( LoginLimit\ERROR_CODE, $result->get_error_code() );
		$this->assertStringContainsString( 'Try again in 15 minutes', $result->get_error_message() );
	}

	public function test_lock_is_per_address(): void {
		$this->fail_logins( LoginLimit\MAX_FAILURES );

		$this->from( '198.51.100.7' );
		$this->assertInstanceOf( WP_User::class, $this->login( self::PASSWORD ) );
	}

	public function test_successful_login_does_not_reset_the_count(): void {
		$this->fail_logins( LoginLimit\MAX_FAILURES - 1 );
		$this->assertInstanceOf( WP_User::class, $this->login( self::PASSWORD ) );
		$this->fail_logins( 1 );

		$this->assertSame( LoginLimit\ERROR_CODE, $this->login( self::PASSWORD )->get_error_code() );
	}

	public function test_ipv6_addresses_are_grouped_by_64(): void {
		for ( $i = 1; $i <= LoginLimit\MAX_FAILURES; $i++ ) {
			$this->from( "2001:db8:1:2::{$i}" );
			$this->fail_logins( 1 );
		}

		$this->from( '2001:db8:1:2:ffff::99' );
		$this->assertSame( LoginLimit\ERROR_CODE, $this->login( self::PASSWORD )->get_error_code() );

		$this->from( '2001:db8:1:3::1' );
		$this->assertInstanceOf( WP_User::class, $this->login( self::PASSWORD ) );
	}

	public function test_forged_forwarded_header_is_ignored(): void {
		$this->fail_logins( LoginLimit\MAX_FAILURES );

		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.99';
		try {
			$this->assertSame( LoginLimit\ERROR_CODE, $this->login( self::PASSWORD )->get_error_code() );
		} finally {
			unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
		}
	}

	public function test_without_an_address_nothing_is_limited(): void {
		unset( $_SERVER['REMOTE_ADDR'] );
		$this->fail_logins( LoginLimit\MAX_FAILURES * 2 );

		$this->assertInstanceOf( WP_User::class, $this->login( self::PASSWORD ) );
	}

	public function test_application_passwords_are_off_while_locked(): void {
		// Application passwords normally need HTTPS; tests run without it.
		add_filter( 'wp_is_application_passwords_available', '__return_true', 5 );
		$this->assertTrue( wp_is_application_passwords_available() );

		do_action( 'application_password_failed_authentication', new WP_Error( 'incorrect_password' ) );
		$this->fail_logins( LoginLimit\MAX_FAILURES - 1 );

		$this->assertFalse( wp_is_application_passwords_available() );
	}

	/**
	 * Pretend the request comes from this address.
	 *
	 * @param string $ip Address.
	 */
	private function from( string $ip ): void {
		$_SERVER['REMOTE_ADDR'] = $ip;
	}

	/**
	 * Log in as alice.
	 *
	 * @param string $password Password.
	 * @return WP_User|WP_Error
	 */
	private function login( string $password ) {
		return wp_authenticate( 'alice', $password );
	}

	/**
	 * Fail to log in $times times.
	 *
	 * @param int $times How many.
	 */
	private function fail_logins( int $times ): void {
		for ( $i = 0; $i < $times; $i++ ) {
			$this->assertInstanceOf( WP_Error::class, $this->login( 'wrong-' . $i ) );
		}
	}
}
