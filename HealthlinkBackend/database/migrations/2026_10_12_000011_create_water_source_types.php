<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    // The Household survey asks where a household's water comes from (1/2/3),
    // which is a different question from the existing water_sanitation field
    // (Improved / Natural / Questionable). Stored as a small reference table
    // so the labels can be corrected later without another schema change.
    public function up(): void {
        Schema::create('water_source_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 8)->unique();
            $table->string('label');
            $table->timestamps();
        });

        DB::table('water_source_types')->insert([
            ['code' => '1', 'label' => 'Level I - point source (deep well, spring, river)', 'created_at' => now(), 'updated_at' => now()],
            ['code' => '2', 'label' => 'Level II - communal supply', 'created_at' => now(), 'updated_at' => now()],
            ['code' => '3', 'label' => 'Level III - waterworks / treated piped', 'created_at' => now(), 'updated_at' => now()],
        ]);

        Schema::table('households', function (Blueprint $table) {
            $table->foreignId('water_source_id')->nullable()->after('water_sanitation')
                ->constrained('water_source_types')->nullOnDelete();
        });
    }

    public function down(): void {
        Schema::table('households', function (Blueprint $table) {
            $table->dropConstrainedForeignId('water_source_id');
        });
        Schema::dropIfExists('water_source_types');
    }
};