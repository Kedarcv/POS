<?php

declare(strict_types=1);

namespace App\Libraries\Zimra;

/**
 * The strings ZIMRA requires to be hashed and signed, and the QR code built
 * from the signature. Fiscal Device Gateway API v7.2, sections 11 to 13.
 */
class Signer
{
    private const COUNTERS = [
        'SaleByTax', 'SaleTaxByTax', 'CreditNoteByTax', 'CreditNoteTaxByTax',
        'DebitNoteByTax', 'DebitNoteTaxByTax', 'BalanceByMoneyType',
    ];
    private const MONEY = ['Cash', 'Card', 'MobileWallet', 'Coupon', 'Credit', 'BankTransfer', 'Other'];

    public static function receiptString(int $deviceId, array $receipt, ?string $previousHash): string
    {
        $taxes = $receipt['receiptTaxes'];
        usort($taxes, static fn (array $a, array $b): int => [$a['taxID'], $a['taxCode'] ?? ''] <=> [$b['taxID'], $b['taxCode'] ?? '']);

        $text = $deviceId
            . strtoupper($receipt['receiptType'])
            . strtoupper($receipt['receiptCurrency'])
            . $receipt['receiptGlobalNo']
            . $receipt['receiptDate']
            . self::cents($receipt['receiptTotal']);

        foreach ($taxes as $tax) {
            $text .= ($tax['taxCode'] ?? '') . self::percent($tax['taxPercent'] ?? null)
                . self::cents($tax['taxAmount']) . self::cents($tax['salesAmountWithTax']);
        }

        return $text . ($previousHash ?? '');
    }

    public static function dayString(int $deviceId, int $dayNo, string $dayDate, array $counters): string
    {
        $text = $deviceId . $dayNo . $dayDate;

        foreach (self::sortCounters($counters) as $counter) {
            $text .= strtoupper($counter['fiscalCounterType'])
                . strtoupper($counter['fiscalCounterCurrency'])
                . self::percent($counter['fiscalCounterTaxPercent'] ?? null)
                . strtoupper($counter['fiscalCounterMoneyType'] ?? '')
                . self::cents($counter['fiscalCounterValue']);
        }

        return $text;
    }

    /**
     * ZIMRA's order, without the zero counters it does not accept.
     */
    public static function sortCounters(array $counters): array
    {
        $counters = array_filter($counters, static fn (array $c): bool => self::cents($c['fiscalCounterValue']) !== 0);
        $key      = static fn (array $c): array => [
            array_search($c['fiscalCounterType'], self::COUNTERS, true),
            $c['fiscalCounterCurrency'],
            $c['fiscalCounterTaxID'] ?? -1,
            array_search($c['fiscalCounterMoneyType'] ?? 'Cash', self::MONEY, true),
        ];
        usort($counters, static fn (array $a, array $b): int => $key($a) <=> $key($b));

        return $counters;
    }

    public static function hash(string $text): string
    {
        return base64_encode(hash('sha256', $text, true));
    }

    public static function sign(string $text, string $privateKeyPem): string
    {
        $key = openssl_pkey_get_private($privateKeyPem);
        if ($key === false || ! openssl_sign($text, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new Zimra_exception('The ZIMRA private key could not be used. Set the device up again.');
        }

        return base64_encode($signature);
    }

    /**
     * The 16 characters that identify the receipt in the QR code.
     */
    public static function verificationCode(string $signature): string
    {
        return strtoupper(substr(md5((string) base64_decode($signature, true)), 0, 16));
    }

    public static function qrUrl(string $baseUrl, int $deviceId, string $receiptDate, int $globalNo, string $signature): string
    {
        return rtrim($baseUrl, '/') . '/'
            . str_pad((string) $deviceId, 10, '0', STR_PAD_LEFT)
            . date_create($receiptDate)->format('dmY')
            . str_pad((string) $globalNo, 10, '0', STR_PAD_LEFT)
            . self::verificationCode($signature);
    }

    /**
     * A new P-256 key and the certificate request ZIMRA signs.
     *
     * @return array{key:string,csr:string}
     */
    public static function newKey(string $serialNo, int $deviceId): array
    {
        $config = self::opensslConfig();
        $key    = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'private_key_bits' => 2048] + $config);
        $csr    = $key === false ? false : openssl_csr_new(
            ['commonName' => 'ZIMRA-' . $serialNo . '-' . str_pad((string) $deviceId, 10, '0', STR_PAD_LEFT)],
            $key,
            ['digest_alg' => 'sha256'] + $config,
        );
        if ($csr === false || ! openssl_csr_export($csr, $csrPem) || ! openssl_pkey_export($key, $keyPem, null, $config)) {
            throw new Zimra_exception('This computer could not create a device key: ' . openssl_error_string());
        }

        // OpenSSL fills in country, state and company by itself. ZIMRA refuses
        // names that are not its own, and only the common name is needed.
        $subject = openssl_csr_get_subject($csrPem);
        if (array_keys((array) $subject) !== ['CN']) {
            throw new Zimra_exception('The certificate request has fields ZIMRA does not accept: ' . implode(', ', array_keys((array) $subject)));
        }

        return ['key' => $keyPem, 'csr' => $csrPem];
    }

    public static function cents(float|int|string $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private static function percent(float|int|string|null $percent): string
    {
        return $percent === null ? '' : number_format((float) $percent, 2, '.', '');
    }

    /**
     * A minimal OpenSSL configuration: the bundled PHP on Windows has none on
     * its search path, and system ones add default names to the request.
     */
    private static function opensslConfig(): array
    {
        $file = rtrim(WRITEPATH, '/\\') . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'zimra-openssl.cnf';
        $text = "[req]\ndistinguished_name = dn\nprompt = no\nstring_mask = utf8only\n[dn]\n";
        if (! is_file($file) || file_get_contents($file) !== $text) {
            file_put_contents($file, $text);
        }

        return ['config' => $file];
    }
}
