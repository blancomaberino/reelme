<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The model order an admin sets on /admin/ai-models. Append-only: the newest row
 * of the active driver is in force, so every rotation keeps who and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_model_chains', function (Blueprint $table) {
            $table->id();
            $table->string('driver', 32); // ai.remote_driver the ids belong to
            $table->jsonb('steps')->nullable(); // null = back to the .env order
            $table->foreignId('set_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at');

            $table->index(['driver', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_model_chains');
    }
};
