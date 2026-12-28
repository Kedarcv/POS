<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Libraries\Shop_features;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/SignsInTrait.php';

/**
 * @internal
 */
final class PrintOperatorTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use SignsInTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private int $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->beginIsolation();
        $this->operator = $this->insertEmployee(['username' => 'printer'], ['home', 'printjobs', 'machines']);
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    public function testTheMenuIsOnlyThePrintShop(): void
    {
        $items = array_merge(...array_column(Shop_features::menu(['home', 'printjobs', 'machines']), 'items'));
        $this->assertSame(['printjobs', 'printjobs/myjobs', 'printjobs/history', 'printjobs/performance', 'printjobs/materials', 'machines'], $items);
        $this->assertFalse(Shop_features::isPrintOperator(['home', 'printjobs', 'sales']));
        $this->assertFalse(Shop_features::isPrintOperator(['home', 'machines']));
    }

    #[DataProvider('provideTheyStartAtTheJobs')]
    public function testTheyStartAtTheJobs(string $page): void
    {
        $this->signIn($this->operator);
        $result = $this->get($page);
        $result->assertRedirect();
        $this->assertStringEndsWith('/printjobs', $result->getRedirectUrl());
    }

    public static function provideTheyStartAtTheJobs(): iterable
    {
        yield ['dashboard'];

        yield ['home'];
    }

    #[DataProvider('provideOfficePagesAreClosed')]
    public function testOfficePagesAreClosed(string $method, string $page): void
    {
        $this->signIn($this->operator);
        $result = $method === 'get' ? $this->get($page) : $this->post($page, []);
        $result->assertRedirect();
        $this->assertStringNotContainsString('login', (string) $result->getRedirectUrl());
    }

    public static function provideOfficePagesAreClosed(): iterable
    {
        foreach (['printjobs/new', 'printjobs/pricing', 'printjobs/processes', 'printjobs/settings', 'printjobs/sync', 'printjobs/edit/1', 'machines/new'] as $page) {
            yield $page => ['get', $page];
        }

        foreach (['printjobs/save', 'printjobs/delete/1', 'printjobs/assign/1', 'printjobs/save_pricing', 'printjobs/save_settings', 'printjobs/save_material', 'printjobs/receive_material/1', 'machines/save', 'machines/delete/1'] as $page) {
            yield $page => ['post', $page];
        }
    }

    public function testTheirPagesShowTheWorkAndNoMoney(): void
    {
        db_connect()->table('print_jobs')->insert(['job_number' => 'PRINT-OP-1', 'job_type' => 'banner', 'quantity' => 3, 'total_cost' => 987.65, 'unit_cost' => 329.21, 'status' => 'pending', 'notes' => 'Red banner', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $id = db_connect()->insertID();

        foreach (['printjobs', "printjobs/view/{$id}", 'printjobs/myjobs', 'printjobs/history', 'printjobs/performance', 'printjobs/materials', 'machines'] as $page) {
            $this->signIn($this->operator);
            $result = $this->get($page);
            $result->assertStatus(200);
            $html = (string) $result->response()->getBody();
            $this->assertStringContainsString('printjobs/myjobs', $html, $page);

            foreach (['987.65', '329.21', 'printjobs/pricing', 'printjobs/settings', 'printjobs/edit', 'printjobs/new"', 'printjobs/delete/', 'machines/new', 'sales/receipt', 'OPEN POS'] as $hidden) {
                $this->assertStringNotContainsString($hidden, $html, "{$page} shows {$hidden}");
            }
        }
        $this->signIn(1);
        $this->assertStringContainsString('987.65', (string) $this->get("printjobs/view/{$id}")->response()->getBody());
    }

    public function testTheyMakeTheirOwnJobAndItIsOnTheirList(): void
    {
        $this->signIn($this->operator);
        $this->assertStringNotContainsString('total_cost', (string) $this->get('printjobs/mine')->response()->getBody());
        $this->signIn($this->operator);
        $this->post('printjobs/mine', $this->job(['client_name' => 'Rudo', 'total_cost' => '5', 'assigned_to' => '1', 'status' => 'collected']))->assertRedirect();

        $job = db_connect()->table('print_jobs')->orderBy('id', 'DESC')->get()->getRow();
        $this->assertSame("Customer: Rudo\nTwo red banners", $job->notes);
        $this->assertSame([$this->operator, $this->operator, 0.0, 'pending'], [(int) $job->assigned_to, (int) $job->accepted_by, (float) $job->total_cost, $job->status]);
        $this->assertSame([6, $this->operator], [(int) $job->difficulty, (int) $job->difficulty_by]);
        $this->signIn($this->operator);
        $this->assertStringContainsString($job->job_number, (string) $this->get('printjobs/myjobs')->response()->getBody());
        $this->signIn(1);
        $this->assertStringContainsString('No price yet', (string) $this->get('printjobs')->response()->getBody());
    }

    public function testTheyChangeOnlyTheirOwnJobsAndOnlyBeforeThePrice(): void
    {
        $db = db_connect();
        $this->signIn($this->operator);
        $this->post('printjobs/mine', $this->job());
        $id = (int) $db->table('print_jobs')->selectMax('id')->get()->getRow()->id;

        $change = function (string $notes) use ($db, $id): string {
            $this->signIn($this->operator);
            $this->post("printjobs/mine/{$id}", $this->job(['notes' => $notes]))->assertRedirect();

            return $db->table('print_jobs')->where('id', $id)->get()->getRow()->notes;
        };
        $this->assertSame('Changed', $change('Changed'));
        $this->signIn($this->operator);
        $this->post("printjobs/mine/{$id}", $this->job(['notes' => 'Changed', 'difficulty' => '9']));
        $this->assertSame(9, (int) $db->table('print_jobs')->where('id', $id)->get()->getRow()->difficulty);
        $db->table('print_jobs')->where('id', $id)->update(['total_cost' => 20]);
        $this->assertSame('Changed', $change('After the price'));
        $db->table('print_jobs')->where('id', $id)->update(['total_cost' => 0, 'sent_by' => 1]);
        $this->assertSame('Changed', $change('Not my job'));
    }

    public function testAnIncompleteJobIsNotSaved(): void
    {
        $before = db_connect()->table('print_jobs')->countAllResults();

        foreach ([['quantity' => '0'], ['notes' => ''], ['job_type' => 'castle'], ['priority' => 'now'], ['deadline' => 'someday'], ['difficulty' => ''], ['difficulty' => '11']] as $wrong) {
            $this->signIn($this->operator);
            $this->post('printjobs/mine', $this->job($wrong))->assertRedirect();
        }
        $this->assertSame($before, db_connect()->table('print_jobs')->countAllResults());
    }

    public function testTheirProfileIsARealPageWithTheMenu(): void
    {
        $this->signIn($this->operator);
        $html = (string) $this->get("home/changePassword/{$this->operator}")->response()->getBody();
        $this->assertStringContainsString('printjobs/myjobs', $html);
        $this->assertStringContainsString('Save new password', $html);
        $this->assertStringContainsString('printer', $html);
    }

    private function job(array $change = []): array
    {
        return $change + ['job_type' => 'banner', 'quantity' => '2', 'difficulty' => '6', 'priority' => 'normal', 'notes' => 'Two red banners', 'finish' => 'matte', 'colors' => 'full_color', 'machine' => '', 'material' => '', 'width_mm' => '', 'height_mm' => '', 'client_phone' => '', 'deadline' => ''];
    }
}
