<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Indexes for what reads `place_sources` other than by place (T-184).
 *
 * - `share_id`, `analysis_run_id`: foreign keys with no index. Deleting a share
 *   scanned this whole table once per share and once per analysis run.
 * - The partial one holds only the few rows whose video mentioned a discount, so
 *   the card filter does not unpack every snapshot. Its condition is spelled out
 *   here because a migration is history; the query's copy is
 *   `Place::HAS_DISCOUNTS`, and a plan test fails if the two stop matching.
 *
 * One table per migration: workers are still writing while a deploy migrates, and
 * a transaction that locks `place_sources` and then `shares` can deadlock with a
 * job that writes them in the other order. The lock is a plain CREATE INDEX's, as
 * {@see 2026_09_07_100000_index_places_created_at_id} explains,
 * and is held longer than usual: the partial index reads every snapshot once.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX place_sources_share_id_index ON place_sources (share_id)');
        DB::statement('CREATE INDEX place_sources_analysis_run_id_index ON place_sources (analysis_run_id)');
        DB::statement(<<<'SQL'
            CREATE INDEX place_sources_with_discounts_index ON place_sources (place_id)
            WHERE jsonb_typeof(extraction_snapshot_json->'discounts') = 'array'
              AND extraction_snapshot_json->'discounts' <> '[]'::jsonb
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX place_sources_with_discounts_index');
        DB::statement('DROP INDEX place_sources_analysis_run_id_index');
        DB::statement('DROP INDEX place_sources_share_id_index');
    }
};
