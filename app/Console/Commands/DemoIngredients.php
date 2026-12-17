<?php

namespace App\Console\Commands;

use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\ParameterValue;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Services\BusinessDay;
use App\Services\Numbers;
use App\Services\StockLedger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DemoIngredients extends Command
{
    protected $signature = 'maple:demo-ingredients';

    protected $description = 'Add common kitchen seasonings (salt, MSG, stock powder...) with opening stock, for a demo; names that exist are left alone';

    private const CATEGORY = 'Bumbu';

    private const SUPPLIER = 'Toko Bumbu Dapur';

    /** name => [base unit, min stock, purchase unit, base units in it, packs bought, price per pack]. Sample prices. */
    private const ITEMS = [
        'Garam' => ['g', 500, 'Pack', 500, 6, 6000],
        'Micin (MSG)' => ['g', 250, 'Pack', 250, 5, 13000],
        'Kaldu ayam bubuk' => ['g', 500, 'Pack', 250, 8, 14000],
        'Kaldu sapi bubuk' => ['g', 500, 'Pack', 250, 6, 15000],
        'Kaldu jamur' => ['g', 200, 'Pack', 100, 8, 18000],
        'Gula pasir' => ['g', 2000, 'Pack', 1000, 8, 18000],
        'Lada bubuk' => ['g', 200, 'Pack', 100, 6, 22000],
        'Bawang putih bubuk' => ['g', 200, 'Pack', 100, 6, 16000],
        'Cabai bubuk' => ['g', 200, 'Pack', 100, 6, 17000],
        'Oregano' => ['g', 50, 'Pack', 50, 5, 20000],
        'Tepung terigu' => ['g', 3000, 'Pack', 1000, 12, 13000],
        'Tepung maizena' => ['g', 500, 'Pack', 250, 6, 10000],
        'Kecap manis' => ['ml', 1000, 'Bottle', 550, 6, 26000],
        'Kecap asin' => ['ml', 500, 'Bottle', 600, 4, 19000],
        'Saus sambal' => ['ml', 1000, 'Bottle', 1000, 5, 30000],
        'Saus tomat' => ['ml', 1000, 'Bottle', 1000, 5, 28000],
        'Minyak goreng' => ['ml', 4000, 'Pouch', 2000, 8, 38000],
    ];

    public function handle(): int
    {
        $known = Ingredient::pluck('name')->map(fn ($n) => mb_strtolower(trim($n)))->all();
        $new = array_filter(self::ITEMS, fn ($name) => ! in_array(mb_strtolower($name), $known, true), ARRAY_FILTER_USE_KEY);
        if ($new === []) {
            $this->info('Nothing to add: all of them exist already.');

            return self::SUCCESS;
        }
        $owner = User::role('Owner')->where('is_active', true)->orderBy('id')->first();
        $units = Unit::where('is_base', true)->pluck('id', 'symbol');
        if (! $owner || ! isset($units['g'], $units['ml'])) {
            $this->error('Needs an Owner and the base units g and ml.');

            return self::FAILURE;
        }
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'this site';
        $this->line(count($new).' ingredients, the supplier "'.self::SUPPLIER.'" and one goods receipt with their opening stock: '.implode(', ', array_keys($new)).'.');
        if (trim((string) $this->ask("Type {$host} to add them")) !== $host) {
            $this->error('Cancelled, nothing changed.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($new, $owner, $units) {
            ParameterValue::ensure('ingredient_category', self::CATEGORY);
            $supplier = Supplier::firstOrCreate(['name' => self::SUPPLIER], ['lead_time_days' => 1]);
            // A posted receipt, as staff would record it: the ledger and the average cost are real.
            $gr = GoodsReceipt::create(['number' => sprintf('GR-%04d', Numbers::next('goods_receipt', '2000-01-01')), 'supplier_id' => $supplier->id, 'received_on' => BusinessDay::date()->toDateString(), 'user_id' => $owner->id]);
            foreach ($new as $name => [$unit, $min, $pack, $contains, $qty, $price]) {
                $i = Ingredient::create(['name' => $name, 'category' => self::CATEGORY, 'base_unit_id' => $units[$unit], 'min_stock' => $min, 'supplier_id' => $supplier->id]);
                $p = $i->purchaseUnits()->create(['name' => $pack, 'contains_qty' => $contains]);
                $gr->lines()->create(['ingredient_id' => $i->id, 'purchase_unit_id' => $p->id, 'qty' => $qty, 'price' => $price, 'line_total' => $qty * $price, 'base_qty' => $qty * $contains]);
            }
            $gr->forceFill(['total' => $gr->lines()->sum('line_total')])->save();
            StockLedger::receive($gr);
        });
        $this->info('Done: '.count($new).' ingredients added. Put them in recipes (Menu List) to have sales use them.');

        return self::SUCCESS;
    }
}
