<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tag names are unique by kind (the owner's decision of 2026-12-07, TAGKIND-7; coverage/tags.md
 * TAG-08): system and partition tags share one name space in their partition, and each member's
 * personal tags have their own, so another member's personal tag never blocks a name.
 *
 * tags.name_scope, generated from the row: '' for a system or partition tag (is_system or
 * is_public), the creator's id (created_by) for a personal one; unique(partition_id, name,
 * name_scope) replaces unique(name, partition_id). Generated, so no write path can leave it out of
 * step: VIRTUAL on SQLite (which cannot add a STORED column to a table), STORED on MySQL. Deleted
 * tags keep their slot, as they did, so a restore never meets a name taken since. Existing data
 * needs no change: the new index is weaker than the old one, which every row already met.
 *
 * tags_archive gets a plain nullable name_scope: the archive copies a deleted tag's row whole
 * (ArchiveService::moveToArchive(), SELECT *), and it has no index there.
 *
 * Idempotent. down() restores the partition-wide index, and refuses before changing anything when
 * two tags of one partition now share a name (the old index cannot hold them).
 *
 * The tables are named literally (not in a loop): Larastan reads the schema from the migrations.
 */
return new class extends Migration
{
    private const SCOPE = "CASE WHEN is_system = 1 OR is_public = 1 THEN '' ELSE created_by END";

    public function up(): void
    {
        if (! Schema::hasColumn('tags', 'name_scope')) {
            Schema::table('tags', function (Blueprint $table) {
                $column = $table->string('name_scope', 36);
                DB::getDriverName() === 'sqlite' ? $column->virtualAs(self::SCOPE) : $column->storedAs(self::SCOPE);
            });
        }
        if (! Schema::hasIndex('tags', 'tags_partition_id_name_name_scope_unique')) {
            Schema::table('tags', function (Blueprint $table) {
                $table->unique(['partition_id', 'name', 'name_scope'], 'tags_partition_id_name_name_scope_unique');
            });
        }
        if (Schema::hasIndex('tags', 'tags_name_partition_id_unique')) {
            Schema::table('tags', function (Blueprint $table) {
                $table->dropUnique('tags_name_partition_id_unique');
            });
        }
        if (Schema::hasTable('tags_archive') && ! Schema::hasColumn('tags_archive', 'name_scope')) {
            Schema::table('tags_archive', function (Blueprint $table) {
                $table->string('name_scope', 36)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('tags')) {
            return;
        }
        if (! Schema::hasIndex('tags', 'tags_name_partition_id_unique')) {
            $shared = DB::table('tags')->select('partition_id', 'name')
                ->groupBy('partition_id', 'name')->havingRaw('count(*) > 1')->limit(1)->first();
            if ($shared !== null) {
                throw new \RuntimeException('Cannot restore unique(name, partition_id) on tags: two tags of one partition share a name '
                    .'(each a different member\'s personal tag, or one personal and one partition-wide). Rename one first.');
            }
            Schema::table('tags', function (Blueprint $table) {
                $table->unique(['name', 'partition_id'], 'tags_name_partition_id_unique');
            });
        }
        if (Schema::hasIndex('tags', 'tags_partition_id_name_name_scope_unique')) {
            Schema::table('tags', function (Blueprint $table) {
                $table->dropUnique('tags_partition_id_name_name_scope_unique');
            });
        }
        if (Schema::hasColumn('tags', 'name_scope')) {
            Schema::table('tags', function (Blueprint $table) {
                $table->dropColumn('name_scope');
            });
        }
        if (Schema::hasTable('tags_archive') && Schema::hasColumn('tags_archive', 'name_scope')) {
            Schema::table('tags_archive', function (Blueprint $table) {
                $table->dropColumn('name_scope');
            });
        }
    }
};
