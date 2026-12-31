<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use CodeIgniter\Database\BaseConnection;
use Config\Services;
use DomainException;

/**
 * What part this install plays: "off", "hq" (receives everything) or
 * "branch" (sends to head office). Read straight from the database because the
 * worker runs for hours and must notice a change made on screen.
 */
class Sync_settings
{
    public const OFF    = 'off';
    public const HQ     = 'hq';
    public const BRANCH = 'branch';

    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function get(string $key, string $default = ''): string
    {
        $row = $this->db->table('app_config')->where('key', $key)->get()->getRow();

        return $row === null ? $default : (string) $row->value;
    }

    /**
     * @param array<string, int|string> $values
     */
    public function set(array $values): void
    {
        foreach ($values as $key => $value) {
            $this->db->query('REPLACE INTO ' . $this->db->prefixTable('app_config') . ' (`key`, `value`) VALUES (?, ?)', [$key, (string) $value]);
        }
    }

    public function role(): string
    {
        $role = $this->get('sync_role', self::OFF);

        return in_array($role, [self::HQ, self::BRANCH], true) ? $role : self::OFF;
    }

    public function installId(): string
    {
        $id = $this->get('sync_install_id');
        if ($id === '') {
            $id = self::uuid();
            $this->set(['sync_install_id' => $id]);
        }

        return $id;
    }

    public function saveKey(string $key): void
    {
        $this->saveSecret('sync_api_key', $key);
    }

    public function key(): string
    {
        return $this->secret('sync_api_key');
    }

    public function saveSecret(string $name, string $key): void
    {
        helper('security');
        if (! check_encryption()) {
            throw new DomainException('The connection key could not be stored safely: this install has no encryption key.');
        }
        $this->set([$name => base64_encode(Services::encrypter()->encrypt($key))]);
    }

    public function secret(string $name): string
    {
        $stored = $this->get($name);

        return $stored === '' ? '' : Services::encrypter()->decrypt((string) base64_decode($stored, true));
    }

    /**
     * Accepts "hq.example.com" or a full address. Plain http is only allowed
     * inside the building: over the internet it would expose sales and the key.
     */
    public static function cleanAddress(string $address): string
    {
        $address = rtrim(trim($address), '/');
        if ($address !== '' && ! str_contains($address, '://')) {
            $address = 'https://' . $address;
        }
        $parts = parse_url($address);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host']) || isset($parts['user']) || isset($parts['query'])) {
            throw new DomainException('Enter the head office address, for example https://pos.example.co.zw.');
        }
        if ($parts['scheme'] === 'http') {
            $ip = gethostbyname($parts['host']);
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                throw new DomainException('Use an https:// address. Plain http is only allowed on your own network.');
            }
        }

        return $address;
    }

    public static function uuid(): string
    {
        $bytes    = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3F | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
