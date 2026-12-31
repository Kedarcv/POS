<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Lets a shop choose what gets a ZIMRA fiscal receipt: by category, by item,
 * and line by line at the till. Everything is fiscal until someone says not.
 */
class AddFiscalChoice extends Migration
{
    public function up(): void
    {
        // NULL follows the category.
        $this->forge->addColumn('items', ['fiscal' => ['type' => 'TINYINT', 'constraint' => 1, 'null' => true]]);
        $this->forge->addColumn('sales_items', [
            'fiscal'         => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'fiscal_by_hand' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
        ]);
        $this->forge->addColumn('zimra_settings', ['categories_off' => ['type' => 'TEXT', 'null' => true]]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('items', 'fiscal');
        $this->forge->dropColumn('sales_items', ['fiscal', 'fiscal_by_hand']);
        $this->forge->dropColumn('zimra_settings', 'categories_off');
    }
}
