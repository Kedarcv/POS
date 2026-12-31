<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use App\Libraries\Webhooks;
use App\Models\Branch;
use CodeIgniter\Database\BaseConnection;
use InvalidArgumentException;

/**
 * Writes a branch's records into head office's copy.
 */
class Mirror
{
    private const DOCUMENTS = ['receiving', 'expense', 'print_job', 'layby', 'cashup', 'movement', 'customer'];
    private const STOCK     = ['item_number' => 255, 'item_name' => 255, 'category' => 255, 'location_name' => 255, 'quantity' => 0, 'reorder_level' => 0, 'cost_price' => 0, 'unit_price' => 0];

    private Webhooks $webhooks;
    private array $branches = [];

    public function __construct(private readonly BaseConnection $db)
    {
        $this->webhooks = new Webhooks($db);
    }

    public function apply(int $branchId, string $entity, int $id, int $subId, ?array $data): void
    {
        match (true) {
            $entity === 'sale'                       => $this->sale($branchId, $id, $data),
            $entity === 'stock'                      => $this->stock($branchId, $id, $subId, $data),
            $entity === 'item'                       => $this->item($branchId, $id, $data),
            in_array($entity, self::DOCUMENTS, true) => $this->document($branchId, $entity, $id, $data),
            default                                  => throw new InvalidArgumentException("Unknown record type {$entity}"),
        };
    }

    private function sale(int $branchId, int $id, ?array $data): void
    {
        $key    = ['branch_id' => $branchId, 'sale_id' => $id];
        $before = $this->db->table('branch_sales')->select('sale_time, hash')->where($key)->get()->getRow();
        $hash   = md5((string) json_encode($data));

        $this->db->transException(true)->transStart();
        $this->db->table('branch_sale_items')->where($key)->delete();
        $this->db->table('branch_sale_payments')->where($key)->delete();
        $this->db->table('branch_sales')->where($key)->delete();

        if ($data !== null) {
            $this->db->table('branch_sales')->insert($key + [
                'hash'        => $hash,
                'sale_time'   => $this->time($data['sale_time'] ?? null) ?? date('Y-m-d H:i:s'),
                'sale_status' => (int) ($data['sale_status'] ?? 0), 'sale_type' => (int) ($data['sale_type'] ?? 0),
                'comment'     => mb_substr((string) ($data['comment'] ?? ''), 0, 2000),
                'fiscal_total' => is_numeric($data['fiscal_total'] ?? null) ? $data['fiscal_total'] : null,
                'zimra_no'     => is_scalar($data['zimra_no'] ?? null) ? mb_substr((string) $data['zimra_no'], 0, 30) : null,
            ] + $this->pick($data, ['customer_name' => 255, 'employee_name' => 255, 'invoice_number' => 32, 'total' => 0, 'tax' => 0, 'cost' => 0, 'units' => 0]));

            foreach ($data['lines'] ?? [] as $line) {
                $this->db->table('branch_sale_items')->insert($key + ['line' => (int) $line['line'], 'item_id' => (int) $line['item_id']]
                    + $this->pick($line, ['item_number' => 255, 'item_name' => 255, 'category' => 255, 'quantity' => 0, 'unit_price' => 0, 'cost_price' => 0, 'line_total' => 0]));
            }

            foreach ($data['payments'] ?? [] as $payment) {
                $this->db->table('branch_sale_payments')->insert($key + [
                    'payment_id' => (int) $payment['payment_id'], 'payment_time' => $this->time($payment['payment_time'] ?? null) ?? date('Y-m-d H:i:s'),
                ] + $this->pick($payment, ['payment_type' => 40, 'amount' => 0, 'reference_code' => 40]));
            }
        }
        if ($data === null) {
            if ($before !== null) {
                $this->webhooks->emit('sale', 'deleted', $branchId, ['sale_id' => $id]);
            }
        } elseif ($before === null ? $this->isNews($branchId, $data['sale_time'] ?? null) : $before->hash !== null && $before->hash !== $hash) {
            $this->webhooks->emit('sale', $before === null ? 'created' : 'updated', $branchId, ['sale_id' => $id] + $data);
        }
        $this->db->transComplete();
    }

    private function stock(int $branchId, int $itemId, int $locationId, ?array $data): void
    {
        $key = ['branch_id' => $branchId, 'item_id' => $itemId, 'location_id' => $locationId];
        if ($data === null) {
            $this->db->table('branch_stock')->where($key)->delete();

            return;
        }
        $before = $this->db->table('branch_stock')->select('quantity, unit_price')->where($key)->get()->getRow();
        $row    = $this->pick($data, self::STOCK);
        $this->db->table('branch_stock')->replace($key + $row + ['deleted' => (int) ! empty($data['deleted']), 'updated_at' => date('Y-m-d H:i:s')]);
        // Computers sharing a shelf all report the same change; the main one speaks for the shop.
        if ($before !== null && ((float) $before->quantity !== (float) $row['quantity'] || (float) $before->unit_price !== (float) $row['unit_price']) && (string) $this->branch($branchId)?->shop_code === '') {
            $this->webhooks->emit('stock', 'updated', $branchId, ['item_id' => $itemId, 'was' => (float) $before->quantity] + $row);
        }
    }

    private function item(int $branchId, int $itemId, ?array $data): void
    {
        foreach ($data['rows'] ?? [] as $row) {
            $this->stock($branchId, $itemId, (int) $row['location_id'], $row);
        }
        if ($data === null) {
            $this->db->table('branch_stock')->where(['branch_id' => $branchId, 'item_id' => $itemId])->update(['deleted' => 1]);
        }
    }

    private function document(int $branchId, string $entity, int $id, ?array $data): void
    {
        $key = ['branch_id' => $branchId, 'entity' => $entity, 'record_id' => $id];
        if ($data === null) {
            $this->db->table('branch_documents')->where($key)->update(['deleted' => 1]);

            return;
        }
        $move = is_array($data['move'] ?? null) ? $data['move'] : null;
        $json = json_encode($data['data'] ?? [], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

        $this->db->transException(true)->transStart();
        $before = $this->db->table('branch_documents')->select('data')->where($key)->get()->getRow();
        $this->db->table('branch_documents')->replace($key + $this->pick($data, ['title' => 255, 'status' => 50, 'amount' => 0]) + [
            'doc_time' => $this->time($data['doc_time'] ?? null), 'deleted' => (int) ! empty($data['deleted']), 'data' => $json,
        ]);
        $branch = $this->branch($branchId);
        if ($move !== null && $entity === 'movement' && $branch !== null) {
            (new Relay($this->db))->stockMoved($branch, $id, $move);
        }
        if ($before === null ? $this->isNews($branchId, $data['doc_time'] ?? null) : $before->data !== $json) {
            $this->webhooks->emit($entity, $before === null ? 'created' : 'updated', $branchId, ['record_id' => $id, 'status' => $data['status'] ?? '', 'amount' => $data['amount'] ?? 0] + (array) ($data['data'] ?? []));
        }
        $this->db->transComplete();
    }

    /**
     * A shop that connects sends its whole past first; that is not news to anyone.
     */
    private function isNews(int $branchId, mixed $time): bool
    {
        $joined = $this->branch($branchId)?->joined_at;
        $time   = $this->time($time);

        return $joined !== null && $time !== null && $time >= $joined;
    }

    private function branch(int $id): ?object
    {
        return $this->branches[$id] ??= model(Branch::class)->find($id);
    }

    /**
     * @param array<string, int> $columns column => longest text, or 0 for a number
     */
    private function pick(array $data, array $columns): array
    {
        $row = [];

        foreach ($columns as $column => $length) {
            $value        = $data[$column] ?? null;
            $row[$column] = $length === 0 ? (is_numeric($value) ? $value : 0) : mb_substr(is_scalar($value) ? (string) $value : '', 0, $length);
        }

        return $row;
    }

    private function time(mixed $value): ?string
    {
        $time = is_string($value) ? strtotime($value) : false;

        return $time === false ? null : date('Y-m-d H:i:s', $time);
    }
}
