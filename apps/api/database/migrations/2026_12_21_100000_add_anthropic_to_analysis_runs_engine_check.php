<?php

use App\Enums\AnalysisEngine;
use App\Support\Database\Constraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Widen the analysis_runs.engine CHECK to admit `anthropic`: Claude is now the
 * hosted extraction engine, and every attempt is booked as a run row.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE analysis_runs DROP CONSTRAINT analysis_runs_engine_check');
        // Rebuilds the CHECK from the enum's cases (now including Anthropic).
        Constraints::enumCheck('analysis_runs', 'engine', AnalysisEngine::class);
    }

    public function down(): void
    {
        // Runs already booked against Claude cannot satisfy the old CHECK; the
        // rollback refuses rather than silently rewriting spend history.
        DB::statement('ALTER TABLE analysis_runs DROP CONSTRAINT analysis_runs_engine_check');
        DB::statement("ALTER TABLE analysis_runs ADD CONSTRAINT analysis_runs_engine_check CHECK (engine IN ('local','openrouter'))");
    }
};
