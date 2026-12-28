<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * How hard each print job is (1-10) and who said so.
 */
class AddPrintJobDifficulty extends Migration
{
    private const COLUMNS = [
        'difficulty'    => ['type' => 'TINYINT', 'constraint' => 2, 'unsigned' => true, 'null' => true],
        'difficulty_by' => ['type' => 'INT', 'constraint' => 11, 'null' => true],
    ];

    public function up(): void
    {
        $this->db->resetDataCache();

        foreach (self::COLUMNS as $name => $definition) {
            if (! $this->db->fieldExists($name, 'print_jobs')) {
                $this->forge->addColumn('print_jobs', [$name => $definition]);
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::COLUMNS) as $name) {
            if ($this->db->fieldExists($name, 'print_jobs')) {
                $this->forge->dropColumn('print_jobs', $name);
            }
        }
    }
}
