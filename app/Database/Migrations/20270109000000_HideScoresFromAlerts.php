<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Alerts already sent to print workers named the difficulty score, which only the till and managers see now.
 */
class HideScoresFromAlerts extends Migration
{
    public function up(): void
    {
        $this->db->query('UPDATE ' . $this->db->prefixTable('notifications') . " SET message = REGEXP_REPLACE(message, ', difficulty [0-9]+/10', '') WHERE message LIKE '%, difficulty %/10%'");
    }

    public function down(): void
    {
    }
}
