<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Models\Expense_category;
use CodeIgniter\Database\Migration;

/**
 * Print jobs priced from the price list and paid at the till, design fees the
 * till approves, print materials taken from shop stock, every layby payment
 * kept, and a permission of its own for management reports.
 */
class AddJobBilling extends Migration
{
    private const MONEY = ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0];

    public function up(): void
    {
        $this->db->resetDataCache();
        $this->addColumns('print_jobs', [
            // '' nobody priced it, 'list' from the price list, 'manual' typed by the office or the till.
            'price_source' => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => ''],
            'price_note'   => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'paid_amount'  => self::MONEY,
            // The print shop asks, the till answers; the counters say who spoke last.
            'design_asks'    => ['type' => 'TINYINT', 'constraint' => 3, 'unsigned' => true, 'default' => 0],
            'design_note'    => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'design_answers' => ['type' => 'TINYINT', 'constraint' => 3, 'unsigned' => true, 'default' => 0],
            'design_answer'  => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true],
            'design_fee'     => self::MONEY,
            // Ecosolvent or UV, colour or black and white: the price depends on it.
            'print_method' => ['type' => 'VARCHAR', 'constraint' => 60, 'null' => true],
        ]);
        $this->addColumns('print_pricing', [
            'price_basis'   => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'piece'],
            'max_width_mm'  => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'max_height_mm' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'min_charge'    => self::MONEY,
            'print_method'  => ['type' => 'VARCHAR', 'constraint' => 60, 'default' => ''],
            // The machine that usually does it.
            'machine' => ['type' => 'VARCHAR', 'constraint' => 100, 'default' => ''],
        ]);
        // How much of the material one shop item holds: a bottle of ink is 1000 ml.
        $this->addColumns('print_materials', ['per_item' => ['type' => 'DECIMAL', 'constraint' => '12,3', 'default' => 1]]);
        $this->addColumns('print_material_usage', ['stock_quantity' => ['type' => 'DECIMAL', 'constraint' => '15,3', 'null' => true]]);
        // A millilitre of ink costs less than a cent.
        $this->forge->modifyColumn('print_materials', ['unit_cost' => ['name' => 'unit_cost', 'type' => 'DECIMAL', 'constraint' => '15,4', 'default' => 0]]);
        $this->db->resetDataCache();

        // Jobs that already belong to a sale were paid with it.
        $this->db->table('print_jobs')->where('sale_id IS NOT NULL')->set('paid_amount', 'total_cost', false)->update();
        $this->db->table('print_jobs')->where('total_cost >', 0)->update(['price_source' => 'manual']);
        // Stock the print shop uses is a real cost: nothing else in the books records it.
        $this->db->table('expense_categories')->where('category_name', Expense_category::PRINT_MATERIALS_CATEGORY)
            ->update(['is_internal' => 0, 'category_description' => 'Shop stock used by the print shop.']);

        $this->laybyPayments();
        $this->managementReports();
    }

    public function down(): void
    {
        $this->forge->dropTable('layby_payments', true);
        $this->db->table('grants')->where('permission_id', 'reports_management')->delete();
        $this->db->table('role_permissions')->where('permission_id', 'reports_management')->delete();
        $this->db->table('permissions')->where('permission_id', 'reports_management')->delete();
        $this->forge->dropColumn('print_material_usage', 'stock_quantity');
        $this->forge->dropColumn('print_materials', 'per_item');
        $this->forge->dropColumn('print_pricing', ['price_basis', 'max_width_mm', 'max_height_mm', 'min_charge', 'print_method', 'machine']);
        $this->forge->dropColumn('print_jobs', ['price_source', 'price_note', 'paid_amount', 'design_asks', 'design_note', 'design_answers', 'design_answer', 'design_fee', 'print_method']);
    }

    private function addColumns(string $table, array $columns): void
    {
        $missing = array_filter($columns, fn (string $name): bool => ! $this->db->fieldExists($name, $table), ARRAY_FILTER_USE_KEY);
        if ($missing !== []) {
            $this->forge->addColumn($table, $missing);
        }
    }

    private function laybyPayments(): void
    {
        if ($this->db->tableExists('layby_payments')) {
            return;
        }
        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            // Empty for money the old till took from the customer without saying for which layby.
            'layby_id'    => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'customer_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'kind'        => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'payment'],
            'amount'      => self::MONEY,
            'method'      => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
            'reference'   => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'person_id'   => ['type' => 'INT', 'constraint' => 11, 'null' => true],
            'paid_at'     => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('layby_id');
        $this->forge->addKey(['customer_id', 'paid_at']);
        // The same old deposit is never loaded twice.
        $this->forge->addKey(['kind', 'reference']);
        $this->forge->createTable('layby_payments', true);

        $payments = $this->db->prefixTable('layby_payments');
        $plans    = $this->db->prefixTable('layby_plans');
        $parts    = $this->db->prefixTable('layby_installments');
        $this->db->query("INSERT INTO {$payments} (layby_id, customer_id, kind, amount, person_id, paid_at)
            SELECT id, customer_id, 'deposit', deposit_amount, employee_id, CONCAT(start_date, ' 00:00:00') FROM {$plans} WHERE deposit_amount > 0 AND layby_number NOT LIKE 'OLD-%' AND start_date IS NOT NULL");
        $this->db->query("INSERT INTO {$payments} (layby_id, customer_id, kind, amount, method, reference, paid_at)
            SELECT p.id, p.customer_id, 'payment', i.amount_paid, i.payment_method, i.reference_number, CONCAT(IFNULL(i.paid_date, p.start_date), ' 00:00:00')
            FROM {$parts} i JOIN {$plans} p ON p.id = i.layby_id WHERE i.amount_paid > 0 AND IFNULL(i.paid_date, p.start_date) IS NOT NULL");
    }

    private function managementReports(): void
    {
        if ($this->db->table('permissions')->where('permission_id', 'reports_management')->countAllResults() > 0
            || $this->db->table('modules')->where('module_id', 'reports')->countAllResults() === 0) {
            return;
        }
        $this->db->table('permissions')->insert(['permission_id' => 'reports_management', 'module_id' => 'reports']);
        $reports = array_column($this->db->table('grants')->select('person_id')->where('permission_id', 'reports')->get()->getResultArray(), 'person_id');

        // Administrators saw these figures until now; everyone else has to be ticked.
        foreach ($reports as $person) {
            $held = $this->db->table('grants')->where('person_id', $person)->whereIn('permission_id', ADMIN_MODULES)->countAllResults();
            if ((int) $person === 1 || $held === count(ADMIN_MODULES)) {
                $this->db->table('grants')->insert(['permission_id' => 'reports_management', 'person_id' => $person, 'menu_group' => '--']);
            }
        }
    }
}
