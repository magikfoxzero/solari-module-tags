<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A tag's usage_count is counted when read (the owner's answer W4-13, 2026-12-05:
 * Tag::getUsageCountAttribute(), its live tagged_with links), so the stored column goes, from the
 * archive too (a restore copies an archived row's columns back into tags). Nothing kept the column
 * up to date: every tag showed 0 uses (coverage/tags.md TAG-03).
 *
 * The tables are named literally (not in a loop): Larastan reads the schema from the migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('tags', 'usage_count')) {
            Schema::table('tags', function (Blueprint $table) {
                $table->dropColumn('usage_count');
            });
        }
        if (Schema::hasColumn('tags_archive', 'usage_count')) {
            Schema::table('tags_archive', function (Blueprint $table) {
                $table->dropColumn('usage_count');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('tags') && ! Schema::hasColumn('tags', 'usage_count')) {
            Schema::table('tags', function (Blueprint $table) {
                $table->unsignedInteger('usage_count')->default(0)->after('is_system');
            });
        }
        if (Schema::hasTable('tags_archive') && ! Schema::hasColumn('tags_archive', 'usage_count')) {
            Schema::table('tags_archive', function (Blueprint $table) {
                $table->unsignedInteger('usage_count')->default(0)->after('is_system');
            });
        }
    }
};
