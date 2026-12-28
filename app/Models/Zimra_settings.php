<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

/**
 * Single-row table holding this till's ZIMRA fiscal device.
 */
class Zimra_settings extends Model
{
    protected $table            = 'zimra_settings';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'object';
    protected $allowedFields    = [
        'enabled', 'environment', 'tin', 'device_serial_no', 'device_model_name', 'device_model_version',
        'device_id', 'certificate', 'private_key', 'config_json', 'untaxed_tax_id', 'default_hs_code',
        'day_close_time', 'default_currency', 'last_fiscal_day_no', 'last_receipt_global_no',
        'categories_off', 'last_error', 'last_contact_at', 'registered_at',
    ];
    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    public function getSingleton(): object
    {
        return $this->first() ?? $this->find($this->insert(['enabled' => 0, 'environment' => 'test'], true));
    }

    public function updateSettings(array $data): bool
    {
        return $this->update($this->getSingleton()->id, $data);
    }
}
