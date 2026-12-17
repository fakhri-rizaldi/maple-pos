<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banner_slides', function (Blueprint $table) {
            $table->id();
            $table->string('builtin', 40)->nullable(); // one of the graphics shipped in public/images/banners, or...
            $table->string('image_path')->nullable(); // ...an uploaded file on the public disk
            $table->string('title', 60);
            $table->string('text', 150)->nullable();
            $table->string('button_label', 40)->nullable();
            $table->string('target_type', 10)->default('none'); // pos | category | bundles | none; never a URL
            $table->unsignedBigInteger('target_id')->nullable();
            $table->date('starts_on')->nullable(); // both empty = always; both ends are whole days, included
            $table->date('ends_on')->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banner_slides');
    }
};
