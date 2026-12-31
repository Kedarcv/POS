<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Libraries\Sync\Branch_sync;
use App\Libraries\Sync\Job_links;
use App\Libraries\Sync\Mailbox;
use App\Libraries\Sync\Sync_settings;
use App\Models\Branch;
use App\Models\Item;
use App\Models\Printjob;
use CodeIgniter\Database\BaseConnection;
use Config\OSPOS;
use DomainException;
use RuntimeException;

/**
 * Paying for print jobs at the till. A job is a line in the cart whose serial
 * number is the job's reference.
 */
class Print_till
{
    public const ITEM_NUMBER = 'PRINT-JOB';

    private readonly BaseConnection $db;
    private readonly Printjob $jobs;

    public function __construct()
    {
        $this->db   = db_connect();
        $this->jobs = model(Printjob::class);
    }

    /**
     * The service item every print job is sold as.
     */
    public function itemId(): int
    {
        $row = $this->db->table('items')->select('item_id, deleted')->where('item_number', self::ITEM_NUMBER)->get()->getRow();
        if ($row !== null) {
            if ((int) $row->deleted === 1) {
                $this->db->table('items')->where('item_id', $row->item_id)->update(['deleted' => 0]);
            }

            return (int) $row->item_id;
        }
        $item = [
            'name'               => 'Print job', 'category' => 'PRINTING', 'item_number' => self::ITEM_NUMBER, 'description' => '', 'cost_price' => 0, 'unit_price' => 0, 'reorder_level' => 0,
            'receiving_quantity' => 1, 'allow_alt_description' => 1, 'is_serialized' => 1, 'stock_type' => HAS_NO_STOCK, 'item_type' => ITEM, 'deleted' => 0,
        ];
        model(Item::class)->save_value($item);
        $settings = config(OSPOS::class)->settings;
        if ((float) ($settings['default_tax_1_rate'] ?? 0) > 0) {
            $this->db->table('items_taxes')->insert(['item_id' => $item['item_id'], 'name' => $settings['default_tax_1_name'] ?: 'VAT', 'percent' => $settings['default_tax_1_rate']]);
        }

        return (int) $item['item_id'];
    }

    /**
     * Put what is still owed for a job in the cart.
     *
     * @throws DomainException with the reason when it cannot be paid now
     */
    public function addToCart(Sale_lib $cart, object $job, int $personId, float $price = 0.0): void
    {
        if (! in_array($cart->get_mode(), ['sale', 'sale_invoice'], true)) {
            throw new DomainException('Change the register to a normal sale to take payment for a print job.');
        }
        if ($price > 0 && ! Printjob::hasPrice($job)) {
            $job = (new Print_shop())->setPrice((int) $job->id, $price, $personId);
        }
        $this->place($cart, $job->job_number, $this->payable($job), (new Print_shop())->describe($job));
        if ((int) $job->customer_id > 0 && $cart->get_customer() === NEW_ENTRY) {
            $cart->set_customer((int) $job->customer_id);
        }
    }

    /**
     * The same for a job that is on the server and not on this computer.
     */
    public function addFromServer(Sale_lib $cart, string $reference): void
    {
        if (! in_array($cart->get_mode(), ['sale', 'sale_invoice'], true)) {
            throw new DomainException('Change the register to a normal sale to take payment for a print job.');
        }
        $offer = $this->askServer($reference);
        $this->place($cart, $offer['number'], $offer['owed'], $offer['about']);
        session()->set('print_offers', [$offer['number'] => $offer['owed']] + (session('print_offers') ?? []));
    }

    public function canAskServer(): bool
    {
        return (new Sync_settings($this->db))->role() === Sync_settings::BRANCH;
    }

    /**
     * What a customer owes for a job made here, for a till on another computer.
     *
     * @return array{number: string, about: string, owed: float}
     */
    public function offer(string $reference): array
    {
        $job = $this->jobs->findByReference($reference);

        return ['number' => $job->job_number, 'about' => (new Print_shop())->describe($job), 'owed' => $this->payable($job)];
    }

    /**
     * Another computer's till took, or gave back, money for a job made here.
     */
    public function paidElsewhere(string $from, array $payment): void
    {
        $job    = $this->jobs->where('job_number', (string) ($payment['reference'] ?? ''))->first();
        $amount = round((float) ($payment['amount'] ?? 0), 2);
        if ($job === null) {
            throw new DomainException('A payment came for the print job ' . mb_substr((string) ($payment['reference'] ?? ''), 0, 50) . ', which is not here.');
        }
        if ($amount !== 0.0) {
            (new Print_shop())->recordPayment((int) $job->id, null, $amount, null, 'POS ' . (int) ($payment['sale'] ?? 0) . ' at ' . (model(Branch::class)->findByCode($from)->name ?? $from));
        }
    }

    /**
     * Somebody else may have changed or paid the job since it was put in the cart.
     *
     * @param array<int, array<string, mixed>> $cart
     */
    public function problem(array $cart): ?string
    {
        foreach ($this->lines($cart) as $reference => $amount) {
            if ($amount <= 0) {
                continue;
            }

            try {
                if ($this->isOnServer((string) $reference)) {
                    if ($amount > $this->owedAtServer((string) $reference) + 0.005) {
                        return "Less is owed for {$reference} now. Remove it from the sale and add it again.";
                    }

                    continue;
                }
                $job = $this->jobs->findByReference((string) $reference);
                if ($amount > $this->payable($job) + 0.005) {
                    return 'Only ' . to_currency(Printjob::owed($job)) . " is owed for {$job->job_number}. Remove it from the sale and add it again.";
                }
            } catch (DomainException $e) {
                return $e->getMessage();
            }
        }

        return null;
    }

    /**
     * Write a finished sale onto its jobs; a returned line takes the payment off again.
     *
     * @param array<int, array<string, mixed>> $cart
     */
    public function settle(array $cart, int $saleId, int $personId): void
    {
        $shop = new Print_shop();
        // Jobs sent from this sale, whose price is one of its ordinary lines.
        $shop->paidWithSale($saleId, $personId);

        foreach ($this->lines($cart) as $reference => $amount) {
            $this->record((string) $reference, $saleId, $amount, $personId);
        }
    }

    /**
     * A deleted sale did not pay for anything.
     *
     * @param list<int> $saleIds
     */
    public function undo(array $saleIds, int $personId): void
    {
        foreach ($saleIds as $saleId) {
            $rows = $this->db->table('sales_items AS s')->select('s.serialnumber, s.quantity_purchased AS quantity, s.item_unit_price AS price, i.item_number')
                ->join('items AS i', 'i.item_id = s.item_id')->where('s.sale_id', $saleId)->where('i.item_number', self::ITEM_NUMBER)->get()->getResultArray();
            $lines = $this->lines($rows);

            foreach ($lines as $reference => $amount) {
                $this->record((string) $reference, $saleId, -$amount, $personId);
            }

            foreach ($this->jobs->where('sale_id', $saleId)->findAll() as $job) {
                $this->jobs->update($job->id, ['sale_id' => null] + (isset($lines[$job->job_number]) ? [] : ['paid_amount' => 0]));
            }
        }
    }

    private function place(Sale_lib $cart, string $reference, float $owed, string $about): void
    {
        foreach ($cart->get_cart() as $line) {
            if ($line['serialnumber'] === $reference) {
                throw new DomainException($reference . ' is already in this sale.');
            }
        }
        $id   = (string) $this->itemId();
        $zero = '0';
        if (! $cart->add_item($id, $cart->get_sale_location(), '1', $zero, PERCENT, PRICE_MODE_STANDARD, null, null, number_format($owed, 2, '.', ''), mb_substr($about, 0, 200), $reference)) {
            throw new DomainException($cart->refusal());
        }
    }

    private function record(string $reference, int $saleId, float $amount, int $personId): void
    {
        $job = $this->jobs->where('job_number', $reference)->first();
        if ($job !== null) {
            (new Print_shop())->recordPayment((int) $job->id, $saleId, $amount, $personId);
        } elseif ($this->canAskServer() && ($server = $this->db->table('branches')->where('is_hq', 1)->get()->getRow()) !== null) {
            (new Mailbox($this->db))->send($server->code, 'job.pay', ['reference' => $reference, 'amount' => $amount, 'sale' => $saleId], 'pay ' . $reference);
        }
    }

    private function isOnServer(string $reference): bool
    {
        return $this->canAskServer() && $this->jobs->where('job_number', $reference)->countAllResults() === 0;
    }

    /**
     * Asked again just before the sale is saved. If the line has gone down since, what the server said earlier stands.
     */
    private function owedAtServer(string $reference): float
    {
        try {
            return $this->askServer($reference)['owed'];
        } catch (DomainException $e) {
            $known = (session('print_offers') ?? [])[$reference] ?? null;
            if ($known !== null && $e->getPrevious()?->getPrevious() !== null) {
                return (float) $known;
            }

            throw $e;
        }
    }

    /**
     * @return array{number: string, about: string, owed: float}
     */
    private function askServer(string $reference): array
    {
        try {
            $job = (new Branch_sync($this->db))->jobToPay($reference);
        } catch (RuntimeException $e) {
            // Only a connection that failed has a cause of its own.
            throw new DomainException($e->getPrevious() !== null ? 'The server cannot be reached, so this job cannot be looked up now.' : str_replace('Head office answered: ', '', $e->getMessage()), 0, $e);
        }

        return ['number' => (string) $job['number'], 'about' => (string) $job['about'], 'owed' => round((float) $job['owed'], 2)];
    }

    /**
     * @throws DomainException when there is nothing to pay, or not yet
     */
    private function payable(object $job): float
    {
        if ($job->status === 'cancelled') {
            throw new DomainException($job->job_number . ' was cancelled.');
        }
        if ((int) $job->design_asks > (int) $job->design_answers) {
            throw new DomainException($job->job_number . ' needs design work. Agree the fee with the customer first, in the print jobs list.');
        }
        if (! Printjob::hasPrice($job)) {
            throw new DomainException($job->job_number . ' has no price yet. Enter one in the print jobs list.');
        }
        $link = (new Job_links($this->db))->find((int) $job->id);
        if ($link !== null && (int) $link->is_origin === 0) {
            throw new DomainException($job->job_number . ' is paid where the order was taken.');
        }
        $owed = Printjob::owed($job);
        if ($owed <= 0) {
            throw new DomainException($job->job_number . ' is already paid.');
        }

        return $owed;
    }

    /**
     * What a cart takes for each job, by reference.
     *
     * @param array<int, array<string, mixed>> $cart
     *
     * @return array<string, float>
     */
    private function lines(array $cart): array
    {
        $amounts = [];

        foreach ($cart as $line) {
            if (($line['item_number'] ?? '') === self::ITEM_NUMBER) {
                // A discount given at the till is money the customer no longer owes, so the price before it counts.
                $key           = (string) $line['serialnumber'];
                $amounts[$key] = round(($amounts[$key] ?? 0) + (float) $line['quantity'] * (float) $line['price'], 2);
            }
        }

        return $amounts;
    }
}
