<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username')->nullable()->after('name');
        });

        // Backfill from email local-part, guaranteeing uniqueness.
        foreach (DB::table('users')->whereNull('username')->get(['id', 'email']) as $u) {
            $base = Str::slug(Str::before($u->email ?? 'user', '@') ?: 'user', '');
            $base = $base !== '' ? $base : 'user';
            $candidate = $base;
            $i = 0;
            while (DB::table('users')->where('username', $candidate)->exists()) {
                $i++;
                $candidate = $base . $u->id . ($i > 1 ? $i : '');
            }
            DB::table('users')->where('id', $u->id)->update(['username' => $candidate]);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->unique('username');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique('users_username_unique');
            $table->dropColumn('username');
        });
    }
};
