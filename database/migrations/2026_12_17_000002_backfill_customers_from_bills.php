<?php

use App\Services\Customers;
use Illuminate\Database\Migrations\Migration;

// Existing bills with a phone number become customers and are linked. Safe to re-run: already linked bills are skipped, a phone is created once.
return new class extends Migration
{
    public function up(): void
    {
        Customers::backfill();
    }

    public function down(): void {}
};
