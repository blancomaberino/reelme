<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Models are chosen by an admin for everyone (ai_model_chains), not per user. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('preferred_analysis_model'));
    }

    /** Restores the column, not the choices it held. */
    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->string('preferred_analysis_model', 120)->nullable());
    }
};
