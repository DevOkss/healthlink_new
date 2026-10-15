<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Headship moves onto the member row: one is_head flag per family.
        // Flipping heads = clear all flags, set the new one — the old head
        // is automatically unmarked, and relationship stays free text.
        Schema::table('members', function (Blueprint $table) {
            $table->boolean('is_head')->default(false);
        });

        // Backfill from the old families.head_member_id pointer (portable: MySQL + SQLite)
        DB::statement('UPDATE members SET is_head = 1 WHERE id IN (SELECT head_member_id FROM families WHERE head_member_id IS NOT NULL)');

        Schema::table('families', function (Blueprint $table) {
            $table->dropForeign(['head_member_id']);
            $table->dropColumn('head_member_id');
        });
    }

    public function down(): void
    {
        Schema::table('families', function (Blueprint $table) {
            $table->foreignId('head_member_id')->nullable()->after('cluster_id')->constrained('members')->nullOnDelete();
        });
        DB::statement('UPDATE families SET head_member_id = (SELECT m.id FROM members m JOIN households h ON h.id = m.household_id WHERE h.family_id = families.id AND m.is_head = 1 ORDER BY m.id LIMIT 1)');
        Schema::table('members', function (Blueprint $table) {
            $table->dropColumn('is_head');
        });
    }
};
