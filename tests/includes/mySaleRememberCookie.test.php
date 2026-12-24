<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

// 20261221 CL/SS SST-815 Created. The flags of Mit salg's remember cookie (mySaleRememberCookieOptions(),
//                mysale/mySaleRemember.php): Secure also behind a proxy that ends HTTPS and says so in X-Forwarded-Proto.

require_once __DIR__ . '/../../mysale/mySaleRemember.php';

final class mySaleRememberCookie extends TestCase
{
    private array $server = [];

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
    }

    public function test_secure_on_https(): void
    {
        $_SERVER['HTTPS'] = 'on';
        $this->assertTrue(mySaleRememberCookieOptions(1900000000)['secure']);
    }

    public function test_secure_behind_a_proxy_that_ends_https(): void
    {
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        $this->assertTrue(mySaleRememberCookieOptions(1900000000)['secure']);
    }

    public function test_not_secure_on_plain_http(): void
    {
        $_SERVER['HTTPS'] = 'off';
        $this->assertFalse(mySaleRememberCookieOptions(1900000000)['secure']);
    }

    public function test_http_only_and_lax_for_mit_salgs_folder(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/saldi/mysale/mysale.php';
        $options = mySaleRememberCookieOptions(1900000000);
        $this->assertSame(['expires' => 1900000000, 'path' => '/saldi/mysale/', 'httponly' => true, 'samesite' => 'Lax'],
            array_diff_key($options, ['secure' => true]));
    }
}
