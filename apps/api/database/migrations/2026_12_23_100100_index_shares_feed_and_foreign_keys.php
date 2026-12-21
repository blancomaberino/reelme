<?php

use App\Services\Feed\PublishedShareFeed;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Indexes for the feed's order and for two foreign keys that had none (T-184).
 *
 * The feed ({@see PublishedShareFeed}) sorted every published share to show 25.
 * The partial index is that order over exactly the rows it can show. The other two
 * leave out the shares still in the pipeline, which rewrite the row at every step.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE INDEX shares_feed_index ON shares (published_at, id)
            WHERE status = 'published' AND published_place_source_id IS NOT NULL
            SQL);
        DB::statement('CREATE INDEX shares_analysis_run_id_index ON shares (analysis_run_id) WHERE analysis_run_id IS NOT NULL');
        DB::statement('CREATE INDEX shares_published_place_source_id_index ON shares (published_place_source_id) WHERE published_place_source_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX shares_published_place_source_id_index');
        DB::statement('DROP INDEX shares_analysis_run_id_index');
        DB::statement('DROP INDEX shares_feed_index');
    }
};
