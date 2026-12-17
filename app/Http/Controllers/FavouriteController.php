<?php

namespace App\Http\Controllers;

use App\Models\MenuItem;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** A cashier's own favourites; never someone else's. Idempotent: PUT adds, DELETE removes. */
class FavouriteController extends Controller
{
    public function add(Request $request, MenuItem $menuItem): Response
    {
        DB::table('menu_favourites')->insertOrIgnore(['user_id' => $request->user()->id, 'menu_item_id' => $menuItem->id]);

        return response()->noContent();
    }

    public function remove(Request $request, MenuItem $menuItem): Response
    {
        DB::table('menu_favourites')->where('user_id', $request->user()->id)->where('menu_item_id', $menuItem->id)->delete();

        return response()->noContent();
    }
}
