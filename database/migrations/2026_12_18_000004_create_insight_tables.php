<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('insight_runs', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 10); // weekly | manual
            $table->string('status', 10); // running | success | failed
            $table->date('business_date'); // the day it ran on; its forecasts start the day after
            $table->jsonb('params'); // the parameters this run used
            $table->jsonb('result')->nullable(); // history, accuracy, heatmap and staffing (App\Services\Insights\Run)
            $table->string('text_source', 10)->nullable(); // gemini | template
            $table->text('error')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->index(['status', 'id']);
        });
        // One run at a time: the backstop behind the unique job.
        DB::statement("create unique index insight_runs_one_running on insight_runs ((1)) where status = 'running'");

        Schema::create('insight_forecasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('insight_runs')->cascadeOnDelete();
            $table->date('date');
            $table->string('metric', 10); // sales (rupiah) | orders | portions (per menu item)
            $table->foreignId('menu_item_id')->nullable()->constrained()->cascadeOnDelete();
            $table->decimal('value', 14, 2);
            $table->decimal('low', 14, 2);
            $table->decimal('high', 14, 2);
            $table->index(['date', 'metric']);
            $table->index(['run_id', 'metric', 'date']);
        });

        Schema::create('insight_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('insight_runs')->cascadeOnDelete();
            $table->unsignedSmallInteger('sort');
            $table->string('type', 12); // opportunity | warning | risk | info
            $table->bigInteger('score'); // estimated impact, rupiah a week
            $table->string('confidence', 6); // high | medium | low
            $table->jsonb('payload');
            $table->string('title');
            $table->text('body');
            $table->string('source', 10); // gemini | template
            $table->unique(['run_id', 'sort']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('insight_cards');
        Schema::dropIfExists('insight_forecasts');
        Schema::dropIfExists('insight_runs');
    }
};
