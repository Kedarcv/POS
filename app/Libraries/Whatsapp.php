<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use DomainException;
use RuntimeException;

/**
 * Sends WhatsApp messages through Meta's Cloud API.
 *
 * WhatsApp only lets a business write freely to someone who wrote to it in the
 * last 24 hours. Everyone else gets one of the TEMPLATES, which Meta has to
 * approve first, word for word.
 */
class Whatsapp
{
    public const TEMPLATES = [
        'layby_reminder' => ['name' => 'beamlink_layby_reminder', 'text' => 'Hello {{1}}. This is a reminder from Beamlink about your layby {{2}}. {{3}}. Please come in to make your payment. If you have already paid, thank you, and please ignore this message.'],
        'job_ready'      => ['name' => 'beamlink_job_ready', 'text' => 'Hello {{1}}. Your print job {{2}} is ready. Please come to Beamlink to collect it, and bring your job number.'],
        'job_redesign'   => ['name' => 'beamlink_job_redesign', 'text' => 'Hello {{1}}. We cannot print your job {{2}} yet, because the design needs a change: {{3}}. Please call us or come to Beamlink so we can sort it out.'],
    ];
    private const FREE_REPLY_SECONDS = 86000;

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    public static function isSetUp(): bool
    {
        return self::setting('WHATSAPP_ACCESS_TOKEN') !== '' && self::setting('WHATSAPP_PHONE_NUMBER_ID') !== '';
    }

    public static function setting(string $name): string
    {
        return (string) (getenv($name) ?: '');
    }

    /**
     * 0771234567, 771234567 and +263 77 123 4567 are all 263771234567. Empty when it can't be a phone number.
     */
    public static function phone(?string $phone): string
    {
        $digits = (string) preg_replace('/\D/', '', (string) $phone);
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0') || strlen($digits) === 9) {
            $digits = '263' . ltrim($digits, '0');
        }

        return strlen($digits) >= 10 && strlen($digits) <= 15 ? $digits : '';
    }

    public function text(string $phone, string $text): void
    {
        $this->post($phone, ['type' => 'text', 'text' => ['preview_url' => false, 'body' => mb_substr($text, 0, 4000)]]);
    }

    /**
     * One of the TEMPLATES, with its {{1}}, {{2}} filled in.
     *
     * @param list<string> $values
     */
    public function notice(string $phone, string $kind, array $values): void
    {
        $template = self::TEMPLATES[$kind] ?? throw new DomainException("Unknown WhatsApp message {$kind}");
        // Meta refuses line breaks and empty values inside a template.
        $values = array_map(static fn ($value): string => mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $value)), 0, 300) ?: '-', array_values($values));

        if ($this->wroteToday($phone)) {
            $this->text($phone, self::fill($template['text'], $values));

            return;
        }
        $this->post($phone, ['type' => 'template', 'template' => [
            'name'       => $template['name'],
            'language'   => ['code' => 'en'],
            'components' => [['type' => 'body', 'parameters' => array_map(static fn (string $value): array => ['type' => 'text', 'text' => $value], $values)]],
        ]]);
    }

    /**
     * @param list<string> $values
     */
    public static function fill(string $text, array $values): string
    {
        $places = array_map(static fn (int $i): string => '{{' . ($i + 1) . '}}', array_keys($values));

        return strtr($text, array_combine($places, $values));
    }

    private function wroteToday(string $phone): bool
    {
        return $this->db->table('whatsapp_conversations')->where('phone', self::phone($phone))
            ->where('updated_at >', date('Y-m-d H:i:s', time() - self::FREE_REPLY_SECONDS))->countAllResults() > 0;
    }

    /**
     * @param array<string, mixed> $message
     */
    protected function post(string $phone, array $message): void
    {
        $to = self::phone($phone);
        if ($to === '') {
            throw new DomainException('That is not a complete phone number.');
        }
        if (! self::isSetUp()) {
            throw new DomainException('WhatsApp is not set up on this server yet.');
        }
        $ch = curl_init('https://graph.facebook.com/v21.0/' . rawurlencode(self::setting('WHATSAPP_PHONE_NUMBER_ID')) . '/messages');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode(['messaging_product' => 'whatsapp', 'to' => $to] + $message, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . self::setting('WHATSAPP_ACCESS_TOKEN'), 'Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $body  = curl_exec($ch);
        $code  = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false || $code < 200 || $code >= 300) {
            $reason = is_string($body) ? (json_decode($body, true)['error']['message'] ?? "HTTP {$code}") : $error;

            throw new RuntimeException('WhatsApp: ' . $reason);
        }
    }
}
