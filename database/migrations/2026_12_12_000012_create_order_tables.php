<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bills', function (Blueprint $table) {
            $table->id();
            $table->string('number')->unique();
            $table->enum('type', ['dine_in', 'takeaway']);
            $table->foreignId('table_id')->nullable()->constrained('tables')->restrictOnDelete();
            $table->string('guest_name');
            $table->string('guest_phone')->nullable();
            $table->enum('status', ['open', 'paid', 'cancelled'])->default('open');
            $table->date('business_date')->index();
            $table->string('pickup_number')->nullable();
            $table->boolean('is_new_table')->default(false);
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
        // One open bill per table: the backstop behind the table row lock in OrderService::place.
        DB::statement("create unique index bills_one_open_per_table on bills (table_id) where status = 'open'");

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained()->restrictOnDelete();
            $table->string('number')->unique();
            $table->enum('source', ['qr', 'cashier']);
            $table->enum('status', ['waiting', 'pending', 'cooking', 'ready', 'served', 'picked_up', 'rejected', 'voided'])->index();
            $table->uuid('idempotency_key')->nullable()->unique();
            $table->string('reject_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('accepted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('cooking_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();
        });

        Schema::create('order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('menu_item_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->smallInteger('qty');
            $table->unsignedInteger('unit_price');
            $table->jsonb('options'); // snapshot: [{group, choice, delta}]
            $table->jsonb('choice_ids');
            $table->string('note')->nullable();
            $table->enum('discount_type', ['percent', 'amount'])->nullable();
            $table->unsignedInteger('discount_value')->default(0);
            $table->unsignedInteger('discount_amount')->default(0);
            $table->unsignedBigInteger('payment_id')->nullable(); // FK added with payments (Task 15)
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('void_approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_lines');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('bills');
    }
};
