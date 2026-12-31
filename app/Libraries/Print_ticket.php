<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Printjob;
use Config\OSPOS;
use Normalizer;

/**
 * What stands on the ticket a customer takes to the till. It carries the
 * reference, not the price: the till shows that when the ticket is scanned.
 */
class Print_ticket
{
    /**
     * Letters on one line of 80mm paper.
     */
    private const WIDTH = 42;

    /**
     * @param string $client name, when known
     *
     * @return array{reference: string, head: string, body: string} plain text, for a ticket printer
     */
    public static function text(object $job, string $client = ''): array
    {
        $settings = config(OSPOS::class)->settings;
        $rows     = self::rows($job, $client);
        $body     = [];

        foreach ($rows as $label => $value) {
            array_push($body, ...self::wrap("{$label}: {$value}"));
        }

        return [
            'reference' => (string) $job->job_number,
            'head'      => self::plain(mb_strtoupper((string) ($settings['company'] ?? ''))),
            'body'      => implode("\n", $body),
        ];
    }

    /**
     * @return array<string, string> label => value, only what is known
     */
    public static function rows(object $job, string $client = ''): array
    {
        $size = (int) $job->width_mm > 0 && (int) $job->height_mm > 0 ? (int) $job->width_mm . ' x ' . (int) $job->height_mm . ' mm' : '';

        return array_filter([
            'Customer'  => $client,
            'Phone'     => trim((string) $job->client_phone),
            'Job'       => Printjob::typeLabel((string) $job->job_type),
            'Quantity'  => (string) (int) $job->quantity,
            'Size'      => $size,
            'Material'  => trim((string) $job->material),
            'Details'   => mb_strimwidth((string) preg_replace('/\s+/u', ' ', trim((string) $job->notes)), 0, 160, '...'),
            'Needed by' => empty($job->deadline) ? '' : date('d/m/Y H:i', strtotime((string) $job->deadline)),
            'Made'      => date('d/m/Y H:i', strtotime((string) $job->created_at)),
            'Payment'   => Printjob::hasPrice($job) && Printjob::owed($job) <= 0 ? 'PAID' : 'NOT PAID',
        ], static fn (string $value): bool => $value !== '');
    }

    /**
     * Ticket printers only know plain letters.
     */
    private static function plain(string $text): string
    {
        $text = strtr($text, ['×' => 'x', '–' => '-', '—' => '-', '’' => "'", '‘' => "'", '“' => '"', '”' => '"', '…' => '...']);
        $text = (string) preg_replace('/\p{Mn}+/u', '', (string) Normalizer::normalize($text, Normalizer::FORM_D));

        return (string) preg_replace('/[^\x20-\x7e]/u', '?', $text);
    }

    /**
     * @return list<string>
     */
    private static function wrap(string $text): array
    {
        return explode("\n", wordwrap(self::plain($text), self::WIDTH, "\n", true));
    }
}
