<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Counting stock with a barcode scanner, and a warehouse next to the store.
 *
 * Every computer gets the same two places with the same names, because stock
 * movements travel between computers by the name of the place.
 */
class AddStockCounts extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('stock_counts')) {
            $this->forge->addField([
                'id'             => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
                'mode'           => ['type' => 'VARCHAR', 'constraint' => 10],
                'location_id'    => ['type' => 'INT'],
                'to_location_id' => ['type' => 'INT', 'null' => true],
                'note'           => ['type' => 'VARCHAR', 'constraint' => 255, 'default' => ''],
                'status'         => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'open'],
                'started_by'     => ['type' => 'INT'],
                'started_at'     => ['type' => 'DATETIME'],
                'finished_by'    => ['type' => 'INT', 'null' => true],
                'finished_at'    => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addPrimaryKey('id');
            $this->forge->addKey('status');
            $this->forge->createTable('stock_counts');
        }
        if (! $this->db->tableExists('stock_count_lines')) {
            $this->forge->addField([
                'count_id'   => ['type' => 'INT', 'unsigned' => true],
                'item_id'    => ['type' => 'INT'],
                'quantity'   => ['type' => 'DECIMAL', 'constraint' => '15,3', 'default' => 0],
                'expected'   => ['type' => 'DECIMAL', 'constraint' => '15,3', 'default' => 0],
                'change'     => ['type' => 'DECIMAL', 'constraint' => '15,3', 'null' => true],
                'scanned_by' => ['type' => 'INT'],
                'scanned_at' => ['type' => 'DATETIME'],
            ]);
            $this->forge->addPrimaryKey(['count_id', 'item_id']);
            $this->forge->createTable('stock_count_lines');
        }
        $this->db->resetDataCache();
        $this->addWarehouse();
    }

    public function down(): void
    {
        // The places keep their stock and history, so they stay.
        $this->forge->dropTable('stock_count_lines', true);
        $this->forge->dropTable('stock_counts', true);
    }

    /**
     * Only for a shop that still has the one place it was installed with.
     */
    private function addWarehouse(): void
    {
        $places = $this->db->table('stock_locations')->where('deleted', 0)->get()->getResult();
        if (count($places) !== 1 || $places[0]->location_name !== 'stock') {
            return;
        }
        $store = (int) $places[0]->location_id;

        // Permissions carry the name of the place.
        foreach (['items', 'sales', 'receivings'] as $module) {
            $this->db->table('permissions')->ignore(true)->insert(['permission_id' => "{$module}_Store", 'module_id' => $module, 'location_id' => $store]);
            $this->moveGrants("{$module}_stock", "{$module}_Store");
            $this->db->table('permissions')->where('permission_id', "{$module}_stock")->delete();
        }
        $this->db->table('stock_locations')->where('location_id', $store)->update(['location_name' => 'Store']);

        $this->db->table('stock_locations')->insert(['location_name' => 'Warehouse', 'deleted' => 0]);
        $warehouse = (int) $this->db->insertID();

        // No permission to sell from the warehouse: tills sell what is in the store.
        foreach (['items', 'receivings'] as $module) {
            $this->db->table('permissions')->insert(['permission_id' => "{$module}_Warehouse", 'module_id' => $module, 'location_id' => $warehouse]);
            $grants = $this->db->prefixTable('grants');
            $this->db->query("INSERT INTO {$grants} (permission_id, person_id, menu_group) SELECT ?, person_id, menu_group FROM {$grants} WHERE permission_id = ?", ["{$module}_Warehouse", "{$module}_Store"]);
            if ($this->db->tableExists('role_permissions')) {
                foreach ($this->db->table('role_permissions')->where('permission_id', "{$module}_Store")->get()->getResultArray() as $row) {
                    unset($row['id']);
                    $this->db->table('role_permissions')->insert(['permission_id' => "{$module}_Warehouse"] + $row);
                }
            }
        }
        $this->db->query('INSERT IGNORE INTO ' . $this->db->prefixTable('item_quantities') . ' (item_id, location_id, quantity) SELECT item_id, ?, 0 FROM ' . $this->db->prefixTable('items') . ' WHERE deleted = 0', [$warehouse]);
    }

    private function moveGrants(string $from, string $to): void
    {
        foreach (['grants', 'role_permissions'] as $table) {
            if ($this->db->tableExists($table)) {
                $this->db->table($table)->where('permission_id', $from)->update(['permission_id' => $to]);
            }
        }
    }
}
