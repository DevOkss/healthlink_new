<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('deworming_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->date('date_given');
            $table->string('deworming_type');
            $table->string('quantity');
            $table->text('remarks')->nullable();
            $table->year('calendar_year');
            $table->foreignId('barangay_id')->constrained('barangays')->cascadeOnDelete();
            $table->foreignId('cluster_id')->nullable()->constrained('clusters')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['member_id', 'calendar_year']);
            $table->index(['barangay_id', 'calendar_year']);
        });

        Schema::create('vitamin_a_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete();
            $table->date('date_given');
            $table->string('quantity');
            $table->text('remarks')->nullable();
            $table->year('calendar_year');
            $table->foreignId('barangay_id')->constrained('barangays')->cascadeOnDelete();
            $table->foreignId('cluster_id')->nullable()->constrained('clusters')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['member_id', 'calendar_year']);
            $table->index(['barangay_id', 'calendar_year']);
        });

        Schema::create('family_planning_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained('members')->cascadeOnDelete(); // woman 10-49
            $table->year('calendar_year');
            $table->enum('status', ['User', 'Non-user']);
            $table->boolean('is_pregnant')->default(false);
            $table->string('method_used')->nullable();
            $table->string('occupation')->nullable();
            $table->string('education')->nullable();
            $table->unsignedInteger('number_of_children')->default(0);
            $table->decimal('monthly_income', 10, 2)->nullable();
            $table->foreignId('partner_member_id')->nullable()->constrained('members')->nullOnDelete();
            $table->foreignId('barangay_id')->constrained('barangays')->cascadeOnDelete();
            $table->foreignId('cluster_id')->nullable()->constrained('clusters')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['member_id', 'calendar_year']);
            $table->unique(['member_id', 'calendar_year']);
        });

        Schema::create('submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submitted_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('barangay_id')->constrained('barangays')->cascadeOnDelete();
            $table->foreignId('cluster_id')->nullable()->constrained('clusters')->nullOnDelete();
            $table->year('calendar_year');
            $table->string('submission_type')->default('household'); // household, deworming, vitamin_a, family_planning, mixed
            $table->enum('status', ['draft', 'submitted', 'returned', 'approved', 'forwarded', 'received', 'rejected'])->default('draft');
            $table->enum('current_stage', ['BHW Head', 'RHM', 'PHN', 'Completed'])->default('BHW Head');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
            $table->index(['barangay_id', 'status']);
            $table->index(['cluster_id', 'status']);
            $table->index(['calendar_year', 'status']);
        });

        Schema::create('submission_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained('submissions')->cascadeOnDelete();
            $table->string('record_type'); // family, household, member, deworming, vitamin_a, family_planning
            $table->unsignedBigInteger('record_id');
            $table->timestamps();
            $table->index(['submission_id', 'record_type']);
        });

        Schema::create('submission_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained('submissions')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('action'); // submit, return, approve, forward, receive, reject
            $table->text('remarks')->nullable();
            $table->string('from_status')->nullable();
            $table->string('to_status')->nullable();
            $table->timestamps();
            $table->index('submission_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_actions');
        Schema::dropIfExists('submission_items');
        Schema::dropIfExists('submissions');
        Schema::dropIfExists('family_planning_records');
        Schema::dropIfExists('vitamin_a_records');
        Schema::dropIfExists('deworming_records');
    }
};
