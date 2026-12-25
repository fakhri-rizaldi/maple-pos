<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Operating costs become monthly: categories with a kind, salary per employee, depreciation, and per-month amounts for variable costs. */
return new class extends Migration
{
    /** old category string => [category name, kind]. */
    private const CATEGORIES = [
        'rent' => ['Rent', 'fixed'],
        'wages' => ['Salary', 'salary'],
        'electricity' => ['Electricity', 'variable'],
        'gas' => ['Gas', 'variable'],
        'other' => ['Other', 'fixed'],
    ];

    public function up(): void
    {
        Schema::create('operating_cost_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->enum('kind', ['fixed', 'variable', 'salary', 'depreciation']);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });
        Schema::table('operating_costs', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->constrained('operating_cost_categories')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // the staff member a salary row is for
            $table->string('role_label', 40)->nullable(); // job title of someone without a POS account
            $table->unsignedBigInteger('asset_value')->nullable();
            $table->unsignedSmallInteger('life_months')->nullable();
        });
        Schema::create('operating_cost_months', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operating_cost_id')->constrained()->cascadeOnDelete();
            $table->date('month'); // first day
            $table->unsignedBigInteger('amount');
            $table->timestamps();
            $table->unique(['operating_cost_id', 'month']);
        });

        $ids = [];
        foreach (array_keys(self::CATEGORIES) as $sort => $old) {
            [$name, $kind] = self::CATEGORIES[$old];
            $ids[$old] = DB::table('operating_cost_categories')->insertGetId(['name' => $name, 'kind' => $kind, 'sort' => $sort, 'created_at' => now(), 'updated_at' => now()]);
        }

        $thisMonth = today()->startOfMonth()->toDateString();
        foreach (DB::table('operating_costs')->get() as $cost) {
            $old = isset($ids[$cost->category]) ? $cost->category : 'other';
            DB::table('operating_costs')->where('id', $cost->id)->update(['category_id' => $ids[$old]] + ($old === 'wages' ? ['name' => 'Wages (all staff)'] : []));
            if (self::CATEGORIES[$old][1] !== 'variable') {
                continue;
            }
            // The entry at the first month carries forward, so past periods keep their figure; this month gets its own entry while the cost still runs.
            $months = [substr($cost->active_from, 0, 7).'-01'];
            if ($months[0] < $thisMonth && ($cost->active_until === null || $cost->active_until >= $thisMonth)) {
                $months[] = $thisMonth;
            }
            foreach ($months as $month) {
                DB::table('operating_cost_months')->insert(['operating_cost_id' => $cost->id, 'month' => $month, 'amount' => $cost->monthly_amount, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        Schema::table('operating_costs', function (Blueprint $table) {
            $table->unsignedBigInteger('category_id')->nullable(false)->change();
            $table->dropColumn('category');
        });
    }

    /** Back to the five old category strings; month history, salary and asset details are lost. */
    public function down(): void
    {
        Schema::table('operating_costs', fn (Blueprint $table) => $table->string('category')->default('other'));
        foreach (DB::table('operating_costs as c')->join('operating_cost_categories as k', 'k.id', '=', 'c.category_id')->get(['c.id', 'k.name', 'k.kind']) as $row) {
            $old = $row->kind === 'salary' ? 'wages' : mb_strtolower($row->name);
            DB::table('operating_costs')->where('id', $row->id)->update(['category' => isset(self::CATEGORIES[$old]) ? $old : 'other']);
        }
        Schema::dropIfExists('operating_cost_months');
        Schema::table('operating_costs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn(['role_label', 'asset_value', 'life_months']);
        });
        Schema::dropIfExists('operating_cost_categories');
    }
};
