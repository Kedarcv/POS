<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Printpricing;
use Config\OSPOS;

/**
 * Works out what a print job costs the customer from the price list: the kind
 * of job, its material, its size and how many.
 */
class Print_prices
{
    public const PIECE = 'piece';
    public const AREA  = 'm2';
    public const METRE = 'metre';
    public const BASES = [self::PIECE => 'Per piece', self::AREA => 'Per square metre', self::METRE => 'Per metre of length (height)'];

    /** Setting: print job prices in whole dollars. On until somebody turns it off. */
    public const ROUND_SETTING = 'print_round_prices';

    public static function rounds(): bool
    {
        return (string) (config(OSPOS::class)->settings[self::ROUND_SETTING] ?? '1') !== '0';
    }

    /**
     * A worked-out price in whole dollars: 7.50 becomes 8, 7.49 becomes 7.
     * Below 0.50 it keeps its cents, because no job may become free.
     */
    public static function rounded(float $price): float
    {
        $price = round($price, 2);

        return self::rounds() && $price >= 0.5 ? round($price) : $price;
    }

    /**
     * @return array{total: float, unit: float, note: string, problem: string, methods: list<string>, method: string, machine: string} total 0 when there is no price, with the reason in problem
     */
    public function quote(string $jobType, ?string $material, ?float $widthMm, ?float $heightMm, int $quantity, ?string $method = null): array
    {
        $material = self::key((string) $material);
        $method   = self::key((string) $method);
        $quantity = max(1, $quantity);
        $sized    = $widthMm > 0 && $heightMm > 0;
        $all      = model(Printpricing::class)->where(['is_active' => 1, 'job_type' => $jobType, 'price_per_unit >' => 0])->orderBy('id', 'ASC')->findAll();
        $exact    = array_filter($all, static fn (object $row): bool => $material !== '' && self::key((string) $row->material) === $material);
        $rows     = array_filter($all, static fn (object $row): bool => self::key((string) $row->material) === '' || self::key((string) $row->material) === $material);
        if ($rows === []) {
            return $this->none($all === [] ? 'The price list has no price for this job yet.' : ($material === '' ? 'Choose the product or material to get the price.' : 'This product or material is not on the price list for this type of job.'));
        }

        // Printed in more than one way at different prices: somebody has to say which.
        $methods = array_values(array_unique(array_filter(array_map(static fn (object $row): string => trim((string) $row->print_method), $exact ?: $rows))));
        $chosen  = array_values(array_filter($methods, static fn (string $name): bool => self::key($name) === $method))[0] ?? (count($methods) === 1 ? $methods[0] : '');
        $rows    = array_filter($rows, static fn (object $row): bool => in_array(self::key((string) $row->print_method), ['', self::key($chosen)], true));
        $about   = ['methods' => $methods, 'method' => $chosen, 'machine' => ''];
        if ($chosen === '' && count($methods) > 1) {
            return $this->none('Choose how it is printed to get the price.', $about);
        }
        $rows = array_filter($rows, static fn (object $row): bool => ! $sized || self::fits($row, $widthMm, $heightMm));
        if ($rows === []) {
            return $this->none('The price list has no price for this size.', $about);
        }
        $fewest = min(array_map(static fn (object $row): int => (int) $row->min_quantity, $rows));
        if ($quantity < $fewest) {
            return $this->none("The smallest order is {$fewest}.", $about);
        }
        $rows = array_filter($rows, static fn (object $row): bool => (int) $row->min_quantity <= $quantity);
        // The closest match wins: this very material, the smallest size it fits, the biggest quantity break.
        $size = static fn (object $row): int => $row->max_width_mm > 0 && $row->max_height_mm > 0 ? (int) $row->max_width_mm * (int) $row->max_height_mm : PHP_INT_MAX;
        usort($rows, static fn (object $a, object $b): int => [self::key((string) $a->material) === '', $a->print_method === '', $size($a), -(int) $a->min_quantity, (int) $a->id] <=> [self::key((string) $b->material) === '', $b->print_method === '', $size($b), -(int) $b->min_quantity, (int) $b->id]);
        $row              = $rows[0];
        $about['machine'] = (string) $row->machine;
        // Sold by length, like DTF film: the width does not change the price.
        $byLength = $row->price_basis === self::METRE && $size($row) === PHP_INT_MAX;
        if ($byLength && $heightMm <= 0) {
            return $this->none('Enter the length in the height box to get the price.', $about);
        }
        if (! $sized && ! $byLength && ($row->price_basis !== self::PIECE || $size($row) !== PHP_INT_MAX)) {
            return $this->none('Enter the width and height to get the price.', $about);
        }

        $price          = (float) $row->price_per_unit;
        [$amount, $how] = match ($row->price_basis) {
            self::AREA  => [$widthMm * $heightMm / 1_000_000 * $quantity, 'm²'],
            self::METRE => [$heightMm / 1000 * $quantity, 'm'],
            default     => [(float) $quantity, 'pcs'],
        };
        $total = round($amount * $price, 2);
        $note  = "{$row->name}: " . rtrim(rtrim(number_format($amount, 3, '.', ''), '0'), '.') . " {$how} at " . number_format($price, 2, '.', '');
        if ((float) $row->setup_fee > 0) {
            $total += (float) $row->setup_fee;
            $note .= ' + ' . number_format((float) $row->setup_fee, 2, '.', '') . ' setup';
        }
        if ($total < (float) $row->min_charge) {
            $total = (float) $row->min_charge;
            $note .= ', minimum charge';
        }
        $exact = round($total, 2);
        $total = self::rounded($exact);
        if ($total !== $exact) {
            $note = mb_substr($note, 0, 225) . ', rounded from ' . number_format($exact, 2, '.', '');
        }

        return ['total' => $total, 'unit' => round($total / $quantity, 2), 'note' => mb_substr($note, 0, 255), 'problem' => $total > 0 ? '' : 'The price list gives no charge for this job.'] + $about;
    }

    /**
     * @param array<string, mixed>|object $job print_jobs columns
     *
     * @return array{total: float, unit: float, note: string, problem: string, methods: list<string>, method: string, machine: string}
     */
    public function forJob(array|object $job): array
    {
        $job = (array) $job;

        return $this->quote((string) ($job['job_type'] ?? ''), $job['material'] ?? null, (float) ($job['width_mm'] ?? 0), (float) ($job['height_mm'] ?? 0), (int) ($job['quantity'] ?? 1), $job['print_method'] ?? null);
    }

    /**
     * What is still missing when a product is printed in more ways than one, each with its own price.
     *
     * @param array<string, mixed>|object $job print_jobs columns
     */
    public function missingMethod(array|object $job): ?string
    {
        $quote = $this->forJob($job);

        return $quote['method'] === '' && count($quote['methods']) > 1 ? 'Choose how it is printed: ' . implode(' or ', $quote['methods']) . '. The price depends on it.' : null;
    }

    /**
     * What the price list offers for each type of job.
     *
     * @return array<string, list<string>>
     */
    public static function products(): array
    {
        $products = [];

        foreach (model(Printpricing::class)->where('is_active', 1)->orderBy('id', 'ASC')->findAll() as $row) {
            $name = trim((string) $row->material);
            if ($name !== '' && ! in_array($name, $products[$row->job_type] ?? [], true)) {
                $products[$row->job_type][] = $name;
            }
        }

        return $products;
    }

    private static function fits(object $row, float $width, float $height): bool
    {
        [$short, $long] = [min($width, $height), max($width, $height)];
        [$w, $h]        = [(int) $row->max_width_mm, (int) $row->max_height_mm];

        return $w <= 0 || $h <= 0 || ($short <= min($w, $h) && $long <= max($w, $h));
    }

    private static function key(string $material): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $material)));
    }

    /**
     * @return array{total: float, unit: float, note: string, problem: string, methods: list<string>, method: string, machine: string}
     */
    private function none(string $problem, array $about = []): array
    {
        return ['total' => 0.0, 'unit' => 0.0, 'note' => '', 'problem' => $problem] + $about + ['methods' => [], 'method' => '', 'machine' => ''];
    }
}
