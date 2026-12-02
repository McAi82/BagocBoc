<?php
// app/Models/Resident.php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\Schema;

class Resident extends Model
{
    use HasFactory;

    protected $fillable = [
        'first_name',
        'middle_name',
        'last_name',
        'suffix',
        'phone_number',
        'email',
        'gender',
        'citizenship',
        'birth_date',
        'place_of_birth',
        'civil_status',
        'voter_status',
        'occupation',
        'monthly_income',
        'education_attainment',
        'relationship_to_head',
        'PSC_with_disability',
        'pwd_type',
        'is_solo_parent',
        'is_4ps_beneficiary',
        'is_indigenous',
        'is_indigent',
        'status',
        'vital_status',
    ];

    protected $casts = [
        'birth_date' => 'date',
        'monthly_income' => 'decimal:2',
        'PSC_with_disability' => 'boolean',
        'is_solo_parent' => 'boolean',
        'is_4ps_beneficiary' => 'boolean',
        'is_indigenous' => 'boolean',
        'is_indigent' => 'boolean',
    ];

    protected $appends = ['age', 'full_name'];

    /* ============================================================
     | DECEASED RESIDENTS
     | Deceased residents must not be added to programs, patient
     | lists or notices. Use Resident::notDeceased() when searching
     | or listing people who can take part in something.
     ============================================================ */

    public function scopeNotDeceased($query)
    {
        return $query->where(function ($q) {
            $q->where(function ($w) {
                $w->whereNull('status')->orWhere('status', '!=', 'deceased');
            });

            if (Schema::hasColumn('residents', 'vital_status')) {
                $q->where(function ($w) {
                    $w->whereNull('vital_status')->orWhere('vital_status', '!=', 'deceased');
                });
            }
        });
    }

    public function isDeceased(): bool
    {
        return $this->status === 'deceased' || ($this->vital_status ?? null) === 'deceased';
    }

    /* ============================================================
     | RELATIONSHIPS
     ============================================================ */

    /**
     * Certifications requested by this resident.
     *
     * Path:
     *   Resident → CertificateRequester (certificate_requesters.resident_id)
     *            → Certification        (certifications.requester_id)
     */
    public function certifications(): HasManyThrough
    {
        return $this->hasManyThrough(
            \App\Models\Certification::class,          // final model
            \App\Models\CertificateRequester::class,   // intermediate model
            'resident_id',                              // FK on certificate_requesters
            'requester_id',                             // FK on certifications
            'id',                                       // local key on residents
            'id'                                        // local key on certificate_requesters
        );
    }

    public function clearances(): HasMany
    {
        return $this->hasMany(Clearance::class);
    }

    public function patientRecords(): HasMany
    {
        return $this->hasMany(\App\Models\PatientRecord::class, 'resident_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function taxPayments(): HasMany
    {
        return $this->hasMany(TaxPayment::class);
    }

    public function checkups(): HasMany
    {
        return $this->hasMany(\App\Models\CheckupRecord::class, 'resident_id');
    }

    public function penalties(): HasMany
    {
        return $this->hasMany(Penalty::class);
    }

    public function optPlusAssessments(): HasMany
    {
        return $this->hasMany(OptPlusAssessment::class);
    }

    public function maternalProfiles(): HasMany
    {
        return $this->hasMany(MaternalProfile::class);
    }

    public function maternalProfile(): HasOne
    {
        return $this->hasOne(MaternalProfile::class);
    }

    public function user(): HasOne
    {
        return $this->hasOne(User::class);
    }

    public function households(): BelongsToMany
    {
        return $this->belongsToMany(Household::class, 'resident_households')
            ->withPivot(
                'relationship_to_household',
                'is_primary',
                'start_date',
                'end_date',
                'status'
            )
            ->withTimestamps()
            ->wherePivot('status', 'active');
    }

    /* ============================================================
     | ACCESSORS
     ============================================================ */

    public function getFullNameAttribute(): string
    {
        return trim(
            $this->first_name . ' ' .
                ($this->middle_name ? $this->middle_name . ' ' : '') .
                $this->last_name
        );
    }

    public function getAgeAttribute(): ?int
    {
        if ($this->birth_date) {
            try {
                $birthDate = \Carbon\Carbon::parse($this->birth_date);

                if ($birthDate->isFuture()) {
                    return 0;
                }

                return max(0, $birthDate->diffInYears(now()));
            } catch (\Exception $e) {
                return null;
            }
        }
        return null;
    }

    public function getAgeInMonthsAttribute(): ?int
    {
        if ($this->birth_date) {
            try {
                $birthDate = \Carbon\Carbon::parse($this->birth_date);

                if ($birthDate->isFuture()) {
                    return 0;
                }

                return max(0, $birthDate->diffInMonths(now()));
            } catch (\Exception $e) {
                return null;
            }
        }
        return null;
    }

    public function getAgeGroupAttribute(): string
    {
        $age = $this->age;
        if ($age === null) return 'Unknown';

        if ($age <= 12) return '0-12';
        if ($age <= 18) return '13-18';
        if ($age <= 35) return '19-35';
        if ($age <= 60) return '36-60';
        return '60+';
    }
}
