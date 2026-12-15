<?php

use App\Models\ParameterValue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->date('due_on')->nullable()->after('received_on');
            $table->timestamp('paid_at')->nullable()->after('posted_at');
            $table->foreignId('paid_by')->nullable()->after('paid_at')->constrained('users')->nullOnDelete();
            $table->index(['status', 'paid_at', 'due_on']);
        });

        $this->backfill();
    }

    /** Callable on its own so a test can run it against old-shaped data. */
    public function backfill(): void
    {
        // Term days are stored on the term, read once from its name here.
        ParameterValue::where('group', 'payment_term')->get()->each(fn (ParameterValue $t) => $t->update(['meta' => ['days' => ParameterValue::termDays($t->name)]]));

        // Posted receipts get the due date their supplier's term gives today; the stored snapshot takes over from here.
        DB::statement("
            update goods_receipts g set due_on = g.received_on + coalesce((
                select (p.meta->>'days')::int from suppliers s join parameter_values p on p.\"group\" = 'payment_term' and p.name = s.payment_terms where s.id = g.supplier_id
            ), 0)
            where g.status = 'posted'");

        // Purchases made before payment tracking are history, not debt: only receipts posted after deploy are tracked.
        DB::table('goods_receipts')->where('status', 'posted')->whereNull('paid_at')->update(['paid_at' => DB::raw('posted_at')]);
    }

    public function down(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->dropIndex(['status', 'paid_at', 'due_on']);
            $table->dropConstrainedForeignId('paid_by');
            $table->dropColumn(['due_on', 'paid_at']);
        });
    }
};
