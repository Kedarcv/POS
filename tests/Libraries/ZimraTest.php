<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\Background_queue;
use App\Libraries\Fiscal_choice;
use App\Libraries\Tax_lib;
use App\Libraries\Zimra\Gateway;
use App\Libraries\Zimra\Signer;
use App\Libraries\Zimra\Zimra_exception;
use App\Libraries\Zimra_lib;
use App\Models\Sale;
use App\Models\Zimra_receipt;
use App\Models\Zimra_settings;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use DateTimeImmutable;
use DateTimeZone;
use Tests\Support\StrictZimra;

/**
 * Fiscal receipts, checked against ZIMRA's specification v7.2.
 *
 * @internal
 */
final class ZimraTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace;
    private StrictZimra $zimra;
    private Zimra_lib $lib;
    private string $now = '2026-03-02 09:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        db_connect()->transBegin();
        config('Encryption')->key = 'test-key-test-key-test-key-12345';
        Services::reset(true);

        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $pem);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'ZIMRA-till-1-0000019000'], $key), null, $key, 365);
        openssl_x509_export($cert, $certPem);

        $this->zimra = new StrictZimra(openssl_pkey_get_details($key)['key']);
        $clock       = fn (): string => $this->now;
        $this->lib   = new class ($this->zimra, $clock) extends Zimra_lib {
            public function __construct(StrictZimra $zimra, private $clock)
            {
                parent::__construct($zimra);
            }

            protected function now(): DateTimeImmutable
            {
                return new DateTimeImmutable(($this->clock)(), new DateTimeZone('Africa/Harare'));
            }
        };
        $this->lib->useExistingCertificate('test', 'Server', 'v1', $certPem, $pem);
        model(Zimra_settings::class)->updateSettings(['enabled' => 1, 'default_hs_code' => '84433200']);
        db_connect()->table('app_config')->where('key', Background_queue::HEARTBEAT_KEY)->delete();
    }

    protected function tearDown(): void
    {
        while (db_connect()->transDepth > 0) {
            db_connect()->transRollback();
        }
        db_connect()->resetTransStatus();
        parent::tearDown();
    }

    /**
     * @param list<array{0:float,1:float,2:?float}> $items    price, quantity, VAT percent
     * @param array<string,float>                   $payments
     */
    private function sell(array $items, array $payments, float $total, array $sale = [], bool $included = true, float $refund = 0): int
    {
        $db = db_connect();
        $db->table('sales')->insert($sale + ['sale_time' => $this->now, 'employee_id' => 1, 'comment' => '', 'sale_status' => COMPLETED, 'sale_type' => $total < 0 ? SALE_TYPE_RETURN : SALE_TYPE_POS]);
        $saleId = (int) $db->insertID();

        foreach ($items as $i => [$price, $quantity, $percent]) {
            $db->table('items')->insert(['name' => "Item {$i} & sons", 'category' => 'c', 'description' => '', 'cost_price' => 1, 'unit_price' => $price, 'allow_alt_description' => 0, 'is_serialized' => 0, 'hsn_code' => '']);
            $itemId = (int) $db->insertID();
            $db->table('sales_items')->insert(['sale_id' => $saleId, 'item_id' => $itemId, 'line' => $i + 1, 'quantity_purchased' => $quantity, 'item_cost_price' => 1, 'item_unit_price' => $price, 'item_location' => 1]);
            if ($percent !== null) {
                $db->table('sales_items_taxes')->insert(['sale_id' => $saleId, 'item_id' => $itemId, 'line' => $i + 1, 'name' => 'VAT', 'percent' => $percent,
                    'tax_type'                                     => $included ? Tax_lib::TAX_TYPE_INCLUDED : Tax_lib::TAX_TYPE_EXCLUDED, 'item_tax_amount' => $included ? 0 : $price * $quantity * $percent / 100]);
            }
        }

        foreach ($payments as $type => $amount) {
            $db->table('sales_payments')->insert(['sale_id' => $saleId, 'payment_type' => $type, 'payment_amount' => $amount, 'cash_refund' => $type === lang('Sales.cash') ? $refund : 0, 'reference_code' => '']);
        }

        return $saleId;
    }

    private function cash(float $amount): array
    {
        return [lang('Sales.cash') => $amount];
    }

    private function assertAccepted(): void
    {
        $this->assertSame([], $this->zimra->problems);
    }

    public function testSigningMatchesThePublishedVectors(): void
    {
        $vectors = json_decode(file_get_contents(SUPPORTPATH . 'zimra-fdms-vectors.json'), true);

        foreach ($vectors['receipts'] as $vector) {
            $text = Signer::receiptString($vector['deviceId'], $vector['receipt'], $vector['previousReceiptHash']);
            $this->assertSame($vector['canonical'], $text, $vector['name']);
            $this->assertSame($vector['hash'], Signer::hash($text));
        }

        foreach ($vectors['fiscalDays'] as $vector) {
            $this->assertSame($vector['canonical'], Signer::dayString($vector['deviceId'], $vector['fiscalDayNo'], $vector['fiscalDayDate'], $vector['counters']), $vector['name']);
        }

        foreach ($vectors['qr'] as $vector) {
            $this->assertSame(strtoupper($vector['expected']), strtoupper(Signer::qrUrl($vector['qrUrl'], $vector['deviceId'], $vector['receiptDate'], $vector['receiptGlobalNo'], $vector['deviceSignatureBase64'])));
        }
    }

    /**
     * Section 13.2.1. ZIMRA's first printed example has a space before the
     * previous hash. The other printed examples do not match their own text.
     */
    public function testSigningMatchesZimrasOwnExamples(): void
    {
        $previous = 'hNVJXP/ACOiE8McD3pKsDlqBXpuaUqQOfPnMyfZWI9k=';
        $tax      = static fn (int $id, string $code, ?float $percent, float $amount, float $sales): array => ['taxID' => $id, 'taxCode' => $code, 'taxPercent' => $percent, 'taxAmount' => $amount, 'salesAmountWithTax' => $sales];

        $sale = ['receiptType' => 'FiscalInvoice', 'receiptCurrency' => 'ZWL', 'receiptGlobalNo' => 432, 'receiptDate' => '2019-09-19T15:43:12', 'receiptTotal' => 9450,
            'receiptTaxes'     => [$tax(3, 'D', 15, 300, 2300), $tax(2, 'B', 0, 0, 3500), $tax(3, 'C', 15, 150, 1150), $tax(1, 'A', null, 0, 2500)]];
        $this->assertSame('zDxEalWUpwX2BcsYxRUAEfY/13OaCrTwDt01So3a6uU=', Signer::hash(Signer::receiptString(321, $sale, ' ' . $previous)));

        $credit = ['receiptType' => 'CreditNote', 'receiptCurrency' => 'USD', 'receiptGlobalNo' => 85, 'receiptDate' => '2020-09-19T09:23:07', 'receiptTotal' => -40.35,
            'receiptTaxes'       => [$tax(1, '', null, 0, -7), $tax(2, '', 0, 0, -10), $tax(3, '', 14.5, -3, -23)]];
        $this->assertSame('F9/QB0vhxQlEF2nk+oebwP8V+qBcNlOFvoTeE/1QxPc=', Signer::hash(Signer::receiptString(322, $credit, $previous)));
    }

    public function testADayOfSalesIsAcceptedAndClosed(): void
    {
        $first = $this->sell([[23.10, 1, 15.5]], $this->cash(30), 23.10, refund: 6.90);
        $view  = $this->lib->fiscalise($first, 23.10);
        $this->assertTrue($view['success'], $view['message'] ?? '');
        $this->assertSame('1/928', $view['invoice_no']);
        $this->assertSame('307', (string) $view['fiscal_day_no']);
        $this->assertMatchesRegularExpression('~^https://fdmstest\.zimra\.co\.zw/00000190000203202600000009\d\d[0-9A-F]{16}$~', $view['qr_url']);
        $this->assertStringEndsWith(str_replace('-', '', $view['verification_code']), $view['qr_url']);

        $this->lib->fiscalise($this->sell([[10, 3, 15.5], [4.99, 1.333, 15.5], [5, 2, 0], [7.25, 3, null]], [lang('Sales.ecocash') => 40, lang('Sales.card') => 28.40], 68.40), 68.40);
        // Prices without VAT, as this shop's till is set up now.
        $this->lib->fiscalise($this->sell([[1.11, 3, 15.5], [0.33, 7, 15.5], [19.99, 1, 15.5]], $this->cash(29.60), 29.60, included: false), 29.60);
        // Sold on account.
        $this->lib->fiscalise($this->sell([[50, 1, 15.5]], [lang('Sales.due') => 50], 50), 50);
        // The same item handed back within a sale.
        $this->lib->fiscalise($this->sell([[20, 1, 15.5], [5, -1, 15.5]], [lang('Sales.bank_transfer') => 15], 15), 15);
        // The return of part of the first sale.
        $return = $this->sell([[23.10, -0.5, 15.5]], $this->cash(-11.55), -11.55);
        $credit = $this->lib->fiscalise($return, -11.55, $first);
        $this->assertSame('CREDIT NOTE', $credit['title']);
        $this->assertSame('928', (string) $credit['credited']['invoice_no']);

        // Paid in two parts with a code each: one row, so the receipt can be opened again.
        db_connect()->query("UPDATE ospos_sales_payments SET reference_code = CONCAT('REF', payment_id)");
        $info = model(Sale::class)->get_info($first + 1)->getResultArray();
        $this->assertCount(1, $info);
        $this->assertSame(68.40, (float) $info[0]['amount_tendered']);

        $this->assertAccepted();
        $this->assertCount(6, $this->zimra->receipts);
        $this->assertSame([['moneyTypeCode' => 'Cash', 'paymentAmount' => 23.1]], $this->zimra->receipts[0]['receiptPayments']);
        $this->assertSame(['MobileWallet', 'Card'], array_column($this->zimra->receipts[1]['receiptPayments'], 'moneyTypeCode'));
        $this->assertSame('Credit', $this->zimra->receipts[3]['receiptPayments'][0]['moneyTypeCode']);

        $this->lib->closeDay();
        $this->assertAccepted();
        $this->assertNull($this->lib->currentDay());
        $this->assertSame('FiscalDayClosed', $this->zimra->dayStatus);

        // The next day starts a new chain but carries on numbering.
        $this->now = '2026-03-03 08:00:00';
        $this->assertSame('1/934', $this->lib->fiscalise($this->sell([[1, 1, 15.5]], $this->cash(1), 1), 1)['invoice_no']);
        $this->assertAccepted();
    }

    public function testReceiptsPrintOfflineAndAreSentInOrderLater(): void
    {
        $this->lib->fiscalise($this->sell([[5, 1, 15.5]], $this->cash(5), 5), 5);
        $this->zimra->offline = true;
        $second               = $this->lib->fiscalise($this->sell([[6, 1, 15.5]], $this->cash(6), 6), 6);
        $this->lib->fiscalise($this->sell([[7, 1, 15.5]], $this->cash(7), 7), 7);
        $this->assertTrue($second['success']);
        $this->assertNotSame('', $second['qr_url']);
        $this->assertCount(1, $this->zimra->receipts);
        $this->assertCount(2, model(Zimra_receipt::class)->unsent());

        $this->zimra->offline = false;
        $this->lib->work(true);
        $this->assertAccepted();
        $this->assertCount(3, $this->zimra->receipts);
        $this->assertSame([], model(Zimra_receipt::class)->unsent());
    }

    public function testADayCanStartWithNoInternet(): void
    {
        $this->lib->fiscalise($this->sell([[5, 1, 15.5]], $this->cash(5), 5), 5);
        $this->lib->closeDay();
        $this->now            = '2026-03-03 08:00:00';
        $this->zimra->offline = true;
        $this->assertTrue($this->lib->fiscalise($this->sell([[6, 1, 15.5]], $this->cash(6), 6), 6)['success']);

        $this->zimra->offline = false;
        $this->lib->work(true);
        $this->assertAccepted();
        $this->assertSame(308, $this->zimra->dayNo);
        $this->assertCount(1, $this->zimra->receipts);
    }

    public function testADayLeftOpenIsClosedBeforeTheNextSale(): void
    {
        $this->lib->fiscalise($this->sell([[5, 1, 15.5]], $this->cash(5), 5), 5);
        $this->now = '2026-03-03 10:00:00';
        $view      = $this->lib->fiscalise($this->sell([[6, 1, 15.5]], $this->cash(6), 6), 6);
        $this->assertSame('308', (string) $view['fiscal_day_no']);
        $this->assertAccepted();
    }

    public function testTheWorkerClosesTheDayAtClosingTime(): void
    {
        model(Zimra_settings::class)->updateSettings(['day_close_time' => '18:00']);
        $this->lib->fiscalise($this->sell([[5, 1, 15.5]], $this->cash(5), 5), 5);
        $this->now = '2026-03-02 17:59:00';
        $this->lib->work();
        $this->assertNotNull($this->lib->currentDay());
        $this->now = '2026-03-02 18:00:00';
        $this->lib->work();
        $this->assertNull($this->lib->currentDay());
        $this->assertAccepted();
    }

    public function testItRefusesADeviceThatAnotherTillIsUsing(): void
    {
        $this->zimra->dayStatus = 'FiscalDayOpened';
        $view                   = $this->lib->fiscalise($this->sell([[5, 1, 15.5]], $this->cash(5), 5), 5);
        $this->assertFalse($view['success']);
        $this->assertStringContainsString('Another till or tablet', $view['message']);
        $this->assertNotContains('SubmitReceipt', $this->zimra->calls);
        $this->assertNotContains('OpenDay', $this->zimra->calls);
    }

    public function testProblemsAreFoundBeforeAReceiptGetsANumber(): void
    {
        model(Zimra_settings::class)->updateSettings(['default_hs_code' => '']);
        $sale = $this->sell([[5, 1, 15.5]], $this->cash(5), 5);
        $this->assertStringContainsString('HS code', $this->lib->fiscalise($sale, 5)['message']);
        // Fixing the setting is enough; nothing has to be rung up again.
        model(Zimra_settings::class)->updateSettings(['default_hs_code' => '84433200']);
        $this->lib->work(true);
        $this->assertTrue($this->lib->forSale($sale)['success']);

        $this->assertStringContainsString('15%', $this->lib->fiscalise($this->sell([[5, 1, 15]], $this->cash(5), 5), 5)['message']);
        $this->assertStringContainsString('original receipt', $this->lib->fiscalise($this->sell([[5, -1, 15.5]], $this->cash(-5), -5), -5)['message']);
        $this->assertStringContainsString('More is being returned', $this->lib->fiscalise($this->sell([[6, -1, 15.5]], $this->cash(-6), -6), -6, $sale)['message']);
        $this->assertAccepted();
        $this->assertCount(1, $this->zimra->receipts);
    }

    public function testSalesFromBeforeFiscalisationNeedNoCreditNote(): void
    {
        $old = $this->sell([[5, 1, 15.5]], $this->cash(5), 5);
        $this->assertNull($this->lib->fiscalise($this->sell([[5, -1, 15.5]], $this->cash(-5), -5), -5, $old));
        $this->assertSame([], $this->zimra->receipts);
    }

    public function testTheCertificateRequestHasOnlyTheNameZimraAccepts(): void
    {
        $new = Signer::newKey('SN 001', 187);
        $this->assertSame(['CN' => 'ZIMRA-SN 001-0000000187'], openssl_csr_get_subject($new['csr']));
        $key = openssl_pkey_get_details(openssl_pkey_get_private($new['key']));
        $this->assertSame('prime256v1', $key['ec']['curve_name']);
        $this->assertSame(1, openssl_verify('x', base64_decode(Signer::sign('x', $new['key']), true), $key['key'], OPENSSL_ALGO_SHA256));
    }

    public function testLinesLeftOffAreNotSent(): void
    {
        $sale = $this->sell([[10, 1, 15.5], [4, 2, 15.5], [2.50, 1, null]], [lang('Sales.ecocash') => 15, lang('Sales.cash') => 5.50], 20.50);
        db_connect()->table('sales_items')->where(['sale_id' => $sale, 'line' => 2])->update(['fiscal' => 0]);
        $view = $this->lib->fiscalise($sale, 20.50);

        $this->assertTrue($view['success'], $view['message'] ?? '');
        $this->assertSame(12.50, (float) $view['total']);
        $this->assertSame(['Item 1 & sons'], $view['left_off']);
        $this->assertSame(2.0, (float) $view['item_count']);
        $this->assertAccepted();

        // Returning everything credits only what was on the fiscal receipt.
        $return = $this->sell([[10, -1, 15.5], [4, -2, 15.5], [2.50, -1, null]], $this->cash(-20.50), -20.50);
        db_connect()->table('sales_items')->where(['sale_id' => $return, 'line' => 2])->update(['fiscal' => 0]);
        $this->assertSame(-12.50, (float) $this->lib->fiscalise($return, -20.50, $sale)['total']);
        $this->lib->closeDay();
        $this->assertAccepted();
    }

    public function testASaleWithNothingFiscalGetsAnOrdinaryReceipt(): void
    {
        $sale = $this->sell([[10, 1, 15.5]], $this->cash(10), 10);
        db_connect()->table('sales_items')->where('sale_id', $sale)->update(['fiscal' => 0]);
        $this->assertNull($this->lib->fiscalise($sale, 10));
        $this->assertSame([], $this->zimra->receipts);
    }

    public function testAnItemsOwnSettingWinsOverItsCategory(): void
    {
        $choice = new Fiscal_choice();
        db_connect()->table('items')->insert(['name' => 'x', 'category' => 'Design Work', 'description' => '', 'cost_price' => 1, 'unit_price' => 1, 'allow_alt_description' => 0, 'is_serialized' => 0]);
        $this->assertTrue($choice->forItem((object) ['category' => 'Design Work', 'fiscal' => null]));
        $choice->saveCategories(array_values(array_diff(array_column($choice->categories(), 'name'), ['Design Work'])), 1);
        $this->assertFalse($choice->forItem((object) ['category' => 'design work ', 'fiscal' => null]));
        $this->assertTrue($choice->forItem((object) ['category' => 'Design Work', 'fiscal' => '1']));
        $this->assertTrue($choice->forItem((object) ['category' => 'Brand new', 'fiscal' => null]));
        $this->assertFalse($choice->forItem((object) ['category' => 'Brand new', 'fiscal' => '0']));
    }

    public function testTheKeyIsStoredEncryptedAndDevelopmentCannotGoLive(): void
    {
        $settings = $this->lib->getSettings();
        $this->assertStringNotContainsString('PRIVATE KEY', $settings->private_key . base64_decode($settings->private_key, true));
        $this->expectException(Zimra_exception::class);
        Gateway::baseUrl('production');
    }

    public function testTheQrCodeForThePrinterIsReal(): void
    {
        $rows = $this->lib->getQrMatrixRows('https://fdmstest.zimra.co.zw/00000190000203202600000009281FFFFBC7516CDF86');
        $this->assertGreaterThan(25, count($rows));
        $this->assertStringStartsWith('1111111', ltrim($rows[array_key_first(array_filter($rows, static fn (string $r): bool => str_contains($r, '1')))], '0'));
        $this->assertSame([], $this->lib->getQrMatrixRows(''));
    }
}
