<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sequences', function (Blueprint $table) {
            $table->string('key');
            $table->date('business_date');
            $table->unsignedInteger('value');
            $table->primary(['key', 'business_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sequences');
    }
};
