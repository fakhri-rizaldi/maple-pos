<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Laravel's database-notifications table plus what the bell needs. One row per recipient.
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->json('data'); // title, detail, tone, icon, action, popup_actions, sound, popup: never phone numbers or PINs
            $table->timestamp('read_at')->nullable();
            $table->string('event', 40); // key in NotifyEvents::EVENTS (kept even if the key is retired, so old rows still render)
            $table->string('subject', 80)->nullable(); // what the event is about ("opname:12"); Notify::done() closes by it
            $table->string('dedupe_key', 120)->nullable();
            $table->boolean('in_bell')->default(true); // false = sound/popup only, never listed
            $table->boolean('needs_action')->default(false); // true until Notify::done($subject)
            $table->timestamps();
            $table->index(['notifiable_id', 'created_at']);
            $table->index('subject');
            // Two processes cannot both insert the same event instance for one person (nulls never collide).
            $table->unique(['notifiable_type', 'notifiable_id', 'dedupe_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
