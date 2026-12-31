<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The server passes messages, print jobs, files and stock movements between
 * computers, and tells other systems about them.
 */
class AddSyncServer extends Migration
{
    private const COLUMNS = [
        'branches' => [
            // Another computer in the same shop names the shop's main computer here.
            'shop_code'  => ['type' => 'VARCHAR', 'constraint' => 12, 'default' => ''],
            'print_code' => ['type' => 'VARCHAR', 'constraint' => 12, 'default' => ''],
            'joined_at'  => ['type' => 'DATETIME', 'null' => true],
        ],
        'inventory' => [
            // Set on movements that happened on another computer of this shop.
            'remote_code' => ['type' => 'VARCHAR', 'constraint' => 12, 'null' => true],
            'remote_id'   => ['type' => 'INT', 'constraint' => 11, 'null' => true],
        ],
        'print_job_events' => [
            'uuid'        => ['type' => 'CHAR', 'constraint' => 36, 'null' => true],
            'person_name' => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
        ],
        'print_job_files' => [
            'uuid'       => ['type' => 'CHAR', 'constraint' => 36, 'null' => true],
            'sha256'     => ['type' => 'CHAR', 'constraint' => 64, 'null' => true],
            'sync_state' => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => ''],
        ],
        'branch_sales' => [
            'hash' => ['type' => 'CHAR', 'constraint' => 32, 'null' => true],
        ],
    ];

    public function up(): void
    {
        $this->db->resetDataCache();

        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $name => $definition) {
                if (! $this->db->fieldExists($name, $table)) {
                    $this->forge->addColumn($table, [$name => $definition]);
                }
            }
        }
        $this->index('inventory', 'remote', 'remote_code, remote_id');
        $this->index('print_job_events', 'uuid', 'uuid');
        $this->index('print_job_files', 'uuid', 'uuid');

        $uuid = ['type' => 'CHAR', 'constraint' => 36];
        $code = ['type' => 'VARCHAR', 'constraint' => 12];
        $time = ['type' => 'DATETIME'];
        $id   = ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true];
        $rev  = ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'default' => 0];
        $name = ['type' => 'VARCHAR', 'constraint' => 150, 'default' => ''];

        // On every computer: what it still has to send, and what it already applied.
        $this->table('sync_outbox', [
            'id'      => $id, 'uuid' => $uuid, 'to_code' => $code, 'topic' => ['type' => 'VARCHAR', 'constraint' => 20],
            'subject' => ['type' => 'VARCHAR', 'constraint' => 40, 'default' => ''], 'payload' => ['type' => 'MEDIUMTEXT'], 'created_at' => $time,
        ], 'id', ['subject']);
        $this->table('sync_inbox', [
            'uuid'       => $uuid, 'topic' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => ''], 'confirmed' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'payload'    => ['type' => 'MEDIUMTEXT', 'null' => true], 'from_code' => $code + ['default' => ''], 'error' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'applied_at' => $time,
        ], 'uuid', ['confirmed', 'applied_at']);
        $this->table('sync_state', ['name' => ['type' => 'VARCHAR', 'constraint' => 40], 'value' => ['type' => 'MEDIUMTEXT']], 'name');

        // On the server: the post office.
        $this->table('sync_messages', [
            'id'      => $id, 'uuid' => $uuid, 'from_code' => $code, 'topic' => ['type' => 'VARCHAR', 'constraint' => 20],
            'payload' => ['type' => 'MEDIUMTEXT'], 'created_at' => $time,
        ], 'id', ['created_at'], 'uuid');
        $this->table('sync_deliveries', [
            'branch_id'    => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true], 'message_id' => ['type' => 'BIGINT', 'unsigned' => true],
            'delivered_at' => ['type' => 'DATETIME', 'null' => true],
        ], ['branch_id', 'message_id'], ['message_id']);
        $this->table('sync_files', [
            'sha256' => ['type' => 'CHAR', 'constraint' => 64], 'branch_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'size'   => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true], 'complete' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0], 'created_at' => $time,
        ], ['sha256', 'branch_id']);

        // A print job that lives on two computers: where it was taken, and where it is made.
        $this->table('print_job_links', [
            'print_job_id'  => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true], 'uuid' => $uuid, 'peer_code' => $code,
            'is_origin'     => ['type' => 'TINYINT', 'constraint' => 1], 'local_rev' => $rev, 'sent_rev' => $rev, 'seen_rev' => $rev, 'told_rev' => $rev, 'acked_rev' => $rev,
            'customer_name' => $name, 'sent_by_name' => $name, 'accepted_by_name' => $name, 'assigned_name' => $name,
            'removed_files' => ['type' => 'TEXT', 'null' => true], 'created_at' => $time,
        ], 'print_job_id', [], 'uuid');

        $this->table('webhooks', [
            'id'           => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true], 'name' => $name, 'url' => ['type' => 'VARCHAR', 'constraint' => 500],
            'secret'       => ['type' => 'TEXT'], 'events' => ['type' => 'VARCHAR', 'constraint' => 255], 'active' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'failures'     => $rev, 'next_try_at' => ['type' => 'DATETIME', 'null' => true], 'last_error' => ['type' => 'VARCHAR', 'constraint' => 300, 'default' => ''],
            'last_sent_at' => ['type' => 'DATETIME', 'null' => true], 'created_at' => $time,
        ], 'id');
        $this->table('webhook_events', [
            'id'   => $id, 'webhook_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true], 'event' => ['type' => 'VARCHAR', 'constraint' => 40],
            'body' => ['type' => 'MEDIUMTEXT'], 'created_at' => $time, 'sent_at' => ['type' => 'DATETIME', 'null' => true],
        ], 'id', ['webhook_id', 'sent_at']);
    }

    public function down(): void
    {
        foreach (['webhook_events', 'webhooks', 'print_job_links', 'sync_files', 'sync_deliveries', 'sync_messages', 'sync_state', 'sync_inbox', 'sync_outbox'] as $table) {
            $this->forge->dropTable($table, true);
        }

        foreach (self::COLUMNS as $table => $columns) {
            foreach (array_keys($columns) as $name) {
                if ($this->db->fieldExists($name, $table)) {
                    $this->forge->dropColumn($table, $name);
                }
            }
        }
    }

    private function table(string $name, array $fields, array|string $primary, array $index = [], ?string $unique = null): void
    {
        $this->forge->addField($fields);
        $this->forge->addKey($primary, true);
        if ($index !== []) {
            $this->forge->addKey($index);
        }
        if ($unique !== null) {
            $this->forge->addUniqueKey($unique);
        }
        $this->forge->createTable($name, true);
    }

    private function index(string $table, string $name, string $columns): void
    {
        $this->db->query('CREATE INDEX IF NOT EXISTS sync_' . $name . ' ON ' . $this->db->prefixTable($table) . " ({$columns})");
    }
}
