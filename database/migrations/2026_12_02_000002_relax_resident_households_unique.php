<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * resident_households unique key
 *
 * The old unique (resident_id, household_id, status) breaks when a resident is
 * moved out of the same household twice (A -> B -> A -> B): two 'moveout' rows
 * for the same pair violate the key and the insert fails with a 500.
 * Move history is meant to keep one row per stay, so the unique key is replaced
 * with plain indexes. "Only one active household per resident" is already
 * enforced in HouseholdController@addResident.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resident_households', function (Blueprint $table) {
            // MySQL needs an index on resident_id for its foreign key before the
            // composite unique (which currently serves that purpose) can be dropped.
            $table->index(['resident_id', 'status'], 'resident_households_resident_status_index');
        });

        Schema::table('resident_households', function (Blueprint $table) {
            $table->dropUnique(['resident_id', 'household_id', 'status']);
            $table->index(['household_id', 'status'], 'resident_households_household_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('resident_households', function (Blueprint $table) {
            $table->dropIndex('resident_households_household_status_index');
            $table->unique(['resident_id', 'household_id', 'status']);
        });

        Schema::table('resident_households', function (Blueprint $table) {
            $table->dropIndex('resident_households_resident_status_index');
        });
    }
};
