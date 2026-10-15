<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('environmental_sanitation_types', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('families', function (Blueprint $table) {
            $table->id();
            $table->string('family_name');
            $table->string('purok'); // free-text, same as BHW assigned purok
            $table->year('calendar_year');
            $table->enum('water_sanitation', ['Improved', 'Natural', 'Questionable']);
            $table->foreignId('barangay_id')->constrained('barangays')->cascadeOnDelete();
            $table->foreignId('cluster_id')->nullable()->constrained('clusters')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['barangay_id', 'calendar_year']);
            $table->index(['cluster_id', 'calendar_year']);
            $table->index('purok');
        });

        Schema::create('family_environmental_sanitation', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained('families')->cascadeOnDelete();
            $table->unsignedBigInteger('environmental_sanitation_type_id');
            $table->foreign('environmental_sanitation_type_id', 'fam_env_san_type_fk')->references('id')->on('environmental_sanitation_types')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['family_id', 'environmental_sanitation_type_id'], 'fam_env_unique');
        });

        Schema::create('households', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained('families')->cascadeOnDelete();
            $table->string('household_no'); // manually entered
            $table->string('household_name');
            $table->boolean('is_4ps')->default(false);
            $table->unsignedBigInteger('head_member_id')->nullable();
            $table->timestamps();
            $table->index('family_id');
            $table->unique(['family_id', 'household_no']);
        });

        Schema::create('members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained('households')->cascadeOnDelete();
            $table->string('first_name');
            $table->string('middle_name')->nullable();
            $table->string('last_name');
            $table->date('birth_date'); // required for eligibility
            $table->enum('sex', ['Male', 'Female']);
            $table->string('relationship');
            $table->string('civil_status');
            $table->string('philhealth_id')->nullable();
            $table->timestamps();
            $table->index('household_id');
            $table->index('birth_date');
            $table->index(['last_name', 'first_name']);
        });

        Schema::table('households', function (Blueprint $table) {
            $table->foreign('head_member_id')->references('id')->on('members')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('households', function (Blueprint $table) {
            $table->dropForeign(['head_member_id']);
        });
        Schema::dropIfExists('members');
        Schema::dropIfExists('households');
        Schema::dropIfExists('family_environmental_sanitation');
        Schema::dropIfExists('families');
        Schema::dropIfExists('environmental_sanitation_types');
    }
};
