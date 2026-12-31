<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Externalpayment;
use DomainException;
use Throwable;

/**
 * Checks and records money that does not go through the cash drawer.
 */
class Till_payments
{
    private Externalpayment $payments;

    private Ecocash_lib $ecocash;

    public function __construct(?Ecocash_lib $ecocash = null)
    {
        $this->ecocash  = $ecocash ?? new Ecocash_lib();
        $this->payments = model(Externalpayment::class);
    }

    /**
     * Check an EcoCash or Pesepay reference before it is accepted on a sale.
     *
     * A reference the gateway confirmed counts for exactly the amount that was
     * paid. Any other reference is one the cashier read off the customer's
     * confirmation message: it is allowed (the gateway may be down, or the
     * customer paid the merchant code directly) but recorded as unconfirmed,
     * and can only ever be used once.
     *
     * @param list<string> $alreadyInSale references already on the open sale
     */
    public function assertUsable(string $gateway, string $reference, string $amount, array $alreadyInSale): void
    {
        if (self::isPhoneNumber($reference)) {
            throw new DomainException('That is a phone number, not an approval code. The code is in the message the customer gets after paying.');
        }
        if (in_array($reference, $alreadyInSale, true)) {
            throw new DomainException('This payment was already added to the sale.');
        }

        if (db_connect()->table('layby_payments')->where(['method' => $gateway, 'reference' => $reference])->countAllResults() > 0) {
            throw new DomainException("Reference {$reference} was already used to pay a tab or layby.");
        }

        $record = $this->payments->where('gateway', $gateway)->where('reference', $reference)->first();

        if ($record !== null) {
            if ($record->sale_id !== null) {
                throw new DomainException("Reference {$reference} was already used for sale {$record->sale_id}.");
            }
            if ($record->status !== 'completed') {
                throw new DomainException('The customer has not approved this payment yet.');
            }
            if (bccomp($record->amount, $amount, 2) < 0) {
                throw new DomainException('Only ' . to_currency($record->amount) . ' was paid with this reference.');
            }

            return;
        }

        $used = db_connect()->table('sales_payments AS p')
            ->select('p.sale_id')
            ->join('sales AS s', 's.sale_id = p.sale_id')
            ->where('p.reference_code', $reference)
            ->where('p.payment_type', lang("Sales.{$gateway}"))
            ->where('s.sale_status !=', CANCELED)
            ->get()->getRow();
        if ($used !== null) {
            throw new DomainException("Reference {$reference} was already used for sale {$used->sale_id}.");
        }
    }

    /**
     * A phone number typed where the approval code belongs proves nothing.
     */
    public static function isPhoneNumber(string $reference): bool
    {
        return preg_match('/^(?:00)?(?:263|0)?7[1378]\d{7}$/', preg_replace('/\D/', '', $reference)) === 1
            && preg_match('/[a-z]/i', $reference) === 0;
    }

    /**
     * Tie the payments of a finished sale to their gateway records.
     */
    public function settle(int $saleId, array $payments): void
    {
        foreach ($payments as $payment) {
            $gateway   = $this->gatewayFor((string) $payment['payment_type']);
            $reference = (string) ($payment['reference_code'] ?? '');
            if ($gateway === null || $reference === '') {
                continue;
            }

            try {
                if ($this->payments->claimForSale($reference, $saleId)) {
                    continue;
                }
                $this->payments->insert([
                    'sale_id'         => $saleId,
                    'gateway'         => $gateway,
                    'reference'       => $reference,
                    'amount'          => $payment['payment_amount'],
                    'currency'        => 'USD',
                    'status'          => 'pending',
                    'gateway_payload' => json_encode(['entered_by_cashier' => true]),
                ]);
            } catch (Throwable $e) {
                log_message('error', "[Till] Could not record {$gateway} payment for sale {$saleId}: " . $e->getMessage());
            }
        }
    }

    public function gatewayFor(string $paymentType): ?string
    {
        return match ($paymentType) {
            lang('Sales.ecocash') => 'ecocash',
            lang('Sales.pesepay') => 'pesepay',
            default               => null,
        };
    }

    /**
     * Ask about prompts no till is waiting for any more, for example because
     * its connection dropped. A paid one is then offered on the Sales page.
     *
     * @return int how many got an answer
     */
    public function recheckEcocash(int $most = 5): int
    {
        if (! $this->ecocash->isConfigured()) {
            return 0;
        }
        $answered = 0;
        $waiting  = $this->payments->where(['gateway' => 'ecocash', 'status' => 'pending', 'sale_id' => null])
            ->where('created_at >=', date('Y-m-d H:i:s', time() - HOUR))
            ->where('created_at <=', date('Y-m-d H:i:s', time() - 20))
            ->orderBy('id', 'DESC')->findAll($most);

        foreach ($waiting as $payment) {
            $answered += $this->refreshEcocash($payment->reference)['status'] === 'pending' ? 0 : 1;
        }

        return $answered;
    }

    /**
     * Ask EcoCash how a payment is doing and store the answer.
     *
     * @return array{status:string,message:string}
     */
    public function refreshEcocash(string $reference): array
    {
        $record = $this->payments->where('gateway', 'ecocash')->where('reference', $reference)->first();
        if ($record === null) {
            return ['status' => 'failed', 'message' => 'Unknown EcoCash payment.'];
        }
        if ($record->status !== 'pending') {
            return ['status' => $record->status, 'message' => ''];
        }

        $payload = json_decode((string) $record->gateway_payload, true) ?: [];
        $result  = $this->ecocash->lookupStatus((string) ($payload['msisdn'] ?? ''), $reference);
        $status  = Ecocash_lib::outcome((string) ($result['status'] ?? ''), (bool) ($result['network_error'] ?? false));

        if ($status !== 'pending') {
            $this->payments->update($record->id, [
                'status'          => $status,
                'gateway_payload' => json_encode(['msisdn' => $payload['msisdn'] ?? '', 'result' => $result['data'] ?? null]),
                'processed_at'    => date('Y-m-d H:i:s'),
            ]);
        }

        return ['status' => $status, 'message' => (string) ($result['message'] ?? '')];
    }
}
