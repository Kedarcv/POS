<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Design files on their way through the server, in the database instead of on disk.
 */
class AddSyncFilePieces extends Migration
{
    public function up(): void
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS {$this->db->prefixTable('sync_file_pieces')} (
            sha256 CHAR(64) NOT NULL,
            start INT UNSIGNED NOT NULL,
            bytes MEDIUMBLOB NOT NULL,
            PRIMARY KEY (sha256, start)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        // The pieces so far were on disk; senders start those files again.
        $this->db->table('sync_files')->where('complete', 1)->update(['complete' => 0]);
    }

    public function down(): void
    {
        $this->forge->dropTable('sync_file_pieces', true);
    }
}
