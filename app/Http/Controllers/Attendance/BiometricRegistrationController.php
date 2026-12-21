<?php

namespace App\Http\Controllers\Attendance;

use App\Http\Controllers\Controller;
use App\Models\Attendance\AttendanceLog;
use App\Models\Attendance\BiometricDevice;
use App\Models\Attendance\BiometricEnrollment;
use App\Models\Attendance\BiometricTemplate;
use App\Models\Attendance\BiometricTransferLog;
use App\Models\Department;
use App\Models\DepartmentAdmin;
use App\Models\EmployeeDepartmentAssignment;
use App\Models\HRAccount;
use App\Models\HrisEmployee;
use App\Models\HrisOffice;
use App\Services\Attendance\BiometricTransferService;
use App\Services\Attendance\LanBioTemplateSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BiometricRegistrationController extends Controller
{
    public function __construct(
        private readonly BiometricTransferService $transferService,
        private readonly LanBioTemplateSyncService $lanTemplateService
    ) {}

    public function hrIndex(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $statusFilter = strtolower(trim((string) $request->input('status', 'all')));
        $page = max(1, (int) $request->input('page', 1));
        $perPage = max(1, min(100, (int) $request->input('per_page', 30)));

        $allEnrollments = BiometricEnrollment::query()->get();
        $registeredCount = $allEnrollments->whereIn('status', [BiometricEnrollment::STATUS_REGISTERED, BiometricEnrollment::STATUS_FINGERPRINT_ENROLLED])->count();
        $pendingCount = $allEnrollments->where('status', BiometricEnrollment::STATUS_PENDING_ENROLLMENT)->count();
        $totalHris = HrisEmployee::query(true)->count();
        $notRegisteredCount = max(0, $totalHris - $registeredCount - $pendingCount);

        $enrolledControlNos = $allEnrollments
            ->filter(fn ($e) => in_array($e->status, [
                BiometricEnrollment::STATUS_REGISTERED,
                BiometricEnrollment::STATUS_FINGERPRINT_ENROLLED,
                BiometricEnrollment::STATUS_PENDING_ENROLLMENT,
            ], true))
            ->pluck('employee_control_no')
            ->all();

        $deviceMap = BiometricDevice::query()->get()->keyBy('serial_number');
        $resolveDeviceOffices = function ($enrollment) use ($deviceMap) {
            $sns = $enrollment->synced_devices ?: ($enrollment->enrollment_device_sn ? [$enrollment->enrollment_device_sn] : []);

            return collect($sns)->map(function ($sn) use ($deviceMap) {
                $dev = $deviceMap->get($sn);

                return $dev ? ($dev->device_name ?: $dev->department_name ?: $sn) : $sn;
            })->unique()->values()->all();
        };

        $items = collect();
        $total = 0;

        if ($statusFilter === 'registered') {
            $query = BiometricEnrollment::query()
                ->whereIn('status', [BiometricEnrollment::STATUS_REGISTERED, BiometricEnrollment::STATUS_FINGERPRINT_ENROLLED]);

            if ($search !== '') {
                $query->where(function ($q) use ($search): void {
                    $q->where('employee_control_no', 'like', "%{$search}%")
                        ->orWhere('employee_name', 'like', "%{$search}%");
                });
            }

            $total = $query->count();
            $enrollments = $query->forPage($page, $perPage)->get();

            $items = $enrollments->map(function ($enrollment) use ($resolveDeviceOffices) {
                $hris = HrisEmployee::findByControlNo($enrollment->employee_control_no, true);

                return [
                    'control_no' => $enrollment->employee_control_no,
                    'full_name' => $enrollment->employee_name,
                    'biometric_status' => BiometricEnrollment::STATUS_REGISTERED,
                    'enrolled_at' => $enrollment->enrolled_at,
                    'enrollment_device_sn' => $enrollment->enrollment_device_sn,
                    'synced_devices' => $enrollment->synced_devices ?? [],
                    'device_offices' => $resolveDeviceOffices($enrollment),
                    'office' => $hris?->office ?: 'Unknown',
                    'office_acronym' => $hris?->officeAcronym,
                    'designation' => $hris?->designation,
                ];
            });
        } elseif ($statusFilter === 'pending' || $statusFilter === 'pending_enrollment') {
            $query = BiometricEnrollment::query()
                ->where('status', BiometricEnrollment::STATUS_PENDING_ENROLLMENT);

            if ($search !== '') {
                $query->where(function ($q) use ($search): void {
                    $q->where('employee_control_no', 'like', "%{$search}%")
                        ->orWhere('employee_name', 'like', "%{$search}%");
                });
            }

            $total = $query->count();
            $enrollments = $query->forPage($page, $perPage)->get();

            foreach ($enrollments as $enrollment) {
                $this->reconcileSingleEnrollment($enrollment, false);
            }

            $items = $enrollments->map(function ($enrollment) use ($resolveDeviceOffices) {
                $hris = HrisEmployee::findByControlNo($enrollment->employee_control_no, true);

                return [
                    'control_no' => $enrollment->employee_control_no,
                    'full_name' => $enrollment->employee_name,
                    'biometric_status' => $enrollment->status,
                    'enrolled_at' => $enrollment->enrolled_at,
                    'enrollment_device_sn' => $enrollment->enrollment_device_sn,
                    'synced_devices' => $enrollment->synced_devices ?? [],
                    'device_offices' => $resolveDeviceOffices($enrollment),
                    'office' => $hris?->office ?: 'Unknown',
                    'office_acronym' => $hris?->officeAcronym,
                    'designation' => $hris?->designation,
                ];
            });
        } elseif ($statusFilter === 'not_registered') {
            $hrisQuery = HrisEmployee::query(true);

            if (! empty($enrolledControlNos)) {
                $hrisQuery->whereNotIn('xp.ControlNo', $enrolledControlNos);
            }

            if ($search !== '') {
                $hrisQuery->where(function ($q) use ($search): void {
                    $q->where('xp.ControlNo', 'like', "%{$search}%")
                        ->orWhere('xp.Firstname', 'like', "%{$search}%")
                        ->orWhere('xp.Surname', 'like', "%{$search}%");
                });
            }

            $total = $hrisQuery->count();
            $hrisEmployees = $hrisQuery->forPage($page, $perPage)->get();

            $items = $hrisEmployees->map(function ($hris) {
                return [
                    'control_no' => $hris->control_no,
                    'full_name' => trim(($hris->firstname ?? '').' '.($hris->middlename ? $hris->middlename[0].'. ' : '').($hris->surname ?? '')),
                    'biometric_status' => 'NOT REGISTERED',
                    'enrolled_at' => null,
                    'enrollment_device_sn' => null,
                    'synced_devices' => [],
                    'device_offices' => [],
                    'office' => $hris->office ?: 'Unknown',
                    'office_acronym' => $hris->officeAcronym ?? null,
                    'designation' => $hris->designation ?? null,
                ];
            });
        } else {
            // 'all'
            $enrollmentsQuery = BiometricEnrollment::query();
            if ($search !== '') {
                $enrollmentsQuery->where(function ($q) use ($search): void {
                    $q->where('employee_control_no', 'like', "%{$search}%")
                        ->orWhere('employee_name', 'like', "%{$search}%");
                });
            }
            $enrollmentsTotal = $enrollmentsQuery->count();

            $hrisQuery = HrisEmployee::query(true);
            if (! empty($enrolledControlNos)) {
                $hrisQuery->whereNotIn('xp.ControlNo', $enrolledControlNos);
            }
            if ($search !== '') {
                $hrisQuery->where(function ($q) use ($search): void {
                    $q->where('xp.ControlNo', 'like', "%{$search}%")
                        ->orWhere('xp.Firstname', 'like', "%{$search}%")
                        ->orWhere('xp.Surname', 'like', "%{$search}%");
                });
            }
            $hrisTotal = $hrisQuery->count();
            $total = $enrollmentsTotal + $hrisTotal;

            $offset = ($page - 1) * $perPage;

            if ($offset < $enrollmentsTotal) {
                $takeEnrollments = min($perPage, $enrollmentsTotal - $offset);
                $enrollments = $enrollmentsQuery->skip($offset)->take($takeEnrollments)->get();

                foreach ($enrollments as $enrollment) {
                    $hris = HrisEmployee::findByControlNo($enrollment->employee_control_no, true);
                    $status = $enrollment->status;
                    if ($status === BiometricEnrollment::STATUS_FINGERPRINT_ENROLLED) {
                        $status = BiometricEnrollment::STATUS_REGISTERED;
                    }

                    $items->push([
                        'control_no' => $enrollment->employee_control_no,
                        'full_name' => $enrollment->employee_name,
                        'biometric_status' => $status,
                        'enrolled_at' => $enrollment->enrolled_at,
                        'enrollment_device_sn' => $enrollment->enrollment_device_sn,
                        'synced_devices' => $enrollment->synced_devices ?? [],
                        'device_offices' => $resolveDeviceOffices($enrollment),
                        'office' => $hris?->office ?: 'Unknown',
                        'office_acronym' => $hris?->officeAcronym,
                        'designation' => $hris?->designation,
                    ]);
                }

                $remaining = $perPage - $items->count();
                if ($remaining > 0) {
                    $hrisEmployees = $hrisQuery->skip(0)->take($remaining)->get();
                    foreach ($hrisEmployees as $hris) {
                        $items->push([
                            'control_no' => $hris->control_no,
                            'full_name' => trim(($hris->firstname ?? '').' '.($hris->middlename ? $hris->middlename[0].'. ' : '').($hris->surname ?? '')),
                            'biometric_status' => 'NOT REGISTERED',
                            'enrolled_at' => null,
                            'enrollment_device_sn' => null,
                            'synced_devices' => [],
                            'device_offices' => [],
                            'office' => $hris->office ?: 'Unknown',
                            'office_acronym' => $hris->officeAcronym ?? null,
                            'designation' => $hris->designation ?? null,
                        ]);
                    }
                }
            } else {
                $hrisOffset = $offset - $enrollmentsTotal;
                $hrisEmployees = $hrisQuery->skip($hrisOffset)->take($perPage)->get();

                foreach ($hrisEmployees as $hris) {
                    $items->push([
                        'control_no' => $hris->control_no,
                        'full_name' => trim(($hris->firstname ?? '').' '.($hris->middlename ? $hris->middlename[0].'. ' : '').($hris->surname ?? '')),
                        'biometric_status' => 'NOT REGISTERED',
                        'enrolled_at' => null,
                        'enrollment_device_sn' => null,
                        'synced_devices' => [],
                        'device_offices' => [],
                        'office' => $hris->office ?: 'Unknown',
                        'office_acronym' => $hris->officeAcronym ?? null,
                        'designation' => $hris->designation ?? null,
                    ]);
                }
            }
        }

        return response()->json([
            'employees' => $items->values()->all(),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'stats' => [
                'total_employees' => $totalHris,
                'registered' => $registeredCount,
                'pending' => $pendingCount,
                'not_registered' => $notRegisteredCount,
            ],
        ]);
    }

    public function hrRegister(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_control_no' => ['required', 'string'],
            'device_serial_number' => ['required', 'string'],
        ]);

        if (! $request->user() instanceof HRAccount) {
            return response()->json(['message' => 'Unauthorized: Only HR can initiate biometric registration.'], 403);
        }

        $controlNo = $validated['employee_control_no'];
        $deviceSn = $validated['device_serial_number'];

        $device = BiometricDevice::query()->where('serial_number', $deviceSn)->first();
        if (! $device) {
            return response()->json(['message' => "Terminal {$deviceSn} is not registered."], 404);
        }

        $emp = HrisEmployee::findByControlNo($controlNo, true);
        $fullName = $emp
            ? trim(($emp->firstname ?? '').' '.($emp->middlename ? $emp->middlename[0].'. ' : '').($emp->surname ?? ''))
            : 'EMP '.$controlNo;

        $enrollment = BiometricEnrollment::query()->firstOrCreate(
            ['employee_control_no' => $controlNo],
            ['employee_name' => $fullName]
        );

        $templatesTransferred = 0;
        $credentialsTransferred = false;
        $requiresLocalScan = true;
        $commMode = $device->getTemplateCommunicationMode();

        if ($device->communication_mode === 'LAN_POLL') {
            $pushResult = $this->lanTemplateService->pushEmployeeToDevice($device, $controlNo, $fullName, true);
            if (! $pushResult['success']) {
                $transferLog = BiometricTransferLog::query()->create([
                    'employee_control_no' => $controlNo,
                    'employee_name' => $fullName,
                    'action_type' => BiometricTransferLog::ACTION_REGISTRATION,
                    'to_department_id' => $device->department_id ?: BiometricTransferService::CHRMO_DEPARTMENT_ID,
                    'to_office_name' => $this->resolveOfficeAcronym($device->department_id, $device->department_name)
                        ?: ($this->resolveOfficeAcronym(BiometricTransferService::CHRMO_DEPARTMENT_ID) ?? 'CHRMO'),
                    'to_device_sn' => $deviceSn,
                    'status' => BiometricTransferLog::STATUS_FAILED,
                    'remarks' => $pushResult['message'],
                    'performed_by_user_id' => $request->user()->id,
                    'performed_by_name' => $request->user()->full_name ?? $request->user()->username ?? 'HR Admin',
                ]);

                return response()->json([
                    'message' => $pushResult['message'],
                    'transfer_log_id' => $transferLog->id,
                ], 422);
            }

            $templatesTransferred = (int) ($pushResult['templates_pushed'] ?? 0);
            $credentialsTransferred = (bool) ($pushResult['credentials_pushed'] ?? false);
            $requiresLocalScan = $templatesTransferred === 0 && ! $credentialsTransferred;
        } else {
            $provision = $this->transferService->provisionEmployeeToDevice($device, $controlNo, $fullName, $request->user()->id);
            $templatesTransferred = (int) ($provision['templates_transferred'] ?? 0);
            $credentialsTransferred = (bool) ($provision['credentials_transferred'] ?? false);
            $requiresLocalScan = (bool) ($provision['requires_local_scan'] ?? ($templatesTransferred === 0 && ! $credentialsTransferred));
        }

        $existingSynced = is_array($enrollment->synced_devices) ? $enrollment->synced_devices : [];
        if (! in_array($deviceSn, $existingSynced, true)) {
            $existingSynced[] = $deviceSn;
        }

        $isRegistered = $templatesTransferred > 0 || $credentialsTransferred || $enrollment->hasAuthCredentials();

        $enrollment->update([
            'status' => $isRegistered ? BiometricEnrollment::STATUS_REGISTERED : BiometricEnrollment::STATUS_PENDING_ENROLLMENT,
            'enrollment_device_sn' => $deviceSn,
            'enrolled_at' => $enrollment->enrolled_at ?? now(),
            'enrolled_by_user_id' => $enrollment->enrolled_by_user_id ?? $request->user()?->id,
            'synced_devices' => array_values(array_unique($existingSynced)),
        ]);

        $remarks = $requiresLocalScan
            ? 'Registration initiated; awaiting scan'
            : ($templatesTransferred > 0 && $credentialsTransferred
                ? "Registered ({$templatesTransferred} template + credentials synced)"
                : ($credentialsTransferred
                    ? 'Registered (password/card credentials synced)'
                    : ($templatesTransferred > 0
                        ? "Registered ({$templatesTransferred} template synced)"
                        : 'Registration completed')));

        $transferLog = BiometricTransferLog::query()->create([
            'employee_control_no' => $controlNo,
            'employee_name' => $fullName,
            'action_type' => BiometricTransferLog::ACTION_REGISTRATION,
            'to_department_id' => $device->department_id ?: BiometricTransferService::CHRMO_DEPARTMENT_ID,
            'to_office_name' => $this->resolveOfficeAcronym($device->department_id, $device->department_name)
                ?: ($this->resolveOfficeAcronym(BiometricTransferService::CHRMO_DEPARTMENT_ID) ?? 'CHRMO'),
            'to_device_sn' => $deviceSn,
            'status' => BiometricTransferLog::STATUS_SUCCESS,
            'remarks' => $remarks,
            'performed_by_user_id' => $request->user()->id,
            'performed_by_name' => $request->user()->full_name ?? $request->user()->username ?? 'HR Admin',
        ]);

        $message = $requiresLocalScan
            ? "Registration initiated for {$fullName} on {$device->device_name}. Please step up to the device to scan."
            : ($templatesTransferred > 0 && $credentialsTransferred
                ? "Successfully pushed {$fullName}, credentials, and {$templatesTransferred} {$commMode} template(s) to {$device->device_name}."
                : ($credentialsTransferred
                    ? "Successfully pushed {$fullName} and password/card credentials to {$device->device_name}."
                    : "Successfully pushed {$fullName} and {$templatesTransferred} {$commMode} template(s) to {$device->device_name}."));

        return response()->json([
            'message' => $message,
            'templates_transferred' => $templatesTransferred,
            'credentials_transferred' => $credentialsTransferred,
            'requires_local_scan' => $requiresLocalScan,
            'transfer_log_id' => $transferLog->id,
            'command_id' => $transferLog->id,
            'enrollment' => $enrollment->fresh(),
        ]);
    }

    /**
     * Check biometric enrollment status for a specific employee.
     */
    public function employeeStatus(string $controlNo): JsonResponse
    {
        $enrollment = BiometricEnrollment::query()
            ->where('employee_control_no', $controlNo)
            ->first();

        return response()->json([
            'control_no' => $controlNo,
            'is_registered' => $enrollment?->isRegistered() ?? false,
            'is_enrolled' => $enrollment?->isEnrolled() ?? false,
            'status' => $enrollment?->status ?? 'NOT_REGISTERED',
            'enrolled_at' => $enrollment?->enrolled_at?->format('Y-m-d H:i:s'),
            'enrollment_device_sn' => $enrollment?->enrollment_device_sn,
            'synced_devices' => $enrollment?->synced_devices ?? [],
        ]);
    }

    /**
     * Manually trigger biometric reconciliation against stored templates and attendance logs.
     * Can reconcile a specific employee or all pending records.
     */
    public function reconcile(Request $request): JsonResponse
    {
        $controlNo = $request->input('employee_control_no');

        if ($controlNo) {
            $enrollment = BiometricEnrollment::query()->where('employee_control_no', $controlNo)->first();
            if (! $enrollment) {
                return response()->json(['message' => "No enrollment found for control number [{$controlNo}]."], 404);
            }

            $this->reconcileSingleEnrollment($enrollment, true);

            return response()->json([
                'message' => "Biometric enrollment for [{$controlNo}] reconciled.",
                'enrollment' => [
                    'control_no' => $enrollment->employee_control_no,
                    'status' => $enrollment->status,
                    'enrollment_device_sn' => $enrollment->enrollment_device_sn,
                    'enrolled_at' => $enrollment->enrolled_at?->format('Y-m-d H:i:s'),
                    'synced_devices' => $enrollment->synced_devices ?? [],
                    'notes' => $enrollment->notes,
                ],
            ]);
        }

        $pendingEnrollments = BiometricEnrollment::query()
            ->where('status', BiometricEnrollment::STATUS_PENDING_ENROLLMENT)
            ->get();

        $updatedCount = 0;
        foreach ($pendingEnrollments as $enrollment) {
            if ($this->reconcileSingleEnrollment($enrollment, true)) {
                $updatedCount++;
            }
        }

        return response()->json([
            'message' => "Reconciliation complete. {$updatedCount} enrollment(s) updated.",
            'updated_count' => $updatedCount,
        ]);
    }

    public function adminPullToOffice(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_control_no' => ['required', 'string'],
            'device_serial_number' => ['required', 'string'],
        ]);

        $account = $request->user();
        if (! ($account instanceof DepartmentAdmin)) {
            return response()->json(['message' => 'Unauthorized: Only Department Admins can pull employees.'], 403);
        }

        $controlNo = $validated['employee_control_no'];
        $deviceSn = $validated['device_serial_number'];

        $assignment = EmployeeDepartmentAssignment::query()
            ->where('employee_control_no', $controlNo)
            ->where('department_id', $account->department_id)
            ->first();

        if (! $assignment) {
            return response()->json(['message' => 'Employee is not assigned to your department roster.'], 403);
        }

        $device = BiometricDevice::query()->where('serial_number', $deviceSn)->first();
        if (! $device) {
            return response()->json(['message' => "Terminal {$deviceSn} is not registered."], 404);
        }

        $enrollment = BiometricEnrollment::query()
            ->where('employee_control_no', $controlNo)
            ->first();

        $emp = HrisEmployee::findByControlNo($controlNo, true);
        $fullName = $emp
            ? trim(($emp->firstname ?? '').' '.($emp->middlename ? $emp->middlename[0].'. ' : '').($emp->surname ?? ''))
            : ($enrollment->employee_name ?? 'EMP '.$controlNo);

        $provision = $this->transferService->provisionEmployeeToDevice(
            $device,
            $controlNo,
            $fullName,
            $account->id
        );

        $credentialsTransferred = (bool) ($provision['credentials_transferred'] ?? false);
        $hasSyncedAccess = $provision['templates_transferred'] > 0 || $credentialsTransferred;

        if (! $enrollment) {
            $enrollment = BiometricEnrollment::query()->create([
                'employee_control_no' => $controlNo,
                'employee_name' => $fullName,
                'status' => $hasSyncedAccess
                    ? BiometricEnrollment::STATUS_REGISTERED
                    : BiometricEnrollment::STATUS_PENDING_ENROLLMENT,
                'enrolled_at' => now(),
                'enrolled_by_user_id' => $account->id,
                'synced_devices' => [$deviceSn],
            ]);

            $this->logRegistration(
                $controlNo,
                $fullName,
                BiometricTransferLog::STATUS_SUCCESS,
                $provision['templates_transferred'] > 0 && $credentialsTransferred
                    ? "New biometric enrollment created; synced {$provision['templates_transferred']} template(s) and credentials to {$deviceSn}."
                    : ($credentialsTransferred
                        ? "New biometric enrollment created; synced password/card credentials to {$deviceSn}."
                        : ($provision['templates_transferred'] > 0
                            ? "New biometric enrollment created; synced {$provision['templates_transferred']} template(s) to {$deviceSn}."
                            : "New biometric enrollment created (pending scan) via office pull to {$deviceSn}.")),
                $deviceSn,
                (int) $account->department_id,
                $this->resolveOfficeAcronym($device->department_id, $device->department_name) ?: 'CHRMO',
                $account
            );
        } else {
            $synced = is_array($enrollment->synced_devices) ? $enrollment->synced_devices : [];
            $needsSave = false;
            if (! in_array($deviceSn, $synced, true)) {
                $synced[] = $deviceSn;
                $enrollment->synced_devices = $synced;
                $needsSave = true;
            }
            if ($hasSyncedAccess && ! $enrollment->isRegistered()) {
                $enrollment->status = BiometricEnrollment::STATUS_REGISTERED;
                $needsSave = true;
            }
            if ($enrollment->enrolled_by_user_id === null) {
                $enrollment->enrolled_by_user_id = $account->id;
                $needsSave = true;
            }
            if ($needsSave) {
                $enrollment->save();
            }
        }

        $deptLabel = HrisOffice::labelForDepartment($account->department) ?: "Office #{$account->department_id}";
        $sourceDevice = ($enrollment && $enrollment->enrollment_device_sn && $enrollment->enrollment_device_sn !== $deviceSn)
            ? BiometricDevice::query()->where('serial_number', $enrollment->enrollment_device_sn)->first()
            : null;
        $sourceDeptId = ($sourceDevice && (int) $sourceDevice->department_id !== (int) $account->department_id)
            ? (int) $sourceDevice->department_id
            : null;
        $sourceOfficeLabel = $sourceDeptId !== null
            ? ($this->resolveOfficeAcronym($sourceDeptId) ?? 'CHRMO')
            : null;
        $remarks = $provision['requires_local_scan']
            ? 'Profile provisioned; scan needed'
            : ($provision['templates_transferred'] > 0 && $credentialsTransferred
                ? "Transferred ({$provision['templates_transferred']} template + credentials synced)"
                : ($credentialsTransferred
                    ? 'Transferred (password/card credentials synced)'
                    : ($provision['templates_transferred'] > 0
                        ? "Transferred ({$provision['templates_transferred']} template synced)"
                        : 'Transferred to office')));

        $transferLog = BiometricTransferLog::query()->create([
            'employee_control_no' => $controlNo,
            'employee_name' => $fullName,
            'action_type' => BiometricTransferLog::ACTION_TRANSFER,
            'from_department_id' => $sourceDeptId,
            'from_office_name' => $sourceOfficeLabel,
            'from_device_sn' => $sourceDevice?->serial_number,
            'to_department_id' => $account->department_id,
            'to_office_name' => $deptLabel,
            'to_device_sn' => $deviceSn,
            'status' => BiometricTransferLog::STATUS_SUCCESS,
            'remarks' => $remarks,
            'performed_by_user_id' => $account->id,
            'performed_by_name' => $account->full_name ?? $account->username ?? 'Department Admin',
        ]);

        return response()->json([
            'message' => $remarks,
            'templates_transferred' => $provision['templates_transferred'],
            'credentials_transferred' => $credentialsTransferred,
            'requires_local_scan' => $provision['requires_local_scan'],
            'transfer_log_id' => $transferLog->id,
            'command_id' => $transferLog->id,
        ]);
    }

    public function adminPullDepartmentRoster(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'device_serial_number' => ['required', 'string'],
        ]);

        $deviceSn = $validated['device_serial_number'];
        $account = $request->user();

        if (! ($account instanceof DepartmentAdmin)) {
            return response()->json(['message' => 'Unauthorized: Only Department Admins can sync office roster.'], 403);
        }

        $device = BiometricDevice::query()->where('serial_number', $deviceSn)->first();
        if (! $device) {
            return response()->json(['message' => "Terminal {$deviceSn} is not registered."], 404);
        }

        $deptId = (int) $account->department_id;
        $assignedControlNos = EmployeeDepartmentAssignment::query()
            ->where('department_id', $deptId)
            ->pluck('employee_control_no')
            ->filter()
            ->values()
            ->all();

        if ($assignedControlNos === []) {
            return response()->json(['message' => 'No employees assigned to this department.'], 404);
        }

        $registeredEnrollments = BiometricEnrollment::query()
            ->whereIn('employee_control_no', $assignedControlNos)
            ->get();

        $queuedCount = 0;
        $templatesTransferred = 0;

        foreach ($registeredEnrollments as $enrollment) {
            $prov = $this->transferService->provisionEmployeeToDevice(
                $device,
                (string) $enrollment->employee_control_no,
                (string) ($enrollment->employee_name ?: 'EMP '.$enrollment->employee_control_no),
                $account->id
            );

            $templatesTransferred += $prov['templates_transferred'];

            $synced = is_array($enrollment->synced_devices) ? $enrollment->synced_devices : [];
            if (! in_array($deviceSn, $synced, true)) {
                $synced[] = $deviceSn;
                $enrollment->synced_devices = $synced;
                $enrollment->save();
            }
            $queuedCount++;
        }

        return response()->json([
            'message' => "Successfully synced {$queuedCount} employee(s) ({$templatesTransferred} {$device->getTemplateCommunicationMode()} template(s)) to Office Terminal ({$deviceSn}).",
            'queued_count' => $queuedCount,
            'templates_transferred' => $templatesTransferred,
            'total_in_roster' => count($assignedControlNos),
            'skipped_unregistered' => count($assignedControlNos) - $queuedCount,
        ]);
    }

    public function syncFromLogs(): JsonResponse
    {
        $rawLogs = AttendanceLog::query()
            ->select('biometric_pin', 'device_serial_number', 'punch_time')
            ->orderBy('id')
            ->get();

        $byPin = [];
        foreach ($rawLogs as $log) {
            $pin = trim((string) $log->biometric_pin);
            if ($pin === '') {
                continue;
            }
            if (! isset($byPin[$pin])) {
                $byPin[$pin] = [
                    'device_sn' => $log->device_serial_number,
                    'punch_time' => $log->punch_time,
                ];
            }
        }

        $syncedCount = 0;
        foreach ($byPin as $pin => $info) {
            $emp = HrisEmployee::findByControlNo($pin, true);
            $canonicalControlNo = $emp?->control_no ? (string) $emp->control_no : $pin;

            $enrollment = BiometricEnrollment::query()
                ->where('employee_control_no', $canonicalControlNo)
                ->orWhere('employee_control_no', $pin)
                ->orWhere('employee_control_no', ltrim($pin, '0'))
                ->firstOrCreate(['employee_control_no' => $canonicalControlNo]);

            $needsSave = false;
            if (! $enrollment->isRegistered()) {
                $fullName = $emp
                    ? trim(($emp->firstname ?? '').' '.($emp->middlename ? $emp->middlename[0].'. ' : '').($emp->surname ?? ''))
                    : 'EMP '.$pin;

                $enrollment->employee_name = $fullName;
                $enrollment->status = BiometricEnrollment::STATUS_REGISTERED;
                $enrollment->enrolled_at = $enrollment->enrolled_at ?? ($info['punch_time'] ?? now());
                $enrollment->enrollment_device_sn = $enrollment->enrollment_device_sn ?: ($info['device_sn'] ?: null);
                $enrollment->notes = $enrollment->notes ?: 'Auto-registered from physical biometric device punch';
                $needsSave = true;
                $syncedCount++;
            }

            if (! empty($info['device_sn'])) {
                $synced = $enrollment->synced_devices ?? [];
                if (! in_array($info['device_sn'], $synced, true)) {
                    $synced[] = $info['device_sn'];
                    $enrollment->synced_devices = $synced;
                    $needsSave = true;
                }
            }

            if ($needsSave) {
                $enrollment->save();
            }
        }

        return response()->json([
            'message' => "Successfully synchronized {$syncedCount} employee(s) from attendance logs into biometric registry.",
            'synced_count' => $syncedCount,
        ]);
    }

    /**
     * Retrieve paginated biometric transfer and assignment audit transaction logs.
     */
    public function transferLogs(Request $request): JsonResponse
    {
        $query = BiometricTransferLog::query();

        if ($request->filled('employee_control_no')) {
            $query->where('employee_control_no', $request->input('employee_control_no'));
        }

        if ($request->filled('action_type')) {
            $query->where('action_type', $request->input('action_type'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->input('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->input('end_date'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search): void {
                $q->where('employee_control_no', 'like', "%{$search}%")
                    ->orWhere('employee_name', 'like', "%{$search}%")
                    ->orWhere('from_office_name', 'like', "%{$search}%")
                    ->orWhere('to_office_name', 'like', "%{$search}%")
                    ->orWhere('from_device_sn', 'like', "%{$search}%")
                    ->orWhere('to_device_sn', 'like', "%{$search}%")
                    ->orWhere('performed_by_name', 'like', "%{$search}%")
                    ->orWhere('remarks', 'like', "%{$search}%");
            });
        }

        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));
        $logs = $query->orderByDesc('id')->paginate($perPage);

        $departmentIds = collect($logs->items())
            ->flatMap(static fn (BiometricTransferLog $log): array => [
                $log->from_department_id,
                $log->to_department_id,
            ])
            ->filter()
            ->unique()
            ->values();

        $departmentsById = $departmentIds->isNotEmpty()
            ? Department::query()->whereIn('id', $departmentIds)->get(['id', 'name'])->keyBy('id')
            : collect();

        $mappedLogs = collect($logs->items())->map(function (BiometricTransferLog $log) use ($departmentsById): BiometricTransferLog {
            $fromDepartment = $log->from_department_id ? $departmentsById->get((int) $log->from_department_id) : null;
            $toDepartment = $log->to_department_id ? $departmentsById->get((int) $log->to_department_id) : null;

            $fromAcronym = $this->resolveOfficeAcronymFromDepartment(
                $fromDepartment,
                $log->from_department_id,
                $log->from_office_name
            );
            $toAcronym = $this->resolveOfficeAcronymFromDepartment(
                $toDepartment,
                $log->to_department_id,
                $log->to_office_name
            );

            $log->setAttribute('from_office_acronym', $fromAcronym);
            $log->setAttribute('to_office_acronym', $toAcronym);
            $log->from_office_name = $fromDepartment?->name ?: $log->from_office_name;
            $log->to_office_name = $toDepartment?->name ?: $log->to_office_name;

            return $log;
        });

        return response()->json([
            'logs' => $mappedLogs,
            'total' => $logs->total(),
            'current_page' => $logs->currentPage(),
            'last_page' => $logs->lastPage(),
        ]);
    }

    /**
     * Reconcile a single pending enrollment against stored templates or attendance logs.
     */
    private function reconcileSingleEnrollment(BiometricEnrollment $enrollment, bool $allowSocketPull): bool
    {
        if ($enrollment->status !== BiometricEnrollment::STATUS_PENDING_ENROLLMENT) {
            return false;
        }

        $controlNo = (string) $enrollment->employee_control_no;

        if ($allowSocketPull && $enrollment->enrollment_device_sn) {
            $dev = BiometricDevice::query()->where('serial_number', $enrollment->enrollment_device_sn)->first();
            if ($dev && $dev->communication_mode === 'LAN_POLL' && ! empty($dev->ip_address)) {
                $this->lanTemplateService->pullTemplatesFromDevice($dev, $controlNo);
                $enrollment->refresh();
            }
        }

        $hasTemplate = BiometricTemplate::query()
            ->where('employee_control_no', $controlNo)
            ->exists();

        $hasCredentials = $enrollment->hasAuthCredentials();
        $hasLogs = $hasTemplate || $hasCredentials || AttendanceLog::query()
            ->where('employee_control_no', $controlNo)
            ->orWhere('biometric_pin', $controlNo)
            ->exists();

        if (! $hasLogs) {
            return false;
        }

        $enrollment->status = BiometricEnrollment::STATUS_REGISTERED;
        $enrollment->enrolled_at = $enrollment->enrolled_at ?? now();
        $enrollment->save();

        $this->logRegistration(
            $controlNo,
            (string) ($enrollment->employee_name ?: 'EMP '.$controlNo),
            BiometricTransferLog::STATUS_SUCCESS,
            $hasTemplate
                ? 'Enrollment confirmed via stored biometric template'
                : ($hasCredentials
                    ? 'Enrollment confirmed via stored password/card credentials'
                    : 'Enrollment confirmed via punch log'),
            $enrollment->enrollment_device_sn ? (string) $enrollment->enrollment_device_sn : null,
            null,
            null,
            request()->user()
        );

        return true;
    }

    /**
     * Record a REGISTRATION audit entry in the biometric transfer log.
     */
    private function logRegistration(
        string $controlNo,
        string $employeeName,
        string $status,
        string $remarks,
        ?string $deviceSn,
        ?int $departmentId,
        ?string $officeName,
        mixed $performedBy
    ): BiometricTransferLog {
        return BiometricTransferLog::query()->create([
            'employee_control_no' => $controlNo,
            'employee_name' => $employeeName,
            'action_type' => BiometricTransferLog::ACTION_REGISTRATION,
            'to_department_id' => $departmentId,
            'to_office_name' => $this->resolveOfficeAcronym($departmentId, $officeName),
            'to_device_sn' => $deviceSn,
            'status' => $status,
            'remarks' => $remarks,
            'performed_by_user_id' => $performedBy?->id,
            'performed_by_name' => $performedBy?->full_name ?? $performedBy?->username ?? 'System',
        ]);
    }

    /**
     * Resolve the office abbreviation/acronym for a department via HRIS yOffice.
     */
    private function resolveOfficeAcronym(?int $departmentId, ?string $fallbackName = null): ?string
    {
        $department = $departmentId ? Department::query()->find($departmentId) : null;

        return $this->resolveOfficeAcronymFromDepartment($department, $departmentId, $fallbackName);
    }

    private function resolveOfficeAcronymFromDepartment(
        ?Department $department,
        ?int $departmentId,
        ?string $fallbackName = null
    ): ?string {
        if ($department !== null) {
            return HrisOffice::labelForDepartment($department, $fallbackName)
                ?: ($departmentId ? "Office #{$departmentId}" : null);
        }

        if (! empty($fallbackName)) {
            $cleanFallback = trim($fallbackName);

            return HrisOffice::acronymForName($cleanFallback) ?: $cleanFallback;
        }

        if ($departmentId) {
            return "Office #{$departmentId}";
        }

        return null;
    }
}
