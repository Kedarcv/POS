<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddEmployeeIdNextOfKinAndCustomerType extends Migration
{
    public function up(): void
    {
        $employeeColumns = [
            'national_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
            ],
            'next_of_kin_name' => [
                'type'       => 'VARCHAR',
                'constraint' => 150,
                'null'       => true,
            ],
            'next_of_kin_phone' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
            ],
            'next_of_kin_relationship' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
            ],
            'next_of_kin_address' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
        ];

        foreach ($employeeColumns as $column => $definition) {
            if (!$this->db->fieldExists($column, 'employees')) {
                $this->forge->addColumn('employees', [$column => $definition]);
            }
        }

        if (!$this->db->fieldExists('customer_type', 'customers')) {
            $this->forge->addColumn('customers', [
                'customer_type' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 20,
                    'default'    => 'individual',
                    'null'       => false,
                ],
            ]);
        }
    }

    public function down(): void
    {
        foreach (['national_id', 'next_of_kin_name', 'next_of_kin_phone', 'next_of_kin_relationship', 'next_of_kin_address'] as $column) {
            if ($this->db->fieldExists($column, 'employees')) {
                $this->forge->dropColumn('employees', $column);
            }
        }

        if ($this->db->fieldExists('customer_type', 'customers')) {
            $this->forge->dropColumn('customers', 'customer_type');
        }
    }
}
