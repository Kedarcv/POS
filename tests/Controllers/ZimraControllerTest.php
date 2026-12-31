<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Models\Zimra_settings;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

require_once __DIR__ . '/SignsInTrait.php';

/**
 * @internal
 */
final class ZimraControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use SignsInTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->beginIsolation();
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    public function testOnlySomeoneWhoManagesSettingsCanChangeTheSetUp(): void
    {
        $this->signIn($this->insertEmployee([], ['home', 'sales', 'zimra']));
        $before = model(Zimra_settings::class)->getSingleton();

        foreach (['save_settings', 'register_device', 'use_certificate'] as $action) {
            $this->post('zimra/' . $action, ['enabled' => '1', 'default_hs_code' => '12345678', 'device_id' => '5', 'environment' => 'test']);
        }
        $after = model(Zimra_settings::class)->getSingleton();
        $this->assertSame([$before->enabled, $before->default_hs_code, $before->device_id], [$after->enabled, $after->default_hs_code, $after->device_id]);
    }

    public function testItCannotBeSwitchedOnWithoutADevice(): void
    {
        $this->signIn(1);
        $this->post('zimra/save_settings', ['enabled' => '1', 'untaxed_tax_id' => '', 'default_hs_code' => '', 'day_close_time' => '20:00', 'default_currency' => 'USD']);
        $this->assertSame(0, (int) model(Zimra_settings::class)->getSingleton()->enabled);
    }
}
