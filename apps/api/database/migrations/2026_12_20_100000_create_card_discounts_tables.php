<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card discounts read from Divicuenta, and the places each one applies at.
 *
 * Both tables are derived: `reelmap:discounts:sync` fills them from the list and
 * can rebuild them at any time, so nothing here is backfilled by the migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_discounts', function (Blueprint $table): void {
            $table->id();
            // Divicuenta's own id. The sync upserts on it, so a discount that is
            // still in the list keeps its row, and with it its places.
            $table->uuid('external_id')->unique();
            $table->string('issuer', 32);
            $table->string('card', 64);
            $table->string('merchant', 160);
            $table->text('terms');
            $table->smallInteger('percent')->nullable();
            // Whether `percent` is the best of several rates rather than everyone's.
            $table->boolean('up_to')->default(false);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->jsonb('departments');
            $table->jsonb('points');
            // The list knows of more shops than it has points for.
            $table->boolean('points_incomplete')->default(false);
            $table->timestamps();
        });

        DB::statement(
            'ALTER TABLE card_discounts ADD CONSTRAINT card_discounts_percent_check '
            .'CHECK (percent IS NULL OR percent BETWEEN 1 AND 100)'
        );

        Schema::create('place_card_discount', function (Blueprint $table): void {
            $table->foreignId('place_id')->constrained('places')->cascadeOnDelete();
            $table->foreignId('card_discount_id')->constrained('card_discounts')->cascadeOnDelete();
            $table->primary(['place_id', 'card_discount_id']);
            $table->index('card_discount_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('place_card_discount');
        Schema::dropIfExists('card_discounts');
    }
};
