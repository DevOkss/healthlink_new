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

        // Household is the top-level record: one dwelling per barangay/purok/year.
        // It owns the household number, the location and the water/sanitation answers.
        Schema::create('households', function (Blueprint $table) {
            $table->id();
            $table->string('household_no'); // manually entered
            $table->string('household_name');
            $table->string('purok'); // free-text, same as BHW assigned purok
            $table->year('calendar_year');
            $table->enum('water_sanitation', ['Improved', 'Natural', 'Questionable']);
            $table->foreignId('barangay_id')->constrained('barangays')->cascadeOnDelete();
            $table->foreignId('cluster_id')->nullable()->constrained('clusters')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['barangay_id', 'calendar_year']);
            $table->index(['cluster_id', 'calendar_year']);
            $table->index(['barangay_id', 'calendar_year', 'household_no']);
            $table->index('purok');
        });

        Schema::create('household_environmental_sanitation', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained('households')->cascadeOnDelete();
            $table->unsignedBigInteger('environmental_sanitation_type_id');
            $table->foreign('environmental_sanitation_type_id', 'hh_env_san_type_fk')->references('id')->on('environmental_sanitation_types')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['household_id', 'environmental_sanitation_type_id'], 'hh_env_unique');
        });

        // Family is a family within a household. A household can hold several
        // (e.g. extended families sharing one dwelling). No household_no here:
        // the number identifies the household, not the family.
        Schema::create('families', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained('households')->cascadeOnDelete();
            $table->string('family_name');
            $table->boolean('is_4ps')->default(false);
            $table->timestamps();
            $table->index('household_id');
        });

        Schema::create('members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained('families')->cascadeOnDelete();
            $table->string('first_name');
            $table->string('middle_name')->nullable();
            $table->string('last_name');
            $table->date('birth_date'); // required for eligibility
            $table->enum('sex', ['Male', 'Female']);
            $table->string('relationship');
            $table->string('civil_status');
            $table->string('philhealth_id')->nullable();
            $table->boolean('is_head')->default(false);
            $table->timestamps();
            $table->index('family_id');
            $table->index('birth_date');
            $table->index(['last_name', 'first_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('members');
        Schema::dropIfExists('families');
        Schema::dropIfExists('household_environmental_sanitation');
        Schema::dropIfExists('households');
        Schema::dropIfExists('environmental_sanitation_types');
    }
};
