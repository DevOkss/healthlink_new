<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // One head per family (not per household).
        Schema::table('families', function (Blueprint $table) {
            $table->foreignId('head_member_id')->nullable()->after('cluster_id')->constrained('members')->nullOnDelete();
        });

        // Carry over: first household head found becomes the family head.
        $families = DB::table('families')->whereNull('head_member_id')->get(['id']);
        foreach ($families as $fam) {
            $headId = DB::table('households')
                ->where('family_id', $fam->id)
                ->whereNotNull('head_member_id')
                ->orderBy('id')
                ->value('head_member_id');
            if ($headId) {
                DB::table('families')->where('id', $fam->id)->update(['head_member_id' => $headId]);
            }
        }

        Schema::table('households', function (Blueprint $table) {
            $table->dropForeign(['head_member_id']);
            $table->dropColumn('head_member_id');
        });
    }

    public function down(): void
    {
        Schema::table('households', function (Blueprint $table) {
            $table->unsignedBigInteger('head_member_id')->nullable();
            $table->foreign('head_member_id')->references('id')->on('members')->nullOnDelete();
        });
        Schema::table('families', function (Blueprint $table) {
            $table->dropConstrainedForeignId('head_member_id');
        });
    }
};
