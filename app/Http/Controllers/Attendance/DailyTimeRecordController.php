<?php

namespace App\Http\Controllers\Attendance;

use App\Http\Controllers\Controller;
use App\Models\Attendance\AttendanceRawLog;
use App\Models\Attendance\BiometricDevice;
use App\Models\Attendance\BiometricEnrollment;
use App\Models\Attendance\DailyTimeRecord;
use App\Models\Attendance\DtrDeleteRequest;
use App\Models\Attendance\DtrPrintLog;
use App\Models\Department;
use App\Models\DepartmentAdmin;
use App\Models\DepartmentHead;
use App\Models\EmployeeDepartmentAssignment;
use App\Models\HRAccount;
use App\Models\HrisEmployee;
use App\Models\HrisOffice;
use App\Services\Attendance\DtrCalculationService;
use App\Services\Attendance\UsbAttlogParserService;
use App\Services\HrAccessControlService;
use App\Services\Leave\LeaveEligibilityService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Controller for managing Daily Time Records (DTR / CSC Form 48),
 * manual adjustments (Pass Slips, Travel Orders), and device monitoring.
 */
class DailyTimeRecordController extends Controller
{
    public function __construct(
        private readonly DtrCalculationService $dtrService,
        private readonly UsbAttlogParserService $usbParser,
        private readonly ?LeaveEligibilityService $leaveEligibilityService = null
    ) {}

    /**
     * Get monthly DTR records for an ALMS-onboarded employee via ERMS integration.
     */
    public function ermsEmployeeMonthlyDtr(Request $request, string $controlNo): JsonResponse
    {
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2010', 'max:2099'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);

        $employee = HrisEmployee::findByControlNo($controlNo, true)
            ?? HrisEmployee::findByControlNo($controlNo, false);
        if (! $employee) {
            return response()->json([
                'message' => 'Employee not found in active HRIS records.',
            ], 404);
        }

        $canonicalControlNo = (string) ($employee->control_no ?? $controlNo);

        $eligibilityService = $this->leaveEligibilityService ?? app(LeaveEligibilityService::class);
        $denied = $eligibilityService->assertErmsEmployeeIsPulled(
            $canonicalControlNo,
            fn (string $no): array => $this->dtrService->resolveControlNoVariants($no, $canonicalControlNo)
        );
        if ($denied !== null) {
            return $denied;
        }

        if (! empty($validated['start_date']) && ! empty($validated['end_date'])) {
            $startDate = CarbonImmutable::parse($validated['start_date'])->startOfDay();
            $endDate = CarbonImmutable::parse($validated['end_date'])->startOfDay();
            if ($startDate->isAfter($endDate)) {
                [$startDate, $endDate] = [$endDate, $startDate];
            }
            if ($startDate->diffInDays($endDate) > 45) {
                return response()->json([
                    'message' => 'Date range must not exceed 45 days.',
                ], 422);
            }
            $year = $startDate->year;
            $month = $startDate->month;
        } else {
            $startDate = CarbonImmutable::createFromDate($year, $month, 1)->startOfMonth();
            $endDate = $startDate->endOfMonth();
        }

        $schedule = $this->dtrService->resolveSchedule($canonicalControlNo);
        $records = $this->dtrService->calculateForEmployeeRange(
            $canonicalControlNo,
            $startDate->format('Y-m-d'),
            $endDate->format('Y-m-d'),
            null,
            $employee,
            $schedule
        );

        $workStartMinutes = $this->timeStringToMinutes($schedule['work_start_time'] ?? '08:00:00') ?? 480;
        $breakEndMinutes = $this->timeStringToMinutes($schedule['break_end_time'] ?? '13:00:00') ?? 780;

        $formattedRecords = $records->map(function (DailyTimeRecord $record) use ($workStartMinutes, $breakEndMinutes): array {
            $waivedLate = (bool) $record->is_adjusted && in_array(
                strtoupper(trim((string) ($record->adjustment_reason ?? ''))),
                ['OFFICIAL_BUSINESS', 'PASS_SLIP', 'TRAVEL_ORDER', 'CERTIFICATE_OF_APPEARANCE'],
                true
            );
            $statusUpper = strtoupper(trim((string) ($record->status ?? '')));
            $amInMinutes = $this->timeStringToMinutes($record->am_arrival);
            $pmInMinutes = $this->timeStringToMinutes($record->pm_arrival);

            $amLate = ! $waivedLate
                && ! in_array($statusUpper, [DailyTimeRecord::STATUS_ON_LEAVE, DailyTimeRecord::STATUS_ON_LEAVE_AM], true)
                && $amInMinutes !== null
                && $amInMinutes > $workStartMinutes;

            $pmLate = ! $waivedLate
                && ! in_array($statusUpper, [DailyTimeRecord::STATUS_ON_LEAVE, DailyTimeRecord::STATUS_ON_LEAVE_PM], true)
                && $pmInMinutes !== null
                && $pmInMinutes > $breakEndMinutes;

            return [
                'record_date' => substr((string) $record->record_date, 0, 10),
                'day_of_week' => $record->day_of_week,
                'am_arrival' => $record->am_arrival,
                'am_departure' => $record->am_departure,
                'pm_arrival' => $record->pm_arrival,
                'pm_departure' => $record->pm_departure,
                'late_minutes' => (int) ($record->late_minutes ?? 0),
                'undertime_minutes' => (int) ($record->undertime_minutes ?? 0),
                'overtime_minutes' => (int) ($record->overtime_minutes ?? 0),
                'rendered_hours' => (float) ($record->rendered_hours ?? 0),
                'status' => (string) ($record->status ?? ''),
                'leave_type_code' => $record->leave_type_code,
                'is_adjusted' => (bool) ($record->is_adjusted ?? false),
                'adjustment_reason' => $record->adjustment_reason,
                'adjustment_remarks' => $record->adjustment_remarks,
                'adjusted_slots' => $record->adjusted_slots,
                'workload_undertaken' => $record->workload_undertaken,
                'am_late' => $amLate,
                'pm_late' => $pmLate,
            ];
        })->values()->all();

        $employmentStatus = strtoupper(trim((string) ($employee->status ?? '')));

        return response()->json([
            'employee_control_no' => $canonicalControlNo,
            'is_contractual' => in_array($employmentStatus, ['CONTRACTUAL', 'HONORARIUM'], true),
            'period' => [
                'year' => $year,
                'month' => $month,
                'month_name' => $startDate->format('F'),
                'start_date' => $startDate->format('Y-m-d'),
                'end_date' => $endDate->format('Y-m-d'),
                'days_in_month' => $startDate->daysInMonth,
            ],
            'schedule' => $schedule,
            'records' => $formattedRecords,
        ]);
    }

    /**
     * Save employee self-encoded workload undertaken for Contractual and Honorarium personnel via ERMS.
     */
    public function ermsSaveAccomplishment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_control_no' => ['required', 'string', 'max:64'],
            'entries' => ['required', 'array', 'min:1', 'max:31'],
            'entries.*.date' => ['required', 'date_format:Y-m-d'],
            'entries.*.workload' => ['nullable', 'string', 'max:500'],
        ]);

        $controlNo = trim((string) $validated['employee_control_no']);
        $employee = HrisEmployee::findByControlNo($controlNo, true)
            ?? HrisEmployee::findByControlNo($controlNo, false);
        if (! $employee) {
            return response()->json([
                'message' => 'Employee not found in active HRIS records.',
            ], 404);
        }

        $canonicalControlNo = (string) ($employee->control_no ?? $controlNo);

        $eligibilityService = $this->leaveEligibilityService ?? app(LeaveEligibilityService::class);
        $denied = $eligibilityService->assertErmsEmployeeIsPulled(
            $canonicalControlNo,
            fn (string $no): array => $this->dtrService->resolveControlNoVariants($no, $canonicalControlNo)
        );
        if ($denied !== null) {
            return $denied;
        }

        $employmentStatus = strtoupper(trim((string) ($employee->status ?? '')));
        if (! in_array($employmentStatus, ['CONTRACTUAL', 'HONORARIUM'], true)) {
            return response()->json([
                'message' => 'Workload encoding is only available for Contractual and Honorarium employees.',
            ], 403);
        }

        $entriesByDate = [];
        foreach ($validated['entries'] as $entry) {
            $dateStr = (string) $entry['date'];
            $trimmedWorkload = trim((string) ($entry['workload'] ?? ''));
            $entriesByDate[$dateStr] = $trimmedWorkload !== '' ? $trimmedWorkload : null;
        }

        $variants = $this->dtrService->resolveControlNoVariants($controlNo, $canonicalControlNo);
        $schedule = $this->dtrService->resolveSchedule($canonicalControlNo, $variants);

        $savedRecords = DB::connection('bio')->transaction(function () use (
            $canonicalControlNo,
            $variants,
            $employee,
            $schedule,
            $entriesByDate
        ): array {
            $saved = [];

            foreach ($entriesByDate as $dateStr => $normalizedValue) {
                $dtr = DailyTimeRecord::query()
                    ->whereIn('employee_control_no', $variants)
                    ->where('record_date', $dateStr)
                    ->first();

                if ($dtr === null) {
                    if ($normalizedValue === null) {
                        continue;
                    }

                    $dtr = $this->dtrService->calculateForEmployeeDate(
                        $canonicalControlNo,
                        $dateStr,
                        null,
                        $employee,
                        $schedule
                    );
                } elseif ($dtr->employee_control_no !== $canonicalControlNo) {
                    $dtr = $this->dtrService->calculateForEmployeeDate(
                        $canonicalControlNo,
                        $dateStr,
                        null,
                        $employee,
                        $schedule
                    );
                }

                $dtr->workload_undertaken = $normalizedValue;
                $dtr->save();

                $saved[] = [
                    'record_date' => substr((string) $dtr->record_date, 0, 10),
                    'workload_undertaken' => $dtr->workload_undertaken,
                ];
            }

            return $saved;
        });

        return response()->json([
            'message' => 'Workload saved successfully.',
            'records' => $savedRecords,
        ]);
    }

    /**
     * Get monthly DTR records for a specific employee formatted for CSC Form 48.
     */
    public function employeeMonthlyDtr(Request $request, string $controlNo): JsonResponse
    {
        if ($denied = $this->authorizeDtrReadAccess($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2020', 'max:2099'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);

        if (! empty($validated['start_date']) && ! empty($validated['end_date'])) {
            $startDate = CarbonImmutable::parse($validated['start_date'])->startOfDay();
            $endDate = CarbonImmutable::parse($validated['end_date'])->startOfDay();
            if ($startDate->isAfter($endDate)) {
                [$startDate, $endDate] = [$endDate, $startDate];
            }
            $year = $startDate->year;
            $month = $startDate->month;
        } else {
            $startDate = CarbonImmutable::createFromDate($year, $month, 1)->startOfMonth();
            $endDate = $startDate->endOfMonth();
        }

        $employee = HrisEmployee::findByControlNo($controlNo, true)
            ?? HrisEmployee::findByControlNo($controlNo, false);
        if (! $employee) {
            return response()->json([
                'message' => 'Employee not found in active HRIS records.',
            ], 404);
        }

        $canonicalControlNo = (string) ($employee->control_no ?? $controlNo);

        // Calculate/refresh DTR for the requested period
        $records = $this->dtrService->calculateForEmployeeRange(
            $canonicalControlNo,
            $startDate->format('Y-m-d'),
            $endDate->format('Y-m-d'),
            null,
            $employee
        );

        $daysLate = $records->filter(fn ($r) => (int) ($r->late_minutes ?? 0) > 0)->count();
        $daysOvertime = $records->filter(fn ($r) => (int) ($r->overtime_minutes ?? 0) > 0 || ! empty($r->ot_arrival))->count();

        $summary = [
            'present_days' => $records->where('status', DailyTimeRecord::STATUS_PRESENT)->count(),
            'absent_days' => $records->where('status', DailyTimeRecord::STATUS_ABSENT)->count(),
            'late_days' => $daysLate,
            'overtime_days' => $daysOvertime,
            'total_worked_hours' => round((float) $records->sum('rendered_hours'), 1),
            'total_late_minutes' => (int) $records->sum('late_minutes'),
            'total_undertime_minutes' => (int) $records->sum('undertime_minutes'),
            'total_rendered_hours' => (float) $records->sum('rendered_hours'),
            'days_present' => $records->where('status', DailyTimeRecord::STATUS_PRESENT)->count(),
            'days_on_leave' => $records->where('status', DailyTimeRecord::STATUS_ON_LEAVE)->count(),
            'days_absent' => $records->where('status', DailyTimeRecord::STATUS_ABSENT)->count(),
        ];

        $devices = BiometricDevice::query()->get()->keyBy('serial_number')->map(fn ($d) => [
            'serial_number' => $d->serial_number,
            'device_name' => $d->device_name ?: 'Biometric Device',
            'location' => $d->location ?: 'Office',
        ]);

        $charges = HrisEmployee::chargesByControlNo(
            $canonicalControlNo,
            $startDate->format('Y-m-d'),
            $endDate->format('Y-m-d')
        );

        $defaultInCharge = $this->resolveDefaultInCharge($canonicalControlNo, $employee);
        $departmentHeads = $this->getFormattedDepartmentHeads();
        $pendingDeleteRequests = Schema::connection('bio')->hasTable('tblDtrDeleteRequests')
            ? DtrDeleteRequest::query()
                ->where('employee_control_no', $canonicalControlNo)
                ->whereBetween('record_date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
                ->where('status', DtrDeleteRequest::STATUS_PENDING)
                ->orderByDesc('id')
                ->get()
            : collect();

        return response()->json([
            'employee' => [
                'control_no' => $canonicalControlNo,
                'name' => trim(($employee->firstname ?? '').' '.($employee->middlename ? $employee->middlename[0].'. ' : '').($employee->surname ?? '')),
                'office' => $employee->office ?? 'General Office',
                'designation' => $employee->designation ?? 'Employee',
                'charges' => $charges ?? '',
                'employment_status' => strtoupper(trim((string) ($employee->status ?? ''))),
                'is_contractual' => in_array(strtoupper(trim((string) ($employee->status ?? ''))), ['CONTRACTUAL', 'HONORARIUM'], true),
                'in_charge' => $defaultInCharge,
                'schedule' => $this->dtrService->resolveSchedule($canonicalControlNo),
            ],
            'in_charge' => $defaultInCharge,
            'department_heads' => $departmentHeads,
            'period' => [
                'year' => $year,
                'month' => $month,
                'month_name' => $startDate->format('F'),
                'start_date' => $startDate->format('Y-m-d'),
                'end_date' => $endDate->format('Y-m-d'),
                'days_in_month' => $startDate->daysInMonth,
            ],
            'records' => $records,
            'pending_delete_requests' => $pendingDeleteRequests,
            'summary' => $summary,
            'devices' => $devices,
        ]);
    }

    /**
     * Get monthly/cutoff DTR records for multiple employees formatted for bulk CSC Form 48 printing.
     */
    public function bulkDtr(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeDtrWriteAccess($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'control_nos' => ['required', 'array', 'min:1'],
            'control_nos.*' => ['required', 'string'],
            'year' => ['nullable', 'integer', 'min:2020', 'max:2099'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);

        if (! empty($validated['start_date']) && ! empty($validated['end_date'])) {
            $startDate = CarbonImmutable::parse($validated['start_date'])->startOfDay();
            $endDate = CarbonImmutable::parse($validated['end_date'])->startOfDay();
            if ($startDate->isAfter($endDate)) {
                [$startDate, $endDate] = [$endDate, $startDate];
            }
            $year = $startDate->year;
            $month = $startDate->month;
        } else {
            $startDate = CarbonImmutable::createFromDate($year, $month, 1)->startOfMonth();
            $endDate = $startDate->endOfMonth();
        }

        $devices = BiometricDevice::query()->get()->keyBy('serial_number')->map(fn ($d) => [
            'serial_number' => $d->serial_number,
            'device_name' => $d->device_name ?: 'Biometric Device',
            'location' => $d->location ?: 'Office',
        ]);

        $departmentHeads = $this->getFormattedDepartmentHeads();

        $period = [
            'year' => $year,
            'month' => $month,
            'month_name' => $startDate->format('F'),
            'start_date' => $startDate->format('Y-m-d'),
            'end_date' => $endDate->format('Y-m-d'),
            'days_in_month' => $startDate->daysInMonth,
        ];

        $results = [];

        foreach ($validated['control_nos'] as $controlNo) {
            $employee = HrisEmployee::findByControlNo($controlNo, true)
                ?? HrisEmployee::findByControlNo($controlNo, false);
            if (! $employee) {
                continue;
            }

            $canonicalControlNo = (string) ($employee->control_no ?? $controlNo);

            $records = $this->dtrService->calculateForEmployeeRange(
                $canonicalControlNo,
                $startDate->format('Y-m-d'),
                $endDate->format('Y-m-d')
            );

            $daysLate = $records->filter(fn ($r) => (int) ($r->late_minutes ?? 0) > 0)->count();
            $daysOvertime = $records->filter(fn ($r) => (int) ($r->overtime_minutes ?? 0) > 0 || ! empty($r->ot_arrival))->count();

            $summary = [
                'present_days' => $records->where('status', DailyTimeRecord::STATUS_PRESENT)->count(),
                'absent_days' => $records->where('status', DailyTimeRecord::STATUS_ABSENT)->count(),
                'late_days' => $daysLate,
                'overtime_days' => $daysOvertime,
                'total_worked_hours' => round((float) $records->sum('rendered_hours'), 1),
                'total_late_minutes' => (int) $records->sum('late_minutes'),
                'total_undertime_minutes' => (int) $records->sum('undertime_minutes'),
                'total_rendered_hours' => (float) $records->sum('rendered_hours'),
                'days_present' => $records->where('status', DailyTimeRecord::STATUS_PRESENT)->count(),
                'days_on_leave' => $records->where('status', DailyTimeRecord::STATUS_ON_LEAVE)->count(),
                'days_absent' => $records->where('status', DailyTimeRecord::STATUS_ABSENT)->count(),
            ];

            $charges = HrisEmployee::chargesByControlNo(
                $canonicalControlNo,
                $startDate->format('Y-m-d'),
                $endDate->format('Y-m-d')
            );

            $defaultInCharge = $this->resolveDefaultInCharge($canonicalControlNo, $employee);

            $results[] = [
                'employee' => [
                    'control_no' => $canonicalControlNo,
                    'name' => trim(($employee->firstname ?? '').' '.($employee->middlename ? $employee->middlename[0].'. ' : '').($employee->surname ?? '')),
                    'office' => $employee->office ?? 'General Office',
                    'designation' => $employee->designation ?? 'Employee',
                    'charges' => $charges ?? '',
                    'employment_status' => strtoupper(trim((string) ($employee->status ?? ''))),
                    'is_contractual' => in_array(strtoupper(trim((string) ($employee->status ?? ''))), ['CONTRACTUAL', 'HONORARIUM'], true),
                    'in_charge' => $defaultInCharge,
                    'schedule' => $this->dtrService->resolveSchedule($canonicalControlNo),
                ],
                'in_charge' => $defaultInCharge,
                'records' => $records,
                'summary' => $summary,
            ];
        }

        return response()->json([
            'period' => $period,
            'department_heads' => $departmentHeads,
            'devices' => $devices,
            'employees_dtr' => $results,
        ]);
    }

    /**
     * Get department attendance overview for a specific date or cutoff.
     */
    public function departmentOverview(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeDtrReadAccess($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'department_id' => ['nullable', 'integer'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:100'],
            'employment_status' => ['nullable', 'string', 'max:50'],
        ]);

        $account = $request->user();
        $isAdmin = $account instanceof DepartmentAdmin;

        $targetDepartmentId = $isAdmin ? (int) $account->department_id : (isset($validated['department_id']) ? (int) $validated['department_id'] : null);
        $targetDate = $validated['date'] ?? now()->format('Y-m-d');

        // Resolve assigned employee control numbers with office metadata
        $assignmentsQuery = EmployeeDepartmentAssignment::query()
            ->with('assignedDepartment:id,name');
        if ($targetDepartmentId !== null) {
            $assignmentsQuery->where('department_id', $targetDepartmentId);
        }
        $assignments = $assignmentsQuery->get();

        $assignedControlNos = [];
        $assignmentsByControlNo = [];
        foreach ($assignments as $assignment) {
            $rawControlNo = trim((string) ($assignment->employee_control_no ?? ''));
            if ($rawControlNo === '') {
                continue;
            }
            $unpaddedKey = ltrim($rawControlNo, '0');
            $dedupeKey = $unpaddedKey !== '' ? $unpaddedKey : $rawControlNo;
            if (isset($assignmentsByControlNo[$dedupeKey])) {
                continue;
            }

            $deptName = $assignment->assignedDepartment?->name ? trim((string) $assignment->assignedDepartment->name) : null;
            $officeAcronym = HrisOffice::acronymForDepartment($assignment->assignedDepartment);

            $assignmentMeta = [
                'department_id' => $assignment->department_id !== null ? (int) $assignment->department_id : null,
                'office_name' => $deptName,
                'office_acronym' => $officeAcronym,
            ];

            $assignmentsByControlNo[$dedupeKey] = $assignmentMeta;
            $assignmentsByControlNo[$rawControlNo] = $assignmentMeta;
            $assignedControlNos[] = $rawControlNo;
        }

        if ($assignedControlNos === []) {
            return response()->json([
                'date' => $targetDate,
                'department_id' => $targetDepartmentId,
                'employees' => [],
                'stats' => ['present' => 0, 'late' => 0, 'on_leave' => 0, 'absent' => 0, 'total' => 0],
                'devices' => [],
            ]);
        }

        // 1. Batch directory lookup for assigned employees in ONE cached query
        $employeeDirectory = HrisEmployee::directoryByControlNos($assignedControlNos);

        // Compute DTR for today for these employees
        $dtrRows = [];
        $presentCount = 0;
        $lateCount = 0;
        $onLeaveCount = 0;
        $absentCount = 0;

        // Build all variants for assigned control numbers for robust biometric enrollment and DTR lookup
        $allLookupVariants = [];
        foreach ($assignedControlNos as $cNo) {
            $cNoStr = trim((string) $cNo);
            if ($cNoStr === '') {
                continue;
            }
            $allLookupVariants[] = $cNoStr;
            $allLookupVariants[] = ltrim($cNoStr, '0');
            $allLookupVariants[] = str_pad(ltrim($cNoStr, '0'), 6, '0', STR_PAD_LEFT);
        }
        $allLookupVariants = array_values(array_unique(array_filter($allLookupVariants)));

        $enrollments = BiometricEnrollment::query()
            ->whereIn('employee_control_no', $allLookupVariants)
            ->get();

        $enrollmentsMap = [];
        foreach ($enrollments as $enr) {
            $cNo = trim((string) $enr->employee_control_no);
            $unpadded = ltrim($cNo, '0');
            $padded = str_pad($unpadded, 6, '0', STR_PAD_LEFT);
            $enrollmentsMap[$cNo] = $enr;
            if ($unpadded !== '') {
                $enrollmentsMap[$unpadded] = $enr;
                $enrollmentsMap[$padded] = $enr;
            }
        }

        // 2. Pre-load existing DTR records for target date in ONE query
        $existingDtrs = DailyTimeRecord::query()
            ->whereIn('employee_control_no', $allLookupVariants)
            ->where('record_date', $targetDate)
            ->get();
        $dtrMap = [];
        foreach ($existingDtrs as $row) {
            $cNo = trim((string) $row->employee_control_no);
            $unpadded = ltrim($cNo, '0');
            $padded = str_pad($unpadded, 6, '0', STR_PAD_LEFT);
            $dtrMap[$cNo] = $row;
            if ($unpadded !== '') {
                $dtrMap[$unpadded] = $row;
                $dtrMap[$padded] = $row;
            }
        }

        // 3. Check which employees have unprocessed punches for this date
        $unprocessedControlNos = AttendanceRawLog::query()
            ->unprocessed()
            ->whereDate('punch_time', $targetDate)
            ->where(function ($q) use ($allLookupVariants): void {
                $q->whereIn('employee_control_no', $allLookupVariants)
                    ->orWhereIn('biometric_pin', $allLookupVariants);
            })
            ->pluck('employee_control_no')
            ->merge(
                AttendanceRawLog::query()
                    ->unprocessed()
                    ->whereDate('punch_time', $targetDate)
                    ->where(function ($q) use ($allLookupVariants): void {
                        $q->whereIn('employee_control_no', $allLookupVariants)
                            ->orWhereIn('biometric_pin', $allLookupVariants);
                    })
                    ->pluck('biometric_pin')
            )
            ->filter()
            ->unique()
            ->all();
        $unprocessedSet = array_flip($unprocessedControlNos);
        $isTargetDateFuture = CarbonImmutable::parse($targetDate)->isAfter(CarbonImmutable::today());

        foreach ($assignedControlNos as $controlNo) {
            $controlNoStr = (string) $controlNo;
            $unpadded = ltrim($controlNoStr, '0');

            $emp = $employeeDirectory[$controlNoStr]
                ?? $employeeDirectory[$unpadded]
                ?? null;

            $canonicalControlNo = $emp?->control_no ?? $controlNoStr;

            // Resolve schedule (fast in-memory)
            $schedule = $this->dtrService->resolveSchedule($canonicalControlNo);

            // Reuse existing DTR if available and no unprocessed punches exist
            $existing = $dtrMap[$canonicalControlNo]
                ?? $dtrMap[$controlNoStr]
                ?? $dtrMap[$unpadded]
                ?? null;

            $hasUnprocessed = isset($unprocessedSet[$canonicalControlNo])
                || isset($unprocessedSet[$controlNoStr])
                || isset($unprocessedSet[$unpadded]);

            $isStalePending = $existing !== null
                && $existing->status === DailyTimeRecord::STATUS_PENDING
                && ! $isTargetDateFuture;

            $assignmentMeta = $assignmentsByControlNo[$canonicalControlNo]
                ?? $assignmentsByControlNo[$controlNoStr]
                ?? $assignmentsByControlNo[$unpadded]
                ?? null;

            $rowDepartmentId = $assignmentMeta['department_id'] ?? $targetDepartmentId;
            $rowOfficeName = $assignmentMeta['office_name'] ?? ($emp?->office ? trim((string) $emp->office) : null);
            $rowOfficeAcronym = $assignmentMeta['office_acronym']
                ?? ($rowOfficeName !== null ? HrisOffice::acronymForName($rowOfficeName) : null);

            if ($existing !== null && ! $hasUnprocessed && ! $isStalePending) {
                $dtr = $existing;
            } else {
                $dtr = $this->dtrService->calculateForEmployeeDate(
                    $controlNoStr,
                    $targetDate,
                    $rowDepartmentId,
                    $emp,
                    $schedule
                );
            }

            $enrollment = $enrollmentsMap[$canonicalControlNo]
                ?? $enrollmentsMap[$controlNoStr]
                ?? $enrollmentsMap[$unpadded]
                ?? null;

            $fullName = $emp ? trim(($emp->firstname ?? '').' '.($emp->middlename ? $emp->middlename[0].'. ' : '').($emp->surname ?? '')) : 'Employee '.$canonicalControlNo;

            if ($dtr->status === DailyTimeRecord::STATUS_PRESENT) {
                $presentCount++;
                if ((int) ($dtr->late_minutes ?? 0) > 0) {
                    $lateCount++;
                }
            } elseif (
                $dtr->status === DailyTimeRecord::STATUS_ON_LEAVE ||
                $dtr->status === DailyTimeRecord::STATUS_HALF_DAY ||
                $dtr->status === DailyTimeRecord::STATUS_ON_LEAVE_AM ||
                $dtr->status === DailyTimeRecord::STATUS_ON_LEAVE_PM
            ) {
                $onLeaveCount++;
            } elseif ($dtr->status === DailyTimeRecord::STATUS_ABSENT) {
                $absentCount++;
            }

            $attendanceStatus = match ($dtr->status) {
                DailyTimeRecord::STATUS_PRESENT => ((int) ($dtr->late_minutes ?? 0) > 0 ? 'Late' : 'Present'),
                DailyTimeRecord::STATUS_ON_LEAVE => 'On Leave',
                DailyTimeRecord::STATUS_ON_LEAVE_AM, 'ON_LEAVE_AM' => 'On Leave (AM)',
                DailyTimeRecord::STATUS_ON_LEAVE_PM, 'ON_LEAVE_PM' => 'On Leave (PM)',
                DailyTimeRecord::STATUS_HALF_DAY => 'On Leave (Half Day)',
                DailyTimeRecord::STATUS_REST_DAY => 'Rest Day',
                DailyTimeRecord::STATUS_ABSENT => 'Absent',
                DailyTimeRecord::STATUS_PENDING => 'Pending',
                default => $dtr->status ?: 'Absent',
            };

            $dtrRows[] = [
                'control_no' => $canonicalControlNo,
                'employee_name' => $fullName,
                'designation' => $emp->designation ?? 'Employee',
                'department_id' => $rowDepartmentId,
                'office_name' => $rowOfficeName,
                'office_acronym' => $rowOfficeAcronym,
                'biometric_status' => $enrollment?->status ?? 'NOT_REGISTERED',
                'is_biometric_registered' => $enrollment?->isRegistered() ?? false,
                'synced_devices' => $enrollment?->synced_devices ?? [],
                'attendance_status' => $attendanceStatus,
                'employment_status' => $emp?->status ?? null,
                'schedule' => $schedule,
                'dtr' => $dtr,
            ];
        }

        // Apply employment status filter if provided
        $employmentStatusFilter = strtoupper(trim((string) ($validated['employment_status'] ?? '')));
        if ($employmentStatusFilter !== '' && $employmentStatusFilter !== 'ALL') {
            $dtrRows = array_values(array_filter($dtrRows, function ($row) use ($employmentStatusFilter): bool {
                $rowStatus = strtoupper(trim((string) ($row['employment_status'] ?? '')));

                return $rowStatus === $employmentStatusFilter;
            }));
        }

        // Apply search filter if provided
        $searchTerm = trim((string) ($validated['search'] ?? ''));
        if ($searchTerm !== '') {
            $dtrRows = array_values(array_filter($dtrRows, function ($row) use ($searchTerm): bool {
                return stripos($row['employee_name'], $searchTerm) !== false
                    || stripos($row['control_no'], $searchTerm) !== false
                    || stripos((string) ($row['designation'] ?? ''), $searchTerm) !== false
                    || stripos((string) ($row['office_name'] ?? ''), $searchTerm) !== false
                    || stripos((string) ($row['office_acronym'] ?? ''), $searchTerm) !== false;
            }));
        }

        $devices = BiometricDevice::query()->get()->keyBy('serial_number')->map(fn ($d) => [
            'serial_number' => $d->serial_number,
            'device_name' => $d->device_name ?: 'Biometric Device',
            'location' => $d->location ?: 'Office',
        ]);

        return response()->json([
            'date' => $targetDate,
            'department_id' => $targetDepartmentId,
            'employees' => $dtrRows,
            'stats' => [
                'total' => count($assignedControlNos),
                'present' => $presentCount,
                'late' => $lateCount,
                'on_leave' => $onLeaveCount,
                'absent' => $absentCount,
            ],
            'devices' => $devices,
        ]);
    }

    /**
     * Manual adjustment for a DTR record (Pass Slip, Travel Order, Official Business).
     */
    public function adjust(Request $request, int $id): JsonResponse
    {
        if ($denied = $this->authorizeDtrWriteAccess($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'adjustment_reason' => [
                'nullable',
                'string',
                Rule::in([
                    'OFFICIAL_BUSINESS',
                    'TRAVEL_ORDER',
                    'PASS_SLIP',
                    'CERTIFICATE_OF_APPEARANCE',
                    'MANUAL_OVERRIDE',
                ]),
            ],
            'adjustment_remarks' => ['nullable', 'string', 'max:255'],
            'am_arrival' => ['nullable', 'string'],
            'am_departure' => ['nullable', 'string'],
            'pm_arrival' => ['nullable', 'string'],
            'pm_departure' => ['nullable', 'string'],
            'ot_arrival' => ['nullable', 'string'],
            'ot_departure' => ['nullable', 'string'],
        ]);

        $dtr = DailyTimeRecord::query()->find($id);
        if (! $dtr) {
            return response()->json(['message' => 'DTR record not found.'], 404);
        }

        foreach ([
            'am_arrival' => 'AM In',
            'am_departure' => 'AM Out',
            'pm_arrival' => 'PM In',
            'pm_departure' => 'PM Out',
        ] as $slotKey => $slotLabel) {
            if (! $dtr->isSlotPrintedLocked($slotKey) || ! array_key_exists($slotKey, $validated)) {
                continue;
            }

            $existingTime = $this->normalizeTimeInput($dtr->{$slotKey});
            $incomingTime = $this->normalizeTimeInput($validated[$slotKey]);
            $sameTime = ($existingTime === null && $incomingTime === null)
                || ($existingTime !== null && $incomingTime !== null && substr($existingTime, 0, 5) === substr($incomingTime, 0, 5));

            if (! $sameTime) {
                return response()->json([
                    'message' => "Overridden entry for {$slotLabel} is locked because this DTR has already been printed. Please submit a DTR Delete Request instead.",
                ], 422);
            }
        }

        $account = $request->user();
        $adminId = $account?->id ?? null;

        $previousPunches = [
            'am_arrival' => $dtr->am_arrival,
            'am_departure' => $dtr->am_departure,
            'pm_arrival' => $dtr->pm_arrival,
            'pm_departure' => $dtr->pm_departure,
            'ot_arrival' => $dtr->ot_arrival,
            'ot_departure' => $dtr->ot_departure,
        ];

        $dtr->is_adjusted = true;
        $dtr->adjustment_reason = $validated['adjustment_reason'] ?? 'MANUAL_OVERRIDE';
        $dtr->adjustment_remarks = $validated['adjustment_remarks'] ?? 'Manual time override';
        $dtr->adjusted_by_admin_id = $adminId;

        // Apply time overrides if supplied
        if (array_key_exists('am_arrival', $validated)) {
            $dtr->am_arrival = $this->normalizeTimeInput($validated['am_arrival']);
        }
        if (array_key_exists('am_departure', $validated)) {
            $dtr->am_departure = $this->normalizeTimeInput($validated['am_departure']);
        }
        if (array_key_exists('pm_arrival', $validated)) {
            $dtr->pm_arrival = $this->normalizeTimeInput($validated['pm_arrival']);
        }
        if (array_key_exists('pm_departure', $validated)) {
            $dtr->pm_departure = $this->normalizeTimeInput($validated['pm_departure']);
        }
        if (array_key_exists('ot_arrival', $validated)) {
            $dtr->ot_arrival = $this->normalizeTimeInput($validated['ot_arrival']);
        }
        if (array_key_exists('ot_departure', $validated)) {
            $dtr->ot_departure = $this->normalizeTimeInput($validated['ot_departure']);
        }

        $currentAdjusted = is_array($dtr->adjusted_slots) ? $dtr->adjusted_slots : [];
        if ($request->has('adjusted_slots') && is_array($request->input('adjusted_slots'))) {
            $submittedSlots = array_filter($request->input('adjusted_slots'));
            $mergedSlots = array_values(array_unique(array_merge($currentAdjusted, $submittedSlots)));
        } else {
            $detectedSlots = [];
            foreach ($previousPunches as $slotKey => $prevVal) {
                if (array_key_exists($slotKey, $validated) && $dtr->{$slotKey} !== $prevVal && $dtr->{$slotKey} !== null) {
                    $detectedSlots[] = $slotKey;
                }
            }
            $mergedSlots = array_values(array_unique(array_merge($currentAdjusted, $detectedSlots)));
        }
        $dtr->adjusted_slots = ! empty($mergedSlots) ? $mergedSlots : null;

        if ($dtr->adjustment_reason === 'MANUAL_OVERRIDE') {
            $schedule = $this->dtrService->resolveSchedule($dtr->employee_control_no);
            $lateAndUndertime = $this->dtrService->calculateLateAndUndertime(
                $dtr->am_arrival,
                $dtr->am_departure,
                $dtr->pm_arrival,
                $dtr->pm_departure,
                $schedule
            );
            $dtr->late_minutes = $lateAndUndertime['late_minutes'];
            $dtr->undertime_minutes = $lateAndUndertime['undertime_minutes'];
            $hasAnyPunches = $dtr->am_arrival !== null || $dtr->am_departure !== null || $dtr->pm_arrival !== null || $dtr->pm_departure !== null;
            $dtr->status = $hasAnyPunches ? DailyTimeRecord::STATUS_PRESENT : DailyTimeRecord::STATUS_ABSENT;
        } else {
            // When justified with official business/pass slip, waive absence/tardiness
            $dtr->late_minutes = 0;
            $dtr->undertime_minutes = 0;
            $dtr->status = $dtr->adjustment_reason;
            if ($dtr->rendered_hours <= 0) {
                $dtr->rendered_hours = 8.00;
            }
        }

        $dtr->save();

        return response()->json([
            'message' => 'DTR record adjusted successfully.',
            'dtr' => $dtr,
        ]);
    }

    /**
     * Override time punches for a DTR record (supporting Morning, Afternoon, and Overtime).
     */
    public function overrideTime(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeDtrWriteAccess($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'employee_control_no' => ['required', 'string'],
            'date' => ['required', 'date_format:Y-m-d'],
            'am_arrival' => ['nullable', 'string'],
            'am_departure' => ['nullable', 'string'],
            'pm_arrival' => ['nullable', 'string'],
            'pm_departure' => ['nullable', 'string'],
            'ot_arrival' => ['nullable', 'string'],
            'ot_departure' => ['nullable', 'string'],
            'remark' => ['nullable', 'string', 'max:100'],
            'adjusted_slots' => ['nullable'],
        ]);

        $controlNo = trim((string) $validated['employee_control_no']);
        $dateStr = $validated['date'];

        $emp = HrisEmployee::findByControlNo($controlNo, true)
            ?? HrisEmployee::findByControlNo($controlNo, false);
        $canonicalControlNo = $emp?->control_no ?? $controlNo;

        // Ensure calculation service initializes or loads the record
        $dtr = $this->dtrService->calculateForEmployeeDate($canonicalControlNo, $dateStr);

        $amArrival = $this->normalizeTimeInput($validated['am_arrival'] ?? null);
        $amDeparture = $this->normalizeTimeInput($validated['am_departure'] ?? null);
        $pmArrival = $this->normalizeTimeInput($validated['pm_arrival'] ?? null);
        $pmDeparture = $this->normalizeTimeInput($validated['pm_departure'] ?? null);
        $otArrival = $this->normalizeTimeInput($validated['ot_arrival'] ?? null);
        $otDeparture = $this->normalizeTimeInput($validated['ot_departure'] ?? null);

        $rawAdjustedSlots = $request->input('adjusted_slots');
        $incomingTimes = [
            'am_arrival' => $amArrival,
            'am_departure' => $amDeparture,
            'pm_arrival' => $pmArrival,
            'pm_departure' => $pmDeparture,
        ];
        $protectedSlotLabels = [
            'am_arrival' => 'AM In',
            'am_departure' => 'AM Out',
            'pm_arrival' => 'PM In',
            'pm_departure' => 'PM Out',
        ];

        foreach ($protectedSlotLabels as $slotKey => $slotLabel) {
            if (! $this->isOriginalBiometricSlot($dtr, $slotKey)) {
                continue;
            }

            $existingNormalized = $this->normalizeTimeInput($dtr->{$slotKey});
            $incomingTime = $incomingTimes[$slotKey];
            $incomingSlotRemark = '';
            if (is_array($rawAdjustedSlots) && array_key_exists($slotKey, $rawAdjustedSlots)) {
                $incomingSlotRemark = trim((string) ($rawAdjustedSlots[$slotKey] ?? ''));
            }

            $sameMinute = $incomingTime !== null
                && $existingNormalized !== null
                && substr($incomingTime, 0, 5) === substr($existingNormalized, 0, 5);

            if (! $sameMinute || $incomingSlotRemark !== '') {
                return response()->json([
                    'message' => "Existing biometric punch for {$slotLabel} cannot be overwritten or cleared without HR approval. Please submit a DTR Delete Request instead.",
                ], 422);
            }

            $incomingTimes[$slotKey] = $existingNormalized;
        }

        foreach ($protectedSlotLabels as $slotKey => $slotLabel) {
            if (! $dtr->isSlotPrintedLocked($slotKey)) {
                continue;
            }

            $existingTime = $this->normalizeTimeInput($dtr->{$slotKey});
            $incomingTime = $incomingTimes[$slotKey];
            $timeMatches = ($existingTime === null && $incomingTime === null)
                || ($existingTime !== null && $incomingTime !== null && substr($existingTime, 0, 5) === substr($incomingTime, 0, 5));

            $existingSlotVal = $this->readSlotAdjustedRemark($dtr, $slotKey);
            $incomingSlotVal = '';
            if (is_array($rawAdjustedSlots)) {
                $isAssocPayload = $rawAdjustedSlots !== [] && array_keys($rawAdjustedSlots) !== range(0, count($rawAdjustedSlots) - 1);
                if ($isAssocPayload) {
                    $incomingSlotVal = trim((string) ($rawAdjustedSlots[$slotKey] ?? ''));
                } else {
                    $incomingSlotVal = in_array($slotKey, $rawAdjustedSlots, true) ? 'TIME' : '';
                }
            }

            if ($existingSlotVal === '' || strtoupper($existingSlotVal) === 'TIME') {
                $remarkMatches = $incomingSlotVal === '' || strtoupper($incomingSlotVal) === 'TIME';
            } else {
                $remarkMatches = strcasecmp($existingSlotVal, $incomingSlotVal) === 0;
            }

            if (! $timeMatches || ! $remarkMatches) {
                return response()->json([
                    'message' => "Overridden entry for {$slotLabel} is locked because this DTR has already been printed. Please submit a DTR Delete Request instead.",
                ], 422);
            }

            $incomingTimes[$slotKey] = $existingTime;
        }

        $amArrival = $incomingTimes['am_arrival'];
        $amDeparture = $incomingTimes['am_departure'];
        $pmArrival = $incomingTimes['pm_arrival'];
        $pmDeparture = $incomingTimes['pm_departure'];

        $account = $request->user();
        $adminId = $account?->id ?? null;

        $previousPunches = [
            'am_arrival' => $dtr->am_arrival,
            'am_departure' => $dtr->am_departure,
            'pm_arrival' => $dtr->pm_arrival,
            'pm_departure' => $dtr->pm_departure,
            'ot_arrival' => $dtr->ot_arrival,
            'ot_departure' => $dtr->ot_departure,
        ];

        $dtr->am_arrival = $amArrival;
        $dtr->am_departure = $amDeparture;
        $dtr->pm_arrival = $pmArrival;
        $dtr->pm_departure = $pmDeparture;
        $dtr->ot_arrival = $otArrival;
        $dtr->ot_departure = $otDeparture;

        $lockedSlotMetadata = [];
        foreach ($dtr->getNormalizedPrintedLockedSlots() as $lockedSlotKey) {
            $lockedRemark = $this->readSlotAdjustedRemark($dtr, $lockedSlotKey);
            if ($lockedRemark !== '') {
                $lockedSlotMetadata[$lockedSlotKey] = $lockedRemark;
            }
        }

        if (is_array($rawAdjustedSlots)) {
            $isAssoc = array_keys($rawAdjustedSlots) !== range(0, count($rawAdjustedSlots) - 1);
            if ($isAssoc) {
                $filtered = array_filter($rawAdjustedSlots, fn ($v) => $v !== null && $v !== '');
                foreach ($lockedSlotMetadata as $lockedSlotKey => $lockedRemark) {
                    if (! array_key_exists($lockedSlotKey, $filtered)) {
                        $filtered[$lockedSlotKey] = $lockedRemark;
                    }
                }
                $dtr->adjusted_slots = ! empty($filtered) ? $filtered : null;
            } else {
                $submittedSlots = array_values(array_filter($rawAdjustedSlots));
                $currentAdjusted = is_array($dtr->adjusted_slots) ? array_values($dtr->adjusted_slots) : [];
                $mergedSlots = array_values(array_unique(array_merge($currentAdjusted, $submittedSlots, array_keys($lockedSlotMetadata))));
                $dtr->adjusted_slots = ! empty($mergedSlots) ? $mergedSlots : null;
            }
        } else {
            $newPunches = [
                'am_arrival' => $amArrival,
                'am_departure' => $amDeparture,
                'pm_arrival' => $pmArrival,
                'pm_departure' => $pmDeparture,
                'ot_arrival' => $otArrival,
                'ot_departure' => $otDeparture,
            ];
            $detectedSlots = [];
            foreach ($newPunches as $slotKey => $slotVal) {
                if ($slotVal !== ($previousPunches[$slotKey] ?? null) && $slotVal !== null) {
                    $detectedSlots[] = $slotKey;
                }
            }
            $currentAdjusted = is_array($dtr->adjusted_slots) ? array_values($dtr->adjusted_slots) : [];
            $mergedSlots = array_values(array_unique(array_merge($currentAdjusted, $detectedSlots, array_keys($lockedSlotMetadata))));
            $dtr->adjusted_slots = ! empty($mergedSlots) ? $mergedSlots : null;
        }

        $dtr->is_adjusted = true;
        $dtr->adjustment_reason = 'MANUAL_OVERRIDE';
        $dtr->adjustment_remarks = 'Manual time override by admin';
        $dtr->adjusted_by_admin_id = $adminId;

        $schedule = $this->dtrService->resolveSchedule($canonicalControlNo);

        // Calculate rendered regular hours
        $rendered = $this->dtrService->calculateRenderedHours(
            $amArrival,
            $amDeparture,
            $pmArrival,
            $pmDeparture,
            null,
            $schedule
        );

        $lateAndUndertime = $this->dtrService->calculateLateAndUndertime(
            $amArrival,
            $amDeparture,
            $pmArrival,
            $pmDeparture,
            $schedule
        );

        $dtr->late_minutes = $lateAndUndertime['late_minutes'];
        $dtr->undertime_minutes = $lateAndUndertime['undertime_minutes'];

        $slotMap = is_array($dtr->adjusted_slots) && (array_keys($dtr->adjusted_slots) !== range(0, count($dtr->adjusted_slots) - 1))
            ? $dtr->adjusted_slots
            : [];

        $amIsSpecial = $this->hasSpecialSlotRemark($slotMap, ['am_arrival', 'am_departure']);
        $pmIsSpecial = $this->hasSpecialSlotRemark($slotMap, ['pm_arrival', 'pm_departure']);

        if ($amIsSpecial) {
            $dtr->late_minutes = 0;
            $rendered += 4.00;
        }
        if ($pmIsSpecial) {
            $dtr->undertime_minutes = 0;
            $rendered += 4.00;
        }

        $hasAnyPunches = $amArrival !== null || $amDeparture !== null || $pmArrival !== null || $pmDeparture !== null || $amIsSpecial || $pmIsSpecial;
        $remarkInput = trim((string) ($validated['remark'] ?? ''));

        $hasSlotMap = ! empty($slotMap);

        if ($hasSlotMap) {
            if ($amIsSpecial && $pmIsSpecial) {
                $amLabel = trim((string) ($slotMap['am_arrival'] ?? $slotMap['am_departure'] ?? ''));
                $pmLabel = trim((string) ($slotMap['pm_arrival'] ?? $slotMap['pm_departure'] ?? ''));
                if ($amLabel !== '' && $pmLabel !== '') {
                    $combinedRemark = strcasecmp($amLabel, $pmLabel) === 0 ? $amLabel : "{$amLabel} / {$pmLabel}";
                } else {
                    $combinedRemark = $amLabel !== '' ? $amLabel : $pmLabel;
                }
                $dtr->adjustment_remarks = $combinedRemark !== '' ? $combinedRemark : 'Slot Override';
                $dtr->status = $this->resolveStatusForRemark($combinedRemark);
                $dtr->rendered_hours = in_array($dtr->status, [DailyTimeRecord::STATUS_ABSENT, DailyTimeRecord::STATUS_REST_DAY], true) ? 0.00 : 8.00;
            } elseif ($hasAnyPunches) {
                $dtr->status = DailyTimeRecord::STATUS_PRESENT;
                $dtr->adjustment_remarks = $remarkInput !== '' ? $remarkInput : 'Slot Override';
                $dtr->rendered_hours = min(8.00, (float) ($rendered > 0 ? $rendered : 8.00));
            } else {
                $dtr->status = DailyTimeRecord::STATUS_ABSENT;
                if ($remarkInput !== '') {
                    $dtr->adjustment_remarks = strtoupper($remarkInput);
                }
                $dtr->rendered_hours = 0.00;
            }
        } elseif ($remarkInput !== '') {
            $upperRemark = strtoupper($remarkInput);
            $dtr->adjustment_remarks = $upperRemark;
            $dtr->status = $this->resolveStatusForRemark($upperRemark);
            $dtr->rendered_hours = $hasAnyPunches
                ? min(8.00, ($rendered > 0 ? (float) $rendered : 8.00))
                : (in_array($dtr->status, [DailyTimeRecord::STATUS_ABSENT, DailyTimeRecord::STATUS_REST_DAY], true) ? 0.00 : 8.00);
        } elseif ($hasAnyPunches) {
            $dtr->status = DailyTimeRecord::STATUS_PRESENT;
            $dtr->rendered_hours = min(8.00, (float) ($rendered > 0 ? $rendered : 8.00));
        } else {
            $dtr->status = DailyTimeRecord::STATUS_ABSENT;
            $dtr->rendered_hours = 0.00;
        }

        // Calculate overtime minutes if applicable
        $dtr->overtime_minutes = 0;
        if ($otArrival !== null && $otDeparture !== null) {
            try {
                $otIn = CarbonImmutable::parse($otArrival);
                $otOut = CarbonImmutable::parse($otDeparture);
                if ($otOut->isAfter($otIn)) {
                    $dtr->overtime_minutes = abs($otOut->diffInMinutes($otIn));
                }
            } catch (\Throwable) {
                // ignore
            }
        }

        $dtr->save();

        return response()->json([
            'message' => 'Attendance time overridden successfully.',
            'dtr' => $dtr,
        ]);
    }

    /**
     * Record CSC Form 48 DTR print events and lock existing manual overrides in the printed range.
     */
    public function logPrint(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeDtrWriteAccess($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'control_nos' => ['required', 'array', 'min:1'],
            'control_nos.*' => ['required', 'string'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'print_mode' => ['nullable', 'string', Rule::in([DtrPrintLog::MODE_SINGLE, DtrPrintLog::MODE_BATCH])],
        ]);

        $uniqueControlNos = array_values(array_unique(array_filter(array_map(
            static fn (string $value): string => trim($value),
            $validated['control_nos']
        ), static fn (string $value): bool => $value !== '')));

        if ($uniqueControlNos === []) {
            return response()->json(['message' => 'At least one employee control number is required.'], 422);
        }

        $startDate = $validated['start_date'];
        $endDate = $validated['end_date'];
        $printMode = $validated['print_mode']
            ?? (count($uniqueControlNos) > 1 ? DtrPrintLog::MODE_BATCH : DtrPrintLog::MODE_SINGLE);

        $account = $request->user();
        $printedAt = now();
        $printedByName = trim((string) ($account?->full_name ?: $account?->name ?: $account?->username ?: 'Department Admin'));
        $adminDepartmentId = $account instanceof DepartmentAdmin && $account->department_id
            ? (int) $account->department_id
            : null;

        $logsCount = 0;
        $totalLockedSlots = 0;

        foreach ($uniqueControlNos as $controlNo) {
            $employee = HrisEmployee::findByControlNo($controlNo, true)
                ?? HrisEmployee::findByControlNo($controlNo, false);
            $canonicalControlNo = (string) ($employee?->control_no ?? $controlNo);

            $unpadded = ltrim($canonicalControlNo, '0');
            $variants = array_values(array_unique(array_filter([
                $controlNo,
                $canonicalControlNo,
                $unpadded,
                $unpadded !== '' ? str_pad($unpadded, 6, '0', STR_PAD_LEFT) : '',
            ], static fn (string $value): bool => $value !== '')));

            $records = DailyTimeRecord::query()
                ->whereIn('employee_control_no', $variants)
                ->whereBetween('record_date', [$startDate, $endDate])
                ->get();

            $employeeLockedCount = 0;
            $resolvedDepartmentId = $adminDepartmentId;

            foreach ($records as $dtr) {
                if ($resolvedDepartmentId === null && $dtr->department_id) {
                    $resolvedDepartmentId = (int) $dtr->department_id;
                }

                $overriddenSlots = [];
                foreach (DailyTimeRecord::REGULAR_SLOTS as $slotKey) {
                    if ($dtr->hasAdjustedOverrideInSlot($slotKey)) {
                        $overriddenSlots[] = $slotKey;
                    }
                }

                $existingLocked = $dtr->getNormalizedPrintedLockedSlots();
                $mergedLocked = array_values(array_unique(array_merge($existingLocked, $overriddenSlots)));
                $newlyLockedCount = count($overriddenSlots);
                $employeeLockedCount += $newlyLockedCount;

                $dtr->printed_locked_slots = $mergedLocked !== [] ? $mergedLocked : null;
                $dtr->last_printed_at = $printedAt;
                $dtr->save();
            }

            DtrPrintLog::query()->create([
                'employee_control_no' => $canonicalControlNo,
                'department_id' => $resolvedDepartmentId,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'print_mode' => $printMode,
                'locked_slot_count' => $employeeLockedCount,
                'printed_by_admin_id' => $account?->id ? (int) $account->id : null,
                'printed_by_name' => $printedByName,
                'printed_at' => $printedAt,
            ]);

            $logsCount++;
            $totalLockedSlots += $employeeLockedCount;
        }

        return response()->json([
            'message' => 'DTR print recorded and overridden entries locked.',
            'printed_at' => $printedAt->toIso8601String(),
            'logs_count' => $logsCount,
            'locked_slot_count' => $totalLockedSlots,
        ]);
    }

    /**
     * Save or clear CSC Form 48 accomplishment workload/quantity for one or more dates.
     */
    public function saveAccomplishment(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeDtrWriteAccess($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'employee_control_no' => ['required', 'string', 'max:64'],
            'field' => ['required', 'string', Rule::in(['workload', 'quantity'])],
            'value' => ['nullable', 'string', 'max:500'],
            'dates' => ['required', 'array', 'min:1', 'max:366'],
            'dates.*' => ['required', 'date_format:Y-m-d'],
        ]);

        $field = $validated['field'];
        $rawValue = trim((string) ($validated['value'] ?? ''));
        $normalizedValue = $rawValue !== '' ? $rawValue : null;

        if ($field === 'quantity' && $normalizedValue !== null && mb_strlen($normalizedValue) > 100) {
            return response()->json([
                'message' => 'Quantity must not exceed 100 characters.',
            ], 422);
        }

        $controlNo = trim((string) $validated['employee_control_no']);
        $employee = HrisEmployee::findByControlNo($controlNo, true)
            ?? HrisEmployee::findByControlNo($controlNo, false);
        if (! $employee) {
            return response()->json([
                'message' => 'Employee not found in active HRIS records.',
            ], 404);
        }

        $canonicalControlNo = (string) ($employee->control_no ?? $controlNo);
        $variants = $this->dtrService->resolveControlNoVariants($controlNo, $canonicalControlNo);
        $column = $field === 'quantity' ? 'workload_quantity' : 'workload_undertaken';
        $dates = array_values(array_unique($validated['dates']));

        $updatedRecords = DB::connection('bio')->transaction(function () use (
            $canonicalControlNo,
            $variants,
            $dates,
            $column,
            $normalizedValue
        ): array {
            $saved = [];

            foreach ($dates as $dateStr) {
                $dtr = DailyTimeRecord::query()
                    ->whereIn('employee_control_no', $variants)
                    ->where('record_date', $dateStr)
                    ->first();

                if ($dtr === null) {
                    if ($normalizedValue === null) {
                        continue;
                    }

                    $dtr = $this->dtrService->calculateForEmployeeDate($canonicalControlNo, $dateStr);
                } elseif ($dtr->employee_control_no !== $canonicalControlNo) {
                    $dtr = $this->dtrService->calculateForEmployeeDate($canonicalControlNo, $dateStr);
                }

                $dtr->{$column} = $normalizedValue;
                $dtr->save();
                $saved[] = $dtr->fresh();
            }

            return $saved;
        });

        return response()->json([
            'message' => $field === 'quantity'
                ? 'Quantity updated successfully.'
                : 'Workload updated successfully.',
            'field' => $field,
            'value' => $normalizedValue,
            'records' => $updatedRecords,
        ]);
    }

    private function resolveStatusForRemark(string $remark): string
    {
        $upper = strtoupper(trim($remark));
        if (in_array($upper, ['RESTDAY', 'REST DAY', 'REST_DAY'], true)) {
            return DailyTimeRecord::STATUS_REST_DAY;
        }
        if ($upper === 'HOLIDAY') {
            return DailyTimeRecord::STATUS_HOLIDAY;
        }
        if ($upper === 'ABSENT') {
            return DailyTimeRecord::STATUS_ABSENT;
        }

        return DailyTimeRecord::STATUS_PRESENT;
    }

    private function normalizeTimeInput(?string $time): ?string
    {
        $trimmed = trim((string) ($time ?? ''));
        if ($trimmed === '' || $trimmed === '—' || $trimmed === '-') {
            return null;
        }

        try {
            return CarbonImmutable::parse($trimmed)->format('H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Recalculate DTR for an employee or department for a date range.
     */
    public function recalculate(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeDtrReadAccess($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'employee_control_no' => ['required', 'string'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d'],
        ]);

        $records = $this->dtrService->calculateForEmployeeRange(
            (string) $validated['employee_control_no'],
            $validated['start_date'],
            $validated['end_date']
        );

        return response()->json([
            'message' => 'DTR recalculated successfully.',
            'count' => $records->count(),
        ]);
    }

    /**
     * Import offline USB attendance logs (attlog.dat).
     */
    public function importUsb(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:20480'], // max 20MB
            'device_serial_number' => ['nullable', 'string', 'max:50'],
        ]);

        $file = $request->file('file');
        $content = file_get_contents($file->getRealPath());

        if ($content === false) {
            return response()->json(['message' => 'Failed to read file content.'], 422);
        }

        $result = $this->usbParser->importFromContent($content, $validated['device_serial_number'] ?? null);

        return response()->json([
            'message' => 'USB attendance logs imported successfully.',
            'result' => $result,
        ]);
    }

    private function authorizeDtrReadAccess(Request $request): ?JsonResponse
    {
        $account = $request->user();
        if ($account instanceof DepartmentAdmin) {
            return null;
        }

        if ($account instanceof HRAccount) {
            if (! app(HrAccessControlService::class)->hasModuleAccess($account, HrAccessControlService::MODULE_DAILY_TIME_RECORDS)) {
                return response()->json([
                    'message' => 'You do not have access to this module.',
                ], 403);
            }

            return null;
        }

        return response()->json(['message' => 'Unauthorized access.'], 403);
    }

    private function authorizeDtrWriteAccess(Request $request): ?JsonResponse
    {
        $account = $request->user();
        if ($account instanceof DepartmentAdmin) {
            return null;
        }

        if ($account instanceof HRAccount) {
            return response()->json([
                'message' => 'HR DTR monitoring is read-only.',
            ], 403);
        }

        return response()->json(['message' => 'Unauthorized access.'], 403);
    }

    /**
     * Resolve the default In-Charge signatory for an employee using the department head's actual designation.
     *
     * @return array{name: string, title: string, control_no: ?string}
     */
    private function resolveDefaultInCharge(string $canonicalControlNo, ?object $employee): array
    {
        $defaultInCharge = [
            'name' => 'JOSEPH NELSON N. BRIONES',
            'title' => 'DEPARTMENT HEAD',
            'control_no' => null,
        ];

        $assignment = EmployeeDepartmentAssignment::with('assignedDepartment.departmentHead')
            ->where('employee_control_no', $canonicalControlNo)
            ->first();

        $dept = $assignment?->assignedDepartment;
        if (! $dept && ! empty($employee?->office)) {
            $dept = Department::with('departmentHead')
                ->where('name', $employee->office)
                ->first();
        }

        $head = $dept?->effectiveDepartmentHead();
        if (! $head) {
            return $defaultInCharge;
        }

        $middleInitial = $head->middlename ? ' '.strtoupper(trim($head->middlename)[0]).'.' : '';
        $headName = strtoupper(trim(($head->firstname ?? '').$middleInitial.' '.($head->surname ?? '')));
        if ($headName === '' && ! empty($head->full_name)) {
            $headName = strtoupper(trim($head->full_name));
        }

        return [
            'name' => $headName ?: 'DEPARTMENT HEAD',
            'title' => $this->resolveDepartmentHeadTitle($head, $dept?->name ?? $head->office),
            'control_no' => $head->control_no,
        ];
    }

    /**
     * Format all configured department heads using each head's actual designation.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function getFormattedDepartmentHeads(): \Illuminate\Support\Collection
    {
        return DepartmentHead::query()
            ->with('department:id,name')
            ->orderBy('surname')
            ->get()
            ->map(function (DepartmentHead $head): array {
                $mi = $head->middlename ? ' '.strtoupper(trim($head->middlename)[0]).'.' : '';
                $name = strtoupper(trim(($head->firstname ?? '').$mi.' '.($head->surname ?? '')));
                if ($name === '' && ! empty($head->full_name)) {
                    $name = strtoupper(trim($head->full_name));
                }

                $deptName = $head->department?->name ?? $head->office ?? '';
                $acronym = trim((string) (HrisEmployee::officeAcronymByName($deptName) ?? ''));

                return [
                    'id' => $head->id,
                    'control_no' => $head->control_no,
                    'name' => $name,
                    'title' => $this->resolveDepartmentHeadTitle($head, $deptName),
                    'department' => $deptName,
                    'acronym' => $acronym,
                ];
            })
            ->values();
    }

    /**
     * Resolve a department head's actual designation, falling back to HRIS or office acronym head title.
     */
    private function resolveDepartmentHeadTitle(DepartmentHead $head, ?string $deptName): string
    {
        $designation = trim((string) ($head->designation ?? ''));

        if ($designation === '' && ! empty($head->control_no)) {
            $hrisHead = HrisEmployee::findByControlNo((string) $head->control_no, true)
                ?? HrisEmployee::findByControlNo((string) $head->control_no, false);
            $designation = trim((string) ($hrisHead->designation ?? ''));
        }

        if ($designation !== '') {
            return strtoupper($designation);
        }

        $acronym = trim((string) (HrisEmployee::officeAcronymByName($deptName) ?? ''));

        return $acronym !== '' ? strtoupper($acronym).' HEAD' : 'DEPARTMENT HEAD';
    }

    /**
     * Determine whether any slot in the provided keys holds a non-time remark (e.g. O.F., O.B., W.S).
     *
     * @param  array<string, mixed>  $slotMap
     * @param  array<int, string>  $keys
     */
    private function hasSpecialSlotRemark(array $slotMap, array $keys): bool
    {
        foreach ($keys as $key) {
            $value = strtoupper(trim((string) ($slotMap[$key] ?? '')));
            if ($value !== '' && $value !== 'TIME' && $value !== 'ABSENT') {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether a slot currently holds an unmodified biometric punch.
     */
    private function isOriginalBiometricSlot(DailyTimeRecord $dtr, string $slotKey): bool
    {
        $rawTime = trim((string) ($dtr->{$slotKey} ?? ''));
        if ($rawTime === '') {
            return false;
        }

        $adjusted = $dtr->adjusted_slots;
        if (! is_array($adjusted) || $adjusted === []) {
            return true;
        }

        $isAssoc = array_keys($adjusted) !== range(0, count($adjusted) - 1);
        if ($isAssoc) {
            return trim((string) ($adjusted[$slotKey] ?? '')) === '';
        }

        return ! in_array($slotKey, $adjusted, true);
    }

    /**
     * Read the normalized remark/marker currently stored in adjusted_slots for a single slot.
     */
    private function readSlotAdjustedRemark(DailyTimeRecord $dtr, string $slotKey): string
    {
        $adjusted = $dtr->adjusted_slots;
        if (! is_array($adjusted) || $adjusted === []) {
            return '';
        }

        $isAssoc = array_keys($adjusted) !== range(0, count($adjusted) - 1);
        if ($isAssoc) {
            return trim((string) ($adjusted[$slotKey] ?? ''));
        }

        return in_array($slotKey, $adjusted, true) ? 'TIME' : '';
    }

    /**
     * Convert an HH:MM[:SS] time string into total minutes from midnight (ignoring seconds).
     */
    private function timeStringToMinutes(?string $time): ?int
    {
        if ($time === null) {
            return null;
        }

        $trimmed = trim($time);
        if ($trimmed === '' || ! preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $trimmed, $matches)) {
            return null;
        }

        $hours = (int) $matches[1];
        $minutes = (int) $matches[2];
        if ($hours > 23 || $minutes > 59) {
            return null;
        }

        return ($hours * 60) + $minutes;
    }
}
