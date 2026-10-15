<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deworming and Vitamin A are semiannual programmes: normally two rounds a
 * calendar year (roughly June and December), against the yearly household, WRA
 * and family planning cycle.
 *
 * Until now the only thing separating round 1 from round 2 was a free-text
 * `date_given`, so a child who got both rounds produced two rows that no report
 * could tell apart, and coverage per round was unanswerable. This adds an
 * explicit round to each service record and backfills it from the month given.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['deworming_records', 'vitamin_a_records'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                if (!Schema::hasColumn($table, 'round')) {
                    $t->unsignedTinyInteger('round')->default(1);
                }
            });

            // Round 1 is the first half of the year, round 2 the second. Existing rows
            // land on 1 from the column default; anything given on or after
            // 1 July is corrected to 2. Boundary dates are built per year from
            // the calendar_year column rather than with a driver-specific date
            // function, so this runs on both MySQL and SQLite.
            $years = DB::table($table)
                ->whereNotNull('date_given')
                ->distinct()
                ->pluck('calendar_year');

            foreach ($years as $year) {
                DB::table($table)
                    ->where('calendar_year', $year)
                    ->whereNotNull('date_given')
                    ->where('date_given', '>=', sprintf('%04d-07-01', $year))
                    ->update(['round' => 2]);
            }
        }
    }

    public function down(): void
    {
        foreach (['deworming_records', 'vitamin_a_records'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                if (Schema::hasColumn($table, 'round')) {
                    $t->dropColumn('round');
                }
            });
        }
    }
};