<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Libraries\Print_shop;
use App\Libraries\Print_ticket;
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
        $this->assertSame(['printjobs', 'printjobs/myjobs', 'printjobs/history', 'printjobs/materials', 'printjobs/clients', 'printjobs/printer', 'machines'], $items);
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
        foreach (['printjobs/new', 'printjobs/pricing', 'printjobs/processes', 'printjobs/settings', 'printjobs/sync', 'printjobs/performance', 'printjobs/edit/1', 'customers', 'items', 'config', 'employees', 'reports', 'sales', 'branches'] as $page) {
            yield $page => ['get', $page];
        }

        foreach (['printjobs/save', 'printjobs/delete/1', 'printjobs/assign/1', 'printjobs/difficulty/1', 'printjobs/save_pricing', 'printjobs/save_settings', 'printjobs/delete_material/1', 'machines/delete/1', 'customers/save/1'] as $page) {
            yield $page => ['post', $page];
        }
    }

    public function testTheirPagesShowTheWorkAndNoMoney(): void
    {
        db_connect()->table('print_jobs')->insert(['job_number' => 'PRINT-OP-1', 'job_type' => 'banner', 'quantity' => 3, 'total_cost' => 987.65, 'unit_cost' => 329.21, 'status' => 'pending', 'notes' => 'Red banner', 'difficulty' => 7, 'assigned_to' => $this->operator, 'accepted_by' => $this->operator, 'accepted_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $id = db_connect()->insertID();
        (new Print_shop())->setDifficulty($id, 8, 1);
        $this->signIn($this->operator);
        $this->post("printjobs/difficulty/{$id}", ['difficulty' => '10']);
        $this->assertSame(8, (int) db_connect()->table('print_jobs')->where('id', $id)->get()->getRow()->difficulty);

        foreach (['printjobs/mine', 'printjobs', "printjobs/view/{$id}", 'printjobs/myjobs', 'printjobs/history', 'printjobs/log', 'printjobs/materials', 'printjobs/clients', 'printjobs/printer', "printjobs/slip/{$id}", 'machines'] as $page) {
            $this->signIn($this->operator);
            $result = $this->get($page);
            $result->assertStatus(200);
            $html = (string) $result->response()->getBody();
            $this->assertStringContainsString('printjobs/myjobs', $html, $page);

            foreach (['987.65', '329.21', 'printjobs/pricing', 'printjobs/settings', 'printjobs/edit', 'printjobs/new"', 'printjobs/delete/', 'machines/delete', 'delete_material', 'sales/receipt', 'OPEN POS', 'printjobs/performance', 'ifficulty', 'score-job', 'out of 10', 'How hard'] as $hidden) {
                $this->assertStringNotContainsString($hidden, $html, "{$page} shows {$hidden}");
            }
        }
        $this->signIn(1);
        $html = (string) $this->get("printjobs/view/{$id}")->response()->getBody();
        $this->assertStringContainsString('987.65', $html);
        $this->assertStringContainsString('8 / 10', $html);
    }

    public function testTheyConnectTheirOwnTicketPrinter(): void
    {
        $this->signIn($this->operator);
        $page = $this->get('printjobs/printer');
        $page->assertSee('Set up my printer');
        $page->assertSee('Did it come out, with a barcode?');
        $this->signIn($this->operator);
        $file = $this->get('printjobs/printer/setup')->response();
        ob_start();
        $file->sendBody();
        $script = (string) ob_get_clean();
        $this->assertStringContainsString("\$for = 'tickets'", $script);
        $this->assertStringNotContainsString('{{', $script);
        $this->assertDoesNotMatchRegularExpression('/(?<!\r)\n/', $script);
    }

    public function testTheTicketSaysWhatTheJobIsButNotThePrice(): void
    {
        helper('locale');
        $job = (object) ['job_number' => 'PRINT-2026-012', 'job_type' => 'banner', 'quantity' => 2, 'width_mm' => 1200, 'height_mm' => 600, 'material' => 'PVC', 'client_phone' => '0771234567', 'notes' => "Chipó’s café\n" . str_repeat('long words ', 40),
            'deadline' => '2026-12-31 15:00:00', 'created_at' => '2026-12-31 09:00:00', 'total_cost' => 987.65, 'paid_amount' => 0, 'price_source' => 'list', 'design_fee' => 0, 'status' => 'printing'];
        $ticket = Print_ticket::text($job, 'Chipó Moyo');
        $this->assertSame('PRINT-2026-012', $ticket['reference']);

        foreach (['Customer: Chipo Moyo', 'Quantity: 2', 'Size: 1200 x 600 mm', 'Material: PVC', "Details: Chipo's cafe", 'Needed by: 31/12/2026 15:00', 'NOT PAID'] as $text) {
            $this->assertStringContainsString($text, $ticket['body']);
        }
        $this->assertStringNotContainsString('987', implode($ticket));
        $this->assertDoesNotMatchRegularExpression('/[^\x20-\x7e\n]/', implode($ticket));
        $this->assertLessThan(900, strlen(implode($ticket)), 'It has to fit in a link.');
        $job->paid_amount = 987.65;
        $this->assertStringContainsString('Payment: PAID', Print_ticket::text($job)['body']);
    }

    public function testEachPersonsWorkIsInOrderAndOnlyTheirOwn(): void
    {
        $other = $this->insertEmployee(['username' => 'otherprinter'], ['home', 'printjobs']);
        $add   = static function (string $number, string $status, int $worker, ?string $finished = null): void {
            $now = date('Y-m-d H:i:s');
            db_connect()->table('print_jobs')->insert(['job_number' => $number, 'job_type' => 'banner', 'quantity' => 1, 'status' => $status, 'assigned_to' => $worker, 'accepted_at' => $now, 'completed_at' => $finished, 'created_at' => $now, 'updated_at' => $now]);
        };
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $add('PRINT-T-STUCK', 'printing', $this->operator);
        db_connect()->table('print_jobs')->where('job_number', 'PRINT-T-STUCK')->update(['created_at' => $yesterday . ' 08:00:00']);
        $add('PRINT-T-QC', 'qc', $this->operator);
        $add('PRINT-T-NEW', 'pending', $this->operator);
        $add('PRINT-T-LATE', 'ready', $this->operator, date('Y-m-d 00:00:09'));
        $add('PRINT-T-EARLY', 'collected', $this->operator, date('Y-m-d 00:00:05'));
        $add('PRINT-T-OLD', 'ready', $this->operator, $yesterday . ' 10:00:00');
        $add('PRINT-T-GONE', 'collected', $this->operator, $yesterday . ' 09:00:00');
        $add('PRINT-T-THEIRS', 'ready', $other, date('Y-m-d 00:00:07'));

        $order = static function (string $html): array {
            preg_match_all('#<(?:strong|a href="[^"]*printjobs/view/\d+")>(PRINT-T-[A-Z]+)<#', $html, $found);

            return $found[1];
        };
        $this->signIn($this->operator);
        $html = (string) $this->get('printjobs/myjobs')->response()->getBody();
        $this->assertSame(['PRINT-T-NEW', 'PRINT-T-QC', 'PRINT-T-STUCK', 'PRINT-T-EARLY', 'PRINT-T-LATE', 'PRINT-T-OLD'], $order($html), 'Today in step order, then the backlog, then what is finished.');
        $this->assertStringContainsString('Today (2)', $html);
        $this->assertStringContainsString('Backlog: not finished on earlier days (1)', $html);
        $this->assertStringContainsString('Finished today (2)', $html);

        $this->signIn($this->operator);
        $html = (string) $this->get('printjobs/history', ['worker' => $other, 'from' => $yesterday, 'to' => date('Y-m-d')])->response()->getBody();
        $this->assertSame(['PRINT-T-EARLY', 'PRINT-T-LATE', 'PRINT-T-GONE', 'PRINT-T-OLD'], $order($html), 'Only their own, whoever they ask for.');
        $this->assertStringNotContainsString('name="worker"', $html);

        $this->signIn(1);
        $this->assertSame(['PRINT-T-THEIRS'], $order((string) $this->get('printjobs/history', ['worker' => $other])->response()->getBody()));
        $this->signIn(1);
        $board = (string) $this->get('printjobs')->response()->getBody();
        $this->assertMatchesRegularExpression('#PRINT-T-QC</a>.*?job-worker">.*?' . preg_quote($this->nameOf($this->operator), '#') . '#s', $board);
        $this->assertMatchesRegularExpression('#history\?worker=' . $this->operator . '&from=[^>]*>2 #', html_entity_decode($board));
    }

    public function testANewDayStartsAnEmptyBoardWithTheBacklogMarked(): void
    {
        $db = db_connect();
        $db->table('print_jobs')->update(['status' => 'cancelled'], '1 = 1');
        $yesterday = date('Y-m-d', strtotime('-1 day')) . ' 10:00:00';
        $now       = date('Y-m-d H:i:s');
        $add       = static function (string $number, string $status, string $made, ?string $finished, ?string $collected = null) use ($db, $now): void {
            // Paid for just now, so touched today whatever day it belongs to.
            $db->table('print_jobs')->insert(['job_number' => $number, 'job_type' => 'banner', 'quantity' => 1, 'status' => $status, 'created_at' => $made, 'updated_at' => $now, 'completed_at' => $finished]);
            if ($collected !== null) {
                $db->table('print_job_events')->insert(['print_job_id' => $db->insertID(), 'job_number' => $number, 'event' => 'status', 'to_status' => 'collected', 'created_at' => $collected]);
            }
        };
        $add('OPEN-NEW', 'printing', $now, null);
        $add('OPEN-OLD', 'printing', $yesterday, null);
        $add('READY-NEW', 'ready', $yesterday, $now);
        $add('READY-OLD', 'ready', $yesterday, $yesterday);
        $add('GONE-NEW', 'collected', $yesterday, $yesterday, $now);
        $add('GONE-OLD', 'collected', $yesterday, $yesterday, $yesterday);

        $jobs  = model(\App\Models\Printjob::class);
        $shown = array_map(static fn (array $step): array => [array_column($step['today'], 'job_number'), array_column($step['earlier'], 'job_number')], $jobs->getBoard());
        $this->assertSame([['OPEN-NEW'], ['OPEN-OLD']], $shown['printing']);
        $this->assertSame([['READY-NEW'], ['READY-OLD']], $shown['ready']);
        $this->assertSame([['GONE-NEW'], []], $shown['collected']);
        $this->assertSame(['new' => 1, 'finished' => 1, 'backlog' => 1, 'ready' => 2], $jobs->getDay());

        $this->signIn(1);
        $board = (string) $this->get('printjobs')->response()->getBody();
        $this->assertStringContainsString('Backlog, earlier days (1)', $board);
        $this->assertStringContainsString('Not collected, earlier days (1)', $board);
        $this->assertStringNotContainsString('GONE-OLD', $board);

        foreach (['OPEN-NEW' => 'new', 'OPEN-OLD' => 'backlog', 'READY-NEW' => 'finished ready', 'READY-OLD' => 'ready', 'GONE-NEW' => ''] as $number => $views) {
            $this->assertMatchesRegularExpression('#data-views="' . $views . '"[^>]*data-search="' . strtolower($number) . '#', $board, 'What its button shows.');
        }
        $this->signIn(1);
        $history = (string) $this->get('printjobs/history', ['q' => 'GONE'])->response()->getBody();
        $this->assertStringContainsString('GONE-OLD', $history);
        $this->assertStringNotContainsString('READY-OLD', $history);
        $customer = $db->table('people')->select('person_id, first_name, last_name')->where('person_id', 1)->get()->getRow();
        $db->table('print_jobs')->where('job_number', 'READY-NEW')->update(['customer_id' => 1]);
        $found = array_column($jobs->getFinished(0, null, null, false, $customer->first_name . ' ' . $customer->last_name), 'job_number');
        $this->assertSame(['READY-NEW'], $found);
        $this->assertSame([], $jobs->getFinished(0, null, null, false, "x' OR 1=1 %_!"));

        // A pile of uncollected jobs must not push open ones off the till's list.
        $pile = [];
        for ($i = 0; $i < 70; $i++) {
            $pile[] = ['job_number' => 'PILE-' . $i, 'job_type' => 'banner', 'quantity' => 1, 'status' => 'ready', 'created_at' => $now, 'updated_at' => $now];
        }
        $db->table('print_jobs')->insertBatch($pile);
        $this->assertContains('OPEN-OLD', array_column($jobs->getTillQueue(), 'job_number'));
    }

    private function nameOf(int $person): string
    {
        $row = db_connect()->table('people')->where('person_id', $person)->get()->getRow();

        return esc(trim($row->first_name . ' ' . $row->last_name));
    }

    public function testTheCountStartsAgainEachDay(): void
    {
        $jobs  = model(\App\Models\Printjob::class);
        $today = 'PRINT-' . date('Y-md') . '-';
        $add   = static fn (string $number): bool => db_connect()->table('print_jobs')->insert(['job_number' => $number, 'job_type' => 'banner', 'quantity' => 1, 'status' => 'ready', 'total_cost' => 5, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        db_connect()->table('print_jobs')->like('job_number', $today, 'after')->delete();
        $add('PRINT-' . date('Y') . '-9166');
        $add('PRINT-' . date('Y-md', strtotime('-1 day')) . '-9012');
        $this->assertSame($today . '001', $jobs->generateJobNumber());
        $add($today . '9012');
        $this->assertSame($today . '9013', $jobs->generateJobNumber());

        $this->assertSame($today . '9012', $jobs->findByReference(date('md') . '-9012')->job_number);
        $this->assertSame('PRINT-' . date('Y') . '-9166', $jobs->findByReference('9166')->job_number);
        $this->expectExceptionMessage('More than one unpaid job');
        $jobs->findByReference('9012');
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
        $this->assertNull($job->difficulty, 'The till scores it, whatever the form sends.');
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
        $db->table('print_jobs')->where('id', $id)->update(['total_cost' => 20]);
        $this->assertSame('Changed', $change('After the price'));
        $db->table('print_jobs')->where('id', $id)->update(['total_cost' => 0, 'sent_by' => 1]);
        $this->assertSame('Changed', $change('Not my job'));
    }

    public function testTheyAddAndChangeMachinesAndMaterials(): void
    {
        $db   = db_connect();
        $send = function (string $page, array $data): void {
            $this->signIn($this->operator);
            $this->post($page, $data)->assertRedirect();
        };
        $send('machines/save', ['name' => 'Roland 1', 'machine_type' => array_key_first(\App\Models\Machine::MACHINE_TYPES), 'status' => 'active']);
        $machine = $db->table('print_machines')->where('name', 'Roland 1')->get()->getRow();
        $this->assertNotNull($machine);
        $send('machines/save', ['id' => $machine->id, 'name' => 'Roland 1', 'machine_type' => $machine->machine_type, 'status' => 'maintenance']);
        $send('machines/save', ['id' => $machine->id, 'name' => 'Roland 1', 'machine_type' => $machine->machine_type, 'status' => 'broken']);
        $send("machines/delete/{$machine->id}", []);
        $this->assertSame('maintenance', $db->table('print_machines')->where('id', $machine->id)->get()->getRow()->status);

        $send('printjobs/save_material', ['name' => 'From nowhere', 'category' => 'vinyl', 'unit' => 'roll', 'current_stock' => '2']);
        $this->assertSame(0, $db->table('print_materials')->where('name', 'From nowhere')->countAllResults(), 'New material only comes from stock.');
        $db->table('print_materials')->insert(['name' => 'Gloss vinyl', 'category' => 'vinyl', 'unit' => 'roll', 'current_stock' => 5]);
        $id = (int) $db->table('print_materials')->where('name', 'Gloss vinyl')->get()->getRow()->id;
        $send('printjobs/save_material', ['id' => $id, 'name' => ' ', 'category' => 'vinyl']);
        $send('printjobs/save_material', ['id' => $id, 'name' => 'Gloss vinyl', 'category' => 'vinyl', 'reorder_level' => '3', 'current_stock' => '99']);
        $this->assertSame(3.0, (float) $db->table('print_materials')->where('id', $id)->get()->getRow()->reorder_level);
        $send("printjobs/delete_material/{$id}", []);
        $this->assertSame(5.0, (float) $db->table('print_materials')->where('id', $id)->get()->getRow()->current_stock);
        $this->assertSame(0, $db->table('print_materials')->where('name', ' ')->countAllResults());
    }

    public function testTheyAddClientsAndUseThemOnJobs(): void
    {
        $db   = db_connect();
        $find = static fn (string $name): ?object => $db->table('people')->join('customers', 'customers.person_id = people.person_id')->where('first_name', $name)->get()->getRow();
        $this->signIn($this->operator);
        $this->post('printjobs/clients', ['first_name' => 'Chipo', 'last_name' => 'Moyo', 'phone_number' => '0771000001', 'discount' => '50'])->assertRedirect();
        $client = $find('Chipo');
        $this->assertSame(['0771000001', 0.0], [$client->phone_number, (float) $client->discount]);
        $db->table('customers')->where('person_id', $client->person_id)->update(['discount' => 5]);
        $this->signIn($this->operator);
        $this->post("printjobs/clients/{$client->person_id}", ['first_name' => 'Chipo', 'last_name' => 'Dube', 'company_name' => 'Dube Signs', 'discount' => '50'])->assertRedirect();
        $client = $find('Chipo');
        $this->assertSame(['Dube', 'Dube Signs', 5.0], [$client->last_name, $client->company_name, (float) $client->discount]);

        // An employee who is not a client cannot be changed through this page.
        $this->signIn($this->operator);
        $this->post('printjobs/clients/1', ['first_name' => 'Hacked'])->assertRedirect();
        $this->assertNotSame('Hacked', $db->table('people')->where('person_id', 1)->get()->getRow()->first_name);

        $this->signIn($this->operator);
        $this->assertStringContainsString('Dube', (string) $this->get('printjobs/client_search?term=Chi')->response()->getBody());
        $this->signIn($this->operator);
        $this->post('printjobs/mine', $this->job(['customer_id' => (string) $client->person_id]))->assertRedirect();
        $this->assertSame((int) $client->person_id, (int) $db->table('print_jobs')->orderBy('id', 'DESC')->get()->getRow()->customer_id);
        $this->signIn($this->operator);
        $this->post('printjobs/mine', $this->job(['client_name' => 'Farai', 'client_phone' => '0772000002', 'save_client' => '1']))->assertRedirect();
        $this->assertSame([(int) $find('Farai')->person_id, 'Two red banners'], [(int) ($job = $db->table('print_jobs')->orderBy('id', 'DESC')->get()->getRow())->customer_id, $job->notes]);
    }

    public function testTheyHandOverOnlyWhatIsPaid(): void
    {
        $db = db_connect();
        $this->signIn($this->operator);
        $this->post('printjobs/mine', $this->job());
        $id      = (int) $db->table('print_jobs')->selectMax('id')->get()->getRow()->id;
        $collect = function () use ($db, $id): string {
            $db->table('print_jobs')->where('id', $id)->update(['status' => 'ready']);
            $this->signIn($this->operator);
            $this->post("printjobs/update_status/{$id}", ['status' => 'collected', 'from' => 'ready']);

            return $db->table('print_jobs')->where('id', $id)->get()->getRow()->status;
        };
        $this->assertSame('ready', $collect(), 'No price');
        $db->table('print_jobs')->where('id', $id)->update(['total_cost' => 20, 'price_source' => 'list']);
        $this->assertSame('ready', $collect(), 'Not paid');
        $db->table('print_jobs')->where('id', $id)->update(['paid_amount' => 20]);
        $this->assertSame('collected', $collect());
    }

    public function testAProductWithTwoPricesNeedsTheWayItIsPrinted(): void
    {
        $db = db_connect();

        foreach (['Ecosolvent' => 6, 'UV' => 8] as $method => $price) {
            $db->table('print_pricing')->insert(['name' => "Bond roll, {$method}", 'job_type' => 'large_format', 'material' => 'Bond roll', 'print_method' => $method, 'min_quantity' => 1, 'price_basis' => 'm2', 'price_per_unit' => $price, 'is_active' => 1]);
        }
        $order  = ['job_type' => 'large_format', 'material' => 'bond roll', 'width_mm' => '1000', 'height_mm' => '1000'];
        $before = $db->table('print_jobs')->countAllResults();
        $this->signIn($this->operator);
        $this->post('printjobs/mine', $this->job($order));
        $this->signIn(1);
        $this->post('sales/send_to_printing', $order + ['quantity' => '1', 'details' => 'Plan', 'difficulty' => '2'])->assertSee('Ecosolvent or UV');
        $this->assertSame($before, $db->table('print_jobs')->countAllResults());

        $this->signIn($this->operator);
        $this->post('printjobs/mine', $this->job($order + ['print_method' => 'UV']));
        $this->assertSame(16.0, (float) $db->table('print_jobs')->orderBy('id', 'DESC')->get()->getRow()->total_cost);
    }

    public function testAnIncompleteJobIsNotSaved(): void
    {
        $before = db_connect()->table('print_jobs')->countAllResults();

        foreach ([['quantity' => '0'], ['notes' => ''], ['job_type' => 'castle'], ['priority' => 'now'], ['deadline' => 'someday']] as $wrong) {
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
