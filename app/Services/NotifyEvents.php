<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use Spatie\Permission\Models\Role;

/**
 * Every notification event of the design, in the design's order. Task 5 and later code only fire these keys through Notify::event().
 *
 * Fields: group, label, hint (shown in Settings), how (fixed: 'Sound + popup' | 'Popup' | 'Sound' | 'Bell'), roles (ticked by default;
 * only used until the matrix is first saved), permission (acting permission: holders receive it even without a role tick; null = none),
 *   (Only a permission that really acts on the event: stock.receive is held by every Dapur, so it would override the ticks for payments, prices and deliveries.)
 * open (permission needed to see the item's links; null = anyone), tone (danger|warning|info|success), icon (see ICONS in the bell),
 * needs_action (stays under "Needs action" until Notify::done), bell (listed in the bell; false = sound/popup only),
 * skip_actor (the signed-in user who caused it is not told: their own action is noise).
 */
class NotifyEvents
{
    public const EVENTS = [
        'qr_order_waiting' => ['group' => 'Orders', 'label' => 'New table QR order waiting', 'hint' => 'Cashier must accept it', 'how' => 'Sound + popup', 'roles' => ['Kasir'], 'permission' => null,
            'open' => 'pos.order', 'tone' => 'warning', 'icon' => 'qr', 'needs_action' => false, 'bell' => false, 'skip_actor' => false],
        'bill_opened' => ['group' => 'Orders', 'label' => 'New open bill', 'hint' => 'First order of a table or an unpaid takeaway', 'how' => 'Popup', 'roles' => ['Owner', 'Kasir'], 'permission' => null,
            'open' => 'pos.order', 'tone' => 'info', 'icon' => 'info', 'needs_action' => false, 'bell' => true, 'skip_actor' => true],
        'bill_items_added' => ['group' => 'Orders', 'label' => 'Items added to an open bill', 'hint' => 'Another order joins an open bill', 'how' => 'Popup', 'roles' => ['Owner', 'Kasir'], 'permission' => null,
            'open' => 'pos.order', 'tone' => 'info', 'icon' => 'info', 'needs_action' => false, 'bell' => true, 'skip_actor' => true],
        'order_ready' => ['group' => 'Orders', 'label' => 'Order ready to serve / pick up', 'hint' => 'Kitchen tapped Ready', 'how' => 'Sound + popup', 'roles' => ['Kasir'], 'permission' => null,
            'open' => 'pos.order', 'tone' => 'success', 'icon' => 'check-circle', 'needs_action' => false, 'bell' => false, 'skip_actor' => true],
        'item_voided_after_cooking' => ['group' => 'Orders', 'label' => 'Item voided after cooking started', 'hint' => 'Stop cooking it; logged as waste', 'how' => 'Popup', 'roles' => ['Owner', 'Dapur'], 'permission' => null,
            'open' => null, 'tone' => 'danger', 'icon' => 'x', 'needs_action' => false, 'bell' => true, 'skip_actor' => true],
        'refund_done' => ['group' => 'Orders', 'label' => 'Refund done', 'hint' => 'Who, amount, reason', 'how' => 'Bell', 'roles' => ['Owner'], 'permission' => 'pos.approve_refund',
            'open' => 'reports.orders', 'tone' => 'warning', 'icon' => 'alert', 'needs_action' => false, 'bell' => true, 'skip_actor' => true],
        'many_voids' => ['group' => 'Orders', 'label' => 'Many voids by one cashier', 'hint' => 'More than the limit in one shift', 'how' => 'Bell', 'roles' => ['Owner'], 'permission' => 'pos.approve_void',
            'open' => 'reports.orders', 'tone' => 'warning', 'icon' => 'alert', 'needs_action' => false, 'bell' => true, 'skip_actor' => true],
        'new_order_to_cook' => ['group' => 'Kitchen', 'label' => 'New order to cook', 'hint' => 'On the Kitchen Display', 'how' => 'Sound', 'roles' => ['Dapur'], 'permission' => null,
            'open' => 'kitchen.view', 'tone' => 'info', 'icon' => 'info', 'needs_action' => false, 'bell' => false, 'skip_actor' => true],
        'order_late' => ['group' => 'Kitchen', 'label' => 'Order late', 'hint' => 'Over the cooking time limit', 'how' => 'Popup', 'roles' => ['Kasir', 'Dapur'], 'permission' => null,
            'open' => 'kitchen.view', 'tone' => 'warning', 'icon' => 'clock', 'needs_action' => false, 'bell' => true, 'skip_actor' => false],
        'menu_sold_out' => ['group' => 'Kitchen', 'label' => 'Menu sold out', 'hint' => 'An ingredient ran out', 'how' => 'Popup', 'roles' => ['Owner', 'Kasir', 'Dapur'], 'permission' => null,
            'open' => 'stock.receive', 'tone' => 'danger', 'icon' => 'x', 'needs_action' => true, 'bell' => true, 'skip_actor' => false],
        'ingredient_below_minimum' => ['group' => 'Stock', 'label' => 'Ingredient below minimum stock', 'hint' => 'From sales and waste', 'how' => 'Bell', 'roles' => ['Owner', 'Dapur'], 'permission' => null,
            'open' => 'stock.receive', 'tone' => 'warning', 'icon' => 'alert', 'needs_action' => true, 'bell' => true, 'skip_actor' => false],
        'opname_waiting' => ['group' => 'Stock', 'label' => 'Stock opname waiting for approval', 'hint' => 'After the count is submitted', 'how' => 'Bell', 'roles' => ['Owner'], 'permission' => 'stock.opname_approve',
            'open' => ['stock.opname', 'stock.opname_approve'], 'tone' => 'info', 'icon' => 'database', 'needs_action' => true, 'bell' => true, 'skip_actor' => true],
        'purchase_price_up' => ['group' => 'Stock', 'label' => 'Purchase price went up', 'hint' => 'Goods Receipt vs last purchase', 'how' => 'Bell', 'roles' => ['Owner'], 'permission' => null,
            'open' => 'stock.receive', 'tone' => 'warning', 'icon' => 'arrow-up', 'needs_action' => false, 'bell' => true, 'skip_actor' => true],
        'delivery_today' => ['group' => 'Stock', 'label' => 'Delivery expected today', 'hint' => 'Supplier delivery day, at opening', 'how' => 'Bell', 'roles' => ['Dapur'], 'permission' => null,
            'open' => 'stock.receive', 'tone' => 'info', 'icon' => 'info', 'needs_action' => false, 'bell' => true, 'skip_actor' => false],
        'cash_difference' => ['group' => 'Staff and cash', 'label' => 'Cash difference at close shift', 'hint' => 'Short or over the limit', 'how' => 'Bell', 'roles' => ['Owner'], 'permission' => null,
            'open' => 'pos.shift', 'tone' => 'warning', 'icon' => 'alert', 'needs_action' => false, 'bell' => true, 'skip_actor' => true],
        'staff_late_absent' => ['group' => 'Staff and cash', 'label' => 'Staff late or absent', 'hint' => 'From Attendance', 'how' => 'Bell', 'roles' => ['Owner'], 'permission' => null,
            'open' => 'staff.attendance', 'tone' => 'warning', 'icon' => 'clock', 'needs_action' => false, 'bell' => true, 'skip_actor' => false],
        'account_locked' => ['group' => 'Staff and cash', 'label' => 'Account locked', 'hint' => '5 wrong PINs', 'how' => 'Bell', 'roles' => ['Owner'], 'permission' => 'master.users',
            'open' => 'master.users', 'tone' => 'warning', 'icon' => 'lock', 'needs_action' => true, 'bell' => true, 'skip_actor' => false],
        'supplier_payment_due' => ['group' => 'Staff and cash', 'label' => 'Supplier payment due', 'hint' => '3 days before the due date', 'how' => 'Bell', 'roles' => ['Owner'], 'permission' => null,
            'open' => 'master.suppliers', 'tone' => 'warning', 'icon' => 'dollar', 'needs_action' => true, 'bell' => true, 'skip_actor' => false],
        'weekly_insights' => ['group' => 'Reports', 'label' => 'Weekly insights ready', 'hint' => 'After the weekly run', 'how' => 'Bell', 'roles' => ['Owner'], 'permission' => null,
            'open' => 'reports.insights', 'tone' => 'info', 'icon' => 'chart-sq', 'needs_action' => false, 'bell' => true, 'skip_actor' => false],
        'daily_summary' => ['group' => 'Reports', 'label' => 'Daily sales summary', 'hint' => 'At closing time', 'how' => 'Bell', 'roles' => ['Owner'], 'permission' => null,
            'open' => 'reports.sales', 'tone' => 'info', 'icon' => 'chart-sq', 'needs_action' => false, 'bell' => true, 'skip_actor' => false],
    ];

    /** The limits of the Settings page: setting key => [label, default, min, max]. "Order late after" is the Kitchen setting itself. */
    public const LIMITS = [
        'notify_cash_difference' => ['Cash difference', 20000, 0, 100000000],
        'notify_price_increase' => ['Price increase', 10, 1, 1000],
        'notify_voids_per_shift' => ['Voids per shift', 3, 1, 1000],
    ];

    public static function limit(string $key): int
    {
        return (int) Setting::get($key);
    }

    /** Role names ticked for an event. Before the first save the design's ticks apply; afterwards a role without a stored tick (a new role) has none. */
    public static function ticked(string $event): array
    {
        $saved = Setting::get('notify_matrix');

        return is_array($saved) ? ($saved[$event] ?? []) : (self::EVENTS[$event]['roles'] ?? []);
    }

    /** Does this user get the event? Same rule Notify uses to pick recipients, for the pages that need it without a notification. */
    public static function receives(User $user, string $event): bool
    {
        $e = self::EVENTS[$event] ?? null;

        return $e !== null && $user->is_active && (
            $user->roles->pluck('name')->intersect(self::ticked($event))->isNotEmpty()
            || ($e['permission'] && $user->can($e['permission']))
            || ($e['how'] === 'Bell' && $user->isOwner())
        );
    }

    /** Matrix for the Settings page: event => role names ticked. Every existing role appears in the columns. */
    public static function matrix(): array
    {
        return collect(self::EVENTS)->map(fn ($e, $key) => self::ticked($key))->all();
    }

    public static function roles(): array
    {
        return Role::orderByRaw("name = 'Owner' desc")->orderBy('id')->pluck('name')->all();
    }
}
