<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Created with the shift (expected cash reads it); Task 15 adds the Payment model and PaymentService on top. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('shift_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_method_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->integer('subtotal');
            $table->enum('bill_discount_type', ['percent', 'amount'])->nullable();
            $table->integer('bill_discount_value')->default(0);
            $table->integer('bill_discount_amount')->default(0);
            $table->integer('tax')->default(0);
            $table->integer('service')->default(0);
            $table->integer('rounding')->default(0);
            $table->integer('total');
            $table->integer('received');
            $table->integer('change')->default(0);
            $table->timestamp('refunded_at')->nullable();
            // The shift open (and locked) when the refund was paid out: its drawer loses the cash.
            $table->foreignId('refund_shift_id')->nullable()->constrained('shifts')->restrictOnDelete();
            $table->foreignId('refunded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('refund_approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('refund_reason')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
