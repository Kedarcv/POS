<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Zimra_settings;
use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Which items get a ZIMRA fiscal receipt. An item's own setting wins over its
 * category's; without either, it does.
 */
class Fiscal_choice
{
    /** Every sale is fiscal. */
    public const TILL_FISCAL = 'fiscal';

    /** Only items that need no fiscal receipt can be sold. */
    public const TILL_EXEMPT = 'exempt';

    public const TILL_RULES = [
        ''                => 'Follow each item, and let the cashier change it',
        self::TILL_FISCAL => 'Every sale gets a fiscal receipt',
        self::TILL_EXEMPT => 'Sell only items that need no fiscal receipt',
    ];

    private readonly BaseConnection $db;
    private readonly Zimra_settings $settings;

    public function __construct(?BaseConnection $db = null)
    {
        $this->db       = $db ?? Database::connect();
        $this->settings = model(Zimra_settings::class);
    }

    public function forItem(object $item): bool
    {
        return isset($item->fiscal) ? (bool) $item->fiscal : ! in_array(self::key((string) $item->category), $this->categoriesOff(), true);
    }

    /**
     * What this person's role says about fiscal receipts: one of TILL_RULES.
     */
    public function tillRule(int $employeeId): string
    {
        $row = $this->db->table('employees AS e')->select('r.till_rule')
            ->join('roles AS r', 'r.role_id = e.role_id AND r.deleted = 0')
            ->where('e.person_id', $employeeId)->get()->getRow();

        return isset(self::TILL_RULES[$row->till_rule ?? '']) ? (string) ($row->till_rule ?? '') : '';
    }

    /**
     * @return list<string>
     */
    public function categoriesOff(): array
    {
        return array_map(self::key(...), json_decode((string) $this->settings->getSingleton()->categories_off, true) ?: []);
    }

    /**
     * Every category in use, how many items it has and whether it is fiscal.
     *
     * @return list<array{name: string, items: int, own: int, fiscal: bool}>
     */
    public function categories(): array
    {
        $off  = $this->categoriesOff();
        $rows = $this->db->table('items')->select('category, COUNT(*) AS items, COUNT(fiscal) AS own')
            ->where('deleted', 0)->groupBy('category')->orderBy('category')->get()->getResult();

        return array_map(static fn (object $row): array => [
            'name' => $row->category, 'items' => (int) $row->items, 'own' => (int) $row->own, 'fiscal' => ! in_array(self::key($row->category), $off, true),
        ], $rows);
    }

    /**
     * @param list<string> $fiscal the categories that get a fiscal receipt; the others in use do not
     */
    public function saveCategories(array $fiscal, int $employeeId): void
    {
        $on  = array_map(self::key(...), $fiscal);
        $off = array_values(array_filter(array_column($this->categories(), 'name'), static fn (string $name): bool => ! in_array(self::key($name), $on, true)));
        $this->settings->updateSettings(['categories_off' => json_encode($off, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        log_message('notice', "[ZIMRA] Employee {$employeeId} set the categories without fiscal receipts to: " . (implode(', ', $off) ?: 'none'));
    }

    /**
     * Sale lines left off fiscal receipts, newest first.
     */
    public function leftOff(int $limit = 50): array
    {
        return $this->db->table('sales_items AS l')
            ->select('l.sale_id, s.sale_time, i.name, i.category, l.quantity_purchased, l.fiscal_by_hand, p.first_name, p.last_name')
            ->select('l.quantity_purchased * l.item_unit_price - CASE WHEN l.discount_type = ' . PERCENT
                . ' THEN l.quantity_purchased * l.item_unit_price * l.discount / 100 ELSE l.quantity_purchased * l.discount END AS amount', false)
            ->join('sales AS s', 's.sale_id = l.sale_id')
            ->join('items AS i', 'i.item_id = l.item_id')
            ->join('people AS p', 'p.person_id = s.employee_id', 'left')
            ->where(['l.fiscal' => 0, 's.sale_status' => COMPLETED])
            ->orderBy('l.sale_id', 'DESC')->limit($limit)->get()->getResult();
    }

    private static function key(string $category): string
    {
        return mb_strtolower(trim($category));
    }
}
