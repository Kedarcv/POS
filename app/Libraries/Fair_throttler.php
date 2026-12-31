<?php

declare(strict_types=1);

namespace App\Libraries;

use Closure;
use CodeIgniter\Throttle\Throttler;

/**
 * The framework reads a counter and writes it back in two steps, so requests
 * sent at the same moment all see the old count and get through. Here they
 * count one after the other.
 */
class Fair_throttler extends Throttler
{
    public function check(string $key, int $capacity, int $seconds, int $cost = 1): bool
    {
        return $this->alone($key, fn (): bool => parent::check($key, $capacity, $seconds, $cost));
    }

    /**
     * Gives back a try that turned out not to count.
     */
    public function giveBack(string $key, int $capacity, int $seconds): void
    {
        $this->alone($key, function () use ($key, $capacity, $seconds): bool {
            $left = $this->cache->get($this->prefix . $key);

            return $left === null || $this->cache->save($this->prefix . $key, min($capacity, $left + 1), $seconds);
        });
    }

    private function alone(string $key, Closure $count): bool
    {
        // A few files shared by all keys, so there is nothing to clean up.
        $lock = @fopen(WRITEPATH . 'cache/throttle-' . (crc32($key) % 64) . '.lock', 'cb');
        if ($lock === false) {
            return $count();
        }

        try {
            flock($lock, LOCK_EX);

            return $count();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
