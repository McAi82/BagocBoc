<?php
// app/Http/Controllers/Mobile/Zone/ZoneController.php

namespace App\Http\Controllers\Mobile\Zone;

use App\Http\Controllers\Controller;
use App\Models\AccountActivation;
use App\Models\FrontDeskRequest;
use App\Models\Resident;
use App\Models\User;
use App\Models\Household;
use App\Models\HouseholdCensusRecord;
use App\Models\FoodProductionType;
use App\Models\HouseholdEnvironment;
use App\Models\HouseGeotag;
use App\Models\RecordActivityLog;
use App\Models\ResidentConfirmation;
use App\Models\ZoneCheckIn;
use App\Traits\ResolvesZones;
use App\Traits\SendsNotifications;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ZoneController extends Controller
{
    use SendsNotifications, ResolvesZones;

    // ============================================================
    // STATS (was ZoneStatsController)
    // ============================================================
    public function residents(Request $request)
    {
        try {
            $query = Resident::with([
                'households.address.barangayZone',
            ])->where('status', 'active');

            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('first_name', 'LIKE', "%{$search}%")
                        ->orWhere('last_name', 'LIKE', "%{$search}%");
                });
            }

            $residents = $query->orderBy('last_name')->get()->map(function ($r) {
                $household = $r->households->first();
                return [
                    'id' => $r->id,
                    'first_name' => $r->first_name,
                    'middle_name' => $r->middle_name,
                    'last_name' => $r->last_name,
                    'full_name' => $r->full_name,
                    'gender' => $r->gender,
                    'age' => $r->age,
                    'birth_date' => $r->birth_date,
                    'civil_status' => $r->civil_status,
                    'phone_number' => $r->phone_number,
                    'household_id' => $household?->id,
                    'household_number' => $household?->household_number,
                    'address' => $household?->address?->street,
                    'zone_name' => $household?->address?->barangayZone?->name,
                    'zone_id' => $household?->address?->zone,
                ];
            });

            return $this->respondSuccess($residents);
        } catch (\Exception $e) {
            Log::error('Zone residents error: ' . $e->getMessage());
            return $this->respondError('Failed to fetch residents', null, 500);
        }
    }
    public function indexStats()
    {
        try {
            $stats = [
                'pendingRequests'       => $this->getPendingRequests(),
                'pendingRegistrations'  => $this->getPendingRegistrations(),
                'totalResidents'        => $this->getTotalResidents(),
                'totalCompliance'       => 0,
            ];

            return response()->json([
                'success' => true,
                'message' => 'Stats retrieved successfully',
                'data'    => $stats,
            ], 200);
        } catch (\Exception $e) {
            Log::error('Zone stats error: ' . $e->getMessage());

            return response()->json([
                'success' => true,
                'message' => 'Stats retrieved with defaults',
                'data'    => [
                    'pendingRequests'      => 0,
                    'pendingRegistrations' => 0,
                    'totalResidents'       => Resident::count(),
                    'totalCompliance'      => 0,
                ],
            ], 200);
        }
    }

    // ============================================================
    // CHECK-INS (was ZoneCheckInController)
    // ============================================================

    public function indexCheckIns(Request $request)
    {
        $query = ZoneCheckIn::with(['zoneLeader', 'zone']);

        if ($request->has('zone_id')) {
            $query->where('zone_id', $request->zone_id);
        }

        if ($request->has('date')) {
            $query->whereDate('checked_in_at', $request->date);
        }

        $checkIns = $query->latest()->paginate(20);
        return $this->respondSuccess($checkIns);
    }

    public function stats()
    {
        try {
            $stats = [
                'pendingRequests'      => FrontDeskRequest::where('status', 'pending')->count(),
                'pendingRegistrations' => AccountActivation::where('status', 'pending')->count(),
                'totalResidents'       => Resident::count(),
                'totalCompliance'      => 0,
            ];

            return $this->respondSuccess($stats);
        } catch (\Exception $e) {
            return $this->respondSuccess([
                'pendingRequests'      => 0,
                'pendingRegistrations' => 0,
                'totalResidents'       => Resident::count(),
                'totalCompliance'      => 0,
            ]);
        }
    }

    public function storeCheckIn(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'zone_id'     => 'required|exists:barangay_zones,id',
            'latitude'    => 'nullable|numeric',
            'longitude'   => 'nullable|numeric',
            'notes'       => 'nullable|string',
            'status'      => 'required|in:clear,needs_attention,urgent',
            'findings'    => 'nullable|string',
            'attachments' => 'nullable|array',
        ]);

        if ($validator->fails()) {
            return $this->respondError('Validation error', $validator->errors(), 422);
        }

        $checkIn = ZoneCheckIn::create([
            'zone_leader_id' => Auth::id(),
            'zone_id'        => $request->zone_id,
            'latitude'       => $request->latitude,
            'longitude'      => $request->longitude,
            'notes'          => $request->notes,
            'status'         => $request->status,
            'findings'       => $request->findings,
            'attachments'    => $request->attachments,
            'checked_in_at'  => now(),
        ]);

        if (in_array($request->status, ['needs_attention', 'urgent'])) {
            $zone = \App\Models\BarangayZone::find($request->zone_id);
            $zoneName = $zone ? $zone->name : "Zone #{$request->zone_id}";

            $emoji    = $request->status === 'urgent' ? '🚨' : '⚠️';
            $priority = $request->status === 'urgent' ? 'high' : 'normal';

            $message = "{$zoneName}: " . ($request->findings ?: 'Needs attention');
            if ($request->notes) {
                $message .= "\n\nNotes: {$request->notes}";
            }

            $this->notifyRoles(
                ['Barangay Captain', 'Barangay Secretary'],
                "{$emoji} Zone Check-In: {$request->status}",
                $message,
                'zone',
                $priority,
                '/zone/check-ins/' . $checkIn->id,
                Auth::id()
            );
        }

        return $this->respondSuccess(
            $checkIn->load(['zoneLeader', 'zone']),
            'Check-in recorded successfully',
            201
        );
    }

    public function myCheckIns()
    {
        $checkIns = ZoneCheckIn::with(['zone'])
            ->where('zone_leader_id', Auth::id())
            ->latest()->get();

        return $this->respondSuccess($checkIns);
    }

    public function showCheckIn($id)
    {
        $checkIn = ZoneCheckIn::with(['zoneLeader', 'zone'])->find($id);

        if (!$checkIn) {
            return $this->respondNotFound('Check-in not found');
        }

        return $this->respondSuccess($checkIn);
    }

    // ============================================================
    // REGISTRATION APPROVAL (was RegistrationApprovalController)
    // ============================================================

    public function submit(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'resident_id'  => 'required|exists:residents,id',
                'household_id' => 'required|exists:households,id',
                'notes'        => 'nullable|string',
                'census_data'  => 'nullable|array',
                'geotag_data'  => 'nullable|array',
            ]);

            if ($validator->fails()) {
                return $this->respondError('Validation error', $validator->errors(), 422);
            }

            DB::beginTransaction();

            $resident = Resident::find($request->resident_id);
            $resident->status = 'pending';
            $resident->save();

            $household = Household::find($request->household_id);
            $household->status = 'pending';
            $household->save();

            $census = null;
            if ($request->has('census_data') && $request->census_data) {
                $census = $this->saveCensusData($request->household_id, $request->census_data);
            }

            if ($request->has('geotag_data') && $request->geotag_data) {
                $this->saveGeotagData($request->household_id, $request->geotag_data);
            }

            RecordActivityLog::create([
                'encoded_by'   => Auth::id(),
                'record_id'    => $resident->id,
                'record_type'  => Resident::class,
                'action'       => 'Submitted for Approval',
                'data_status'  => 'Pending',
                'details'      => "Resident registration submitted for Zone Leader approval by " . Auth::user()->email,
            ]);

            RecordActivityLog::create([
                'encoded_by'   => Auth::id(),
                'record_id'    => $household->id,
                'record_type'  => Household::class,
                'action'       => 'Submitted for Approval',
                'data_status'  => 'Pending',
                'details'      => "Household registration submitted for Zone Leader approval by " . Auth::user()->email,
            ]);

            $this->notifyZoneLeaders($resident, $household, $request->notes);

            DB::commit();

            return $this->respondSuccess([
                'resident_id'  => $resident->id,
                'household_id' => $household->id,
                'census_id'    => $census->id ?? null,
                'status'       => 'pending',
                'message'      => 'Registration submitted for approval successfully',
            ], 'Registration submitted for approval');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Submit registration error: ' . $e->getMessage());
            return $this->respondError('Failed to submit registration: ' . $e->getMessage(), null, 500);
        }
    }

    public function pending()
    {
        try {
            $zoneId = $this->getZoneLeaderZone(Auth::id());

            $query = Resident::with([
                'households',
                'households.address',
                'households.address.barangayZone',
                'households.censusRecords',
            ])->where('status', 'pending');

            if ($zoneId) {
                $query->where(function ($q) use ($zoneId) {
                    $q->whereHas('households.address', function ($sub) use ($zoneId) {
                        $sub->where('zone', $zoneId);
                    });
                    $q->orWhereDoesntHave('households');
                });
            }

            $residents = $query->latest()->get();

            $data = $residents->map(function ($resident) {
                $household = $resident->households->first();
                $census    = $household ? $household->censusRecords->first() : null;
                $address   = $household?->address;
                $zone      = $address?->barangayZone;

                return [
                    'id'                         => $resident->id,
                    'resident_id'                => $resident->id,
                    'resident_name'              => trim(
                        ($resident->first_name ?? '') . ' ' .
                            ($resident->last_name ?? '')
                    ),
                    'first_name'                 => $resident->first_name,
                    'last_name'                  => $resident->last_name,
                    'middle_name'                => $resident->middle_name,
                    'gender'                     => $resident->gender,
                    'birth_date'                 => $resident->birth_date,
                    'phone_number'               => $resident->phone_number,
                    'email'                      => $resident->email,
                    'household_id'               => $household?->id,
                    'household_number'           => $household?->household_number,
                    'household_tracking_number'  => $household?->household_tracking_number,
                    'address'                    => $address?->street,
                    'zone_name'                  => $zone?->name,
                    'zone_id'                    => $address?->zone,
                    'submitted_at'               => $resident->created_at?->toISOString(),
                    'status'                     => $resident->status,
                    'notes'                      => $resident->remarks ?? null,
                    'census_id'                  => $census?->id,
                    'census_status'              => $census?->data_status,
                ];
            });

            return $this->respondSuccess(
                $data,
                'Pending registrations retrieved successfully'
            );
        } catch (\Exception $e) {
            return $this->respondError(
                'Failed to get pending registrations: ' . $e->getMessage(),
                null,
                500
            );
        }
    }

    public function getStatus($residentId)
    {
        try {
            $resident = Resident::with(['households', 'households.censusRecords'])->find($residentId);

            if (!$resident) {
                return $this->respondNotFound('Resident not found');
            }

            $submissionLog = RecordActivityLog::where('record_id', $residentId)
                ->where('record_type', Resident::class)
                ->where('action', 'Submitted for Approval')
                ->where('encoded_by', Auth::id())
                ->first();

            $creationLog = RecordActivityLog::where('record_id', $residentId)
                ->where('record_type', Resident::class)
                ->whereIn('action', ['Created Residents', 'created'])
                ->where('encoded_by', Auth::id())
                ->first();

            $isOwner = $submissionLog !== null || $creationLog !== null;

            if (!$isOwner) {
                $user = User::with('roles')->find(Auth::id());
                $isZoneLeader = $user->roles->contains('name', 'Zone Leader');

                if (!$isZoneLeader) {
                    return $this->respondForbidden('You do not have permission to check this resident\'s status.');
                }
            }

            $latestLog = RecordActivityLog::where('record_id', $residentId)
                ->where('record_type', Resident::class)
                ->whereIn('action', ['Approved', 'Rejected', 'Submitted for Approval'])
                ->latest()->first();

            $status     = 'pending';
            $reason     = null;
            $approvedAt = null;
            $approvedBy = null;

            if ($latestLog) {
                if ($latestLog->action === 'Approved') {
                    $status     = 'approved';
                    $approvedAt = $latestLog->created_at;
                    $approvedBy = $latestLog->encoder->email ?? null;
                } elseif ($latestLog->action === 'Rejected') {
                    $status = 'rejected';
                    $reason = $latestLog->details;
                }
            }

            if ($resident->status === 'active')   $status = 'approved';
            elseif ($resident->status === 'inactive') $status = 'rejected';

            $household = $resident->households->first();
            $census    = $household ? $household->censusRecords->first() : null;

            return $this->respondSuccess([
                'resident_id'       => $residentId,
                'resident_name'     => $resident->first_name . ' ' . $resident->last_name,
                'status'            => $status,
                'reason'            => $reason,
                'approved_at'       => $approvedAt,
                'approved_by'       => $approvedBy,
                'submitted_at'      => $resident->created_at->toISOString(),
                'is_owner'          => $isOwner,
                'census_id'         => $census ? $census->id : null,
                'census_status'     => $census ? $census->data_status : null,
                'household_id'      => $household ? $household->id : null,
                'household_status'  => $household ? $household->status : null,
            ], 'Status retrieved successfully');
        } catch (\Exception $e) {
            return $this->respondError('Failed to get status: ' . $e->getMessage(), null, 500);
        }
    }

    /**
     * Approve a pending resident registration.
     *
     * ⚠️ IMPORTANT: This method does NOT create a User account.
     * The resident self-registers via the mobile app (OTP flow).
     * Creating the User here would block that flow with a false
     * "account already exists" error.
     */
    public function approve($id)
    {
        try {
            DB::beginTransaction();

            $resident = Resident::with(['households'])->find($id);
            if (!$resident) {
                return $this->respondNotFound('Resident not found');
            }

            if ($resident->status !== 'pending') {
                return $this->respondError('Only pending registrations can be approved', null, 422);
            }

            // ── 1. Activate the resident ─────────────────────────
            $resident->status = 'active';
            $resident->save();

            // ── 2. Activate the household + census record ────────
            $household     = $resident->households->first();
            $censusRecord  = null;

            if ($household) {
                $household->status = 'active';
                $household->save();

                $censusRecord = HouseholdCensusRecord::where('household_id', $household->id)
                    ->where('data_status', 'Pending')
                    ->first();

                if ($censusRecord) {
                    $censusRecord->update(['data_status' => 'Approved']);
                }
            }

            // ── 3. DO NOT create a User account here ─────────────
            // The resident will register themselves via the mobile
            // app and verify their email with an OTP. The User row
            // is only created in AuthController::verifyRegistrationOtp().
            $user = null;

            // ── 4. Log the approval ──────────────────────────────
            RecordActivityLog::create([
                'encoded_by'  => Auth::id(),
                'record_id'   => $resident->id,
                'record_type' => Resident::class,
                'action'      => 'Approved',
                'data_status' => 'Active',
                'details'     => "Registration approved by Zone Leader: " . Auth::user()->email,
            ]);

            if ($censusRecord) {
                RecordActivityLog::create([
                    'encoded_by'  => Auth::id(),
                    'record_id'   => $censusRecord->id,
                    'record_type' => HouseholdCensusRecord::class,
                    'action'      => 'Approved',
                    'data_status' => 'Approved',
                    'details'     => "Census record approved by Zone Leader: " . Auth::user()->email,
                ]);
            }

            // ── 5. Notify the submitting BHW ─────────────────────
            $this->notifySubmittingBHWs($resident, 'approved');

            DB::commit();

            return $this->respondSuccess([
                'resident_id'       => $resident->id,
                'resident_name'     => $resident->first_name . ' ' . $resident->last_name,
                'user_id'           => null, // no User created here anymore
                'status'            => 'approved',
                'household_id'      => $household ? $household->id : null,
                'household_status'  => $household ? $household->status : null,
                'census_id'         => $censusRecord->id ?? null,
                'census_status'     => $censusRecord->data_status ?? null,
                'message'           => 'Registration approved successfully',
            ], 'Registration approved successfully');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Approve registration error: ' . $e->getMessage());
            return $this->respondError('Failed to approve registration: ' . $e->getMessage(), null, 500);
        }
    }

    public function reject(Request $request, $id)
    {
        try {
            $validator = Validator::make($request->all(), [
                'reason' => 'required|string|max:500',
            ]);

            if ($validator->fails()) {
                return $this->respondError('Validation error', $validator->errors(), 422);
            }

            DB::beginTransaction();

            $resident = Resident::find($id);
            if (!$resident) {
                return $this->respondNotFound('Resident not found');
            }

            if ($resident->status !== 'pending') {
                return $this->respondError('Only pending registrations can be rejected', null, 422);
            }

            $resident->status  = 'inactive';
            $resident->remarks = $request->reason;
            $resident->save();

            $household    = $resident->households->first();
            $censusRecord = null;

            if ($household) {
                $household->status = 'inactive';
                $household->save();

                $censusRecord = HouseholdCensusRecord::where('household_id', $household->id)
                    ->where('data_status', 'Pending')
                    ->first();

                if ($censusRecord) {
                    $censusRecord->update(['data_status' => 'Rejected']);
                }
            }

            RecordActivityLog::create([
                'encoded_by'  => Auth::id(),
                'record_id'   => $resident->id,
                'record_type' => Resident::class,
                'action'      => 'Rejected',
                'data_status' => 'Inactive',
                'details'     => "Registration rejected by Zone Leader: " . Auth::user()->email . ". Reason: " . $request->reason,
            ]);

            if ($censusRecord) {
                RecordActivityLog::create([
                    'encoded_by'  => Auth::id(),
                    'record_id'   => $censusRecord->id,
                    'record_type' => HouseholdCensusRecord::class,
                    'action'      => 'Rejected',
                    'data_status' => 'Rejected',
                    'details'     => "Census record rejected by Zone Leader: " . Auth::user()->email . ". Reason: " . $request->reason,
                ]);
            }

            $this->notifySubmittingBHWs($resident, 'rejected', $request->reason);

            DB::commit();

            return $this->respondSuccess([
                'resident_id'  => $resident->id,
                'resident_name' => $resident->first_name . ' ' . $resident->last_name,
                'status'       => 'rejected',
                'reason'       => $request->reason,
                'household_id' => $household ? $household->id : null,
                'census_id'    => $censusRecord->id ?? null,
                'census_status' => $censusRecord->data_status ?? null,
                'message'      => 'Registration rejected successfully',
            ], 'Registration rejected');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Reject registration error: ' . $e->getMessage());
            return $this->respondError('Failed to reject registration: ' . $e->getMessage(), null, 500);
        }
    }

    public function pendingConfirmations()
    {
        try {
            $userId = Auth::id();

            $query = ResidentConfirmation::with([
                'resident',
                'resident.households',
                'resident.households.address',
                'resident.households.address.barangayZone',
                'requestedBy',
                'requestedBy.resident',
                'zoneLeader',
                'zoneLeader.resident',
            ])->where('status', 'pending');

            $rows = (clone $query)->where('zone_leader_id', $userId)->latest()->get();

            if ($rows->isEmpty()) {
                $rows = ResidentConfirmation::with([
                    'resident',
                    'resident.households',
                    'resident.households.address',
                    'resident.households.address.barangayZone',
                    'requestedBy',
                    'requestedBy.resident',
                    'zoneLeader',
                    'zoneLeader.resident',
                ])
                    ->where('status', 'pending')
                    ->latest()
                    ->get();
            }

            $data = $rows->map(function ($c) {
                $resident  = $c->resident;
                $household = $resident?->households?->first();
                $address   = $household?->address;
                $zone      = $address?->barangayZone;

                $requestedByName = null;
                if ($c->requestedBy) {
                    $requestedByName =
                        $c->requestedBy->resident?->full_name
                        ?? $c->requestedBy->email;
                }

                return [
                    'id'                         => $c->id,
                    'resident_id'                => $c->resident_id,
                    'resident_name'              => $resident
                        ? trim(($resident->first_name ?? '') . ' ' . ($resident->last_name ?? ''))
                        : 'Unknown',
                    'first_name'                 => $resident?->first_name,
                    'last_name'                  => $resident?->last_name,
                    'middle_name'                => $resident?->middle_name,
                    'gender'                     => $resident?->gender,
                    'birth_date'                 => $resident?->birth_date,
                    'phone_number'               => $resident?->phone_number,
                    'email'                      => $resident?->email,
                    'household_id'               => $household?->id,
                    'household_number'           => $household?->household_number,
                    'household_tracking_number'  => $household?->household_tracking_number,
                    'address'                    => $address?->street,
                    'zone_name'                  => $zone?->name,
                    'zone_id'                    => $address?->zone,
                    'status'                     => $c->status,
                    'notes'                      => $c->notes,
                    'submitted_at'               => $c->created_at?->toISOString(),
                    'requested_at'               => $c->created_at?->toISOString(),
                    'requested_by_name'          => $requestedByName,
                    'zone_leader_name'           => $c->zoneLeader?->resident?->full_name
                        ?? $c->zoneLeader?->email,
                ];
            });

            return $this->respondSuccess($data, 'Pending confirmations retrieved successfully');
        } catch (\Exception $e) {
            Log::error('pendingConfirmations() error: ' . $e->getMessage());
            return $this->respondError('Failed to get pending confirmations: ' . $e->getMessage(), null, 500);
        }
    }

    public function confirmConfirmation($id)
    {
        try {
            $confirmation = ResidentConfirmation::find($id);

            if (!$confirmation) {
                return $this->respondNotFound('Confirmation not found');
            }

            if ($confirmation->status !== 'pending') {
                return $this->respondError('This confirmation request is already processed', null, 422);
            }

            $confirmation->update([
                'status'       => 'confirmed',
                'confirmed_at' => now(),
            ]);

            try {
                $resident = Resident::find($confirmation->resident_id);
                $residentName = $resident
                    ? trim($resident->first_name . ' ' . $resident->last_name)
                    : 'Resident';

                if ($confirmation->requested_by_user_id) {
                    $this->notifyUser(
                        $confirmation->requested_by_user_id,
                        '✅ Resident Confirmed',
                        "The resident {$residentName} has been confirmed by the Zone Leader.",
                        'confirmation',
                        'normal',
                        '/residents/confirmations/' . $confirmation->id,
                        Auth::id(),
                        'resident_confirmation',
                        $confirmation->id
                    );
                }
            } catch (\Exception $e) {
                Log::error('Confirm notify error: ' . $e->getMessage());
            }

            return $this->respondSuccess(
                $confirmation->load(['resident', 'requestedBy', 'zoneLeader']),
                'Resident confirmed successfully'
            );
        } catch (\Exception $e) {
            Log::error('confirmConfirmation error: ' . $e->getMessage());
            return $this->respondError('Failed to confirm resident: ' . $e->getMessage(), null, 500);
        }
    }

    public function rejectConfirmation(Request $request, $id)
    {
        try {
            $validator = Validator::make($request->all(), [
                'reason' => 'required|string|max:500',
            ]);

            if ($validator->fails()) {
                return $this->respondError('Validation error', $validator->errors(), 422);
            }

            $confirmation = ResidentConfirmation::find($id);

            if (!$confirmation) {
                return $this->respondNotFound('Confirmation not found');
            }

            if ($confirmation->status !== 'pending') {
                return $this->respondError('This confirmation request is already processed', null, 422);
            }

            $confirmation->update([
                'status'           => 'rejected',
                'rejected_at'      => now(),
                'rejection_reason' => $request->reason,
            ]);

            try {
                $resident = Resident::find($confirmation->resident_id);
                $residentName = $resident
                    ? trim($resident->first_name . ' ' . $resident->last_name)
                    : 'Resident';

                if ($confirmation->requested_by_user_id) {
                    $this->notifyUser(
                        $confirmation->requested_by_user_id,
                        '❌ Resident Confirmation Rejected',
                        "The resident {$residentName} was rejected. Reason: {$request->reason}",
                        'confirmation',
                        'high',
                        '/residents/confirmations/' . $confirmation->id,
                        Auth::id(),
                        'resident_confirmation',
                        $confirmation->id
                    );
                }
            } catch (\Exception $e) {
                Log::error('Reject notify error: ' . $e->getMessage());
            }

            return $this->respondSuccess($confirmation, 'Resident rejected');
        } catch (\Exception $e) {
            Log::error('rejectConfirmation error: ' . $e->getMessage());
            return $this->respondError('Failed to reject resident: ' . $e->getMessage(), null, 500);
        }
    }

    // ============================================================
    // PRIVATE HELPERS
    // ============================================================

    private function getPendingRequests()
    {
        try {
            if (class_exists('App\Models\FrontDeskRequest')) {
                return FrontDeskRequest::where('status', 'pending')->count();
            }
            return 0;
        } catch (\Exception $e) {
            return 0;
        }
    }

    private function getPendingRegistrations()
    {
        try {
            if (class_exists('App\Models\AccountActivation')) {
                return AccountActivation::where('status', 'pending')->count();
            }
            return 0;
        } catch (\Exception $e) {
            return 0;
        }
    }

    private function getTotalResidents()
    {
        try {
            return Resident::count();
        } catch (\Exception $e) {
            return 0;
        }
    }

    private function saveCensusData($householdId, $censusData)
    {
        $year = $censusData['census_year'] ?? date('Y');

        $existingCensus = HouseholdCensusRecord::where('household_id', $householdId)
            ->where('census_year', $year)
            ->first();

        if ($existingCensus) {
            $existingCensus->update([
                'census_date'    => $censusData['census_date'] ?? now(),
                'monthly_income' => $censusData['monthly_income'] ?? null,
                'data_status'    => 'Pending',
            ]);
            $census = $existingCensus;
        } else {
            $census = HouseholdCensusRecord::create([
                'household_id'   => $householdId,
                'census_year'    => $year,
                'census_date'    => $censusData['census_date'] ?? now(),
                'monthly_income' => $censusData['monthly_income'] ?? null,
                'encoded_by'     => Auth::id(),
                'data_status'    => 'Pending',
            ]);
        }

        // Only keep keys the model accepts (includes has_electricity).
        if (isset($censusData['environment']) && is_array($censusData['environment'])) {
            $environment = array_intersect_key(
                $censusData['environment'],
                array_flip((new HouseholdEnvironment())->getFillable())
            );
            unset($environment['household_census_id']);

            HouseholdEnvironment::updateOrCreate(
                ['household_census_id' => $census->id],
                $environment
            );
        }

        // Food production types (pivot: census_food_productions)
        if (isset($censusData['food_production_type_ids']) && is_array($censusData['food_production_type_ids'])) {
            $validIds = FoodProductionType::whereIn('id', $censusData['food_production_type_ids'])->pluck('id')->all();
            $census->foodProductionTypes()->sync($validIds);
        }

        return $census;
    }

    private function saveGeotagData($householdId, $geotagData)
    {
        HouseGeotag::updateOrCreate(
            ['household_id' => $householdId],
            [
                'latitude'    => $geotagData['latitude'] ?? 0,
                'longitude'   => $geotagData['longitude'] ?? 0,
                'captured_at' => $geotagData['captured_at'] ?? now(),
            ]
        );
    }

    // ══════════════════════════════════════════════════════════════
    // REMOVED: createUserAccount()
    //
    // This method used to auto-create a User row with a synthetic
    // email (firstname.lastname@barangay.com) whenever a Zone Leader
    // approved a resident registration.
    //
    // That behaviour is now obsolete:
    //   • Residents self-register via the mobile app
    //   • The User row is created only in
    //     AuthController::verifyRegistrationOtp()
    //   • Creating users here blocks the OTP registration flow
    //     with a false "account already exists" error
    // ══════════════════════════════════════════════════════════════

    private function notifySubmittingBHWs($resident, string $status, ?string $reason = null)
    {
        try {
            $submitterIds = RecordActivityLog::where('record_id', $resident->id)
                ->where('record_type', Resident::class)
                ->where('action', 'Submitted for Approval')
                ->pluck('encoded_by')
                ->unique()
                ->toArray();

            if (empty($submitterIds)) {
                $submitterIds = User::whereHas('roles', function ($q) {
                    $q->where('name', 'Barangay Health Worker');
                })->pluck('id')->toArray();
            }

            if (empty($submitterIds)) return;

            $residentName = "{$resident->first_name} {$resident->last_name}";

            if ($status === 'approved') {
                $this->notify(
                    $submitterIds,
                    '✅ Registration Approved',
                    "The registration for {$residentName} has been approved by the Zone Leader.",
                    'registration',
                    'high',
                    '/registrations/status/' . $resident->id,
                    Auth::id(),
                    'resident',
                    $resident->id
                );
            } else {
                $this->notify(
                    $submitterIds,
                    '❌ Registration Rejected',
                    "The registration for {$residentName} was rejected. Reason: " . ($reason ?? 'Not specified'),
                    'registration',
                    'high',
                    '/registrations/status/' . $resident->id,
                    Auth::id(),
                    'resident',
                    $resident->id
                );
            }
        } catch (\Exception $e) {
            Log::error('Notify BHW error: ' . $e->getMessage());
        }
    }

    private function notifyZoneLeaders($resident, $household, $notes)
    {
        try {
            $zoneId = $household?->address?->zone
                ?? $resident->households()->first()?->address?->zone;

            if (!$zoneId) {
                Log::warning('Cannot notify zone leaders — no zone found for registration', [
                    'resident_id'  => $resident->id,
                    'household_id' => $household?->id,
                ]);
                return;
            }

            $message  = "New registration submitted for approval.\n";
            $message .= "Resident: {$resident->first_name} {$resident->last_name}\n";
            $message .= "Household: " . ($household ? $household->household_number : 'N/A');
            if ($notes) {
                $message .= "\nNotes: {$notes}";
            }

            $this->notifyZoneLeadersInZone(
                (int) $zoneId,
                '📥 New Registration for Approval',
                $message,
                'registration',
                'high',
                '/zone/registrations/pending',
                Auth::id(),
                'resident',
                $resident->id
            );
        } catch (\Exception $e) {
            Log::error('Notify zone leaders error: ' . $e->getMessage());
        }
    }
}
