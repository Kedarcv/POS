<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Models\Giftcard;
use Config\OSPOS;

/**
 * Features this shop does not need, kept out of the menu, the till and the
 * settings. Nothing is deleted: one that is switched on or already in use
 * still shows, so nobody is left with a setting they cannot reach.
 */
class Shop_features
{
    /**
     * Menu, in order. A group with one page left becomes a plain link.
     */
    private const MENU = [
        'sales'     => ['sales'],
        'printing'  => ['printjobs', 'machines'],
        'customers' => ['customers', 'laybys', 'messages', 'giftcards'],
        'stock'     => ['items', 'item_kits', 'receivings', 'suppliers', 'attributes'],
        'money'     => ['cashups', 'expenses', 'expenses_categories', 'zimra', 'taxes'],
        'reports'   => ['reports'],
        'branches'  => ['branches'],
        'settings'  => ['employees', 'leave', 'config', 'admin_data'],
    ];

    private const PRINT_SHOP = [
        'printjobs' => 'printjobs', 'printjobs/myjobs' => 'employees', 'printjobs/history' => 'office', 'printjobs/materials' => 'items', 'printjobs/clients' => 'customers', 'printjobs/printer' => 'config',
    ];
    private const ICONS = [
        'printing' => 'printjobs',
        'stock'    => 'items',
        'money'    => 'cashups',
        'settings' => 'config',
    ];

    /**
     * The two old menu screens; everything is in one menu now.
     */
    private const REPLACED = ['home', 'office'];

    private static ?bool $giftCards = null;

    /**
     * Gift cards show only while customers still hold one with money on it.
     */
    public static function giftCards(): bool
    {
        return self::$giftCards ??= model(Giftcard::class)->builder()->where('deleted', 0)->where('value >', 0)->countAllResults() > 0;
    }

    public static function rewards(): bool
    {
        return self::isOn('customer_reward_enable');
    }

    /**
     * Restaurant tables.
     */
    public static function tables(): bool
    {
        return self::isOn('dinner_table_enable');
    }

    /**
     * Tax by place of delivery (codes, categories, jurisdictions). ZIMRA VAT does not use it.
     */
    public static function destinationTax(): bool
    {
        return self::isOn('use_destination_based_tax');
    }

    /**
     * Product tariff (HS) codes. ZIMRA wants one on every line of a fiscal receipt.
     */
    public static function hsn(): bool
    {
        return self::isOn('include_hsn') || (new Zimra_lib())->isRegistered();
    }

    /**
     * Google reCAPTCHA at login: with no internet nobody could sign in.
     */
    public static function captcha(): bool
    {
        return self::isOn('gcaptcha_enable');
    }

    public static function mailchimp(): bool
    {
        return self::isOn('mailchimp_api_key');
    }

    public static function isHidden(string $moduleId): bool
    {
        return match ($moduleId) {
            'home', 'office' => true,
            'giftcards' => ! self::giftCards(),
            'taxes'     => ! self::destinationTax(),
            default     => false,
        };
    }

    /**
     * Someone who only works in the print shop: no till, no office pages.
     *
     * @param list<string> $allowed Pages this person may open
     */
    public static function isPrintOperator(array $allowed): bool
    {
        return in_array('printjobs', $allowed, true) && array_intersect(['sales', 'reports', 'employees', 'config'], $allowed) === [];
    }

    /**
     * Labels are language keys: this runs before the shop's language is set.
     *
     * @param list<string> $allowed Pages this person may open
     *
     * @return list<array{key: string, label: string, icon: string, items: list<string>}>
     */
    public static function menu(array $allowed): array
    {
        $allowed = array_values(array_filter($allowed, static fn (string $id): bool => ! self::isHidden($id)));
        $groups  = self::MENU;

        // A page added later still gets a place.
        $known              = array_merge(self::REPLACED, ...array_values(self::MENU));
        $groups['settings'] = [...$groups['settings'], ...array_diff($allowed, $known)];

        $menu = [];

        if (self::isPrintOperator($allowed)) {
            // Their whole day is the print shop, so its pages are the menu.
            foreach (self::PRINT_SHOP as $page => $icon) {
                $menu[] = ['key' => $page, 'label' => 'Module.' . str_replace('printjobs/', 'print_', $page === 'printjobs' ? 'print_queue' : $page), 'icon' => $icon, 'items' => [$page]];
            }
            $groups['printing'] = ['machines'];
        }

        foreach ($groups as $key => $pages) {
            $items = array_values(array_intersect($pages, $allowed));

            if ($items === []) {
                continue;
            }

            $menu[] = count($items) === 1
                ? ['key' => $key, 'label' => 'Module.' . $items[0], 'icon' => $items[0], 'items' => $items]
                : ['key' => $key, 'label' => 'Module.group_' . $key, 'icon' => self::ICONS[$key] ?? $key, 'items' => $items];
        }

        return $menu;
    }

    private static function isOn(string $setting): bool
    {
        return ! empty(config(OSPOS::class)->settings[$setting] ?? null);
    }
}
