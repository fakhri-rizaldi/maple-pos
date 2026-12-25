<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    /** group => [key => [label, description]]; the access page renders this as-is. */
    public const PERMISSIONS = [
        'POS' => [
            'pos.order' => ['Create orders and take payment', 'POS Menu, Takeaway, bills, reprint receipt'],
            'pos.accept_qr' => ['Accept table QR orders', 'Send guest orders to the kitchen'],
            'pos.mark_served' => ['Mark served / picked up', 'Ready to serve list'],
            'pos.void_before_kitchen' => ['Void before kitchen', 'With a reason, no approval'],
            'pos.discount' => ['Give discount', 'Per item and per bill, up to 100%'],
            'pos.approve_void' => ['Approve void', 'Gets the many-voids alert'],
            'pos.approve_refund' => ['Approve refund', 'PIN for refunds after payment'],
            'pos.shift' => ['Open and close shift', 'Cash drawer count'],
        ],
        'Kitchen' => [
            'kitchen.view' => ['View Kitchen Display', 'Kitchen tablet'],
            'kitchen.update' => ['Update ticket status', 'Start cooking, Ready'],
        ],
        'Reports' => [
            'reports.orders' => ['View Order History', 'Orders, status timeline'],
            'reports.sales' => ['View Sales Report', 'Revenue, payment methods, top items'],
            'reports.insights' => ['View Insights & Forecast', 'Forecast, busy hours, staffing'],
            'reports.insights_refresh' => ['Refresh insights', 'Run the weekly job now'],
            'reports.dashboard' => ['See sales on the dashboard', "Today's revenue and charts, without the Sales Report"],
            'reports.export' => ['Export reports', 'Order History, Sales, Stock History to file'],
        ],
        'Staff' => [
            'staff.attendance' => ['View Attendance', 'Clock in/out, late, hours'],
            'staff.shifts' => ['Change shifts and days off', 'Attendance > Change shift, default shift in Users'],
        ],
        'Stock' => [
            'stock.receive' => ['Receive goods', 'Goods Receipt: record and post deliveries'],
            'stock.waste' => ['Log waste', 'Spoiled or dropped ingredients'],
            'stock.opname' => ['Stock Opname', 'Count physical stock'],
            'stock.opname_approve' => ['Approve stock opname', 'Review differences and post the count'],
            'stock.history' => ['View Stock History', 'Every stock movement'],
            'stock.replace_shared' => ['Replace shared ingredients', 'Frying oil and similar, replaced by cycle'],
        ],
        'Master Data' => [
            'master.menu' => ['Manage menu and recipes', 'Menu List, Recipe, Discounts'],
            'master.bundles' => ['Manage bundles', 'Bundle contents, price, schedule'],
            'master.ingredients' => ['Manage ingredients', 'Master Ingredients'],
            'master.suppliers' => ['Manage suppliers', 'Suppliers, terms, contacts'],
            'master.customers' => ['Manage customers', 'View customers and remove personal data'],
            'master.tables' => ['Manage tables and QR codes', 'Areas, seats, print and regenerate QR'],
            'master.parameters' => ['Manage parameters', 'Units, categories, reasons, shift templates'],
            'master.users' => ['Manage users', 'Staff accounts, PIN reset, unlock'],
            'costs.manage' => ['Manage operating costs', 'Monthly costs, shared ingredients, cost breakdown and profit'],
        ],
        'Settings' => [
            'settings.access' => ['Manage roles and access', 'This page'],
            'settings.outlet' => ['Outlet settings', 'Name, logo, address, hours, tax and service'],
            'settings.banner' => ['Banner', 'Carousel slides'],
            'settings.printer' => ['Printer and receipt', 'Printer connection, receipt layout, test print'],
            'settings.notifications' => ['Notification settings', 'Who gets which alert, limits'],
        ],
    ];

    private const DESCRIPTIONS = ['Owner' => 'Full access, cannot be changed', 'Kasir' => 'Cashier, also serves tables', 'Dapur' => 'Kitchen Display, deliveries, waste and stock counts'];

    private const KASIR = ['pos.order', 'pos.accept_qr', 'pos.mark_served', 'pos.void_before_kitchen', 'pos.discount', 'pos.shift', 'reports.orders', 'reports.dashboard', 'settings.printer'];

    private const DAPUR = ['kitchen.view', 'kitchen.update', 'stock.receive', 'stock.waste', 'stock.opname', 'stock.replace_shared'];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $keys = collect(self::PERMISSIONS)->flatMap(fn ($g) => array_keys($g));
        $keys->each(fn ($k) => Permission::findOrCreate($k, 'web'));

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Role::findOrCreate('Owner', 'web')->syncPermissions($keys->all());
        // Defaults only on first seed, so a re-seed never undoes edits made on the access page.
        foreach (['Kasir' => self::KASIR, 'Dapur' => self::DAPUR] as $name => $defaults) {
            $role = Role::findOrCreate($name, 'web');
            if ($role->wasRecentlyCreated) {
                $role->syncPermissions($defaults);
            }
        }
        foreach (self::DESCRIPTIONS as $name => $text) {
            Role::where('name', $name)->whereNull('description')->update(['description' => $text]);
        }
    }
}
