<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Libraries\Sync\Change_tracker;
use CodeIgniter\Database\Migration;
use Throwable;

/**
 * Till → print shop hand-off, branch management and branch ↔ head office sync.
 */
class AddPrintHandoffAndBranchSync extends Migration
{
    private const PRINT_JOB_COLUMNS = [
        'sale_id'     => ['type' => 'INT', 'constraint' => 11, 'null' => true],
        'priority'    => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'normal'],
        'sent_by'     => ['type' => 'INT', 'constraint' => 11, 'null' => true],
        'accepted_by' => ['type' => 'INT', 'constraint' => 11, 'null' => true],
        'accepted_at' => ['type' => 'DATETIME', 'null' => true],
        'erp_dirty'   => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
    ];

    public function up(): void
    {
        // Earlier migrations of the same run may have added tables and columns.
        $this->db->resetDataCache();

        foreach (self::PRINT_JOB_COLUMNS as $name => $definition) {
            if (! $this->db->fieldExists($name, 'print_jobs')) {
                $this->forge->addColumn('print_jobs', [$name => $definition]);
            }
        }

        // Jobs from before this upgrade are already known to the print shop.
        $this->db->query('UPDATE ' . $this->db->prefixTable('print_jobs') . ' SET accepted_at = COALESCE(updated_at, created_at) WHERE accepted_at IS NULL');

        $this->createPrintJobEvents();
        $this->createBackgroundJobs();
        $this->createBranches();
        $this->createSyncTables();
        $this->createMirrorTables();
        $this->registerModule();

        // The change tracker needs the TRIGGER privilege. A database that
        // refuses it must still be able to upgrade; the branch sync page
        // reports the problem and offers to try again.
        try {
            (new Change_tracker($this->db))->install();
        } catch (Throwable $e) {
            log_message('error', '[Branch sync] Change tracking could not be installed: ' . $e->getMessage());
        }
    }

    public function down(): void
    {
        (new Change_tracker($this->db))->uninstall();

        foreach (['branch_documents', 'branch_stock', 'branch_sale_payments', 'branch_sale_items', 'branch_sales',
            'branch_transfers', 'sync_item_map', 'sync_log', 'sync_changes', 'branches', 'background_jobs', 'print_job_events'] as $table) {
            $this->forge->dropTable($table, true);
        }

        foreach (array_keys(self::PRINT_JOB_COLUMNS) as $name) {
            if ($this->db->fieldExists($name, 'print_jobs')) {
                $this->forge->dropColumn('print_jobs', $name);
            }
        }

        foreach (['role_permissions', 'grants', 'permissions'] as $table) {
            $this->db->table($table)->where('permission_id', 'branches')->delete();
        }
        $this->db->table('modules')->where('module_id', 'branches')->delete();
    }

    private function createPrintJobEvents(): void
    {
        $this->forge->addField([
            'id'           => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'print_job_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'job_number'   => ['type' => 'VARCHAR', 'constraint' => 50],
            'event'        => ['type' => 'VARCHAR', 'constraint' => 30],
            'from_status'  => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
            'to_status'    => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
            'note'         => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'person_id'    => ['type' => 'INT', 'constraint' => 11, 'null' => true],
            'created_at'   => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('print_job_id');
        $this->forge->addKey('created_at');
        $this->forge->createTable('print_job_events', true);
    }

    private function createBackgroundJobs(): void
    {
        $this->forge->addField([
            'id'           => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'type'         => ['type' => 'VARCHAR', 'constraint' => 40],
            'payload'      => ['type' => 'TEXT'],
            'status'       => ['type' => 'VARCHAR', 'constraint' => 12, 'default' => 'pending'],
            'attempts'     => ['type' => 'INT', 'constraint' => 11, 'default' => 0],
            'available_at' => ['type' => 'DATETIME'],
            'last_error'   => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'created_at'   => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['status', 'available_at']);
        $this->forge->createTable('background_jobs', true);
    }

    private function createBranches(): void
    {
        $this->forge->addField([
            'id'                => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'code'              => ['type' => 'VARCHAR', 'constraint' => 12],
            'name'              => ['type' => 'VARCHAR', 'constraint' => 120],
            'address'           => ['type' => 'VARCHAR', 'constraint' => 255, 'default' => ''],
            'city'              => ['type' => 'VARCHAR', 'constraint' => 100, 'default' => ''],
            'phone'             => ['type' => 'VARCHAR', 'constraint' => 40, 'default' => ''],
            'email'             => ['type' => 'VARCHAR', 'constraint' => 150, 'default' => ''],
            'manager'           => ['type' => 'VARCHAR', 'constraint' => 120, 'default' => ''],
            'opening_hours'     => ['type' => 'VARCHAR', 'constraint' => 150, 'default' => ''],
            'notes'             => ['type' => 'TEXT', 'null' => true],
            'status'            => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'active'],
            'is_self'           => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'is_hq'             => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'api_key_hash'      => ['type' => 'CHAR', 'constraint' => 64, 'null' => true],
            'api_key_issued_at' => ['type' => 'DATETIME', 'null' => true],
            'install_id'        => ['type' => 'CHAR', 'constraint' => 36, 'null' => true],
            'last_batch'        => ['type' => 'BIGINT', 'unsigned' => true, 'default' => 0],
            'pending_records'   => ['type' => 'INT', 'constraint' => 11, 'default' => 0],
            'app_version'       => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            'last_seen_at'      => ['type' => 'DATETIME', 'null' => true],
            'last_sync_at'      => ['type' => 'DATETIME', 'null' => true],
            'created_at'        => ['type' => 'DATETIME', 'null' => true],
            'updated_at'        => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('code');
        $this->forge->createTable('branches', true);
    }

    private function createSyncTables(): void
    {
        // What still has to be sent. One row per changed record, however many
        // times it changed; `version` stops an acknowledgement from clearing
        // a change made while the batch was in flight.
        $this->forge->addField([
            'entity'     => ['type' => 'VARCHAR', 'constraint' => 20],
            'record_id'  => ['type' => 'BIGINT', 'default' => 0],
            'sub_id'     => ['type' => 'BIGINT', 'default' => 0],
            'version'    => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'default' => 1],
            'changed_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey(['entity', 'record_id', 'sub_id'], true);
        $this->forge->addKey('changed_at');
        $this->forge->createTable('sync_changes', true);

        $this->forge->addField([
            'id'          => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'branch_id'   => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'direction'   => ['type' => 'VARCHAR', 'constraint' => 10],
            'status'      => ['type' => 'VARCHAR', 'constraint' => 10],
            'records'     => ['type' => 'INT', 'constraint' => 11, 'default' => 0],
            'message'     => ['type' => 'VARCHAR', 'constraint' => 500, 'default' => ''],
            'duration_ms' => ['type' => 'INT', 'constraint' => 11, 'default' => 0],
            'created_at'  => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['branch_id', 'created_at']);
        $this->forge->createTable('sync_log', true);

        // Head office item id → this install's item id.
        $this->forge->addField([
            'hq_item_id' => ['type' => 'INT', 'constraint' => 11],
            'item_id'    => ['type' => 'INT', 'constraint' => 11],
        ]);
        $this->forge->addKey('hq_item_id', true);
        $this->forge->addKey('item_id');
        $this->forge->createTable('sync_item_map', true);

        $this->forge->addField([
            'uuid'        => ['type' => 'CHAR', 'constraint' => 36],
            'reference'   => ['type' => 'VARCHAR', 'constraint' => 40],
            'from_code'   => ['type' => 'VARCHAR', 'constraint' => 12],
            'to_code'     => ['type' => 'VARCHAR', 'constraint' => 12],
            'status'      => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'sent'],
            'items'       => ['type' => 'MEDIUMTEXT'],
            'note'        => ['type' => 'VARCHAR', 'constraint' => 255, 'default' => ''],
            'sent_by'     => ['type' => 'VARCHAR', 'constraint' => 120, 'default' => ''],
            'sent_at'     => ['type' => 'DATETIME'],
            'received_by' => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
            'received_at' => ['type' => 'DATETIME', 'null' => true],
            'revision'    => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'default' => 1],
            'dirty'       => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'updated_at'  => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('uuid', true);
        $this->forge->addKey('from_code');
        $this->forge->addKey('to_code');
        $this->forge->createTable('branch_transfers', true);
    }

    /**
     * Head office's copy of every branch's records. Local ids repeat between
     * installs, so everything is keyed by branch + local id.
     */
    private function createMirrorTables(): void
    {
        $id     = ['type' => 'INT', 'constraint' => 11];
        $branch = ['type' => 'INT', 'constraint' => 11, 'unsigned' => true];
        $money  = ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0];
        $qty    = ['type' => 'DECIMAL', 'constraint' => '15,3', 'default' => 0];
        $text   = static fn (int $length): array => ['type' => 'VARCHAR', 'constraint' => $length, 'default' => ''];

        $this->forge->addField([
            'branch_id'     => $branch, 'sale_id' => $id, 'sale_time' => ['type' => 'DATETIME'],
            'sale_status'   => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'sale_type'     => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'customer_name' => $text(255), 'employee_name' => $text(255), 'invoice_number' => $text(32),
            'total'         => $money, 'tax' => $money, 'cost' => $money, 'units' => $qty, 'comment' => ['type' => 'TEXT', 'null' => true],
        ]);
        $this->forge->addKey(['branch_id', 'sale_id'], true);
        $this->forge->addKey(['sale_time', 'sale_status']);
        $this->forge->createTable('branch_sales', true);

        $this->forge->addField([
            'branch_id'   => $branch, 'sale_id' => $id, 'line' => $id, 'item_id' => $id,
            'item_number' => $text(255), 'item_name' => $text(255), 'category' => $text(255),
            'quantity'    => $qty, 'unit_price' => $money, 'cost_price' => $money, 'line_total' => $money,
        ]);
        $this->forge->addKey(['branch_id', 'sale_id', 'line', 'item_id'], true);
        $this->forge->createTable('branch_sale_items', true);

        $this->forge->addField([
            'branch_id' => $branch, 'payment_id' => $id, 'sale_id' => $id, 'payment_type' => $text(40),
            'amount'    => $money, 'reference_code' => $text(40), 'payment_time' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey(['branch_id', 'payment_id'], true);
        $this->forge->addKey(['branch_id', 'sale_id']);
        $this->forge->createTable('branch_sale_payments', true);

        $this->forge->addField([
            'branch_id'   => $branch, 'item_id' => $id, 'location_id' => $id,
            'item_number' => $text(255), 'item_name' => $text(255), 'category' => $text(255), 'location_name' => $text(255),
            'quantity'    => $qty, 'reorder_level' => $qty, 'cost_price' => $money, 'unit_price' => $money,
            'deleted'     => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0], 'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey(['branch_id', 'item_id', 'location_id'], true);
        $this->forge->addKey('item_number');
        $this->forge->addKey('updated_at');
        $this->forge->createTable('branch_stock', true);

        // Receivings, expenses, print jobs, laybys, cash-ups, stock movements
        // and customers: the common columns are typed, the rest is JSON.
        $this->forge->addField([
            'branch_id' => $branch, 'entity' => $text(20), 'record_id' => $id, 'doc_time' => ['type' => 'DATETIME', 'null' => true],
            'title'     => $text(255), 'status' => $text(50), 'amount' => $money,
            'deleted'   => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0], 'data' => ['type' => 'MEDIUMTEXT', 'null' => true],
        ]);
        $this->forge->addKey(['branch_id', 'entity', 'record_id'], true);
        $this->forge->addKey(['entity', 'doc_time']);
        $this->forge->createTable('branch_documents', true);
    }

    private function registerModule(): void
    {
        $this->db->table('modules')->ignore(true)->insert([
            'module_id' => 'branches', 'name_lang_key' => 'Module.branches', 'desc_lang_key' => 'Module.branches_desc', 'sort' => 75,
        ]);
        $this->db->table('permissions')->ignore(true)->insert(['permission_id' => 'branches', 'module_id' => 'branches']);
        $this->db->table('grants')->ignore(true)->insert(['permission_id' => 'branches', 'person_id' => 1, 'menu_group' => 'both']);

        if ($this->db->tableExists('role_permissions')) {
            $role = $this->db->table('roles')->where('name', 'Administrator')->get()->getRow();
            if ($role !== null) {
                $this->db->table('role_permissions')->ignore(true)->insert([
                    'role_id' => $role->role_id, 'permission_id' => 'branches', 'menu_group' => 'both',
                ]);
            }
        }
    }
}
