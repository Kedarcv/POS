<?php

namespace Tests\Controllers;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Receipts from a browser, without the desktop app.
 *
 * @internal
 */
final class BrowserPrintingTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = true;
    protected $namespace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withSession(['person_id' => 1, 'menu_group' => 'home']);
    }

    public function testTheSettingsPageOffersPrintingWithoutTheDesktopApp(): void
    {
        $page = $this->get('config/printer');
        $page->assertSee('Set up printers and cash box');
        $page->assertSee('Connect USB printer');
        $page->assertSee('Connect the cash box');
        $page->assertSee('Did it open?');
        $page->assertSee('USB printers print through Windows.');
        $page->assertDontSee('only available in the desktop app.</');
    }

    public function testTheSetupFileOpensThisSiteAndHasWindowsLineEndings(): void
    {
        $file = $this->get('config/printer/setup')->response();
        ob_start();
        $file->sendBody();
        $script = (string) ob_get_clean();
        $this->assertStringContainsString("\$url = '" . site_url('sales') . "'", $script);
        $this->assertStringContainsString("\$start = '" . base_url('till_pc.html') . "'", $script);
        $this->assertStringNotContainsString('{{', $script);
        $this->assertDoesNotMatchRegularExpression('/(?<!\r)\n/', $script);
    }

    public function testNothingOnTheReceiptIsCutOffAndItAddsUp(): void
    {
        helper(['locale', 'tax']);
        $item  = ['quantity' => 3, 'price' => 0.3, 'total' => 0.9, 'discounted_total' => 0.9, 'discount' => 0, 'discount_type' => FIXED, 'print_option' => PRINT_YES, 'description' => '', 'serialnumber' => ''];
        $shown = static fn (array $config, array $data = []): string => view('partial/receipt_body', $data + [
            'config'   => $config + ['company' => 'Beamlink', 'receipt_show_company_name' => 1, 'address' => '58B Fifth Street, Gweru, Zimbabwe', 'phone' => '0542232385 / 0774405411', 'email' => 'shop@example.com'],
            'sale_id'  => 'POS 1', 'transaction_time' => '29/12/2026 08:48:52', 'employee' => 'Ledwin D', 'customer' => 'Chipó Nyamhunga-Mukwindidza and Sons', 'cart' => [$item + ['name' => 'Asus replacement laptop charger 65W with long lead']],
            'subtotal' => 5.19, 'total' => 6.0, 'payments' => [['payment_type' => 'Cash', 'payment_amount' => 10]], 'amount_change' => 4, 'discount' => 0, 'taxes' => [['tax_rate' => 15.5, 'sale_tax_amount' => 0.81]],
        ], ['saveData' => false]);
        $html = $shown(['receipt_show_taxes' => 0]);

        foreach (['0542232385 / 0774405411', 'shop@example.com', 'Chipo Nyamhunga-Mukwindidza', 'LONG LEAD', 'Thank you for shopping', 'receipt_feed'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('5.19', $html, 'A subtotal without its tax does not add up to the total.');
        $this->assertStringContainsString('5.19', $shown(['receipt_show_taxes' => 1]));
        $this->assertStringContainsString('6.50', $shown(['receipt_show_taxes' => 0], ['discount' => 0.5]));
        preg_match_all('/<pre id[^>]*>(.*?)<\/pre>/s', $html, $parts);
        $this->assertCount(2, $parts[1]);
        $this->assertDoesNotMatchRegularExpression('/^$/m', implode("\n", $parts[1]), 'A text-only printer drops empty lines.');
        $this->assertDoesNotMatchRegularExpression('/[^\x20-\x7e\n\x{A0}]/u', implode("\n", $parts[1]));
        $this->assertSame(9, substr_count($parts[1][1], "\n"));
        $this->assertMatchesRegularExpression('/TOTAL +\$?6\.00/', $parts[1][0]);

        foreach (explode("\n", html_entity_decode(implode("\n", $parts[1]), ENT_QUOTES)) as $line) {
            $this->assertSame(48, mb_strlen($line), $line);
        }
        $metre = $shown([], ['cart' => [['quantity' => 0.25, 'name' => 'DTF', 'price' => 8.0] + $item]]);
        $this->assertMatchesRegularExpression('/DTF +0\.25\s/u', $metre);
        $this->assertStringContainsString('@ ', $metre);
        $this->assertStringNotContainsString("\n.", $shown(['receipt_feed_lines' => 0]));
    }

    public function testTheTestReceiptOpensThePrintWindowOnlyWhenAsked(): void
    {
        $opens = "addEventListener('load', function () { window.print(); })";
        $this->assertStringNotContainsString($opens, (string) $this->get('sales/testReceipt')->response()->getBody());
        $asked = (string) $this->get('sales/testReceipt', ['print' => '1'])->response()->getBody();
        $this->assertStringContainsString($opens, $asked);
        $this->assertStringContainsString('js/receipt_printer.js', $asked);
    }
}
