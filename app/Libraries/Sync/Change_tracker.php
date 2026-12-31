<?php

declare(strict_types=1);

namespace App\Libraries\Sync;

use CodeIgniter\Database\BaseConnection;

/**
 * Records which rows still have to be sent to head office.
 *
 * Database triggers write to sync_changes, so a change is captured whichever
 * screen, import or model made it, and in the same transaction as the change
 * itself: a sale that rolls back is never sent, one that commits always is.
 */
class Change_tracker
{
    /**
     * table => [entity, record id expression, sub id expression]
     * "ROW" stands for NEW or OLD.
     */
    private const TRACKED = [
        'sales'            => ['sale', 'ROW.sale_id', '0'],
        'sales_items'      => ['sale', 'ROW.sale_id', '0'],
        'sales_payments'   => ['sale', 'ROW.sale_id', '0'],
        'sales_taxes'      => ['sale', 'ROW.sale_id', '0'],
        'item_quantities'  => ['stock', 'ROW.item_id', 'ROW.location_id'],
        'receivings'       => ['receiving', 'ROW.receiving_id', '0'],
        'receivings_items' => ['receiving', 'ROW.receiving_id', '0'],
        'expenses'         => ['expense', 'ROW.expense_id', '0'],
        'print_jobs'       => ['print_job', 'ROW.id', '0'],
        'layby_plans'      => ['layby', 'ROW.id', '0'],
        'cash_up'          => ['cashup', 'ROW.cashup_id', '0'],
        'inventory'        => ['movement', 'ROW.trans_id', '0'],
        'customers'        => ['customer', 'ROW.person_id', '0'],
        'items'            => ['item', 'ROW.item_id', '0'],
        'zimra_receipts'   => ['sale', 'ROW.sale_id', '0'],
    ];

    private const EVENTS = ['INSERT' => 'NEW', 'UPDATE' => 'NEW', 'DELETE' => 'OLD'];

    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function install(): void
    {
        $changes = $this->db->prefixTable('sync_changes');
        // On a new install the tables were made a moment ago in this same
        // process, and the remembered list of tables is older than that.
        $this->db->resetDataCache();

        foreach (self::TRACKED as $table => [$entity, $record, $sub]) {
            if (! $this->db->tableExists($table)) {
                continue;
            }

            foreach (self::EVENTS as $event => $row) {
                $name = $this->triggerName($table, $event);
                $this->db->query("DROP TRIGGER IF EXISTS {$name}");
                $this->db->query(sprintf(
                    "CREATE TRIGGER %s AFTER %s ON %s FOR EACH ROW INSERT INTO %s (entity, record_id, sub_id, version, changed_at) VALUES ('%s', %s, %s, 1, NOW()) ON DUPLICATE KEY UPDATE version = version + 1, changed_at = NOW()",
                    $name,
                    $event,
                    $this->db->prefixTable($table),
                    $changes,
                    $entity,
                    str_replace('ROW', $row, $record),
                    str_replace('ROW', $row, $sub),
                ));
            }
        }
    }

    /**
     * Put the triggers back if any are gone, for example after a backup was
     * restored without them. Changes made meanwhile are queued as well.
     */
    public function repair(): void
    {
        if (! $this->isInstalled()) {
            log_message('warning', '[Branch sync] Change triggers were missing and have been put back.');
            $this->install();
            $this->queueEverything();
        }
    }

    public function uninstall(): void
    {
        foreach (array_keys(self::TRACKED) as $table) {
            foreach (array_keys(self::EVENTS) as $event) {
                $this->db->query('DROP TRIGGER IF EXISTS ' . $this->triggerName($table, $event));
            }
        }
    }

    public function isInstalled(): bool
    {
        $rows = $this->db->query(
            'SELECT COUNT(*) AS total FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE ?',
            [$this->db->getPrefix() . 'sync\_%'],
        )->getRow();

        return (int) $rows->total >= count(self::TRACKED) * count(self::EVENTS);
    }

    /**
     * Queue every existing record, for an install that starts syncing after
     * it has already been trading.
     */
    public function queueEverything(): int
    {
        $changes = $this->db->prefixTable('sync_changes');
        $done    = [];

        foreach (self::TRACKED as $table => [$entity, $record, $sub]) {
            if (isset($done[$entity]) || ! $this->db->tableExists($table)) {
                continue;
            }
            $done[$entity] = true;
            $this->db->query(sprintf(
                "INSERT IGNORE INTO %s (entity, record_id, sub_id, version, changed_at) SELECT '%s', %s, %s, 1, NOW() FROM %s AS r",
                $changes,
                $entity,
                str_replace('ROW', 'r', $record),
                str_replace('ROW', 'r', $sub),
                $this->db->prefixTable($table),
            ));
        }

        return $this->pendingCount();
    }

    public function pendingCount(): int
    {
        return $this->db->table('sync_changes')->countAllResults();
    }

    private function triggerName(string $table, string $event): string
    {
        return $this->db->getPrefix() . 'sync_' . $table . '_' . strtolower($event);
    }
}
