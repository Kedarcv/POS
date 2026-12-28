<?php

namespace App\Libraries;

/**
 * How a report column is set on paper: which side it lines up on, whether it
 * is money, and whether it stays hidden until someone asks for cost and profit.
 */
class Report_paper
{
    private const TEXT = [
        'id', 'type_code', 'sale_date', 'sale_time', 'receiving_time', 'name', 'category', 'category_name', 'item_name',
        'item_number', 'customer_name', 'employee_name', 'supplier_name', 'location_name', 'tax_name', 'tax_category',
        'reporting_authority', 'jurisdiction_name', 'trans_group', 'trans_type', 'description',
    ];
    private const MONEY = [
        'subtotal', 'tax', 'total', 'cost', 'profit', 'cost_price', 'unit_price', 'total_amount', 'total_tax_amount',
        'trans_amount', 'trans_payments', 'trans_refunded', 'trans_due',
    ];
    private const QUANTITIES = ['total_quantity', 'total_low_sell_quantity'];

    public static function isText(string $column): bool
    {
        return in_array($column, self::TEXT, true);
    }

    public static function isMoney(string $column): bool
    {
        return in_array($column, self::MONEY, true);
    }

    public static function isQuantity(string $total): bool
    {
        return in_array($total, self::QUANTITIES, true);
    }

    public static function isCost(string $column): bool
    {
        return $column === 'cost' || $column === 'profit';
    }

    /**
     * An amount without its currency symbol, which the column heading carries.
     */
    public static function plain(string $amount, string $symbol): string
    {
        return $symbol === '' ? $amount : str_replace([$symbol . "\u{A0}", "\u{A0}" . $symbol, $symbol], '', $amount);
    }
}
