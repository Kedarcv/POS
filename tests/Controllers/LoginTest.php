<?php

declare(strict_types=1);

namespace Tests\Controllers;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;

/**
 * @internal
 */
final class LoginTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;

    protected function setUp(): void
    {
        parent::setUp();
        Services::resetSingle('throttler');
        cache()->clean();
        db_connect()->table('employees')->where('person_id', 1)->update(['username' => 'admin', 'password' => password_hash('right-password', PASSWORD_DEFAULT), 'hash_version' => '2']);
    }

    public function testGuessingIsStoppedAndTheRightPasswordWaitsToo(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->assertStringNotContainsString(lang('Login.reset_too_many'), $this->try('wrong' . $i));
        }
        $this->assertStringContainsString(lang('Login.reset_too_many'), $this->try('wrong'));
        $this->assertStringContainsString(lang('Login.reset_too_many'), $this->try('right-password'));
    }

    public function testSigningInOftenIsNotHeldUp(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $_SESSION = [];
            $this->post('login', ['username' => 'admin', 'password' => 'right-password'])->assertRedirect();
        }
    }

    private function try(string $password): string
    {
        $_SESSION = [];

        return (string) $this->post('login', ['username' => 'admin', 'password' => $password])->response()->getBody();
    }
}
