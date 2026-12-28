<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Email_lib;
use App\Libraries\Password_reset;
use App\Models\Employee;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Controllers\SignsInTrait;

require_once __DIR__ . '/../Controllers/SignsInTrait.php';

/**
 * @internal
 */
final class PasswordResetTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use SignsInTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;

    /**
     * @var list<string>
     */
    private array $sent = [];

    private Password_reset $reset;

    protected function setUp(): void
    {
        parent::setUp();
        $this->beginIsolation();
        $mailer = $this->createMock(Email_lib::class);
        $mailer->method('sendEmail')->willReturnCallback(function (string $to, string $subject, string $message): bool {
            preg_match('/\b\d{6}\b/', $message, $code);
            $this->sent[] = $code[0];

            return true;
        });
        $this->reset = new Password_reset('127.0.0.1', null, $mailer);
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    private function worksFor(string $username, string $password): bool
    {
        return model(Employee::class)->check_password($username, $password);
    }

    public function testACodeWorksOnce(): void
    {
        $this->insertEmployee();
        $this->reset->sendCode('nonadmin');
        $this->assertTrue($this->reset->resetWithCode('nonadmin', $this->sent[0], 'brandnew99'));
        $this->assertTrue($this->worksFor('nonadmin', 'brandnew99'));
        $this->assertFalse($this->worksFor('nonadmin', 'password123'));
        $this->assertFalse($this->reset->resetWithCode('nonadmin', $this->sent[0], 'another999'));
    }

    public function testGuessingOldAndExpiredCodesFails(): void
    {
        $id = $this->insertEmployee();
        $this->insertEmployee(['username' => 'other', 'email' => 'other@test.com']);
        $this->reset->sendCode('nonadmin');
        $this->reset->sendCode('nonadmin');
        if ($this->sent[0] !== $this->sent[1]) {
            $this->assertFalse($this->reset->resetWithCode('nonadmin', $this->sent[0], 'brandnew99'), 'replaced code');
        }
        $this->assertFalse($this->reset->resetWithCode('other', $this->sent[1], 'brandnew99'), 'someone else');

        for ($i = 0; $i < 5; $i++) {
            $this->reset->resetWithCode('nonadmin', 'wrong', 'brandnew99');
        }
        $this->assertFalse($this->reset->resetWithCode('nonadmin', $this->sent[1], 'brandnew99'), 'after five wrong tries');

        $this->reset->sendCode('nonadmin');
        db_connect()->table('password_resets')->where('person_id', $id)->update(['expires_at' => '2020-01-01 00:00:00']);
        $this->assertFalse($this->reset->resetWithCode('nonadmin', $this->sent[2], 'brandnew99'), 'expired');
        $this->assertTrue($this->worksFor('nonadmin', 'password123'));

        $this->reset->sendCode('nobody');
        $this->assertCount(3, $this->sent);
    }

    public function testOnlyAnAdministratorCanApprove(): void
    {
        $this->insertEmployee();
        $this->insertEmployee(['username' => 'cashier2', 'email' => 'c2@test.com']);
        db_connect()->table('employees')->where('person_id', 1)->update(['username' => 'boss', 'password' => password_hash('bosspass1', PASSWORD_DEFAULT), 'hash_version' => 2]);

        $this->assertSame('Login.reset_manager_wrong', $this->reset->resetWithManager('nonadmin', 'cashier2', 'password123', 'brandnew99'));
        $this->assertSame('Login.reset_manager_wrong', $this->reset->resetWithManager('nonadmin', 'boss', 'wrong', 'brandnew99'));
        $this->assertSame('Login.reset_no_employee', $this->reset->resetWithManager('nobody', 'boss', 'bosspass1', 'brandnew99'));
        $this->assertTrue($this->worksFor('nonadmin', 'password123'));

        $this->assertNull($this->reset->resetWithManager('nonadmin', 'boss', 'bosspass1', 'brandnew99'));
        $this->assertTrue($this->worksFor('nonadmin', 'brandnew99'));
        $this->assertSame(1, (int) db_connect()->table('password_resets')->where('method', 'manager')->get()->getRow()->approved_by);
    }
}
