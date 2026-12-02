<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the data the BNS demographic reports need but the schema did not store yet:
 *  - residents: vulnerable-sector flags (PWD type, solo parent, 4Ps, IP, indigent)
 *  - household_environments: electricity
 *  - child_health_services: Vitamin A, deworming, fully immunized, exclusive breastfeeding
 *
 * vital_status, PSC_with_disability and relationship_to_head are also added if missing,
 * because the Resident model and reports already use them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('residents', function (Blueprint $table) {
            if (!Schema::hasColumn('residents', 'vital_status')) {
                $table->string('vital_status')->default('alive');
            }
            if (!Schema::hasColumn('residents', 'PSC_with_disability')) {
                $table->boolean('PSC_with_disability')->default(false);
            }
            if (!Schema::hasColumn('residents', 'relationship_to_head')) {
                $table->string('relationship_to_head')->nullable();
            }
            if (!Schema::hasColumn('residents', 'pwd_type')) {
                // Physical, Visual, Hearing, Speech, Intellectual, Psychosocial
                $table->string('pwd_type')->nullable();
            }
            if (!Schema::hasColumn('residents', 'is_solo_parent')) {
                $table->boolean('is_solo_parent')->default(false);
            }
            if (!Schema::hasColumn('residents', 'is_4ps_beneficiary')) {
                $table->boolean('is_4ps_beneficiary')->default(false);
            }
            if (!Schema::hasColumn('residents', 'is_indigenous')) {
                $table->boolean('is_indigenous')->default(false);
            }
            if (!Schema::hasColumn('residents', 'is_indigent')) {
                $table->boolean('is_indigent')->default(false);
            }
        });

        if (!Schema::hasColumn('household_environments', 'has_electricity')) {
            Schema::table('household_environments', function (Blueprint $table) {
                $table->boolean('has_electricity')->nullable(); // null = not recorded
            });
        }

        if (!Schema::hasTable('child_health_services')) {
            Schema::create('child_health_services', function (Blueprint $table) {
                $table->id();
                $table->foreignId('resident_id')->constrained('residents')->cascadeOnDelete();
                // vitamin_a | deworming | fully_immunized | exclusive_breastfeeding
                $table->string('service_type');
                $table->date('service_date');
                $table->text('notes')->nullable();
                $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['resident_id', 'service_type']);
                $table->index('service_date');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('child_health_services');

        if (Schema::hasColumn('household_environments', 'has_electricity')) {
            Schema::table('household_environments', function (Blueprint $table) {
                $table->dropColumn('has_electricity');
            });
        }

        // vital_status / PSC_with_disability / relationship_to_head are left in place:
        // they may have existed before this migration.
        Schema::table('residents', function (Blueprint $table) {
            foreach (['pwd_type', 'is_solo_parent', 'is_4ps_beneficiary', 'is_indigenous', 'is_indigent'] as $col) {
                if (Schema::hasColumn('residents', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
