<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Printjob;
use Config\OSPOS;

/**
 * Answers customers on WhatsApp: what is in stock, about Beamlink, and how
 * their own print job is doing. Anything else goes to a person.
 */
class Whatsapp_bot
{
    private const SHOWN  = 8;
    private const FILLER = ['do', 'you', 'have', 'any', 'the', 'a', 'an', 'is', 'are', 'there', 'in', 'stock', 'price', 'prices', 'of', 'for', 'how', 'much', 'what', 'whats', 'i', 'want', 'need', 'looking', 'please', 'pls', 'sell', 'your', 'can', 'get', 'me', 'some', 'available', 'cost', 'hi', 'hello', 'hey'];

    /**
     * @var array<string, mixed>
     */
    private array $shop;

    public function __construct()
    {
        $this->shop = config(OSPOS::class)->settings;
    }

    public function answer(string $phone, string $text): string
    {
        $text = trim(mb_substr($text, 0, 200));
        $said = mb_strtolower(trim($text, " \t\n\r?!."));

        if (preg_match('/\bprint-[a-z0-9-]+/i', $text, $match) === 1) {
            return $this->job($phone, strtoupper($match[0]));
        }

        return match (true) {
            in_array($said, ['', 'menu', 'hi', 'hello', 'hey', 'help', 'start', '0', 'good morning', 'good afternoon'], true)                                                              => $this->menu(),
            $said === '1' || in_array($said, ['stock', 'products', 'shop'], true)                                                                                                          => 'Type the name of what you are looking for, for example *vinyl* or *A4 paper*, and I will check our stock.',
            $said === '2' || preg_match('/\b(about|location|address|where|contact|phone|email|open|hours|services|print|printing|beamlink)\b/', $said) === 1 && $this->words($said) === [] => $this->about(),
            $said === '3' || in_array($said, ['status', 'my job', 'job'], true)                                                                                                            => 'Send me your job number, for example *PRINT-' . date('Y-md') . '-012*. It is on your ticket.',
            default                                                                                                                                                                        => $this->stock($text),
        };
    }

    public function noFiles(): string
    {
        return "Thank you, but I can't open files or voice notes here. " . $this->person();
    }

    private function menu(): string
    {
        return "Hello, this is *{$this->name()}*. How can we help?\n\n"
            . "*1* Check if something is in stock\n*2* About us, and where to find us\n*3* Check your print job\n\n"
            . 'Or just type the name of what you are looking for.';
    }

    private function about(): string
    {
        $lines = array_filter([
            "*{$this->name()}*",
            'We print banners, posters, stickers, vinyl, T-shirts, mugs, business cards and flyers, and sell printing supplies, computers and accessories.',
            $this->line('Address', 'address'),
            $this->line('Phone', 'phone'),
            $this->line('Email', 'email'),
            $this->line('Website', 'website'),
        ]);

        return implode("\n", $lines);
    }

    private function stock(string $text): string
    {
        $words = $this->words(mb_strtolower($text));
        if ($words === []) {
            return $this->menu();
        }
        $term  = implode(' ', $words);
        $goods = new Layby_sale();
        $found = $goods->search($term);
        // People ask for "banners" where the item is called "banner".
        if ($found === [] && preg_match('/s\b/', $term) === 1) {
            $found = $goods->search((string) preg_replace('/s\b/', '', $term));
        }
        if ($found === []) {
            return "I could not find \"{$term}\". Try another name, or a shorter one. " . $this->person();
        }
        $has = static fn (array $item): bool => $item['stock'] === null || array_sum((array) $item['stock']) > 0;
        usort($found, static fn (array $a, array $b): int => $has($b) <=> $has($a));
        $lines = array_map(static fn (array $item): string => '• ' . $item['name'] . ($item['price'] > 0 ? ' - ' . to_currency((string) $item['price']) : '') . ($has($item) ? '' : ' (out of stock)'), array_slice($found, 0, self::SHOWN));

        return "Here is what I found:\n\n" . implode("\n", $lines)
            . (count($found) > self::SHOWN ? "\n\nThere are more. Add another word to narrow it down." : '') . "\n\n" . $this->person();
    }

    /**
     * Only the customer whose number is on the job gets to see it.
     */
    private function job(string $phone, string $number): string
    {
        $job = db_connect()->table('print_jobs AS j')->select('j.job_number, j.status, j.client_phone, p.phone_number')
            ->join('people AS p', 'p.person_id = j.customer_id', 'left')->where('j.job_number', $number)->get()->getRow();
        $mine = $job !== null && Whatsapp::phone($phone) !== '' && in_array(Whatsapp::phone($phone), [Whatsapp::phone($job->client_phone), Whatsapp::phone($job->phone_number)], true);
        if (! $mine) {
            return "I could not find {$number} for this phone number. Please check the number on your ticket. " . $this->person();
        }

        return "*{$job->job_number}*: " . match (true) {
            $job->status === 'ready'                                  => 'ready. Please come and collect it.',
            $job->status === 'cancelled'                              => 'cancelled.',
            in_array($job->status, Printjob::FINISHED_STATUSES, true) => 'finished and collected.',
            default                                                   => 'we are working on it (' . mb_strtolower(Print_shop::LABELS[$job->status] ?? $job->status) . '). We will message you when it is ready.',
        };
    }

    /**
     * What is left of a question once the small words are gone.
     *
     * @return list<string>
     */
    private function words(string $said): array
    {
        $info = ['about', 'location', 'address', 'where', 'contact', 'phone', 'email', 'open', 'hours', 'services', 'print', 'printing', 'beamlink', 'located', 'us', 'number', 'time', 'at'];
        $all  = preg_split('/[^\p{L}\p{N}.\/-]+/u', $said, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $left = array_values(array_diff($all, self::FILLER));

        return array_diff($left, $info) === [] ? [] : array_slice($left, 0, 6);
    }

    private function person(): string
    {
        $phone = trim((string) ($this->shop['phone'] ?? ''));

        return $phone === '' ? 'You can also visit us at the shop.' : "To talk to someone, call {$phone}.";
    }

    private function name(): string
    {
        return trim((string) ($this->shop['company'] ?? '')) ?: 'Beamlink';
    }

    private function line(string $label, string $key): string
    {
        $value = trim((string) preg_replace('/\s+/', ' ', (string) ($this->shop[$key] ?? '')));

        return $value === '' ? '' : "{$label}: {$value}";
    }
}
