<?php

namespace App\Http\Controllers;

use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Services\Banner;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PromotionController extends Controller
{
    /** Discounts and Banner tabs: each is null for a user without its permission, who then never sees that tab. */
    public function index(Request $request): Response
    {
        [$canDiscounts, $canBanner] = [$request->user()->can('master.menu'), $request->user()->can('settings.banner')];
        abort_unless($canDiscounts || $canBanner, 403);

        return Inertia::render('promotions/index', [
            // The server clock decides which discounts are active today.
            'now' => now()->toIso8601String(),
            'discounts' => $canDiscounts ? MenuDiscountController::listing() : null,
            // What the discount form picks from. Archived items stay, so an old discount still names them.
            'catalog' => $canDiscounts ? MenuItem::orderBy('sort')->orderBy('name')->get()->map(fn (MenuItem $m) => $m->only('id', 'name', 'price', 'menu_category_id') + ['archived' => $m->archived_at !== null, 'cost' => null]) : [],
            'categories' => $canDiscounts ? MenuCategory::where('is_active', true)->orderBy('sort')->get(['id', 'name']) : [],
            'banner' => $canBanner ? Banner::forSettings() : null,
        ]);
    }
}
