<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Computers that asked the server to let them in.
 */
class AddSyncDevices extends Migration
{
    public function up(): void
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS {$this->db->prefixTable('sync_devices')} (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            key_hash CHAR(64) NOT NULL,
            install_id CHAR(36) NOT NULL,
            name VARCHAR(120) NOT NULL,
            wanted_code VARCHAR(12) NOT NULL DEFAULT '',
            app_version VARCHAR(30) NOT NULL DEFAULT '',
            ip_address VARCHAR(45) NOT NULL DEFAULT '',
            status VARCHAR(10) NOT NULL DEFAULT 'waiting',
            created_at DATETIME NOT NULL,
            last_seen_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY key_hash (key_hash),
            KEY waiting (status, last_seen_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    }

    public function down(): void
    {
        $this->forge->dropTable('sync_devices', true);
    }
}
