<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * What fiscal receipts need that the first ZIMRA tables did not have: the
 * device key kept encrypted, ZIMRA's own settings for the device, and the
 * signed receipt itself. Fiscalisation is switched off until it is set up.
 */
class CompleteZimraFiscalisation extends Migration
{
    private const SETTINGS = [
        'certificate'     => ['type' => 'TEXT', 'null' => true],
        'private_key'     => ['type' => 'TEXT', 'null' => true],
        'config_json'     => ['type' => 'TEXT', 'null' => true],
        'untaxed_tax_id'  => ['type' => 'INT', 'constraint' => 11, 'null' => true],
        'default_hs_code' => ['type' => 'VARCHAR', 'constraint' => 8, 'default' => ''],
        'day_close_time'  => ['type' => 'VARCHAR', 'constraint' => 5, 'default' => '23:30'],
        'last_error'      => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
        'last_contact_at' => ['type' => 'DATETIME', 'null' => true],
    ];
    private const DAYS = [
        'device_id'      => ['type' => 'INT', 'constraint' => 11, 'default' => 0],
        'sent'           => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
        'last_hash'      => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
        'close_tried_at' => ['type' => 'DATETIME', 'null' => true],
    ];
    private const RECEIPTS = [
        'device_id'         => ['type' => 'INT', 'constraint' => 11, 'default' => 0],
        'device_serial'     => ['type' => 'VARCHAR', 'constraint' => 100, 'default' => ''],
        'environment'       => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'test'],
        'sale_total'        => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
        'credit_of_sale_id' => ['type' => 'INT', 'constraint' => 10, 'null' => true],
        'invoice_no'        => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
        'receipt_date'      => ['type' => 'DATETIME', 'null' => true],
        'receipt_hash'      => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
        'zimra_receipt_id'  => ['type' => 'BIGINT', 'null' => true],
        'validation_errors' => ['type' => 'TEXT', 'null' => true],
    ];

    public function up(): void
    {
        $this->forge->addColumn('zimra_settings', self::SETTINGS);
        $this->forge->addColumn('zimra_fiscal_days', self::DAYS);
        $this->forge->addColumn('zimra_receipts', self::RECEIPTS);

        $settings = $this->db->prefixTable('zimra_settings');
        $days     = $this->db->prefixTable('zimra_fiscal_days');
        $receipts = $this->db->prefixTable('zimra_receipts');

        $this->db->query("ALTER TABLE `{$days}` MODIFY `status` VARCHAR(12) NOT NULL DEFAULT 'OPEN'");
        $this->db->query("ALTER TABLE `{$receipts}` MODIFY `status` VARCHAR(12) NOT NULL DEFAULT 'WAITING'");
        // Day numbers start again when a shop moves from the test device to its live one.
        $this->db->query("ALTER TABLE `{$days}` DROP INDEX `fiscal_day_no`, ADD UNIQUE `device_day` (`device_id`, `fiscal_day_no`)");
        // Two receipts must never carry the same number.
        $this->db->query("ALTER TABLE `{$receipts}` ADD UNIQUE `device_receipt` (`device_id`, `receipt_global_no`)");

        // The first version used wrong addresses and signatures, so nothing it
        // recorded ever reached ZIMRA. Its unencrypted key files are not reused.
        $this->db->query("DELETE FROM `{$receipts}`");
        $this->db->query("DELETE FROM `{$days}`");
        $this->db->query("UPDATE `{$settings}` SET enabled = 0, environment = 'test', device_id = NULL, activation_key = NULL,
            certificate_path = NULL, private_key_path = NULL, registered_at = NULL, last_fiscal_day_no = 0, last_receipt_global_no = 0");
    }

    public function down(): void
    {
        $days     = $this->db->prefixTable('zimra_fiscal_days');
        $receipts = $this->db->prefixTable('zimra_receipts');

        $this->db->query("ALTER TABLE `{$receipts}` DROP INDEX `device_receipt`");
        $this->db->query("ALTER TABLE `{$days}` DROP INDEX `device_day`, ADD UNIQUE `fiscal_day_no` (`fiscal_day_no`)");
        $this->forge->dropColumn('zimra_receipts', array_keys(self::RECEIPTS));
        $this->forge->dropColumn('zimra_fiscal_days', array_keys(self::DAYS));
        $this->forge->dropColumn('zimra_settings', array_keys(self::SETTINGS));
    }
}
