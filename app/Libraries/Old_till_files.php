<?php

declare(strict_types=1);

namespace App\Libraries;

use RuntimeException;

/**
 * Reads the CSV files the old till, "Retail Man POS", exports.
 */
trait Old_till_files
{
    /**
     * @return iterable<array<string, string>>
     */
    private function rows(string $path, array $needed, string $name): iterable
    {
        $file = fopen($path, 'rb');
        if ($file === false) {
            throw new RuntimeException("{$name} could not be opened.");
        }
        $head = fgetcsv($file, null, ',', '"', '') ?: [];
        $head = array_map(static fn (?string $column): string => strtoupper(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $column), ' "')), $head);
        if (array_diff($needed, $head) !== []) {
            fclose($file);

            throw new RuntimeException("The file chosen as {$name} is not that file: it has no column " . implode(', ', array_diff($needed, $head)) . '.');
        }

        while (($row = fgetcsv($file, null, ',', '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            if (count($row) !== count($head)) {
                fclose($file);

                throw new RuntimeException("{$name} is damaged near \"" . mb_substr(implode(',', $row), 0, 60) . '".');
            }

            yield array_map(static fn (string $value): string => trim(mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252')), array_combine($head, $row));
        }
        fclose($file);
    }

    private function number(string $value, string $item): float
    {
        if ($value === '') {
            return 0.0;
        }
        if (! is_numeric($value)) {
            throw new RuntimeException("\"{$item}\" has \"{$value}\" where a number should be.");
        }

        return (float) $value;
    }
}
