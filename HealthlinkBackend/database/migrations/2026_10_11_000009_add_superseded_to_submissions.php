<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    // A BHW correcting a returned/rejected batch may resubmit it (status goes
    // back to 'submitted') or, if the batch is built again through another path,
    // a NEW submission is created covering the same records. Without this the
    // superseded row lingers in the queue and the same household shows up twice.
    // Marking rather than deleting keeps the audit trail intact (§13).
    public function up(): void {
        Schema::table('submissions', function (Blueprint $table) {
            $table->timestamp('superseded_at')->nullable()->after('current_stage');
            $table->unsignedBigInteger('superseded_by_id')->nullable()->after('superseded_at');
            $table->foreign('superseded_by_id')->references('id')->on('submissions')->nullOnDelete();
            $table->index('superseded_at');
        });
    }

    public function down(): void {
        Schema::table('submissions', function (Blueprint $table) {
            $table->dropForeign(['superseded_by_id']);
            $table->dropIndex(['superseded_at']);
            $table->dropColumn(['superseded_at', 'superseded_by_id']);
        });
    }
};
