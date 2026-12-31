<?php

namespace Tests\Controllers;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

require_once __DIR__ . '/SignsInTrait.php';

class ReportsControllerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use SignsInTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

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

    public function testReportWithoutItsPermissionIsRefused(): void
    {
        $this->signIn($this->insertEmployee([], ['home', 'reports', 'reports_items']), 'home');

        $response = $this->get('/reports/summary_sales/2026-01-01/2026-01-31/complete/all/0');

        $response->assertRedirect();
        $this->assertStringContainsString('no_access/reports/reports_sales', $response->getRedirectUrl());
    }

    public function testVisitorIsSentToLogin(): void
    {
        $response = $this->get('/reports');

        $response->assertRedirect();
        $this->assertStringContainsString('login', $response->getRedirectUrl());
    }

    public function testTheReportListAndReturnedGoodsOpen(): void
    {
        $this->signIn(1);
        $this->get('/reports')->assertOK();
        $this->get('/reports/returned_goods?from=2026-01-01&to=nonsense&reason=%27x')->assertOK();

        $this->signIn($this->insertEmployee([], ['home', 'reports', 'reports_items']), 'home');
        $this->get('/reports/returned_goods')->assertRedirect();
    }
}
