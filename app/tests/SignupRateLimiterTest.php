<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\SignupRateLimiter;
use App\Support\Db;
use App\Support\Logger;
use PHPUnit\Framework\TestCase;

/**
 * POST /inscription throttle. Integration test against the real dev DB, like
 * AuthServiceTest. Uses TEST-NET-3 addresses (RFC 5737) so it can never count
 * toward a real browser's limit. The global ceiling isn't exercised: it would
 * need 60 rows and would block manual testing on the dev DB for an hour.
 */
final class SignupRateLimiterTest extends TestCase
{
    private const string EMAIL = 'signupratelimitertest@example.invalid';

    private Db $db;
    private SignupRateLimiter $limiter;

    protected function setUp(): void
    {
        $this->db = new Db(['host' => '127.0.0.1', 'port' => 3307, 'name' => 'membership', 'user' => 'membership', 'password' => 'membership']);
        $this->limiter = new SignupRateLimiter($this->db, new Logger(sys_get_temp_dir() . '/signup_limiter_test.log'));
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    private function cleanUp(): void
    {
        $this->db->pdo()->exec("DELETE FROM signup_attempts WHERE email LIKE '%@example.invalid' OR ip LIKE '203.0.113.%'");
    }

    public function testTheSameEmailIsStoppedAfterThreeAttempts(): void
    {
        self::assertTrue($this->limiter->attempt(self::EMAIL, '203.0.113.10'));
        self::assertTrue($this->limiter->attempt(self::EMAIL, '203.0.113.11'));
        self::assertTrue($this->limiter->attempt(self::EMAIL, '203.0.113.12'));
        self::assertFalse($this->limiter->attempt(self::EMAIL, '203.0.113.13'));
    }

    public function testTheSameAddressIsStoppedAfterTenAttempts(): void
    {
        for ($i = 0; $i < 10; $i++) {
            self::assertTrue($this->limiter->attempt("rl{$i}@example.invalid", '203.0.113.20'));
        }
        self::assertFalse($this->limiter->attempt('rl10@example.invalid', '203.0.113.20'));
        self::assertTrue($this->limiter->attempt('rl10@example.invalid', '203.0.113.21'));
    }
}
