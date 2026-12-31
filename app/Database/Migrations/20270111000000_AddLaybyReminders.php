<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Which laybys a customer was reminded about on WhatsApp, when and by whom.
 */
class AddLaybyReminders extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'         => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'layby_id'   => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => false],
            'person_id'  => ['type' => 'INT', 'constraint' => 11, 'null' => false],
            'created_at' => ['type' => 'DATETIME', 'null' => false],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['layby_id', 'created_at']);
        $this->forge->createTable('layby_reminders', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('layby_reminders', true);
    }
}
