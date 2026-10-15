<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    // 'Completed' meant "the workflow finished", which lumped a rejection in
    // with a PHN receipt — a rejected batch is not completed, it is stopped.
    // Giving rejection its own stage keeps the two distinguishable in the
    // queue and in the review stepper.
    private const STAGES = "'BHW Head','RHM','PHN','Completed','Rejected'";

    public function up(): void {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite enforces enums as a CHECK constraint that has to be
            // rebuilt; change() recreates the table to redefine it.
            Schema::table('submissions', function (Blueprint $table) {
                $table->enum('current_stage', ['BHW Head', 'RHM', 'PHN', 'Completed', 'Rejected'])->default('BHW Head')->change();
            });
            return;
        }
        DB::statement("ALTER TABLE submissions MODIFY COLUMN current_stage ENUM(" . self::STAGES . ") NOT NULL DEFAULT 'BHW Head'");
        $this->backfill();
    }

    // Rows rejected before this migration were parked on 'Completed'.
    private function backfill(): void {
        DB::table('submissions')
            ->where('status', 'rejected')
            ->where('current_stage', 'Completed')
            ->update(['current_stage' => 'Rejected']);
    }

    public function down(): void {
        // Any rejected row has to leave the enum before it can be dropped.
        DB::table('submissions')->where('current_stage', 'Rejected')->update(['current_stage' => 'Completed']);
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('submissions', function (Blueprint $table) {
                $table->enum('current_stage', ['BHW Head', 'RHM', 'PHN', 'Completed'])->default('BHW Head')->change();
            });
            return;
        }
        DB::statement("ALTER TABLE submissions MODIFY COLUMN current_stage ENUM('BHW Head','RHM','PHN','Completed') NOT NULL DEFAULT 'BHW Head'");
    }
};
