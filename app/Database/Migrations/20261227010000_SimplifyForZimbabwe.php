<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use Config\OSPOS;

/**
 * EcoCash and bank money in the cash-up, and Zimbabwean defaults for settings
 * nobody has changed.
 */
class SimplifyForZimbabwe extends Migration
{
    private const COLUMNS = ['closed_amount_ecocash', 'closed_amount_bank'];

    public function up(): void
    {
        $this->db->resetDataCache();

        foreach (self::COLUMNS as $column) {
            if (! $this->db->fieldExists($column, 'cash_up')) {
                $this->forge->addColumn('cash_up', [$column => ['type' => 'DECIMAL', 'constraint' => '15,2', 'null' => false, 'default' => 0]]);
            }
        }

        $this->replaceDefault('country_codes', 'us', 'zw');
        $this->replaceDefault('dateformat', 'm/d/Y', 'd/m/Y');

        // Moving the clock of a shop that is already trading would put its old
        // and new sales hours apart, so that one is left to the owner.
        if ($this->db->table('sales')->countAllResults() === 0) {
            $this->replaceDefault('timezone', 'America/New_York', 'Africa/Harare');
        }

        config(OSPOS::class)->update_settings();
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $column) {
            if ($this->db->fieldExists($column, 'cash_up')) {
                $this->forge->dropColumn('cash_up', $column);
            }
        }
    }

    private function replaceDefault(string $key, string $default, string $value): void
    {
        $this->db->table('app_config')->where('key', $key)->where('value', $default)->update(['value' => $value]);
    }
}
