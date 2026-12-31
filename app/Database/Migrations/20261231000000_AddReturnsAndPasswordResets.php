<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Why goods came back, which sale they came from and whether they went back
 * on the shelf; and a record of every password reset from the login screen.
 */
class AddReturnsAndPasswordResets extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('sales', [
            'return_of'     => ['type' => 'INT', 'constraint' => 10, 'null' => true],
            'return_reason' => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            'return_note'   => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
        ]);
        $this->db->query('CREATE INDEX return_of ON ' . $this->db->prefixTable('sales') . ' (return_of)');
        $this->forge->addColumn('sales_items', ['restock' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1]]);

        // Returns already sent to ZIMRA know their sale.
        $this->db->query('UPDATE ' . $this->db->prefixTable('sales') . ' s JOIN ' . $this->db->prefixTable('zimra_receipts')
            . ' r ON r.sale_id = s.sale_id SET s.return_of = r.credit_of_sale_id WHERE r.credit_of_sale_id IS NOT NULL');

        $this->forge->addField([
            'id'          => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'person_id'   => ['type' => 'INT', 'constraint' => 10],
            'method'      => ['type' => 'VARCHAR', 'constraint' => 10],
            'code_hash'   => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'attempts'    => ['type' => 'TINYINT', 'unsigned' => true, 'default' => 0],
            'approved_by' => ['type' => 'INT', 'constraint' => 10, 'null' => true],
            'ip_address'  => ['type' => 'VARCHAR', 'constraint' => 45],
            'created_at'  => ['type' => 'DATETIME'],
            'expires_at'  => ['type' => 'DATETIME', 'null' => true],
            'used_at'     => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('person_id');
        $this->forge->createTable('password_resets', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('password_resets', true);
        $this->forge->dropColumn('sales_items', 'restock');
        $this->forge->dropColumn('sales', ['return_of', 'return_reason', 'return_note']);
    }
}
