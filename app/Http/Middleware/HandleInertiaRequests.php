<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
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
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user() ? [
                    ...$request->user()->only('id', 'name', 'username'),
                    'role' => $request->user()->roles->first()?->name,
                    'permissions' => $request->user()->getAllPermissions()->pluck('name')->all(),
                ] : null,
            ],
            // Resolved theme (guest pages and the TV are forced light), so the client can sync the <html> class on every visit.
            'appearance' => fn () => View::shared('appearance', 'light'),
            'nav' => fn () => $request->user() ? $this->nav($request) : [],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * Sidebar tree: an item shows only when its route exists (later tasks add pages) and the user may open it.
     *
     * @return list<array<string, mixed>>
     */
    private function nav(Request $request): array
    {
        // [title, icon, route name, permission]; groups carry children.
        $tree = [
            ['Dashboard', 'dashboard', 'dashboard', null],
            ['POS', 'pos', [
                ['POS Menu', 'pos', 'pos.index', 'pos.order'],
                ['Menu List', 'menu', 'menu.index', 'master.menu'],
                ['Order TV Display', 'tv', 'queue.index', 'settings.outlet'],
                ['Kitchen Display', 'kitchen', 'kitchen.index', 'kitchen.view'],
            ]],
            ['Master Data', 'data', [
                ['Master Ingredients', 'ingredients', 'ingredients.index', 'master.ingredients'],
                ['Suppliers', 'suppliers', 'suppliers.index', 'master.suppliers'],
                ['Users', 'users', 'users.index', 'master.users'],
                ['Tables', 'tables', 'tables.index', 'master.tables'],
                ['User Access', 'access', 'access.index', 'settings.access'],
            ]],
            ['Stock', 'stock', [
                ['Goods Receipt', 'receipt', 'goods-receipts.index', 'stock.receive'],
                ['Stock History', 'history', 'stock.history', 'stock.history'],
            ]],
            ['Settings', 'settings', 'settings.index', null],
        ];
        $item = fn (array $i) => Route::has($i[2]) && (! $i[3] || collect($i[3])->contains(fn ($p) => $request->user()->can($p)))
            ? ['title' => $i[0], 'icon' => $i[1], 'href' => route($i[2], $i[2] === 'queue.index' && $request->user()->can('settings.outlet') ? ['token' => Setting::get('queue_display_token')] : [], absolute: false)] : null;

        return collect($tree)->map(fn ($n) => is_array($n[2])
            ? ['title' => $n[0], 'icon' => $n[1], 'children' => collect($n[2])->map($item)->filter()->values()->all()]
            : $item($n))
            ->filter(fn ($n) => $n && (! isset($n['children']) || $n['children']))->values()->all();
    }
}
