<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Print job news now goes only to people who work just in the print shop.
 * What was already waiting for the office and the till no longer rings there.
 */
class JobAlertsForPrintStaffOnly extends Migration
{
    public function up(): void
    {
        $this->db->query('UPDATE ' . $this->db->prefixTable('notifications') . " SET is_read = 1 WHERE is_read = 0 AND type IN ('job_new', 'job_status') AND person_id IN (SELECT person_id FROM " . $this->db->prefixTable('grants') . " WHERE permission_id IN ('sales', 'reports', 'employees', 'config'))");
    }

    public function down(): void
    {
    }
}
