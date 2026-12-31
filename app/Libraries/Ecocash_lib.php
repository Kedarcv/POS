<?php

namespace App\Libraries;

/**
 * EcoCash Direct Integration Library
 * Communicates with Econet EcoCash Payment Gateway.
 */
class Ecocash_lib
{
    protected string $username;
    protected string $password;
    protected string $merchantCode;
    protected string $merchantNumber;
    protected string $chargeUrl;
    protected string $lookupUrl;
    protected string $refundUrl;

    public function __construct()
    {
        $this->username       = (string) env('ECOCASH_USERNAME', '');
        $this->password       = (string) env('ECOCASH_PASSWORD', '');
        $this->merchantCode   = (string) env('ECOCASH_MERCHANT_CODE', '');
        $this->merchantNumber = (string) env('ECOCASH_MERCHANT_NUMBER', '');

        $this->chargeUrl = env('ECOCASH_CHARGE_URL', 'https://payonline.ecocash.co.zw/ecocashGateway/payment/v1/transactions/amount/');
        $this->lookupUrl = env('ECOCASH_LOOKUP_URL', 'https://payonline.ecocash.co.zw/ecocashGateway/payment/v1/{endUserId}/transactions/amount/{clientCorrelator}');
        $this->refundUrl = env('ECOCASH_REFUND_URL', 'https://payonline.ecocash.co.zw/ecocashGateway/payment/v1/transactions/refund/');
    }

    public function isConfigured(): bool
    {
        return $this->username !== '' && $this->password !== '' && $this->merchantCode !== '';
    }

    /**
     * Zimbabwean mobile number in the form 2637XXXXXXXX.
     */
    public function isValidMsisdn(string $phone): bool
    {
        return preg_match('/^2637\d{8}$/', $this->formatMsisdn($phone)) === 1;
    }

    /**
     * What a gateway status means for the sale: completed, failed or pending.
     *
     * The gateway answers in phrases ("PENDING SUBSCRIBER VALIDATION"), and
     * failures are checked first so "UNSUCCESSFUL" is never read as success.
     */
    public static function outcome(string $status, bool $networkError = false): string
    {
        if ($networkError) {
            return 'pending';
        }
        $status = strtoupper($status);

        foreach (['FAIL', 'UNSUCCESS', 'NOT SUCCESS', 'DECLIN', 'CANCEL', 'REJECT', 'EXPIRE', 'TIMEOUT', 'TIMED OUT', 'INSUFFICIENT', 'INVALID', 'ERROR', 'DENIED', 'UNPAID'] as $word) {
            if (str_contains($status, $word)) {
                return 'failed';
            }
        }
        if (str_contains($status, 'PENDING')) {
            return 'pending';
        }

        foreach (['COMPLETED', 'SUCCESS', 'PAID'] as $word) {
            if (str_contains($status, $word)) {
                return 'completed';
            }
        }

        return 'pending';
    }

    /**
     * Format phone number to international MSISDN format (2637xxxxxxx)
     */
    public function formatMsisdn(string $phone): string
    {
        $clean = preg_replace('/[^0-9]/', '', $phone);
        if (str_starts_with($clean, '263')) {
            return $clean;
        }
        if (str_starts_with($clean, '0')) {
            return '263' . substr($clean, 1);
        }
        if (strlen($clean) === 9) {
            return '263' . $clean;
        }
        return $clean;
    }

    /**
     * Get HTTP Basic Authorization header string
     */
    protected function getAuthHeader(): string
    {
        return 'Basic ' . base64_encode($this->username . ':' . $this->password);
    }

    /**
     * Initiate EcoCash Payment Charge Prompt (USSD push)
     */
    public function charge(string $phone, float $amount, string $referenceCode = '', string $remarks = ''): array
    {
        $msisdn = $this->formatMsisdn($phone);
        // Letters and digits only: it doubles as the reference code on the sale.
        $clientCorrelator = 'POS' . date('ymdHis') . random_int(1000, 9999);
        $referenceCode = $referenceCode ?: $clientCorrelator;
        // This is what shows up on the customer's phone prompt — the real
        // sale flow (Sales::postInitiateEcocash) never passes a custom
        // remarks, so without a branded default the prompt just said
        // "Payment for POS Sale #..." with no mention of BeamLink at all.
        $remarks = $remarks ?: 'BeamLink POS - Sale #' . $referenceCode;

        $payload = [
            'clientCorrelator' => $clientCorrelator,
            'notifyUrl'        => base_url('webhook/ecocash'),
            'referenceCode'    => $referenceCode,
            // The gateway's own response schema echoes back a top-level
            // "remarks" field (always null in testing) — "tranRemarks" isn't
            // a field it recognizes at all, so our text never reached it,
            // and its prompt fell back to literally displaying the word
            // "Remarks" as a placeholder on the customer's phone.
            'remarks'          => $remarks,
            'paymentAmount'    => [
                'charginginformation' => [
                    'amount'      => number_format($amount, 2, '.', ''),
                    'currency'    => 'USD',
                    'description' => 'BeamLink POS Sale',
                ],
                'chargeMetaData' => [
                    'channel'              => 'WEB',
                    'purchaseCategoryCode' => 'Goods',
                    // Response echoes this back as "onBeHalfOf" (capital H);
                    // we were sending "onBehalfOf", so it was never applied.
                    'onBeHalfOf'           => 'BEAMEDIT',
                ],
            ],
            'merchantCode'   => $this->merchantCode,
            'merchantPin'    => '',
            'merchantNumber' => $this->merchantNumber,
            'endUserId'      => $msisdn,
        ];

        log_message('info', '[EcoCash Charge] Initiating for MSISDN: ' . $msisdn . ', Amount: ' . $amount . ', Correlator: ' . $clientCorrelator);

        $response = $this->sendRequest('POST', $this->chargeUrl, $payload);
        $response['clientCorrelator'] = $clientCorrelator;
        $response['msisdn']           = $msisdn;

        return $response;
    }

    /**
     * Lookup Transaction Status
     */
    public function lookupStatus(string $phone, string $clientCorrelator): array
    {
        $msisdn = $this->formatMsisdn($phone);
        $url = str_replace(
            ['{endUserId}', '{clientCorrelator}'],
            [$msisdn, $clientCorrelator],
            $this->lookupUrl
        );
        // EcoCash's firewall turns this address away when it ends in a slash.
        $url = rtrim($url, '/');

        log_message('info', '[EcoCash Lookup] Checking status for MSISDN: ' . $msisdn . ', Correlator: ' . $clientCorrelator);

        return $this->sendRequest('GET', $url);
    }

    /**
     * Refund Transaction
     */
    public function refund(string $originalClientCorrelator, float $amount, string $remarks = ''): array
    {
        $refundCorrelator = 'REF' . date('ymdHis') . random_int(1000, 9999);
        $remarks = $remarks ?: 'Refund for transaction ' . $originalClientCorrelator;

        $payload = [
            'clientCorrelator'         => $refundCorrelator,
            'originalClientCorrelator' => $originalClientCorrelator,
            'merchantCode'             => $this->merchantCode,
            'merchantNumber'           => $this->merchantNumber,
            'paymentAmount'            => [
                'charginginformation' => [
                    'amount'      => number_format($amount, 2, '.', ''),
                    'currency'    => 'USD',
                    'description' => $remarks,
                ],
            ],
        ];

        log_message('info', '[EcoCash Refund] Refunding ' . $amount . ' for original correlator: ' . $originalClientCorrelator);

        return $this->sendRequest('POST', $this->refundUrl, $payload);
    }

    /**
     * Send HTTP Curl Request to EcoCash API
     */
    protected function sendRequest(string $method, string $url, ?array $data = null): array
    {
        if (! $this->isConfigured()) {
            return ['success' => false, 'status' => 'FAILED', 'message' => 'EcoCash is not set up on this till yet.'];
        }

        $ch = curl_init();

        $headers = [
            'Authorization: ' . $this->getAuthHeader(),
            'Content-Type: application/json',
            'Accept: application/json',
        ];

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            if ($data !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            }
        }

        $result    = curl_exec($ch);
        $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            log_message('error', '[EcoCash API Error] Curl error: ' . $curlError);
            return [
                'success' => false,
                'status'  => 'FAILED',
                'message' => 'Network error: ' . $curlError,
                'network_error' => true,
            ];
        }

        log_message('info', '[EcoCash API Response] HTTP Code: ' . $httpCode . ' Body: ' . mb_substr((string) $result, 0, 2000));

        return self::interpret($method, $httpCode, (string) $result);
    }

    /**
     * What a reply says about the payment.
     *
     * Only a question can go unanswered: when starting a payment is refused,
     * no prompt was sent, so the till must say so and not wait for one.
     */
    public static function interpret(string $method, int $httpCode, string $body): array
    {
        $decoded = json_decode($body, true);
        $decoded = is_array($decoded) ? $decoded : null;
        $asking  = $method === 'GET';
        $reply   = ['http_code' => $httpCode, 'data' => $decoded ?? []];

        if ($decoded === null && $httpCode < 500 && trim($body) !== '') {
            return $reply + ['success' => false, 'status' => 'FAILED', 'message' => 'EcoCash turned the request away. Try again, or ask EcoCash to check the shop\'s account.', 'network_error' => $asking];
        }

        $status = (string) ($decoded['transactionOperationStatus'] ?? '');
        if ($status === '' && isset($decoded['messageId'])) {
            return $reply + ['success' => false, 'status' => 'FAILED', 'message' => trim('EcoCash refused this: ' . ($decoded['text'] ?? '') . ' (' . $decoded['messageId'] . ')'), 'network_error' => $asking];
        }

        // A reply without a status says nothing about whether money moved.
        $status  = $status !== '' ? $status : ($httpCode >= 200 && $httpCode < 300 ? 'PENDING' : 'FAILED');
        $success = self::outcome($status) !== 'failed';

        return $reply + [
            'success'       => $success,
            'status'        => $status,
            'message'       => $decoded['message'] ?? $decoded['description'] ?? ($success ? 'Request processed successfully' : 'EcoCash transaction failed'),
            // Refused keys while asking are no answer about the money either.
            'network_error' => $httpCode >= 500 || ($asking && in_array($httpCode, [401, 403, 404, 429], true)),
        ];
    }
}
