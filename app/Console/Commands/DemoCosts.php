<?php

namespace App\Console\Commands;

use App\Models\GoodsReceipt;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\OperatingCost;
use App\Models\OperatingCostCategory;
use App\Models\SharedReplacement;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\BusinessDay;
use App\Services\Numbers;
use App\Services\SharedCosts;
use App\Services\StockLedger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DemoCosts extends Command
{
    protected $signature = 'maple:demo-costs';

    protected $description = 'Demo operating costs: frying oil shared by cycle for the chicken and fries menus (5 L every 3 days), and monthly fixed costs; what exists is left alone';

    private const OIL = 'Minyak goreng';

    private const BATCH_ML = 5000; // the SOP: one 5 L fryer fill

    /** Menu names that use the fryer, matched case-insensitively. */
    private const FRIED = ['ayam', 'chicken', 'kentang', 'fries'];

    /** Days back of each past oil change (one every 3 days), the last one is the cycle still running. */
    private const CHANGES = [12, 9, 6, 3];

    /** name => [category name, kind, monthly rupiah]. Sample amounts. */
    private const COSTS = [
        'Sewa tempat' => ['Rent', 'fixed', 8_000_000],
        'Gaji karyawan' => ['Salary', 'salary', 14_000_000],
        'Listrik' => ['Electricity', 'variable', 2_500_000],
        'Gas LPG' => ['Gas', 'variable', 1_200_000],
        'Air & internet' => ['Other', 'fixed', 800_000],
    ];

    public function handle(): int
    {
        $oil = Ingredient::whereRaw('lower(name) = ?', [mb_strtolower(self::OIL)])->first();
        $owner = User::role('Owner')->where('is_active', true)->orderBy('id')->first();
        if (! $oil || ! $owner) {
            $this->error('Needs an Owner and the ingredient "'.self::OIL.'": run php artisan maple:demo-ingredients first.');

            return self::FAILURE;
        }
        $fried = MenuItem::whereNull('archived_at')
            ->where(fn ($q) => collect(self::FRIED)->each(fn ($w) => $q->orWhereRaw('lower(name) like ?', ["%{$w}%"])))->get();
        if ($fried->isEmpty()) {
            $this->error('No menu item with ayam, chicken, kentang or fries in its name.');

            return self::FAILURE;
        }
        $changes = SharedReplacement::where('ingredient_id', $oil->id)->exists() ? [] : self::CHANGES;
        $costs = array_diff_key(self::COSTS, OperatingCost::pluck('name')->flip()->all());

        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'this site';
        $this->line(self::OIL.' becomes shared (5 L per change) for: '.$fried->pluck('name')->implode(', ').'.');
        $this->line($changes ? count($changes).' past oil changes, one every 3 days, plus 10 pouches of oil received.' : 'Oil changes exist already: none added.');
        $this->line($costs ? 'Monthly costs: '.implode(', ', array_keys($costs)).'.' : 'Monthly costs exist already: none added.');
        if (trim((string) $this->ask("Type {$host} to add them")) !== $host) {
            $this->error('Cancelled, nothing changed.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($oil, $owner, $fried, $changes, $costs) {
            $oil->forceFill(['shared_batch_qty' => self::BATCH_ML])->save();
            $oil->sharedMenuItems()->syncWithoutDetaching($fried->pluck('id'));

            if ($changes) {
                // Enough oil for the changes, received the way staff record it.
                $pouch = $oil->purchaseUnits()->firstOrCreate(['name' => 'Pouch'], ['contains_qty' => 2000]);
                $gr = GoodsReceipt::create(['number' => sprintf('GR-%04d', Numbers::next('goods_receipt', '2000-01-01')), 'supplier_id' => $oil->supplier_id, 'received_on' => BusinessDay::date()->subDays(13)->toDateString(), 'user_id' => $owner->id]);
                $gr->lines()->create(['ingredient_id' => $oil->id, 'purchase_unit_id' => $pouch->id, 'qty' => 10, 'price' => 38000, 'line_total' => 380000, 'base_qty' => 10 * $pouch->contains_qty]);
                $gr->forceFill(['total' => 380000])->save();
                StockLedger::receive($gr);

                foreach ($changes as $daysBack) {
                    $at = now()->subDays($daysBack)->setTime(21, 30);
                    $r = SharedCosts::replace($oil->fresh(), $owner);
                    $r->update(['replaced_at' => $at]);
                    StockMovement::whereKey($r->stock_movement_id)->update(['created_at' => $at]);
                }
            }

            $from = now()->subMonthsNoOverflow(2)->startOfMonth()->toDateString();
            foreach ($costs as $name => [$category, $kind, $amount]) {
                $category = OperatingCostCategory::firstOrCreate(['name' => $category, 'kind' => $kind]);
                $cost = OperatingCost::create(['name' => $name, 'category_id' => $category->id, 'monthly_amount' => $amount, 'active_from' => $from]);
                $kind === 'variable' && $cost->months()->create(['month' => $from, 'amount' => $amount]);
            }
        });
        $this->info('Done. See Master Data → Operating costs, the menu sheet (Recipe → Cost) and Insights → Monthly profit. Cycles get portions from past sales (php artisan maple:demo-history).');

        return self::SUCCESS;
    }
}
