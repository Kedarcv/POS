<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * A customer's tab is one layby plan that grows with every sale put on it, so
 * each line of it has to know its sale.
 */
class AddCustomerTabs extends Migration
{
    public function up(): void
    {
        $this->db->resetDataCache();
        if (! $this->db->fieldExists('sale_id', 'layby_installments')) {
            $this->forge->addColumn('layby_installments', ['sale_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true]]);
            $this->db->query('CREATE INDEX layby_installments_sale ON ' . $this->db->prefixTable('layby_installments') . ' (sale_id)');
        }
        $this->db->resetDataCache();
    }

    public function down(): void
    {
        $this->forge->dropColumn('layby_installments', 'sale_id');
    }
}
