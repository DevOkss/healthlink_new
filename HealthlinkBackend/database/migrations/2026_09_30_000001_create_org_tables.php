<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique(); // admin, bhw-head, bhw, rhm, rhm-head, phn
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('clusters', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->unique()->nullable();
            $table->timestamps();
        });

        Schema::create('barangays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cluster_id')->nullable()->constrained('clusters')->nullOnDelete();
            $table->string('name');
            $table->string('code')->unique()->nullable();
            $table->timestamps();
            $table->index('cluster_id');
        });

        Schema::create('user_barangays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('barangay_id')->constrained('barangays')->cascadeOnDelete();
            $table->string('purok')->nullable(); // free-text purok assignment per BHW
            $table->timestamps();
            $table->unique(['user_id', 'barangay_id', 'purok']);
            $table->index('barangay_id');
        });

        Schema::create('user_clusters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('cluster_id')->constrained('clusters')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'cluster_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('role_id')->nullable()->after('email')->constrained('roles')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->after('role_id')->constrained('users')->nullOnDelete();
            $table->boolean('is_active')->default(true)->after('created_by');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('role_id');
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn('is_active');
        });
        Schema::dropIfExists('user_clusters');
        Schema::dropIfExists('user_barangays');
        Schema::dropIfExists('barangays');
        Schema::dropIfExists('clusters');
        Schema::dropIfExists('roles');
    }
};
