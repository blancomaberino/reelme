<?php

use App\Enums\AnalysisEngine;
use App\Models\AnalysisRun;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
| A fresh database builds the engine CHECK from the enum's cases, so it admits
| `anthropic` without the widening migration. An existing database (dev, prod)
| still carries the old two-value CHECK: put that back, and prove the migration
| is what lets a Claude run be booked.
*/

it('widens an existing two-value engine CHECK so a Claude run can be booked', function () {
    DB::statement('ALTER TABLE analysis_runs DROP CONSTRAINT analysis_runs_engine_check');
    DB::statement("ALTER TABLE analysis_runs ADD CONSTRAINT analysis_runs_engine_check CHECK (engine IN ('local','openrouter'))");

    $book = fn () => AnalysisRun::factory()->create(['engine' => AnalysisEngine::Anthropic]);

    // Before: the pre-Claude CHECK rejects the row (savepoint keeps the test
    // transaction usable after the failed insert).
    expect(fn () => DB::transaction($book))->toThrow(QueryException::class);

    $migration = require base_path('database/migrations/2026_12_21_100000_add_anthropic_to_analysis_runs_engine_check.php');
    $migration->up();

    expect($book()->engine)->toBe(AnalysisEngine::Anthropic);

    // Still a CHECK, not a free-text column.
    expect(fn () => DB::transaction(fn () => DB::table('analysis_runs')->where('id', AnalysisRun::max('id'))->update(['engine' => 'gpt'])))
        ->toThrow(QueryException::class);

    // Rolling back over booked Claude runs refuses, and leaves the wide CHECK in place.
    expect(fn () => DB::transaction(fn () => $migration->down()))->toThrow(QueryException::class);
    expect($book()->engine)->toBe(AnalysisEngine::Anthropic);
});
