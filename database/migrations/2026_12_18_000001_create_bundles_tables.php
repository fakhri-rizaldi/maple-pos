<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bundles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('description')->nullable();
            $table->string('photo_path')->nullable();
            $table->unsignedInteger('price');
            $table->jsonb('days'); // ISO weekdays 1-7
            $table->time('starts_at')->nullable(); // both null = all day; ends_at <= starts_at runs past midnight
            $table->time('ends_at')->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->boolean('show_pos')->default(true);
            $table->boolean('show_qr')->default(true);
            $table->boolean('show_banner')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('bundle_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bundle_id')->constrained()->cascadeOnDelete();
            $table->foreignId('menu_item_id')->constrained()->restrictOnDelete();
            $table->smallInteger('qty');
        });

        Schema::create('bundle_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bundle_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->smallInteger('pick');
            $table->smallInteger('sort')->default(0);
        });

        Schema::create('bundle_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bundle_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('menu_item_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('upcharge')->default(0);
            $table->smallInteger('sort')->default(0);
        });

        Schema::table('order_lines', function (Blueprint $table) {
            $table->foreignId('bundle_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('bundle_name')->nullable();
            $table->uuid('bundle_group')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('order_lines', fn (Blueprint $t) => $t->dropConstrainedForeignId('bundle_id'));
        Schema::table('order_lines', fn (Blueprint $t) => $t->dropColumn(['bundle_name', 'bundle_group']));
        foreach (['bundle_options', 'bundle_groups', 'bundle_items', 'bundles'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
