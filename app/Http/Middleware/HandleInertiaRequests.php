<?php

namespace App\Http\Middleware;

use App\Http\Controllers\NotificationController;
use App\Models\Setting;
use App\Services\AttendanceService;
use App\Services\Customers;
use App\Services\NotifyEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => Setting::get('app_name'),
            // Public identity only (guests see it too): never a Wi-Fi password or anything from the staff settings.
            'brand' => fn () => $this->brand(),
            'auth' => [
                'user' => $request->user() ? [
                    ...$request->user()->only('id', 'name', 'username'),
                    'avatar' => $request->user()->photoUrl(),
                    'role' => $request->user()->roles->first()?->name,
                    'permissions' => $request->user()->getAllPermissions()->pluck('name')->all(),
                ] : null,
            ],
            // Resolved theme (guest pages and the TV are forced light), so the client can sync the <html> class on every visit.
            'appearance' => fn () => View::shared('appearance', 'light'),
            // The signed-in user's own clock state for the sidebar row: one query.
            'attendance' => fn () => $request->user() ? AttendanceService::own($request->user()) : null,
            // Bell counts (one aggregate query, only when a page asks) and the popup/sound events this user receives.
            'notifications' => fn () => $request->user() ? [
                ...NotificationController::counts($request),
                'now' => now()->toIso8601String(),
                'receives' => collect(NotifyEvents::EVENTS)->filter(fn ($e, $k) => $e['how'] !== 'Bell' && NotifyEvents::receives($request->user(), $k))->keys()->values()->all(),
            ] : null,
            'nav' => fn () => $request->user() ? $this->nav($request) : [],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    private function brand(): array
    {
        $url = fn (?string $path) => $path ? Storage::disk('public')->url($path) : null;
        $wa = Setting::get('outlet_whatsapp');

        return [
            'outlet_name' => Setting::get('outlet_name'), 'short_name' => Setting::get('short_name'),
            'logo_url' => $url(Setting::get('logo_path')), 'mark_url' => $url(Setting::get('mark_path')),
            'whatsapp' => Customers::format($wa), 'whatsapp_url' => $wa ? "https://wa.me/$wa" : null,
        ];
    }

    /**
     * Sidebar tree: an item shows only when its route exists (later tasks add pages) and the user may open it.
     *
     * @return list<array<string, mixed>>
     */
    private function nav(Request $request): array
    {
        // [title, icon, route name, permission]; groups carry children. Titles and nesting follow the design's nav tree; group children show A–Z, POS Menu first. Only top-level items get an icon.
        $tree = [
            ['Dashboard', 'home', 'dashboard', null],
            ['POS', 'cart', [
                ['POS Menu', null, 'pos.index', 'pos.order'],
                ['Menu List', null, 'menu.index', ['master.menu', 'master.bundles']],
                ['Promotions', null, 'promotions.index', ['master.menu', 'settings.banner']],
                ['Order TV Display', null, 'queue.index', 'settings.outlet'],
                ['Kitchen Display', null, 'kitchen.index', 'kitchen.view'],
                ['Order History', null, 'orders.index', 'reports.orders'],
                ['Shift Logs', null, 'shifts.index', 'pos.shift'],
            ]],
            ['Reports', 'reports', [
                ['Sales Report', null, 'reports.sales', 'reports.sales'],
                ['Attendance', null, 'reports.attendance', 'staff.attendance'],
                ['Insights & Forecast', null, 'reports.insights', 'reports.insights'],
            ]],
            ['Master Data', 'data', [
                ['Master Ingredients', null, 'ingredients.index', 'master.ingredients'],
                ['Operating costs', null, 'costs.index', 'costs.manage'],
                ['Suppliers', null, 'suppliers.index', 'master.suppliers'],
                ['Users', null, 'users.index', 'master.users'],
                ['Customers', null, 'customers.index', 'master.customers'],
                ['Tables', null, 'tables.index', 'master.tables'],
                ['User Access (RBAC)', null, 'access.index', 'settings.access'],
                ['Parameters', null, 'parameters.index', 'master.parameters'],
                ['Stock', null, [
                    ['Goods Receipt', null, 'goods-receipts.index', 'stock.receive'],
                    ['Stock Opname', null, 'stock-opname.index', ['stock.opname', 'stock.opname_approve']],
                    ['Stock History', null, 'stock.history', 'stock.history'],
                ]],
            ]],
            ['Settings', 'settings', 'settings.index', null],
        ];
        $build = function (array $i) use (&$build, $request) {
            if (is_array($i[2])) {
                $children = collect($i[2])->map($build)->filter()->sortBy(fn ($c) => $c['title'] === 'POS Menu' ? '' : strtolower($c['title']))->values()->all();

                return $children ? ['title' => $i[0], 'icon' => $i[1], 'children' => $children] : null;
            }

            return Route::has($i[2]) && (! $i[3] || collect($i[3])->contains(fn ($p) => $request->user()->can($p)))
                ? ['title' => $i[0], 'icon' => $i[1], 'href' => route($i[2], $i[2] === 'queue.index' && $request->user()->can('settings.outlet') ? ['token' => Setting::get('queue_display_token')] : [], absolute: false)] : null;
        };

        return collect($tree)->map($build)->filter()->values()->all();
    }
}
