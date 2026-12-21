<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Groups: a place list several people share. The OWNER stays
 * `place_lists.user_id` and never has a `place_list_members` row, so "who owns
 * this" keeps exactly one answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('place_lists', function (Blueprint $table): void {
            $table->boolean('is_group')->default(false);
            $table->string('invite_token', 64)->nullable()->unique();
            $table->timestampTz('invite_expires_at')->nullable();
        });

        // A group is private to its members; the public read knows nothing about
        // membership, so the two flags must never be on together.
        DB::statement(
            'ALTER TABLE place_lists ADD CONSTRAINT place_lists_group_not_public_check '
            .'CHECK (NOT (is_group AND is_public))'
        );

        Schema::create('place_list_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('place_list_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['place_list_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::table('place_list_items', function (Blueprint $table): void {
            $table->foreignId('added_by_user_id')->nullable()->constrained('users')->nullOnDelete();
        });

        // Erasing an account looks these up. Partial: a personal list's are all null.
        DB::statement(
            'CREATE INDEX place_list_items_added_by_user_id_index ON place_list_items (added_by_user_id) '
            .'WHERE added_by_user_id IS NOT NULL'
        );
    }

    public function down(): void
    {
        // Without `is_group` a group is indistinguishable from a personal list,
        // and its owner's own map would absorb everybody else's pins and notes.
        //
        // Not undone: `place_merges` snapshots taken meanwhile name
        // `added_by_user_id`, so undoing such a merge after this fails and leaves
        // the merge in place.
        DB::table('place_lists')->where('is_group', true)->delete();

        Schema::table('place_list_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('added_by_user_id');
        });

        Schema::dropIfExists('place_list_members');

        DB::statement('ALTER TABLE place_lists DROP CONSTRAINT IF EXISTS place_lists_group_not_public_check');

        Schema::table('place_lists', function (Blueprint $table): void {
            $table->dropUnique(['invite_token']);
            $table->dropColumn(['is_group', 'invite_token', 'invite_expires_at']);
        });
    }
};
