<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Layby_lib;
use App\Libraries\Old_till_accounts;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * @internal
 */
final class OldTillAccountsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    private const DEBTORS  = "\xEF\xBB\xBFINTERNAL,CODE,NAME,FIRSTNAME,SURNAME,PHONE,MOBILE,EMAIL,ADDRESS1,ADDRESS2,SUBURB,DISCOUNT,BALANCE\n";
    private const INVOICES = "NUMBER,UNQCODE,TYPE,DATE,CLIENT,AMOUNT,PAID,LLAYBY\n";
    private const LINES    = "UNQCODE,TYPE,PART_NO,DETAILS,QTY\n";

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;

    /**
     * @var list<string>
     */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        helper('locale');
        db_connect()->transBegin();
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);

        while (db_connect()->transDepth > 0) {
            db_connect()->transRollback();
        }
        db_connect()->resetTransStatus();
        parent::tearDown();
    }

    public function testDepositsAreTakenOffTheOldestLaybyFirst(): void
    {
        $data = $this->read();
        $this->assertSame([['11', 0.0], ['12', 40.0], ['13', 30.0]], array_map(static fn (array $l): array => [$l['number'], (float) $l['balance']], $data['laybys']));
        $this->assertSame(['2 x BIG TV'], $data['laybys'][0]['items']);
        $this->assertSame([['C3', 15.0]], array_map(static fn (array $a): array => [$a['customer'], (float) $a['balance']], $data['accounts']));
        $this->assertSame(85.0, (float) $data['total']);
        $this->assertSame(['Rudo Moyo: 5.00'], $data['notes']['credit']);
        $this->assertSame(['1 laybys and 1 unpaid sales'], $data['notes']['cash']);
        $this->assertCount(1, $data['notes']['differs']);
        $this->assertStringContainsString('Wrong', $data['notes']['differs'][0]);
        $this->assertSame(['Shop Ltd (100.00%)'], $data['notes']['discount']);
    }

    public function testLoadingTwiceChangesNothingAndKeepsPaymentsMadeHere(): void
    {
        $till = new Old_till_accounts(db_connect());
        $this->assertSame(['customers' => 4, 'laybys' => 3, 'accounts' => 1, 'kept' => 0, 'settled' => 0], $till->load($this->read(), '2027-03-01', true, 1));
        $plan = $this->plan('OLD-12');
        $this->assertSame(['100.00', '60.00', '40.00', 'active', '2027-03-01'], [$plan->total_amount, $plan->deposit_amount, $plan->balance, $plan->status, $plan->end_date]);
        $this->assertSame('paid', $this->plan('OLD-11')->status);
        $person = db_connect()->table('customers AS c')->join('people AS p', 'p.person_id = c.person_id')->where('account_number', 'C2')->get()->getRow();
        $this->assertSame(['Tariro', 'Tariro Dube', '0771', '0'], [$person->first_name, $person->last_name === '' ? '' : "{$person->first_name} {$person->last_name}", $person->phone_number, (string) $person->consent]);

        $part = db_connect()->table('layby_installments')->where('layby_id', $plan->id)->get()->getRow();
        (new Layby_lib())->pay((int) $part->id, 10, 'Cash', null);

        // The next export: 13 was paid off in the old till meanwhile.
        $next = $this->read(['13' => '50.00']);
        $this->assertSame(['customers' => 0, 'laybys' => 1, 'accounts' => 1, 'kept' => 1, 'settled' => 1], $till->load($next, '2027-04-01', true, 1));
        $this->assertSame('30.00', $this->plan('OLD-12')->balance);
        $this->assertSame(['0.00', 'paid'], [$this->plan('OLD-13')->balance, $this->plan('OLD-13')->status]);
        $this->assertSame(4, db_connect()->table('layby_plans')->like('layby_number', 'OLD-', 'after')->countAllResults());
    }

    private function plan(string $number): object
    {
        return db_connect()->table('layby_plans')->where('layby_number', $number)->get()->getRow();
    }

    /**
     * @param array<string, string> $paid
     */
    private function read(array $paid = []): array
    {
        return (new Old_till_accounts(db_connect()))->read(
            $this->file(self::DEBTORS
                . "1,C1,CASH SALES,,,,,,,,,0.00,99.000\n"
                . "2,C2,Tariro Dube,Tariro,,024,0771,,1 Main St,,Bulawayo,0.00,40.000\n"
                . "3,C3,Shop Ltd,,,,,,,,,100.00,45.000\n"
                . "4,C4,Rudo Moyo,Rudo,Moyo,,,,,,,0.00,-5.000\n"
                . "5,C5,Wrong,,,,,,,,,0.00,12.000\n"),
            $this->file(self::INVOICES
                . "12,L12,SI,2026-08-02,2,100.000,20.000,Y\n"
                . "11,L11,SI,2026-08-01,2,60.000,10.000,Y\n"
                . "1,D1,SD,2026-08-09,2,90.000,0.000,\n"
                . '13,L13,SI,2026-08-03,3,50.000,' . ($paid['13'] ?? '20.000') . ",Y\n"
                . "14,S14,SI,2026-08-04,3,15.000,0.000,N\n"
                . "2,D2,SD,2026-08-09,4,5.000,0.000,\n"
                . "15,S15,SI,2026-08-04,2,9.000,9.000,N\n"
                . "16,L16,SI,2026-08-04,1,9.000,1.000,Y\n"
                . "17,S17,SI,2026-08-04,1,9.000,1.000,N\n"
                . "18,P18,PI,2026-08-04,2,900.000,1.000,N\n"),
            $this->file(self::LINES . "L11,SI,TV,BIG   TV,2.0000\nL12,SI,PH,PHONE,1.0000\nS14,SI,X,X,1\n"),
        );
    }

    private function file(string $text): string
    {
        $this->files[] = $path = tempnam(sys_get_temp_dir(), 'o');
        file_put_contents($path, $text);

        return $path;
    }
}
