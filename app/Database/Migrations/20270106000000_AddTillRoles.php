<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Libraries\Sync\Change_tracker;
use CodeIgniter\Database\Migration;

/**
 * Two kinds of till: one whose sales are all fiscal, and one that only sells
 * what needs no fiscal receipt. Head office learns how much of each sale was fiscal.
 */
class AddTillRoles extends Migration
{
    private const ROLES = [
        'fiscal' => ['Fiscal till', 'Point of sale. Every sale gets a ZIMRA fiscal receipt.'],
        'exempt' => ['Non-fiscal till', 'Point of sale. Sells only items marked as not needing a fiscal receipt.'],
    ];

    public function up(): void
    {
        $this->db->resetDataCache();
        if (! $this->db->fieldExists('till_rule', 'roles')) {
            $this->forge->addColumn('roles', ['till_rule' => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => '']]);
        }
        if (! $this->db->fieldExists('fiscal_total', 'branch_sales')) {
            $this->forge->addColumn('branch_sales', [
                // Unknown for sales reported by a computer that has not been updated.
                'fiscal_total' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'null' => true],
                'zimra_no'     => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            ]);
        }
        $this->db->resetDataCache();
        (new Change_tracker($this->db))->install();

        $sales   = $this->db->table('permissions')->select('permission_id')->where('module_id', 'sales')->get()->getResultArray();
        $modules = $this->db->table('modules')->select('module_id')->whereIn('module_id', ['home', 'customers', 'cashups'])->get()->getResultArray();
        $allowed = array_unique([...array_column($modules, 'module_id'), 'sales', ...array_column($sales, 'permission_id')]);

        foreach (self::ROLES as $rule => [$name, $description]) {
            if ($this->db->table('roles')->where('name', $name)->countAllResults() > 0) {
                continue;
            }
            $this->db->table('roles')->insert(['name' => $name, 'description' => $description, 'till_rule' => $rule, 'created_at' => date('Y-m-d H:i:s')]);
            $role = $this->db->insertID();

            foreach ($allowed as $permission) {
                $this->db->table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission, 'menu_group' => str_contains($permission, '_') ? '--' : 'both']);
            }
        }
    }

    public function down(): void
    {
        $this->forge->dropColumn('branch_sales', ['fiscal_total', 'zimra_no']);
        $this->forge->dropColumn('roles', 'till_rule');
    }
}
