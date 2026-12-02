<?php
// app/Http/Controllers/Web/Dashboard/DemographicsController.php

namespace App\Http\Controllers\Web\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\HouseholdCensusRecord;
use App\Models\LactatingRecord;
use App\Models\MaternalProfile;
use App\Models\Resident;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Barangay-wide demographics & statistics for the Secretary dashboard
 * (see "Statistics and Demographics" spec: section 1 = demographic lists,
 * section 2A = general barangay & socio-demographic statistics).
 *
 * Nutrition numbers (OPT Plus, stunting, vitamin A ...) stay on the BNS dashboard.
 *
 * Population  = every resident who is not deceased / decedent.
 * Households  = households whose status is active.
 * WASH, tenure, structure, electricity and income come from each household's
 * most recent census record (rejected records are ignored).
 */
class DemographicsController extends Controller
{
    public function index(Request $request)
    {
        try {
            $asOf = now();

            // ---------------------------------------------------------
            // Residents (living)
            // ---------------------------------------------------------
            $residents = Resident::query()
                ->where(function ($q) {
                    $q->whereNull('vital_status')->orWhereNotIn('vital_status', ['deceased', 'decedent']);
                })
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', '!=', 'deceased');
                })
                ->get([
                    'id',
                    'gender',
                    'birth_date',
                    'civil_status',
                    'voter_status',
                    'occupation',
                    'education_attainment',
                    'PSC_with_disability',
                    'pwd_type',
                    'is_solo_parent',
                    'is_4ps_beneficiary',
                    'is_indigenous',
                    'is_indigent',
                ]);

            $population = $residents->count();

            // ---------------------------------------------------------
            // Households, zones, membership
            // ---------------------------------------------------------
            $zones = DB::table('barangay_zones')->orderBy('zone_number')->get(['id', 'name']);

            $households = DB::table('households')
                ->leftJoin('household_addresses', 'households.address_id', '=', 'household_addresses.id')
                ->leftJoin('barangay_zones', 'household_addresses.zone', '=', 'barangay_zones.id')
                ->where(function ($q) {
                    $q->whereNull('households.status')->orWhere('households.status', 'active');
                })
                ->get(['households.id', 'barangay_zones.name as zone_name']);

            $hhZone = [];
            foreach ($households as $h) {
                $hhZone[$h->id] = $h->zone_name ?: 'No Zone';
            }
            $totalHouseholds = count($hhZone);

            $members = DB::table('resident_households')
                ->where('status', 'active')
                ->get(['resident_id', 'household_id', 'relationship_to_household']);

            $residentHousehold = [];   // resident_id => household_id (active household only)
            $boarders = 0;
            foreach ($members as $m) {
                if (!isset($hhZone[$m->household_id])) continue;
                $residentHousehold[$m->resident_id] = $m->household_id;
                if (stripos((string) $m->relationship_to_household, 'boarder') !== false) {
                    $boarders++;
                }
            }
            $householdsWithMembers = count(array_unique(array_values($residentHousehold)));

            $zoneOf = fn($residentId) => isset($residentHousehold[$residentId])
                ? $hhZone[$residentHousehold[$residentId]]
                : 'No Zone';

            // ---------------------------------------------------------
            // Age, sex, civil status, education, occupation, voters
            // ---------------------------------------------------------
            $ageBuckets = $this->emptyBuckets([
                '0-5 months',
                '6-11 months',
                '12-23 months',
                '24-59 months',
                '5-12 years',
                '13-17 years',
                '18-30 years',
                '31-59 years',
                '60+ years',
            ]);
            $ageGroupOf = [
                '0-5 months' => 'Infants',
                '6-11 months' => 'Infants',
                '12-23 months' => 'Preschool',
                '24-59 months' => 'Preschool',
                '5-12 years' => 'School-age',
                '13-17 years' => 'Youth',
                '18-30 years' => 'Youth',
                '31-59 years' => 'Working-age adults',
                '60+ years' => 'Senior citizens',
            ];

            $sex = $this->emptyBuckets(['Male', 'Female', 'Not specified']);
            $civil = $this->emptyBuckets(['Single', 'Married', 'Widowed', 'Separated', 'Not specified']);
            $education = $this->emptyBuckets([
                'No Formal Education',
                'Elementary (Level)',
                'Elementary (Graduate)',
                'High School (Level)',
                'High School (Graduate)',
                'Senior High School',
                'Vocational / TESDA',
                'College (Level)',
                'College (Graduate)',
                'Postgraduate',
                'Others',
                'Not specified',
            ]);
            $occupation = $this->emptyBuckets([
                'Farmers / Agricultural Workers',
                'Fisherfolk',
                'Teachers / Government Employees',
                'Private Sector / Office Workers',
                'Skilled Laborers / Construction / Drivers',
                'Self-Employed / Sari-Sari Store / Vendors',
                'OFWs',
                'Students',
                'Housewives / Homemakers',
                'Retired',
                'Unemployed',
                'Others',
                'Not specified',
            ]);
            $voters = $this->emptyBuckets(['Registered Local', 'Registered Outside', 'Not Registered', 'Not specified']);
            $pwdTypes = $this->emptyBuckets(['Physical', 'Visual', 'Hearing', 'Speech', 'Intellectual', 'Psychosocial', 'Not specified']);

            $zoneCounts = [];
            foreach ($zones as $z) {
                $zoneCounts[$z->name] = ['population' => 0, 'seniors' => 0, 'pwd' => 0];
            }
            $zoneCounts['No Zone'] = ['population' => 0, 'seniors' => 0, 'pwd' => 0];

            $counts = [
                'pwd' => 0,
                'seniors' => 0,
                'solo_parents' => 0,
                'four_ps' => 0,
                'indigenous' => 0,
                'indigent' => 0,
                'voting_age' => 0,
                'registered_voters' => 0,
            ];
            $fourPsHouseholds = [];
            $indigentHouseholds = [];
            $employed = 0;
            $unemployed = 0;
            $residentIds = [];

            foreach ($residents as $r) {
                $residentIds[] = $r->id;

                // ---- age
                $years = null;
                if ($r->birth_date) {
                    $months = $r->birth_date->gt($asOf) ? 0 : max(0, (int) $r->birth_date->diffInMonths($asOf));
                    $years = intdiv($months, 12);
                    $bucket = $months <= 5 ? '0-5 months'
                        : ($months <= 11 ? '6-11 months'
                            : ($months <= 23 ? '12-23 months'
                                : ($months <= 59 ? '24-59 months'
                                    : ($years <= 12 ? '5-12 years'
                                        : ($years <= 17 ? '13-17 years'
                                            : ($years <= 30 ? '18-30 years'
                                                : ($years <= 59 ? '31-59 years' : '60+ years')))))));
                    $ageBuckets[$bucket]++;
                }

                // ---- sex
                $g = in_array($r->gender, ['Male', 'Female'], true) ? $r->gender : 'Not specified';
                $sex[$g]++;

                // ---- civil status (DB: Single, Married, Widow, Legally Separated)
                $civil[$this->mapCivil($r->civil_status)]++;

                // ---- education / occupation
                $education[$this->mapEducation($r->education_attainment)]++;
                $occ = $this->mapOccupation($r->occupation);
                $occupation[$occ]++;

                if ($years !== null && $years >= 15 && $years <= 64) {
                    if ($occ === 'Unemployed') {
                        $unemployed++;
                    } elseif (!in_array($occ, ['Students', 'Housewives / Homemakers', 'Retired', 'Not specified'], true)) {
                        $employed++;
                    }
                }

                // ---- voters
                if ($years !== null && $years >= 18) $counts['voting_age']++;
                $vs = $r->voter_status;
                if ($vs === 'Registered Local') {
                    $voters['Registered Local']++;
                    $counts['registered_voters']++;
                } elseif ($vs === 'Registered_Outside') {
                    $voters['Registered Outside']++;
                } elseif ($vs === 'Not Registered') {
                    $voters['Not Registered']++;
                } else {
                    $voters['Not specified']++;
                }

                // ---- sectors
                $zone = $zoneOf($r->id);
                if (!isset($zoneCounts[$zone])) $zoneCounts[$zone] = ['population' => 0, 'seniors' => 0, 'pwd' => 0];
                $zoneCounts[$zone]['population']++;

                $hhId = $residentHousehold[$r->id] ?? null;

                if ($r->PSC_with_disability) {
                    $counts['pwd']++;
                    $zoneCounts[$zone]['pwd']++;
                    $type = in_array($r->pwd_type, ['Physical', 'Visual', 'Hearing', 'Speech', 'Intellectual', 'Psychosocial'], true)
                        ? $r->pwd_type : 'Not specified';
                    $pwdTypes[$type]++;
                }
                if ($years !== null && $years >= 60) {
                    $counts['seniors']++;
                    $zoneCounts[$zone]['seniors']++;
                }
                if ($r->is_solo_parent) $counts['solo_parents']++;
                if ($r->is_4ps_beneficiary) {
                    $counts['four_ps']++;
                    if ($hhId) $fourPsHouseholds[$hhId] = true;
                }
                if ($r->is_indigenous) $counts['indigenous']++;
                if ($r->is_indigent) {
                    $counts['indigent']++;
                    if ($hhId) $indigentHouseholds[$hhId] = true;
                }
            }

            // ---------------------------------------------------------
            // Latest census record per household -> WASH, tenure, income ...
            // ---------------------------------------------------------
            $latest = HouseholdCensusRecord::with('householdEnvironment')
                ->where(function ($q) {
                    $q->whereNull('data_status')->orWhere('data_status', '!=', 'Rejected');
                })
                ->orderByDesc('census_year')
                ->orderByDesc('id')
                ->get()
                ->unique('household_id')
                ->filter(fn($c) => isset($hhZone[$c->household_id]));

            $withCensus = $latest->count();

            $water = $this->emptyBuckets(['Level I - Point source', 'Level II - Communal faucet', 'Level III - Waterworks / piped', 'Unknown / unsafe source']);
            $toilet = $this->emptyBuckets(['Water-sealed / sanitary', 'Pit latrine', 'No toilet', 'Other']);
            $garbage = $this->emptyBuckets(['Collected / segregated', 'Composting', 'Burning', 'Dumping', 'None']);
            $tenure = $this->emptyBuckets(['Owned', 'Rented', 'Rent-free / informal']);
            $structure = $this->emptyBuckets(['Concrete', 'Semi-Concrete', 'Wood', 'Light Materials', 'Unknown']);
            $income = $this->emptyBuckets([
                'Below ₱5,000',
                '₱5,000 - ₱9,999',
                '₱10,000 - ₱19,999',
                '₱20,000 - ₱39,999',
                '₱40,000 and above',
                'Not recorded',
            ]);

            $safeWater = 0;
            $sanitary = 0;
            $elecYes = 0;
            $elecRecorded = 0;
            $osy = 0;

            foreach ($latest as $c) {
                $e = $c->householdEnvironment;

                // income
                $inc = $c->monthly_income;
                if ($inc === null || $inc === '') {
                    $income['Not recorded']++;
                } else {
                    $inc = (float) $inc;
                    $income[$inc < 5000 ? 'Below ₱5,000'
                        : ($inc < 10000 ? '₱5,000 - ₱9,999'
                            : ($inc < 20000 ? '₱10,000 - ₱19,999'
                                : ($inc < 40000 ? '₱20,000 - ₱39,999' : '₱40,000 and above')))]++;
                }

                if (!$e) continue;

                // water
                $w = strtolower(trim((string) $e->water_source));
                if (in_array($w, ['level 1', 'level i'], true)) {
                    $water['Level I - Point source']++;
                    $safeWater++;
                } elseif (in_array($w, ['level 2', 'level ii'], true)) {
                    $water['Level II - Communal faucet']++;
                    $safeWater++;
                } elseif (in_array($w, ['level 3', 'level iii'], true)) {
                    $water['Level III - Waterworks / piped']++;
                    $safeWater++;
                } else {
                    $water['Unknown / unsafe source']++;
                }

                // toilet
                $t = strtolower(trim((string) $e->toilet_type));
                if (str_contains($t, 'water')) {
                    $toilet['Water-sealed / sanitary']++;
                    $sanitary++;
                } elseif (str_contains($t, 'pit')) {
                    $toilet['Pit latrine']++;
                } elseif ($t === 'none' || $t === '' || str_contains($t, 'no toilet')) {
                    $toilet['No toilet']++;
                } else {
                    $toilet['Other']++;
                }

                // garbage
                $gb = strtolower(trim((string) $e->garbage_disposal));
                if (str_contains($gb, 'collect') || str_contains($gb, 'segregat')) $garbage['Collected / segregated']++;
                elseif (str_contains($gb, 'compost')) $garbage['Composting']++;
                elseif (str_contains($gb, 'burn')) $garbage['Burning']++;
                elseif (str_contains($gb, 'dump')) $garbage['Dumping']++;
                else $garbage['None']++;

                // tenure
                $tn = strtolower(trim((string) $e->tenure_status));
                if ($tn === 'owned') $tenure['Owned']++;
                elseif ($tn === 'rent') $tenure['Rented']++;
                else $tenure['Rent-free / informal']++;

                // structure
                $st = strtolower(trim((string) $e->type_of_dwelling_unit));
                if ($st === 'concrete') $structure['Concrete']++;
                elseif (str_contains($st, 'semi')) $structure['Semi-Concrete']++;
                elseif ($st === 'wood') $structure['Wood']++;
                elseif (str_contains($st, 'light')) $structure['Light Materials']++;
                else $structure['Unknown']++;

                // electricity (null = never answered, not counted either way)
                if ($e->has_electricity !== null) {
                    $elecRecorded++;
                    if ($e->has_electricity) $elecYes++;
                }

                $osy += (int) $e->OSY_count;
            }

            // ---------------------------------------------------------
            // Pregnant & lactating women (living residents only)
            // ---------------------------------------------------------
            $pregnant = $this->safeCount(fn() => MaternalProfile::whereIn('resident_id', $residentIds)
                ->where('pregnancy_status', 'pregnant')->distinct()->count('resident_id'));
            $lactating = $this->safeCount(fn() => LactatingRecord::whereIn('resident_id', $residentIds)
                ->distinct()->count('resident_id'));

            // ---------------------------------------------------------
            // Zones
            // ---------------------------------------------------------
            $hhPerZone = array_count_values(array_values($hhZone));
            $zoneRows = [];
            foreach ($zoneCounts as $name => $z) {
                $hhCount = $hhPerZone[$name] ?? 0;
                if ($name === 'No Zone' && $z['population'] === 0 && $hhCount === 0) continue;
                $zoneRows[] = [
                    'zone' => $name,
                    'population' => $z['population'],
                    'households' => $hhCount,
                    'seniors' => $z['seniors'],
                    'pwd' => $z['pwd'],
                ];
            }

            // ---------------------------------------------------------
            // Response
            // ---------------------------------------------------------
            $laborForce = $employed + $unemployed;
            $data = [
                'as_of' => $asOf->toDateString(),
                'overview' => [
                    'population' => $population,
                    'households' => $totalHouseholds,
                    'households_with_members' => $householdsWithMembers,
                    'avg_household_size' => $householdsWithMembers > 0
                        ? round(count($residentHousehold) / $householdsWithMembers, 1) : 0,
                    // The app records one family per household, so families = households.
                    'families' => $totalHouseholds,
                    'registered_voters' => $counts['registered_voters'],
                    'voting_age_population' => $counts['voting_age'],
                    'registered_voters_percent' => $this->pct($counts['registered_voters'], $counts['voting_age']),
                ],
                'sectors' => [
                    'pwd' => ['count' => $counts['pwd'], 'percent' => $this->pct($counts['pwd'], $population), 'by_type' => $this->rows($pwdTypes, $counts['pwd'])],
                    'seniors' => ['count' => $counts['seniors'], 'percent' => $this->pct($counts['seniors'], $population)],
                    'solo_parents' => ['count' => $counts['solo_parents'], 'percent' => $this->pct($counts['solo_parents'], $population)],
                    'four_ps' => ['households' => count($fourPsHouseholds), 'beneficiaries' => $counts['four_ps']],
                    'indigenous' => ['count' => $counts['indigenous'], 'percent' => $this->pct($counts['indigenous'], $population)],
                    'indigent' => [
                        'residents' => $counts['indigent'],
                        'households' => count($indigentHouseholds),
                        'non_indigent_households' => max(0, $totalHouseholds - count($indigentHouseholds))
                    ],
                    'pregnant' => $pregnant,
                    'lactating' => $lactating,
                    'osy' => $osy,
                    'boarders' => $boarders,
                ],
                'livelihood' => [
                    'labor_force' => $laborForce,
                    'unemployed' => $unemployed,
                    'unemployed_rate' => $laborForce > 0 ? $this->pct($unemployed, $laborForce) : null,
                ],
                'coverage' => [
                    'households_with_census' => $withCensus,
                    'households_total' => $totalHouseholds,
                    'safe_water' => ['households' => $safeWater, 'total' => $withCensus, 'percent' => $this->pct($safeWater, $withCensus)],
                    'sanitary_toilet' => ['households' => $sanitary, 'total' => $withCensus, 'percent' => $this->pct($sanitary, $withCensus)],
                    'electricity' => ['households' => $elecYes, 'total' => $elecRecorded, 'percent' => $this->pct($elecYes, $elecRecorded)],
                ],
                'distributions' => [
                    'age' => $this->rows($ageBuckets, $population, $ageGroupOf),
                    'sex' => $this->rows($sex, $population),
                    'civil_status' => $this->rows($civil, $population),
                    'education' => $this->rows($education, $population),
                    'occupation' => $this->rows($occupation, $population),
                    'voters' => $this->rows($voters, $population),
                    'water' => $this->rows($water, $withCensus),
                    'toilet' => $this->rows($toilet, $withCensus),
                    'garbage' => $this->rows($garbage, $withCensus),
                    'tenure' => $this->rows($tenure, $withCensus),
                    'structure' => $this->rows($structure, $withCensus),
                    'income' => $this->rows($income, $withCensus),
                    'zones' => $zoneRows,
                ],
                'notes' => [
                    'Population counts every resident who is not deceased.',
                    'Total families equals total households (the app records one family per household).',
                    'Registered voters counts Registered Local only; % is of residents aged 18 and above.',
                    'Water, toilet, waste, housing, income and electricity use each household\'s latest census record; % is of households with a census record.',
                    'Sanitary toilet = water-sealed. The app does not separate closed pits from open pits.',
                    'Electricity % only counts households that answered the electricity question.',
                    'Unemployment rate = unemployed / (employed + unemployed) among residents aged 15-64, excluding students, homemakers and retirees.',
                    'Education and occupation are free text in the app and are grouped by keyword; unmatched entries appear as Others.',
                    'Not captured by the app: Live-in / Common-Law civil status, unsafe-water type, closed vs open pit.',
                ],
            ];

            return $this->respondSuccess($data);
        } catch (\Throwable $e) {
            Log::error('Demographics error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            return $this->respondError('Failed to load demographics', null, 500);
        }
    }

    // =========================================================
    // helpers
    // =========================================================

    private function emptyBuckets(array $labels): array
    {
        return array_fill_keys($labels, 0);
    }

    private function pct($count, $total): float
    {
        return $total > 0 ? round(($count / $total) * 100, 1) : 0.0;
    }

    /** buckets => [{label, count, percent, group?}], empty "Not specified" / "Others" rows are hidden */
    private function rows(array $buckets, $total, array $groups = []): array
    {
        $out = [];
        foreach ($buckets as $label => $count) {
            if ($count === 0 && in_array($label, ['Not specified', 'Others', 'Unknown', 'Other'], true)) continue;
            $row = ['label' => $label, 'count' => $count, 'percent' => $this->pct($count, $total)];
            if (isset($groups[$label])) $row['group'] = $groups[$label];
            $out[] = $row;
        }
        return $out;
    }

    private function safeCount(callable $fn): int
    {
        try {
            return (int) $fn();
        } catch (\Throwable $e) {
            Log::warning('Demographics optional count failed: ' . $e->getMessage());
            return 0;
        }
    }

    private function mapCivil($value): string
    {
        $v = strtolower(trim((string) $value));
        if ($v === 'single') return 'Single';
        if ($v === 'married') return 'Married';
        if (str_contains($v, 'widow')) return 'Widowed';
        if (str_contains($v, 'separat')) return 'Separated';
        return 'Not specified';
    }

    private function mapEducation($value): string
    {
        $v = strtolower(trim((string) $value));
        if ($v === '' || in_array($v, ['n/a', 'na', 'unknown', '-'], true)) return 'Not specified';

        $has = fn(array $needles) => (bool) array_filter($needles, fn($n) => str_contains($v, $n));
        // Finished the level: the word "graduate/graduated/finished/completed" or a degree title.
        // "grade 5" and "undergraduate" must NOT count (word boundaries), and "level / 2nd year"
        // always means not finished.
        $graduate = (bool) preg_match('/\b(grad|graduate|graduated|finished|completed)\b/', $v)
            || $has(['bachelor', 'degree']);
        if ($has(['level', 'lvl', 'ongoing', 'incomplete', 'undergoing', 'undergrad', 'year', ' yr'])) {
            $graduate = false;
        }

        if ($has(['post', 'master', 'doctor', 'phd', 'mba'])) return 'Postgraduate';
        if ($has(['senior high', 'shs', 'grade 11', 'grade 12'])) return 'Senior High School';
        if ($has(['vocational', 'tesda', 'tech-voc', 'techvoc', 'technical', 'tvl'])) return 'Vocational / TESDA';
        if ($has(['college', 'bachelor', 'university', 'degree', 'undergrad']) || preg_match('/\bbs[a-z]*/', $v)) {
            return $graduate ? 'College (Graduate)' : 'College (Level)';
        }
        if ($has(['high school', 'highschool', 'secondary', 'junior high', 'jhs']) || preg_match('/\bhs\b/', $v)) {
            return $graduate ? 'High School (Graduate)' : 'High School (Level)';
        }
        if ($has(['elementary', 'primary', 'grade'])) {
            return $graduate ? 'Elementary (Graduate)' : 'Elementary (Level)';
        }
        if ($has(['no formal', 'none', 'no schooling', 'illiterate', 'never'])) return 'No Formal Education';
        return 'Others';
    }

    private function mapOccupation($value): string
    {
        $v = strtolower(trim((string) $value));
        if ($v === '' || in_array($v, ['n/a', 'na', '-'], true)) return 'Not specified';

        $has = fn(array $needles) => (bool) array_filter($needles, fn($n) => str_contains($v, $n));

        if ($has(['unemploy', 'jobless', 'no work', 'none', 'no job'])) return 'Unemployed';
        if ($has(['student', 'pupil'])) return 'Students';
        if ($has(['housewife', 'homemaker', 'house wife', 'house maker'])) return 'Housewives / Homemakers';
        if ($has(['retire', 'pensioner'])) return 'Retired';
        if ($has(['ofw', 'overseas', 'seaman', 'seafarer', 'abroad'])) return 'OFWs';
        if ($has(['fisher', 'fishing'])) return 'Fisherfolk';
        if ($has(['farm', 'agricultur', 'planter', 'cultivat', 'livestock', 'poultry'])) return 'Farmers / Agricultural Workers';
        if ($has([
            'teacher',
            'educator',
            'instructor',
            'professor',
            'government',
            'govt',
            'barangay',
            'kagawad',
            'tanod',
            'bhw',
            'bns',
            'midwife',
            'police',
            'pnp',
            'afp',
            'soldier',
            'lgu',
            'civil servant'
        ])) {
            return 'Teachers / Government Employees';
        }
        if ($has([
            'office',
            'clerk',
            'cashier',
            'secretary',
            'accountant',
            'bank',
            'sales',
            'call center',
            'bpo',
            'private',
            'company',
            'employee',
            'staff',
            'encoder',
            'receptionist',
            'engineer',
            'agent',
            'security',
            'guard'
        ])) {
            return 'Private Sector / Office Workers';
        }
        if ($has([
            'vendor',
            'sari',
            'store',
            'business',
            'self',
            'entrepreneur',
            'seller',
            'market',
            'tindera',
            'carinderia',
            'barber',
            'salon',
            'dressmaker',
            'tailor'
        ])) {
            return 'Self-Employed / Sari-Sari Store / Vendors';
        }
        if ($has([
            'driver',
            'construction',
            'carpenter',
            'mason',
            'welder',
            'mechanic',
            'labor',
            'electrician',
            'plumber',
            'painter',
            'tricycle',
            'habal',
            'jeepney',
            'operator',
            'technician',
            'factory',
            'worker'
        ])) {
            return 'Skilled Laborers / Construction / Drivers';
        }
        return 'Others';
    }
}
