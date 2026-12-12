<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use App\Core\CSRF;
use App\Core\Session;

class CSRFTest extends TestCase
{
    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
    }

    public function testTokenGeneration()
    {
        $token = CSRF::token();
        $this->assertNotEmpty($token);
        $this->assertEquals(64, strlen($token));
        // Calling token again should return the same active session token
        $this->assertEquals($token, CSRF::token());
    }

    public function testValidationSucceedsWithValidToken()
    {
        $token = CSRF::token();
        $this->assertTrue(CSRF::validate($token));
    }

    public function testValidationFailsWithInvalidToken()
    {
        CSRF::token();
        $this->assertFalse(CSRF::validate('invalid_token_value_12345'));
    }

    public function testValidationFailsWithEmptyToken()
    {
        CSRF::token();
        $this->assertFalse(CSRF::validate(''));
    }
}
