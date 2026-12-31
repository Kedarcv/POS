<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Layby_lib;
use App\Libraries\Print_shop;
use App\Libraries\Till_payments;
use App\Models\Externalpayment;
use App\Models\Laybyinstallment;
use App\Models\Laybyplan;
use App\Models\Print_job_event;
use App\Models\Printjob;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\OSPOS;
use DomainException;
use Tests\Controllers\SignsInTrait;

require_once __DIR__ . '/../Controllers/SignsInTrait.php';

/**
 * The till's hand-off to the print shop, laybys, and mobile money references.
 *
 * @internal
 */
final class ShopFloorTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use SignsInTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;

    protected function setUp(): void
    {
        parent::setUp();
        helper(['locale']);
        config(OSPOS::class)->update_settings();
        $this->beginIsolation();
    }

    protected function tearDown(): void
    {
        $this->endIsolation();
        parent::tearDown();
    }

    public function testAJobFromTheTillIsAnnouncedAcceptedAndReportedBack(): void
    {
        $cashier = $this->insertEmployee(['username' => 'till1'], ['home', 'sales']);
        $printer = $this->insertEmployee(['username' => 'print1', 'email' => 'p@test.com'], ['home', 'printjobs']);
        $admin   = $this->insertEmployee(['username' => 'boss1', 'email' => 'b@test.com'], ['home', 'sales', 'printjobs', 'reports', 'employees', 'config']);
        $shop    = new Print_shop();

        $job = $shop->create(['job_type' => 'banner', 'quantity' => 2, 'priority' => 'urgent'], $cashier, true);
        $this->assertSame(['pending', 'urgent', 'till'], [$job->status, $job->priority, $job->source]);
        $this->assertNull($job->accepted_at);
        $this->assertGreaterThan(0, $this->notificationsFor($printer));

        $job = $shop->accept((int) $job->id, $printer);
        $this->assertSame($printer, (int) $job->accepted_by);
        $shop->askForDesign((int) $job->id, 'Logo is blurred', $printer);
        $shop->changeStatus((int) $job->id, 'designing', $printer);
        $this->assertSame([0, 0], [$this->notificationsFor($cashier), $this->notificationsFor($admin)], 'Job alerts are for the print shop only.');

        $shop->changeStatus((int) $job->id, 'printing', $printer);
        $events = array_column(model(Print_job_event::class)->where('print_job_id', $job->id)->orderBy('id')->findAll(), 'event');
        $this->assertSame(['sent_from_till', 'accepted', 'design_asked', 'status', 'status'], $events);
    }

    public function testTwoPeopleCannotMoveTheSameJobPastEachOther(): void
    {
        $shop = new Print_shop();
        $job  = $shop->create(['job_type' => 'banner'], 1);
        $shop->changeStatus((int) $job->id, 'designing', 1, '', 'pending');

        $this->expectException(DomainException::class);
        $shop->changeStatus((int) $job->id, 'printing', 1, '', 'pending');
    }

    public function testJobNumbersAreUnique(): void
    {
        $shop = new Print_shop();
        $this->assertNotSame($shop->create([], 1)->job_number, $shop->create([], 1)->job_number);
        $this->assertSame(2, model(Printjob::class)->where('status', 'pending')->countAllResults());
    }

    public function testLaybyInstalmentsAddUpToTheCent(): void
    {
        $rows = (new Layby_lib())->schedule(100.0, 3, '2026-01-31', 'monthly');
        $this->assertSame([33.33, 33.33, 33.34], array_column($rows, 'amount_due'));
        // The 31st does not exist in February, and must not slip into March.
        $this->assertSame(['2026-02-28', '2026-03-31', '2026-04-30'], array_column($rows, 'due_date'));
    }

    public function testALaybyOverpaymentCarriesOverAndTheLastPaymentClosesIt(): void
    {
        $customer = $this->customer();
        $laybys   = new Layby_lib();
        $id       = $laybys->savePlan(['customer_id' => $customer, 'total_amount' => 100, 'deposit_amount' => 10, 'installment_count' => 3, 'start_date' => date('Y-m-d')]);
        $first    = model(Laybyinstallment::class)->getByLayby($id)[0];

        $plan = $laybys->pay((int) $first->id, 50, 'Cash', null);
        $this->assertSame(40.0, (float) $plan->balance);
        $this->assertSame([30.0, 20.0, 0.0], array_map(floatval(...), array_column(model(Laybyinstallment::class)->getByLayby($id), 'amount_paid')));

        $laybys->pay((int) $first->id, 40, 'Cash', null);
        $this->assertSame('paid', model(Laybyplan::class)->find($id)->status);

        $this->expectException(DomainException::class);
        $laybys->pay((int) $first->id, 1, 'Cash', null);
    }

    public function testAnEcocashReferenceIsWorthWhatWasPaidOnce(): void
    {
        $till    = new Till_payments();
        $payment = ['gateway' => 'ecocash', 'reference' => 'REF1', 'amount' => '20.00', 'status' => 'completed', 'phone' => '263770000001'];
        db_connect()->table('external_payments')->insert(array_intersect_key($payment, array_flip(db_connect()->getFieldNames('external_payments'))));

        $till->assertUsable('ecocash', 'REF1', '20.00', []);
        $this->assertRefused(static fn () => $till->assertUsable('ecocash', 'REF1', '20.01', []));
        $this->assertRefused(static fn () => $till->assertUsable('ecocash', 'REF1', '5.00', ['REF1']));

        model(Externalpayment::class)->where('reference', 'REF1')->set(['status' => 'pending'])->update();
        $this->assertRefused(static fn () => $till->assertUsable('ecocash', 'REF1', '20.00', []));
    }

    private function assertRefused(callable $action): void
    {
        try {
            $action();
        } catch (DomainException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The payment should have been refused.');
    }

    private function notificationsFor(int $personId): int
    {
        return db_connect()->table('notifications')->where('person_id', $personId)->countAllResults();
    }

    private function customer(): int
    {
        $id = $this->insertEmployee(['username' => 'cust', 'email' => 'c@test.com'], []);
        db_connect()->table('customers')->insert(['person_id' => $id, 'employee_id' => 1, 'consent' => 1, 'sales_tax_code_id' => null, 'account_number' => null]);

        return $id;
    }
}
