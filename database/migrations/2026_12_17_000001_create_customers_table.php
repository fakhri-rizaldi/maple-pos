<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A customer exists only for a guest who gave a phone number (normalised, digits only, 62...). Bills point at it; guests without a phone are not linked.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone', 20)->nullable()->unique(); // null once personal data is removed
            $table->text('note')->nullable();
            $table->timestamp('first_seen_at')->index();
            $table->timestamp('anonymised_at')->nullable();
            $table->timestamps();
        });
        Schema::table('bills', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->constrained('customers')->restrictOnDelete()->index();
        });
    }

    public function down(): void
    {
        Schema::table('bills', fn (Blueprint $table) => $table->dropConstrainedForeignId('customer_id'));
        Schema::dropIfExists('customers');
    }
};
