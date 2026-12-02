<?php
// app/Http/Controllers/Web/BNS/Concerns/ExtraConsolidations.php
//
// Extra BNS consolidation reports (civil status, education, livelihood, sectors,
// voters, WASH/housing, household income, child health services).
//
// Used by BNSController (`use ExtraConsolidations;`). These methods rely on the
// controller's helpers: residentPlaces, nameOf, zoneOf, householdOf, toRows,
// countBy, numberedRows, zoneNames, buildReport and getDefaultConsolidation.

namespace App\Http\Controllers\Web\BNS\Concerns;

use App\Models\Household;
use App\Models\LactatingRecord;
use App\Models\MaternalProfile;
use App\Models\Resident;
use App\Support\ReportPeriod;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

trait ExtraConsolidations
{
    /* ============================================================
     | SHARED HELPERS
     ============================================================ */

    /** Residents that existed as of the end of the period, excluding deceased ones. */
    private function residentsAsOf($p, array $extraColumns = [])
    {
        $columns = array_values(array_unique(array_merge(
            ['id', 'first_name', 'middle_name', 'last_name', 'gender', 'birth_date'],
            $extraColumns
        )));

        $query = Resident::where('created_at', '<=', $p->asOf);

        if (Schema::hasColumn('residents', 'vital_status')) {
            $query->where(function ($q) {
                $q->whereNull('vital_status')->orWhere('vital_status', '!=', 'deceased');
            });
        }

        return $query->get($columns);
    }

    private function ageAsOf($resident, $p): ?int
    {
        return $resident->birth_date
            ? (int) Carbon::parse($resident->birth_date)->diffInYears($p->asOf)
            : null;
    }

    /** Remove empty catch-all buckets so the report doesn't show a pointless 0 row. */
    private function dropEmptyCatchAll(array $counts): array
    {
        return array_filter(
            $counts,
            fn($c, $k) => !(in_array($k, ['Not Specified', 'Other', 'Unknown'], true) && $c === 0),
            ARRAY_FILTER_USE_BOTH
        );
    }

    private function byZoneCounts(iterable $residents, array $places): array
    {
        $counts = $this->countBy(
            $residents,
            fn($r) => $this->zoneOf($places, $r->id),
            array_merge($this->zoneNames(), ['No Zone'])
        );
        return array_filter($counts, fn($c, $k) => !($k === 'No Zone' && $c === 0), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Generic "count residents by one attribute" report.
     * Breakdown = the attribute, sections = by sex and by zone, details = one row per resident.
     */
    private function residentProfileReport(
        $request,
        string $type,
        callable $valueFn,
        array $order,
        string $columnHeader,
        string $source,
        string $listTitle,
        ?callable $filter = null,
        ?string $extraHeader = null,
        ?callable $extraFn = null,
        bool $sortByCount = false
    ): array {
        $p = ReportPeriod::fromRequest($request);
        $places = $this->residentPlaces();

        $residents = $this->residentsAsOf($p, ['civil_status', 'voter_status', 'occupation', 'education_attainment']);
        if ($filter) {
            $residents = $residents->filter(fn($r) => $filter($r, $p))->values();
        }

        $list = [];
        foreach ($residents as $r) {
            $zone = $this->zoneOf($places, $r->id);
            $cells = [
                $this->nameOf($r),
                $r->gender ?? '—',
                $this->ageAsOf($r, $p) ?? '—',
                $zone,
                $this->householdOf($places, $r->id),
                $valueFn($r, $p),
            ];
            if ($extraFn) {
                $cells[] = $extraFn($r, $p);
            }
            $list[] = ['zone' => $zone, 'name' => $this->nameOf($r), 'cells' => $cells];
        }

        $counts = $this->countBy($residents, fn($r) => $valueFn($r, $p), $order);
        $counts = $this->dropEmptyCatchAll($counts);
        if ($sortByCount) {
            arsort($counts);
        }

        $columns = ['No.', 'Name', 'Sex', 'Age', 'Zone', 'Household No.', $columnHeader];
        if ($extraHeader) {
            $columns[] = $extraHeader;
        }

        return $this->buildReport(
            $type,
            $this->toRows($counts),
            [
                'by_sex'  => $this->toRows($this->countBy($residents, fn($r) => $r->gender ?? 'Unknown', ['Male', 'Female'])),
                'by_zone' => $this->toRows($this->byZoneCounts($residents, $places)),
            ],
            ['by_sex' => 'By Sex', 'by_zone' => 'By Zone'],
            [$listTitle, $columns],
            $this->numberedRows($list),
            $request,
            $source,
            $residents->count()
        );
    }

    /* ============================================================
     | RESIDENT PROFILE REPORTS
     ============================================================ */

    private function getCivilStatusConsolidation($request)
    {
        try {
            return $this->residentProfileReport(
                $request,
                'civil-status',
                fn($r) => $r->civil_status ?: 'Not Specified',
                ['Single', 'Married', 'Widow', 'Legally Separated'],
                'Civil Status',
                'Resident Records',
                'Residents counted'
            );
        } catch (\Exception $e) {
            Log::error('BNS Civil Status Consolidation Error: ' . $e->getMessage());
            return $this->getDefaultConsolidation($request);
        }
    }

    private function getEducationConsolidation($request)
    {
        try {
            return $this->residentProfileReport(
                $request,
                'education',
                fn($r) => trim((string) $r->education_attainment) !== '' ? trim($r->education_attainment) : 'Not Specified',
                [],
                'Educational Attainment',
                'Resident Records',
                'Residents counted',
                null,
                null,
                null,
                true
            );
        } catch (\Exception $e) {
            Log::error('BNS Education Consolidation Error: ' . $e->getMessage());
            return $this->getDefaultConsolidation($request);
        }
    }

    /**
     * Group a free-text occupation into a livelihood category by keyword.
     * This is an approximation: anything not recognised lands in "Other".
     */
    private function livelihoodOf($occupation): string
    {
        $o = mb_strtolower(trim((string) $occupation));
        if ($o === '' || in_array($o, ['none', 'n/a', 'na', '-', 'unemployed', 'no work', 'wala'], true)) {
            return 'Unemployed / None Stated';
        }

        $rules = [
            'OFW'                            => ['ofw', 'overseas', 'abroad', 'seaman', 'seafarer'],
            'Student'                        => ['student', 'estudyante'],
            'Housewife / Homemaker'          => ['housewife', 'house wife', 'homemaker', 'housekeeper'],
            'Retired'                        => ['retired', 'pensioner', 'pensyonado'],
            'Farmer / Agricultural Worker'   => ['farm', 'agri', 'magsasaka', 'planter'],
            'Fisherfolk'                     => ['fisher', 'fish', 'mangingisda'],
            'Teacher / Government Employee'  => ['teacher', 'educator', 'professor', 'instructor', 'government', 'govt', 'barangay', 'kagawad', 'tanod', 'lgu', 'police', 'soldier'],
            'Private Sector / Office Worker' => ['office', 'clerk', 'secretary', 'accountant', 'cashier', 'bank', 'call center', 'encoder', 'private', 'staff', 'manager', 'sales'],
            'Skilled Laborer / Driver'       => ['driver', 'drayber', 'construction', 'carpenter', 'mason', 'welder', 'mechanic', 'electrician', 'laborer', 'labourer', 'plumber', 'tricycle', 'habal', 'helper', 'factory', 'worker'],
            'Self-Employed / Vendor'         => ['vendor', 'sari-sari', 'sari sari', 'store', 'business', 'self-employed', 'self employed', 'tindera', 'tindero', 'entrepreneur', 'selling', 'tailor', 'salon', 'barber'],
        ];

        foreach ($rules as $category => $keywords) {
            foreach ($keywords as $keyword) {
                if (str_contains($o, $keyword)) {
                    return $category;
                }
            }
        }
        return 'Other';
    }

    private function getLivelihoodConsolidation($request)
    {
        try {
            return $this->residentProfileReport(
                $request,
                'livelihood',
                fn($r) => $this->livelihoodOf($r->occupation),
                [
                    'Farmer / Agricultural Worker',
                    'Fisherfolk',
                    'Teacher / Government Employee',
                    'Private Sector / Office Worker',
                    'Skilled Laborer / Driver',
                    'Self-Employed / Vendor',
                    'OFW',
                    'Student',
                    'Housewife / Homemaker',
                    'Retired',
                    'Unemployed / None Stated',
                    'Other',
                ],
                'Livelihood Group',
                'Resident Records (residents 15+; occupation grouped by keyword)',
                'Residents aged 15 and above',
                fn($r, $p) => ($this->ageAsOf($r, $p) ?? 0) >= 15,
                'Occupation (as encoded)',
                fn($r) => $r->occupation ?: '—'
            );
        } catch (\Exception $e) {
            Log::error('BNS Livelihood Consolidation Error: ' . $e->getMessage());
            return $this->getDefaultConsolidation($request);
        }
    }

    private function getVotersConsolidation($request)
    {
        try {
            $labels = [
                'Registered Local'   => 'Registered (Local)',
                'Registered_Outside' => 'Registered (Outside Barangay)',
                'Not Registered'     => 'Not Registered',
            ];

            $report = $this->residentProfileReport(
                $request,
                'voters',
                fn($r) => $labels[$r->voter_status] ?? 'Not Registered',
                array_values($labels),
                'Voter Status',
                'Resident Records (residents 18+, the voting-age population)',
                'Voting-age residents (18+)',
                fn($r, $p) => ($this->ageAsOf($r, $p) ?? 0) >= 18
            );

            $registered = 0;
            $not = 0;
            foreach ($report['breakdown'] as $row) {
                if ($row['category'] === 'Not Registered') {
                    $not += $row['count'];
                } else {
                    $registered += $row['count'];
                }
            }

            $report['sections'] = array_merge(
                ['registered_rate' => $this->toRows(['Registered Voters' => $registered, 'Not Registered' => $not])],
                $report['sections']
            );
            $report['section_titles'] = array_merge(
                ['registered_rate' => 'Share of Voting-Age Population'],
                $report['section_titles']
            );

            return $report;
        } catch (\Exception $e) {
            Log::error('BNS Voters Consolidation Error: ' . $e->getMessage());
            return $this->getDefaultConsolidation($request);
        }
    }

    /* ============================================================
     | VULNERABLE / SPECIAL SECTORS (multi-tag)
     ============================================================ */

    private function getSectorsConsolidation($request)
    {
        try {
            $p = ReportPeriod::fromRequest($request);
            $places = $this->residentPlaces();

            $flagLabels = [
                'PSC_with_disability' => 'Persons with Disabilities (PWD)',
                'is_solo_parent'      => 'Solo Parents',
                'is_4ps_beneficiary'  => '4Ps Beneficiaries',
                'is_indigenous'       => 'Indigenous Peoples (IP)',
                'is_indigent'         => 'Indigent',
            ];

            $tracked = [];
            $notTracked = [];
            foreach ($flagLabels as $column => $label) {
                if (Schema::hasColumn('residents', $column)) {
                    $tracked[$column] = $label;
                } else {
                    $notTracked[] = $label;
                }
            }
            $hasPwdType = Schema::hasColumn('residents', 'pwd_type');

            $residents = $this->residentsAsOf(
                $p,
                array_merge(array_keys($tracked), $hasPwdType ? ['pwd_type'] : [])
            );

            $pregnant = MaternalProfile::where('pregnancy_status', 'pregnant')
                ->where('created_at', '<=', $p->asOf)
                ->pluck('resident_id')->unique()->flip()->all();
            $lactating = LactatingRecord::where('created_at', '<=', $p->asOf)
                ->pluck('resident_id')->unique()->flip()->all();

            // Fixed row order; sectors overlap, so a resident can be counted in several rows.
            $counts = $this->orderSectorCounts([], $tracked);

            $list = [];
            $anyTag = [];
            $pwdTypes = [];

            foreach ($residents as $r) {
                $tags = [];
                foreach ($tracked as $column => $label) {
                    if (!empty($r->{$column})) {
                        $tags[] = $label;
                    }
                }
                $age = $this->ageAsOf($r, $p);
                if ($age !== null && $age >= 60) {
                    $tags[] = 'Senior Citizens (60+)';
                }
                if (isset($pregnant[$r->id])) {
                    $tags[] = 'Pregnant Women';
                }
                if (isset($lactating[$r->id])) {
                    $tags[] = 'Lactating Mothers';
                }

                if (empty($tags)) {
                    continue;
                }

                foreach ($tags as $t) {
                    $counts[$t]++;
                }

                if ($hasPwdType && !empty($r->PSC_with_disability)) {
                    $type = trim((string) $r->pwd_type) !== '' ? trim($r->pwd_type) : 'Not Specified';
                    $pwdTypes[$type] = ($pwdTypes[$type] ?? 0) + 1;
                }

                $zone = $this->zoneOf($places, $r->id);
                $anyTag[] = $r;
                $list[] = [
                    'zone'  => $zone,
                    'name'  => $this->nameOf($r),
                    'cells' => [
                        $this->nameOf($r),
                        $r->gender ?? '—',
                        $age ?? '—',
                        $zone,
                        $this->householdOf($places, $r->id),
                        implode(', ', $tags),
                    ],
                ];
            }

            $population = $residents->count();
            $breakdown = [];
            foreach ($counts as $label => $count) {
                $breakdown[] = [
                    'category'   => $label,
                    'count'      => $count,
                    'percentage' => $population > 0 ? round(($count / $population) * 100, 1) : 0,
                ];
            }

            $sections = [];
            $titles = [];
            if ($hasPwdType && !empty($pwdTypes)) {
                arsort($pwdTypes);
                $sections['pwd_by_type'] = $this->toRows($pwdTypes);
                $titles['pwd_by_type'] = 'PWDs by Disability Type';
            }
            $sections['by_zone'] = $this->toRows($this->byZoneCounts($anyTag, $places));
            $titles['by_zone'] = 'Residents in a Sector, by Zone';

            $source = 'Resident Records (percentages are of total population; a resident can be in several sectors)';
            if (!empty($notTracked)) {
                $source .= '. Not yet tracked: ' . implode(', ', $notTracked);
            }

            return $this->buildReport(
                'sectors',
                $breakdown,
                $sections,
                $titles,
                ['Residents in at least one sector', ['No.', 'Name', 'Sex', 'Age', 'Zone', 'Household No.', 'Sector(s)']],
                $this->numberedRows($list),
                $request,
                $source,
                $population
            );
        } catch (\Exception $e) {
            Log::error('BNS Sectors Consolidation Error: ' . $e->getMessage());
            return $this->getDefaultConsolidation($request);
        }
    }

    /** Put tracked flag sectors first (in their declared order), then seniors, pregnant, lactating. */
    private function orderSectorCounts(array $counts, array $tracked): array
    {
        $ordered = [];
        foreach ($tracked as $label) {
            $ordered[$label] = $counts[$label] ?? 0;
        }
        foreach (['Senior Citizens (60+)', 'Pregnant Women', 'Lactating Mothers'] as $label) {
            $ordered[$label] = $counts[$label] ?? 0;
        }
        return $ordered;
    }

    /* ============================================================
     | HOUSEHOLD-LEVEL REPORTS (latest census record per household)
     ============================================================ */

    private function latestCensusRows($p)
    {
        $columns = [
            'c.household_id',
            'c.census_date',
            'c.monthly_income',
            'h.household_number',
            'z.name as zone',
            'e.toilet_type',
            'e.water_source',
            'e.garbage_disposal',
            'e.tenure_status',
            'e.type_of_dwelling_unit',
            'e.OSY_count',
            'e.ISY_count',
            'e.uses_iodized_salt',
        ];
        if (Schema::hasColumn('household_environments', 'has_electricity')) {
            $columns[] = 'e.has_electricity';
        }

        // Ordered oldest -> newest, so keyBy() keeps the most recent record per household.
        return DB::table('household_census_records as c')
            ->leftJoin('household_environments as e', 'e.household_census_id', '=', 'c.id')
            ->join('households as h', 'h.id', '=', 'c.household_id')
            ->leftJoin('household_addresses as ha', 'ha.id', '=', 'h.address_id')
            ->leftJoin('barangay_zones as z', 'z.id', '=', 'ha.zone')
            ->where('c.census_date', '<=', $p->asOf->toDateString())
            ->orderBy('c.census_date')
            ->orderBy('c.id')
            ->get($columns)
            ->keyBy('household_id');
    }

    private function tally(iterable $rows, string $field): array
    {
        $counts = $this->countBy($rows, function ($r) use ($field) {
            $v = trim((string) ($r->{$field} ?? ''));
            return $v !== '' ? $v : 'Not Specified';
        });
        arsort($counts);
        return $counts;
    }

    private function getWashConsolidation($request)
    {
        try {
            $p = ReportPeriod::fromRequest($request);
            $rows = $this->latestCensusRows($p)->filter(fn($r) => $r->water_source !== null)->values();
            $totalHouseholds = Household::where('created_at', '<=', $p->asOf)->count();
            $surveyed = $rows->count();

            $list = [];
            foreach ($rows as $r) {
                $zone = $r->zone ?: 'No Zone';
                $list[] = [
                    'zone'  => $zone,
                    'name'  => $r->household_number,
                    'cells' => [
                        $r->household_number,
                        $zone,
                        $r->water_source ?: '—',
                        $r->toilet_type ?: '—',
                        $r->garbage_disposal ?: '—',
                        $r->tenure_status ?: '—',
                        $r->type_of_dwelling_unit ?: '—',
                        (int) $r->OSY_count,
                        (int) $r->ISY_count,
                    ],
                ];
            }

            $sections = [
                'toilet'  => $this->toRows($this->tally($rows, 'toilet_type')),
                'garbage' => $this->toRows($this->tally($rows, 'garbage_disposal')),
                'tenure'  => $this->toRows($this->tally($rows, 'tenure_status')),
                'dwelling' => $this->toRows($this->tally($rows, 'type_of_dwelling_unit')),
                'salt'    => $this->toRows($this->tally($rows, 'uses_iodized_salt')),
            ];
            $titles = [
                'toilet'   => 'Toilet Facility',
                'garbage'  => 'Waste / Garbage Disposal',
                'tenure'   => 'Housing Tenure',
                'dwelling' => 'Type of Dwelling Unit',
                'salt'     => 'Uses Iodized Salt',
            ];

            if (Schema::hasColumn('household_environments', 'has_electricity')) {
                $elec = $this->countBy($rows, fn($r) => $r->has_electricity === null ? 'Not Specified' : ((int) $r->has_electricity === 1 ? 'With Electricity' : 'Without Electricity'));
                $sections = ['electricity' => $this->toRows($elec)] + $sections;
                $titles = ['electricity' => 'Electricity'] + $titles;
            }

            $sections['school_age'] = $this->toRows([
                'Out-of-School Youth (OSY)' => (int) $rows->sum('OSY_count'),
                'In-School Youth (ISY)'     => (int) $rows->sum('ISY_count'),
            ]);
            $titles['school_age'] = 'School-Age Youth (all surveyed households)';

            $sections['coverage'] = $this->toRows([
                'Surveyed' => $surveyed,
                'Not Yet Surveyed' => max(0, $totalHouseholds - $surveyed),
            ]);
            $titles['coverage'] = 'Household Survey Coverage';

            return $this->buildReport(
                'wash',
                $this->toRows($this->tally($rows, 'water_source')),
                $sections,
                $titles,
                ['Surveyed households', ['No.', 'Household No.', 'Zone', 'Water Source', 'Toilet', 'Garbage Disposal', 'Tenure', 'Dwelling', 'OSY', 'ISY']],
                $this->numberedRows($list),
                $request,
                'Household Census Records (latest survey per household). Breakdown shows water source.',
                $surveyed
            );
        } catch (\Exception $e) {
            Log::error('BNS WASH Consolidation Error: ' . $e->getMessage());
            return $this->getDefaultConsolidation($request);
        }
    }

    private function incomeBracket($income): string
    {
        if ($income === null || $income === '') return 'Not Recorded';
        $v = (float) $income;
        if ($v < 5000)  return 'Below ₱5,000';
        if ($v < 10000) return '₱5,000 – ₱9,999';
        if ($v < 15000) return '₱10,000 – ₱14,999';
        if ($v < 20000) return '₱15,000 – ₱19,999';
        if ($v < 30000) return '₱20,000 – ₱29,999';
        return '₱30,000 and above';
    }

    private function getIncomeConsolidation($request)
    {
        try {
            $p = ReportPeriod::fromRequest($request);
            $rows = $this->latestCensusRows($p)->values();

            $order = [
                'Below ₱5,000',
                '₱5,000 – ₱9,999',
                '₱10,000 – ₱14,999',
                '₱15,000 – ₱19,999',
                '₱20,000 – ₱29,999',
                '₱30,000 and above',
                'Not Recorded',
            ];
            $counts = $this->countBy($rows, fn($r) => $this->incomeBracket($r->monthly_income), $order);
            $counts = array_filter($counts, fn($c, $k) => !($k === 'Not Recorded' && $c === 0), ARRAY_FILTER_USE_BOTH);

            $zoneCounts = $this->countBy($rows, fn($r) => $r->zone ?: 'No Zone', array_merge($this->zoneNames(), ['No Zone']));
            $zoneCounts = array_filter($zoneCounts, fn($c, $k) => !($k === 'No Zone' && $c === 0), ARRAY_FILTER_USE_BOTH);

            $list = [];
            foreach ($rows as $r) {
                $zone = $r->zone ?: 'No Zone';
                $list[] = [
                    'zone'  => $zone,
                    'name'  => $r->household_number,
                    'cells' => [
                        $r->household_number,
                        $zone,
                        $r->monthly_income !== null ? '₱' . number_format((float) $r->monthly_income, 2) : '—',
                        $this->incomeBracket($r->monthly_income),
                    ],
                ];
            }

            return $this->buildReport(
                'income',
                $this->toRows($counts),
                ['by_zone' => $this->toRows($zoneCounts)],
                ['by_zone' => 'Surveyed Households by Zone'],
                ['Surveyed households', ['No.', 'Household No.', 'Zone', 'Monthly Income', 'Income Bracket']],
                $this->numberedRows($list),
                $request,
                'Household Census Records (latest survey per household; income brackets are fixed ranges)',
                $rows->count()
            );
        } catch (\Exception $e) {
            Log::error('BNS Income Consolidation Error: ' . $e->getMessage());
            return $this->getDefaultConsolidation($request);
        }
    }

    /* ============================================================
     | CHILD HEALTH SERVICES (Vitamin A, deworming, FIC, exclusive breastfeeding)
     ============================================================ */

    private function getChildServicesConsolidation($request)
    {
        try {
            $p = ReportPeriod::fromRequest($request);
            $places = $this->residentPlaces();

            $query = Resident::whereNotNull('birth_date')
                ->where('birth_date', '<=', $p->asOf)
                ->where('birth_date', '>', $p->asOf->copy()->subMonths(60));
            if (Schema::hasColumn('residents', 'vital_status')) {
                $query->where(function ($q) {
                    $q->whereNull('vital_status')->orWhere('vital_status', '!=', 'deceased');
                });
            }
            $children = $query->get(['id', 'first_name', 'middle_name', 'last_name', 'gender', 'birth_date']);

            $tableReady = Schema::hasTable('child_health_services');
            $records = $tableReady && $children->isNotEmpty()
                ? DB::table('child_health_services')
                ->whereIn('resident_id', $children->pluck('id'))
                ->where('service_date', '<=', $p->to->toDateString())
                ->get(['resident_id', 'service_type', 'service_date'])
                : collect();

            $fromDate = $p->from->toDateString();

            // [label, min months, max months, true = must be given inside the period]
            $indicators = [
                'vitamin_a'              => ['Vitamin A Supplementation (6-59 mos)', 6, 59, true],
                'deworming'              => ['Deworming (12-59 mos)', 12, 59, true],
                'fully_immunized'        => ['Fully Immunized Children (0-23 mos)', 0, 23, false],
                'exclusive_breastfeeding' => ['Exclusively Breastfed Infants (0-5 mos)', 0, 5, false],
            ];

            $given = [];
            foreach ($records as $rec) {
                $inPeriod = $rec->service_date >= $fromDate;
                $given[$rec->resident_id][$rec->service_type]['any'] = true;
                if ($inPeriod) {
                    $given[$rec->resident_id][$rec->service_type]['period'] = true;
                }
            }

            $eligible = array_fill_keys(array_keys($indicators), 0);
            $covered  = array_fill_keys(array_keys($indicators), 0);
            $list = [];

            foreach ($children as $child) {
                $months = max(0, (int) Carbon::parse($child->birth_date)->diffInMonths($p->asOf));
                $zone = $this->zoneOf($places, $child->id);
                $cells = [$this->nameOf($child), $child->gender ?? '—', $months, $zone, $this->householdOf($places, $child->id)];

                foreach ($indicators as $key => [$label, $min, $max, $needsPeriod]) {
                    if ($months < $min || $months > $max) {
                        $cells[] = 'n/a';
                        continue;
                    }
                    $eligible[$key]++;
                    $flag = $given[$child->id][$key][$needsPeriod ? 'period' : 'any'] ?? false;
                    if ($flag) {
                        $covered[$key]++;
                    }
                    $cells[] = $flag ? '✓' : '—';
                }

                $list[] = ['zone' => $zone, 'name' => $this->nameOf($child), 'cells' => $cells];
            }

            $breakdown = [];
            $notCovered = [];
            foreach ($indicators as $key => [$label]) {
                $pct = $eligible[$key] > 0 ? round(($covered[$key] / $eligible[$key]) * 100, 1) : 0;
                $breakdown[] = ['category' => $label . ' - coverage', 'count' => $covered[$key], 'percentage' => $pct];
                $notCovered[] = [
                    'category'   => $label,
                    'count'      => $eligible[$key] - $covered[$key],
                    'percentage' => $eligible[$key] > 0 ? round((($eligible[$key] - $covered[$key]) / $eligible[$key]) * 100, 1) : 0,
                ];
            }

            $source = 'Child Health Services (children 0-59 months). Percentage = covered / eligible children.';
            if (!$tableReady) {
                $source = 'Child health services table not found - run the latest migration. All coverage shows 0 until services are recorded.';
            }

            return $this->buildReport(
                'child-services',
                $breakdown,
                [
                    'not_covered' => $notCovered,
                    'by_zone'     => $this->toRows($this->byZoneCounts($children, $places)),
                ],
                ['not_covered' => 'Eligible but Not Yet Covered', 'by_zone' => 'Children 0-59 months by Zone'],
                ['Children 0-59 months', ['No.', 'Child', 'Sex', 'Age (mos)', 'Zone', 'Household No.', 'Vitamin A', 'Deworming', 'Fully Immunized', 'Exclusive BF']],
                $this->numberedRows($list),
                $request,
                $source,
                $children->count()
            );
        } catch (\Exception $e) {
            Log::error('BNS Child Services Consolidation Error: ' . $e->getMessage());
            return $this->getDefaultConsolidation($request);
        }
    }
}
