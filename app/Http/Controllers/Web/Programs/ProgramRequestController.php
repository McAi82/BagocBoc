<?php
// app/Http/Controllers/Web/Programs/ProgramRequestController.php

namespace App\Http\Controllers\Web\Programs;

use App\Http\Controllers\Controller;
use App\Models\Programrequest;
use App\Traits\SendsNotifications;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/**
 * Program requests
 *
 *  - BNS, NDP and Midwives submit a request.
 *  - Barangay Secretary, Barangay Captain and Super Admin approve or reject it.
 *  - On approval the program is created and the approver chooses which users
 *    receive the program notification.
 */
class ProgramRequestController extends Controller
{
    use SendsNotifications;

    private const REQUESTER_ROLES = [
        'Barangay Nutrition Scholar',
        'Nurse Deployment Program',
        'Midwife',
    ];

    private const APPROVER_ROLES = [
        'Super Admin',
        'Barangay Captain',
        'Barangay Secretary',
    ];

    private const TYPE_LABELS = [
        'nutrition'     => 'Nutrition',
        'immunization' => 'Immuniztion',
        'drug'          => 'Drug',
        'sexual_health' => 'Sexual Health',
        'maternal'      => 'Maternal',
        'other'         => 'Other',
    ];

    private const DEEP_LINK = '/barangay-bagocboc/program-requests';

    /* ============================================================
     | LIST / SHOW
     ============================================================ */

    public function index(Request $request)
    {
        [$isApprover, $isRequester] = $this->access();

        if (!$isApprover && !$isRequester) {
            return $this->respondError('You do not have access to program requests.', null, 403);
        }

        $query = Programrequest::with(['requester.resident', 'reviewer.resident']);

        // Requesters only ever see their own; approvers see everything
        if (!$isApprover || $request->boolean('mine')) {
            $query->where('requested_by_user_id', Auth::id());
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('title', 'LIKE', "%{$search}%")
                    ->orWhere('description', 'LIKE', "%{$search}%")
                    ->orWhere('location', 'LIKE', "%{$search}%");
            });
        }

        $perPage = min(max((int) $request->get('per_page', 15), 1), 100);

        $requests = $query->latest()->paginate($perPage)
            ->through(fn(Programrequest $r) => $this->format($r));

        return $this->respondSuccess($requests);
    }

    public function show($id)
    {
        $pr = Programrequest::with(['requester.resident', 'reviewer.resident'])->find($id);

        if (!$pr) {
            return $this->respondNotFound('Program request not found');
        }

        if (!$this->canView($pr)) {
            return $this->respondError('You are not allowed to view this request.', null, 403);
        }

        $data = $this->format($pr);
        $ids = $pr->notified_user_ids ?? [];
        $data['notified_users'] = $this->namesFor(array_slice($ids, 0, 30));
        $data['notified_more'] = max(0, count($ids) - 30);

        return $this->respondSuccess($data);
    }

    /* ============================================================
     | CREATE (BNS / NDP / Midwife)
     ============================================================ */

    public function store(Request $request)
    {
        [, $isRequester] = $this->access();

        if (!$isRequester) {
            return $this->respondError(
                'Only BNS, Nurse Deployment Program and Midwife accounts can request a program.',
                null,
                403
            );
        }

        $validator = Validator::make($request->all(), [
            'title'                => 'required|string|max:255',
            'description'          => 'nullable|string|max:5000',
            'justification'        => 'nullable|string|max:5000',
            'program_type'         => 'required|in:nutrition,immunization,drug,sexual_health,maternal,other',
            'start_date'           => 'required|date',
            'end_date'             => 'required|date|after_or_equal:start_date',
            'location'             => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return $this->respondError('Validation error', $validator->errors(), 422);
        }

        $pr = Programrequest::create($validator->validated() + [
            'requested_by_user_id' => Auth::id(),
            'status'               => 'pending',
        ]);

        // Tell every approver once (a user holding two approver roles gets one notice)
        $requesterName = $this->displayName(Auth::user());
        foreach ($this->approverIds() as $approverId) {
            if ($approverId === Auth::id()) {
                continue;
            }
            $this->notifyUser(
                $approverId,
                '📋 Program Request Awaiting Approval',
                "{$requesterName} requested a new program: '{$pr->title}' (" . self::TYPE_LABELS[$pr->program_type] . ').',
                'program',
                'high',
                self::DEEP_LINK . '?id=' . $pr->id,
                Auth::id(),
                'program_request',
                $pr->id
            );
        }

        return $this->respondSuccess(
            $this->format($pr->load(['requester.resident'])),
            'Program request submitted for approval',
            201
        );
    }

    public function cancel($id)
    {
        $pr = Programrequest::find($id);

        if (!$pr) {
            return $this->respondNotFound('Program request not found');
        }

        if ($pr->requested_by_user_id !== Auth::id()) {
            return $this->respondError('You can only cancel your own request.', null, 403);
        }

        if (!$pr->isPending()) {
            return $this->respondError('Only pending requests can be cancelled.', null, 422);
        }

        $pr->update(['status' => 'cancelled']);

        return $this->respondSuccess($this->format($pr->load(['requester.resident'])), 'Request cancelled');
    }

    /* ============================================================
     | REVIEW (Secretary / Captain / Super Admin)
     ============================================================ */

    /**
     * Audience options for the approval screen:
     * every active user (with roles and the zone they live in) plus the zone list.
     */
    public function recipients()
    {
        [$isApprover] = $this->access();

        if (!$isApprover) {
            return $this->respondError('Only approvers can choose recipients.', null, 403);
        }

        $roles = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->select('user_roles.user_id', 'roles.name')
            ->get()
            ->groupBy('user_id');

        // zone each account's resident currently lives in
        $zoneByUser = DB::table('users as u')
            ->join('resident_households as rh', function ($j) {
                $j->on('rh.resident_id', '=', 'u.resident_id')->where('rh.status', '=', 'active');
            })
            ->join('households as h', 'h.id', '=', 'rh.household_id')
            ->join('household_addresses as a', 'a.id', '=', 'h.address_id')
            ->join('barangay_zones as z', 'z.id', '=', 'a.zone')
            ->select('u.id as user_id', 'z.id as zone_id', 'z.name as zone_name')
            ->get()
            ->unique('user_id')
            ->keyBy('user_id');

        $users = DB::table('users')
            ->leftJoin('residents', 'residents.id', '=', 'users.resident_id')
            ->where('users.account_status', 'active')
            ->where(function ($q) {
                $this->notDeceased($q); // deceased residents are never offered as recipients
            })
            ->select('users.id', 'users.email', 'residents.first_name', 'residents.last_name')
            ->get()
            ->map(function ($u) use ($roles, $zoneByUser) {
                $name = trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? ''));
                $zone = $zoneByUser->get($u->id);

                return [
                    'id'        => (int) $u->id,
                    'name'      => $name !== '' ? $name : $u->email,
                    'email'     => $u->email,
                    'roles'     => ($roles[$u->id] ?? collect())->pluck('name')->values()->all(),
                    'zone_id'   => $zone ? (int) $zone->zone_id : null,
                    'zone_name' => $zone->zone_name ?? null,
                ];
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();

        $zones = DB::table('barangay_zones')
            ->orderBy('zone_number')
            ->get(['id', 'zone_number', 'name'])
            ->map(fn($z) => ['id' => (int) $z->id, 'zone_number' => (int) $z->zone_number, 'name' => $z->name])
            ->all();

        return $this->respondSuccess(['users' => $users, 'zones' => $zones]);
    }

    public function approve(Request $request, $id)
    {
        [$isApprover] = $this->access();

        if (!$isApprover) {
            return $this->respondError('Only the Secretary, Captain or Super Admin can approve requests.', null, 403);
        }

        $pr = Programrequest::with(['requester.resident'])->find($id);

        if (!$pr) {
            return $this->respondNotFound('Program request not found');
        }

        if (!$pr->isPending()) {
            return $this->respondError('Only pending requests can be approved.', null, 422);
        }

        $validator = Validator::make($request->all(), [
            'audience'             => 'required_without:recipient_user_ids|array',
            'audience.everyone'    => 'sometimes|boolean',
            'audience.roles'       => 'sometimes|array',
            'audience.roles.*'     => 'string|exists:roles,name',
            'audience.zone_ids'    => 'sometimes|array',
            'audience.zone_ids.*'  => 'integer|exists:barangay_zones,id',
            'audience.user_ids'    => 'sometimes|array',
            'audience.user_ids.*'  => 'integer',
            'recipient_user_ids'   => 'sometimes|array',   // legacy payload
            'recipient_user_ids.*' => 'integer',
            'remarks'              => 'nullable|string|max:2000',
        ]);

        if ($validator->fails()) {
            return $this->respondError('Validation error', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $recipientIds = $this->resolveAudience($data['audience'] ?? [], $data['recipient_user_ids'] ?? []);

        if (empty($recipientIds)) {
            return $this->respondError(
                'No active users match the audience you selected. Choose at least one group or person.',
                null,
                422
            );
        }

        try {
            DB::transaction(function () use ($pr, $request, $recipientIds) {
                $now = now();

                $programId = DB::table('programs')->insertGetId([
                    'programs'             => $pr->title,
                    'description'          => $pr->description,
                    'start_date'           => $pr->start_date->toDateString(),
                    'end_date'             => $pr->end_date->toDateString(),
                    'program_type'         => $pr->program_type,
                    'status'               => 'planned',
                    'budget'               => $pr->budget,
                    'target_beneficiaries' => $pr->target_beneficiaries,
                    'location'             => $pr->location,
                    'implementing_agency'  => $this->requesterRole($pr->requested_by_user_id),
                    'focal_person_id'      => $pr->requested_by_user_id,
                    'created_at'           => $now,
                    'updated_at'           => $now,
                ]);

                $pr->update([
                    'status'              => 'approved',
                    'reviewed_by_user_id' => Auth::id(),
                    'reviewed_at'         => $now,
                    'review_remarks'      => $request->input('remarks'),
                    'program_id'          => $programId,
                    'notified_user_ids'   => $recipientIds,
                ]);
            });
        } catch (\Throwable $e) {
            Log::error('Program request approval failed', ['id' => $id, 'error' => $e->getMessage()]);

            return $this->respondError('Failed to approve the request: ' . $e->getMessage(), null, 500);
        }

        $pr->refresh()->load(['requester.resident', 'reviewer.resident']);

        $dates   = $pr->start_date->format('M j, Y') . ' - ' . $pr->end_date->format('M j, Y');
        $typeLbl = self::TYPE_LABELS[$pr->program_type];
        $by      = $this->displayName(Auth::user());

        @set_time_limit(0); // large audiences (e.g. all residents) can take a while

        // 1. Selected recipients (the requester gets their own message below)
        foreach ($recipientIds as $userId) {
            if ($userId === $pr->requested_by_user_id) {
                continue;
            }
            $this->notifyUser(
                $userId,
                "📣 New Program: {$pr->title}",
                "{$typeLbl} program '{$pr->title}' ({$dates}"
                    . ($pr->location ? ", {$pr->location}" : '')
                    . ') has been approved by ' . $by . '.',
                'program',
                'normal',
                self::DEEP_LINK . '?id=' . $pr->id,
                Auth::id(),
                'program_request',
                $pr->id
            );
        }

        // 2. The requester
        $this->notifyUser(
            $pr->requested_by_user_id,
            '✅ Program Request Approved',
            "Your program request '{$pr->title}' was approved and created. "
                . count($recipientIds) . ' user(s) were notified.'
                . ($pr->review_remarks ? " Remarks: {$pr->review_remarks}" : ''),
            'program',
            'high',
            self::DEEP_LINK . '?id=' . $pr->id,
            Auth::id(),
            'program_request',
            $pr->id
        );

        $data = $this->format($pr);
        $data['notified_users'] = $this->namesFor(array_slice($recipientIds, 0, 30));
        $data['notified_more'] = max(0, count($recipientIds) - 30);

        return $this->respondSuccess($data, 'Request approved and program created');
    }

    public function reject(Request $request, $id)
    {
        [$isApprover] = $this->access();

        if (!$isApprover) {
            return $this->respondError('Only the Secretary, Captain or Super Admin can reject requests.', null, 403);
        }

        $pr = Programrequest::with(['requester.resident'])->find($id);

        if (!$pr) {
            return $this->respondNotFound('Program request not found');
        }

        if (!$pr->isPending()) {
            return $this->respondError('Only pending requests can be rejected.', null, 422);
        }

        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|max:2000',
        ]);

        if ($validator->fails()) {
            return $this->respondError('Validation error', $validator->errors(), 422);
        }

        $pr->update([
            'status'              => 'rejected',
            'reviewed_by_user_id' => Auth::id(),
            'reviewed_at'         => now(),
            'review_remarks'      => $request->reason,
        ]);

        $this->notifyUser(
            $pr->requested_by_user_id,
            '❌ Program Request Rejected',
            "Your program request '{$pr->title}' was rejected. Reason: {$request->reason}",
            'program',
            'high',
            self::DEEP_LINK . '?id=' . $pr->id,
            Auth::id(),
            'program_request',
            $pr->id
        );

        return $this->respondSuccess($this->format($pr->load(['reviewer.resident'])), 'Request rejected');
    }

    /* ============================================================
     | HELPERS
     ============================================================ */

    /**
     * Turn the approver's audience choices into a list of ACTIVE user ids.
     * Accounts that belong to a deceased resident are always left out.
     *
     * audience = {
     *   everyone: bool,        // every active account
     *   roles:    string[],    // users holding any of these roles
     *   zone_ids: int[],       // users whose resident lives in these zones
     *   user_ids: int[],       // hand-picked people
     * }
     */
    private function resolveAudience(array $audience, array $legacyUserIds = []): array
    {
        $active = fn() => DB::table('users')
            ->where('users.account_status', 'active')
            ->where(function ($q) {
                $this->notDeceased($q);
            });
        $ids = [];

        if (!empty($audience['everyone'])) {
            $ids = array_merge($ids, $active()->pluck('users.id')->all());
        } else {
            if (!empty($audience['roles'])) {
                $roleNames = $audience['roles'];
                $ids = array_merge($ids, $active()
                    ->whereIn('users.id', function ($s) use ($roleNames) {
                        $s->select('user_roles.user_id')
                            ->from('user_roles')
                            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
                            ->whereIn('roles.name', $roleNames);
                    })
                    ->pluck('users.id')
                    ->all());
            }

            if (!empty($audience['zone_ids'])) {
                $zoneIds = $audience['zone_ids'];
                $ids = array_merge($ids, $active()
                    ->whereIn('users.resident_id', function ($s) use ($zoneIds) {
                        $s->select('rh.resident_id')
                            ->from('resident_households as rh')
                            ->join('households as h', 'h.id', '=', 'rh.household_id')
                            ->join('household_addresses as a', 'a.id', '=', 'h.address_id')
                            ->where('rh.status', 'active')
                            ->whereIn('a.zone', $zoneIds);
                    })
                    ->pluck('users.id')
                    ->all());
            }
        }

        $specific = array_values(array_unique(array_map(
            'intval',
            array_merge($audience['user_ids'] ?? [], $legacyUserIds)
        )));

        foreach (array_chunk($specific, 500) as $chunk) {
            $ids = array_merge($ids, $active()->whereIn('users.id', $chunk)->pluck('users.id')->all());
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Exclude accounts whose resident is deceased (vital_status, or status, = 'deceased').
     * Apply inside a where() closure on a query that selects from `users`.
     */
    private function notDeceased($query)
    {
        return $query->whereNotExists(function ($s) {
            $s->select(DB::raw(1))
                ->from('residents as dr')
                ->whereColumn('dr.id', 'users.resident_id')
                ->where(function ($w) {
                    $w->where('dr.status', 'deceased');
                    if (Schema::hasColumn('residents', 'vital_status')) {
                        $w->orWhere('dr.vital_status', 'deceased');
                    }
                });
        });
    }

    /** @return array{0:bool,1:bool} [isApprover, isRequester] */
    private function access(): array
    {
        $roles = $this->roleNames(Auth::id());

        return [
            count(array_intersect($roles, self::APPROVER_ROLES)) > 0,
            count(array_intersect($roles, self::REQUESTER_ROLES)) > 0,
        ];
    }

    private function canView(Programrequest $pr): bool
    {
        [$isApprover] = $this->access();

        return $isApprover || $pr->requested_by_user_id === Auth::id();
    }

    private function roleNames(?int $userId): array
    {
        if (!$userId) {
            return [];
        }

        return DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $userId)
            ->pluck('roles.name')
            ->all();
    }

    private function requesterRole(int $userId): string
    {
        return array_values(array_intersect($this->roleNames($userId), self::REQUESTER_ROLES))[0]
            ?? 'Barangay Health Office';
    }

    /** Distinct ids of active users holding any approver role. */
    private function approverIds(): array
    {
        return DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->join('users', 'users.id', '=', 'user_roles.user_id')
            ->whereIn('roles.name', self::APPROVER_ROLES)
            ->where('users.account_status', 'active')
            ->distinct()
            ->pluck('user_roles.user_id')
            ->map(fn($id) => (int) $id)
            ->all();
    }

    private function displayName($user): string
    {
        if (!$user) {
            return 'Unknown';
        }

        $user->loadMissing('resident');

        return $user->resident?->full_name ?: $user->email;
    }

    private function namesFor(array $userIds): array
    {
        if (empty($userIds)) {
            return [];
        }

        return DB::table('users')
            ->leftJoin('residents', 'residents.id', '=', 'users.resident_id')
            ->whereIn('users.id', $userIds)
            ->select('users.id', 'users.email', 'residents.first_name', 'residents.last_name')
            ->get()
            ->map(function ($u) {
                $name = trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? ''));

                return ['id' => (int) $u->id, 'name' => $name !== '' ? $name : $u->email];
            })
            ->values()
            ->all();
    }

    private function format(Programrequest $r): array
    {
        return [
            'id'                   => $r->id,
            'title'                => $r->title,
            'description'          => $r->description,
            'justification'        => $r->justification,
            'program_type'         => $r->program_type,
            'program_type_label'   => self::TYPE_LABELS[$r->program_type] ?? $r->program_type,
            'start_date'           => $r->start_date?->toDateString(),
            'end_date'             => $r->end_date?->toDateString(),
            'location'             => $r->location,
            'status'               => $r->status,
            'review_remarks'       => $r->review_remarks,
            'reviewed_at'          => $r->reviewed_at?->toIso8601String(),
            'program_id'           => $r->program_id,
            'notified_count'       => count($r->notified_user_ids ?? []),
            'requested_by_user_id' => $r->requested_by_user_id,
            'requester_name'       => $r->requester ? $this->displayName($r->requester) : null,
            'requester_role'       => $this->requesterRole($r->requested_by_user_id),
            'reviewer_name'        => $r->reviewer ? $this->displayName($r->reviewer) : null,
            'created_at'           => $r->created_at?->toIso8601String(),
        ];
    }
}
