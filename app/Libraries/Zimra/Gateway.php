<?php

declare(strict_types=1);

namespace App\Libraries\Zimra;

/**
 * HTTPS calls to ZIMRA's Fiscal Device Gateway, signed in with the device's
 * own certificate.
 */
class Gateway
{
    private const TEST = 'https://fdmsapitest.zimra.co.zw';
    private const LIVE = 'https://fdmsapi.zimra.co.zw';

    public function __construct(private readonly int $timeout = 15)
    {
    }

    /**
     * @param array{device_id:int,environment:string,model:string,version:string,certificate:?string,key:?string} $device
     *
     * @return array<string,mixed>
     */
    public function device(array $device, string $method, string $operation, ?array $body = null): array
    {
        return $this->send($device, $method, "/Device/v1/{$device['device_id']}/{$operation}", $body);
    }

    /**
     * @return array<string,mixed>
     */
    public function register(array $device, string $activationKey, string $csr): array
    {
        return $this->send(['certificate' => null, 'key' => null] + $device, 'POST', "/Public/v1/{$device['device_id']}/RegisterDevice", [
            'activationKey'      => $activationKey,
            'certificateRequest' => $csr,
        ]);
    }

    public static function baseUrl(string $environment): string
    {
        if ($environment === 'production') {
            // Development and test copies must never write into real tax records.
            if (ENVIRONMENT !== 'production') {
                throw new Zimra_exception('The live ZIMRA system can only be used by an installed shop, not by a development copy.');
            }

            return self::LIVE;
        }

        // A stand-in for ZIMRA's test system, used by the automated tests.
        return rtrim((string) (env('ZIMRA_TEST_URL') ?: self::TEST), '/');
    }

    protected function send(array $device, string $method, string $path, ?array $body): array
    {
        $curl    = curl_init(self::baseUrl($device['environment']) . $path);
        $options = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
                // The specification and the published API description name this differently.
                'DeviceModelName: ' . $this->header($device['model']),
                'DeviceModelVersion: ' . $this->header($device['version']),
                'DeviceModelVersionNo: ' . $this->header($device['version']),
            ],
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } elseif ($method === 'POST') {
            $options[CURLOPT_POSTFIELDS] = '';
        }
        if (! empty($device['certificate'])) {
            // Handed over in memory so the private key is never written to disk.
            $options[CURLOPT_SSLCERT_BLOB] = $device['certificate'];
            $options[CURLOPT_SSLKEY_BLOB]  = $device['key'];
        }
        $ca = $device['environment'] === 'production' ? null : env('ZIMRA_TEST_CA');
        if (! empty($ca)) {
            $options[CURLOPT_CAINFO] = $ca;
        }
        curl_setopt_array($curl, $options);

        $raw    = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error  = curl_error($curl);
        curl_close($curl);

        if ($raw === false || $status === 0 || $status >= 500) {
            throw new Zimra_exception('ZIMRA could not be reached (' . ($error ?: "HTTP {$status}") . ').', Zimra_exception::UNREACHABLE);
        }
        $data = json_decode((string) $raw, true);
        $data = is_array($data) ? $data : [];
        if ($status >= 200 && $status < 300) {
            return $data;
        }

        throw new Zimra_exception($this->explain($status, $data));
    }

    private function explain(int $status, array $data): string
    {
        $code = (string) ($data['errorCode'] ?? '');
        $text = match ($code) {
            'DEV01'  => 'ZIMRA does not know this device, or it is not active',
            'DEV02'  => 'The activation key is wrong',
            'DEV03'  => 'ZIMRA did not accept the certificate request. Check the serial number',
            'DEV04'  => 'ZIMRA has blocked this device model',
            'DEV05'  => 'The taxpayer is not active at ZIMRA',
            'DEV06'  => 'The device model name and version are not registered at ZIMRA',
            'RCPT01' => 'ZIMRA says the fiscal day is not open',
            'RCPT02' => 'ZIMRA did not accept the receipt',
            'FISC01' => 'ZIMRA did not allow the fiscal day to open',
            'FISC03' => 'The fiscal day is already being closed',
            'FISC04' => 'ZIMRA says no fiscal day is open',
            default  => $status === 401 ? 'ZIMRA did not accept the device certificate' : 'ZIMRA refused the request',
        };
        $detail = $data['detail'] ?? (isset($data['errors']) ? json_encode($data['errors']) : ($data['title'] ?? ''));

        return $text . ' (' . trim(($code ?: "HTTP {$status}") . ' ' . mb_substr((string) $detail, 0, 200)) . ').';
    }

    private function header(string $value): string
    {
        return trim(preg_replace('/[^\x20-\x7E]/', '', $value));
    }
}
