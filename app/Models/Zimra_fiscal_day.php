<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

/**
 * Fiscal days of this device. OPEN and CLOSE_FAILED days can take receipts;
 * CLOSING means ZIMRA is still checking the totals.
 */
class Zimra_fiscal_day extends Model
{
    protected $table            = 'zimra_fiscal_days';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'object';
    protected $allowedFields    = [
        'device_id', 'fiscal_day_no', 'fiscal_date', 'status', 'sent', 'last_receipt_counter', 'last_hash',
        'operation_id', 'counters_json', 'opened_at', 'closed_at', 'close_tried_at',
    ];
    protected $useTimestamps = false;

    /**
     * The day that has not been closed yet, if any.
     */
    public function current(int $deviceId): ?object
    {
        return $this->where('device_id', $deviceId)->where('status !=', 'CLOSED')->orderBy('fiscal_day_no', 'DESC')->first();
    }

    public function getRecent(int $limit = 20): array
    {
        return $this->orderBy('id', 'DESC')->findAll($limit);
    }
}
