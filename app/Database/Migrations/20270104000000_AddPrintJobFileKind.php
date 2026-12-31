<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Tells the pictures a customer brought from the files that are ready to print.
 */
class AddPrintJobFileKind extends Migration
{
    public function up(): void
    {
        if (! $this->db->fieldExists('kind', 'print_job_files')) {
            $this->forge->addColumn('print_job_files', ['kind' => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'raw', 'after' => 'file_type']]);
        }
    }

    public function down(): void
    {
        $this->forge->dropColumn('print_job_files', 'kind');
    }
}
