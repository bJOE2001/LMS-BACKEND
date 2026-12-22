<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FiltersEmployeeControlNos;
use App\Http\Requests\HrLeaveApplicationIndexRequest;
use App\Http\Requests\HrVerifyLeaveApplicationDocumentRequest;
use App\Models\DepartmentAdmin;
use App\Models\DepartmentHead;
use App\Models\EmployeeDepartmentAssignment;
use App\Models\HRAccount;
use App\Models\HrisEmployee;
use App\Models\LeaveApplication;
use App\Models\LeaveApplicationLog;
use App\Models\LeaveApplicationPrintLog;
use App\Models\LeaveApplicationUpdateRequest;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceAccrualHistory;
use App\Models\LeaveType;
use App\Models\Notification;
use App\Services\CocLedgerService;
use App\Services\FutureYearResettableLeaveService;
use App\Services\HrAccessControlService;
use App\Services\LeaveApplicationDocumentVerificationService;
use App\Services\SmsGatewayService;
use App\Services\WorkScheduleService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Leave Application Workflow Controller.
 *
 * Flow: Employee submits → Admin approves/rejects → HR approves/rejects.
 * On HR approval, credit-based leave balances are deducted.
 * This system uses ERMS ControlNo as the authoritative employee identifier.
 * Employee records are resolved from HRIS (xPersonal + vwpartitionforseparated).
 */
class LeaveApplicationController extends Controller
{
    use FiltersEmployeeControlNos;

    private const CTO_STANDARD_DAY_HOURS = WorkScheduleService::STANDARD_WORKDAY_HOURS;

    private const CTO_MIN_WORKING_DAYS_BEFORE_AVAILMENT = 3;

    private const VL_MIN_WORKING_DAYS_BEFORE_AVAILMENT = 3;

    private const APPROVED_LEAVE_REQUEST_MIN_WORKING_DAYS_BEFORE_START = 5;

    private const TERMINAL_LEAVE_ESTIMATE_FACTOR = 0.0478087;

    private const TERMINAL_LEAVE_AMOUNT_PRECISION = 12;

    private const CERTIFICATION_SELECTED_LEAVE_TYPE_BUCKET = 'selected_leave_type';

    private const HR_APPLICATION_EDIT_REQUEST_KIND = LeaveApplicationUpdateRequest::REQUEST_KIND_HR_EDIT;

    private const DETAILS_OF_LEAVE_FIELDS = [
        'vacation_detail',
        'vacation_specify',
        'sick_detail',
        'sick_specify',
        'women_specify',
        'study_detail',
        'other_purpose',
        'spl_detail',
        'spl_specify',
    ];

    private const QUEUE_GROUP_PENDING = 'PENDING';

    private const QUEUE_GROUP_APPROVED = 'APPROVED';

    private const QUEUE_GROUP_REJECTED = 'REJECTED';

    private const QUEUE_GROUP_RECALLED = 'RECALLED';

    private const QUEUE_GROUP_OTHER = 'OTHER';

    private const QUEUE_GROUP_PRIORITY = [
        self::QUEUE_GROUP_PENDING => 0,
        self::QUEUE_GROUP_APPROVED => 1,
        self::QUEUE_GROUP_REJECTED => 2,
        self::QUEUE_GROUP_RECALLED => 3,
        self::QUEUE_GROUP_OTHER => 4,
    ];

    private const QUEUE_STAGE_PRIORITY = [
        'PENDING_LATE_HR' => 1,
        'PENDING_HR_RECEIVE' => 2,
        'PENDING_HR_REVIEW' => 3,
        'PENDING_HR_CLASSIFICATION' => 4,
        'PENDING_ADMIN' => 5,
        'PENDING_ADMIN_REVIEW' => 6,
        'PENDING_CMO_CBMO_REVIEW' => 7,
        'PENDING_RELEASE' => 8,
        'PENDING' => 9,
    ];

    private const QUEUE_NON_PENDING_STAGE_PRIORITY = 999;

    public function __construct(
        private LeaveApplicationDocumentVerificationService $documentVerificationService
    ) {}

    private function workScheduleService(): WorkScheduleService
    {
        return app(WorkScheduleService::class);
    }

    private function cocLedgerService(): CocLedgerService
    {
        return app(CocLedgerService::class);
    }

    private function smsGatewayService(): SmsGatewayService
    {
        return app(SmsGatewayService::class);
    }

    private function hasLeaveApplicationCtoHoursColumn(): bool
    {
        static $resolved = false;
        static $hasColumn = false;

        if (! $resolved) {
            $hasColumn = Schema::hasColumn('tblLeaveApplications', 'cto_deducted_hours');
            $resolved = true;
        }

        return $hasColumn;
    }

    private function hasLeaveApplicationCertificationCreditsSnapshotColumn(): bool
    {
        static $resolved = false;
        static $hasColumn = false;

        if (! $resolved) {
            $hasColumn = Schema::hasColumn('tblLeaveApplications', 'certification_leave_credits_snapshot');
            $resolved = true;
        }

        return $hasColumn;
    }
    // ─── Employee: List own applications ──────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $account = $request->user();
        $controlNo = $account->employee_control_no ?? $account->erms_control_no ?? $account->employee_id ?? null;
        if (! is_object($account) || $controlNo === null) {
            return response()->json(['message' => 'Only employee accounts can list their leave applications.'], 403);
        }

        $applications = LeaveApplication::with(['leaveType', 'applicantAdmin.department', 'updateRequests'])
            ->where(fn ($query) => $this->applyApplicationOwnershipFilter($query, (string) $controlNo))
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'applications' => $applications->map(fn ($app) => $this->formatApplication($app)),
        ]);
    }

    // ─── Employee: Fetch leave balance for monetization ─────────────

    /**
     * GET /employee/leave-balance/{leaveTypeId}
     * Returns the current balance for a specific leave type.
     * Used by the monetization form to show available credits.
     */
    public function getLeaveBalance(Request $request, int $leaveTypeId): JsonResponse
    {
        $account = $request->user();
        $controlNo = $account->employee_control_no ?? $account->erms_control_no ?? $account->employee_id ?? null;
        if (! is_object($account) || $controlNo === null) {
            return response()->json(['message' => 'Only employee accounts can access this endpoint.'], 403);
        }

        $employee = $this->findEmployeeByControlNo((string) $controlNo);
        if (! $employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $resolvedLeaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;
        $leaveType = LeaveType::find($resolvedLeaveTypeId);
        if (! $leaveType) {
            return response()->json(['message' => 'Leave type not found.'], 404);
        }

        $leaveTypeBalanceAccess = $this->assertEmployeeCanAccessLeaveTypeBalance($employee, $leaveType);
        if ($leaveTypeBalanceAccess instanceof JsonResponse) {
            return $leaveTypeBalanceAccess;
        }

        $ctoBalanceHours = null;
        if ($this->isCtoLeaveType($leaveType, (int) $leaveType->id)) {
            $this->syncEmployeeCtoBalance((string) $employee->control_no);
            $ctoSnapshot = $this->cocLedgerService()->syncEmployeeLedger(
                (string) $employee->control_no,
                (int) $leaveType->id,
                null,
                false
            );
            $ctoBalanceHours = isset($ctoSnapshot['availableHours'])
                ? (float) $ctoSnapshot['availableHours']
                : null;
        }

        $balance = $this->findPreferredEmployeeLeaveBalanceRecord((string) $employee->control_no, (int) $leaveType->id);
        if ($balance instanceof LeaveBalance) {
            $balance->loadMissing('accrualHistories');
        }

        return response()->json([
            'leave_type_id' => $leaveType->id,
            'leave_type_name' => $leaveType->name,
            'balance' => $balance ? (float) $balance->balance : 0,
            'balance_hours' => $this->isCtoLeaveType($leaveType, (int) $leaveType->id)
                ? $this->resolveCtoDeductedHours((float) ($balance?->balance ?? 0.0))
                : null,
        ]);
    }

    /**
     * GET /erms/leave-balance/{id}
     * Protected endpoint for ERMS-to-LMS integration.
     *
     * Supports either:
     * - /erms/leave-balance/{leaveTypeId}?employee_control_no={controlNo}
     * - /erms/leave-balance/{controlNo}?leave_type_id={leaveTypeId}
     *
     * Includes accrual metadata so ERMS can show the latest Vacation/Sick leave credits.
     */
    public function ermsGetLeaveBalance(Request $request, int $id): JsonResponse
    {
        $this->mergeEmployeeControlNoInput($request);

        $validated = $request->validate([
            'employee_control_no' => ['nullable', 'string', 'regex:/^\d+$/'],
            'leave_type_id' => ['nullable', 'integer', 'exists:tblLeaveTypes,id'],
        ]);

        $queryControlNo = $validated['employee_control_no'] ?? null;
        $queryLeaveTypeId = $validated['leave_type_id'] ?? null;

        if ($queryControlNo !== null && $queryLeaveTypeId === null) {
            $controlNo = trim((string) $queryControlNo);
            $leaveTypeId = $id;
        } elseif ($queryControlNo === null && $queryLeaveTypeId !== null) {
            $controlNo = (string) $id;
            $leaveTypeId = (int) $queryLeaveTypeId;
        } elseif ($queryControlNo !== null && $queryLeaveTypeId !== null) {
            $controlNo = trim((string) $queryControlNo);
            $leaveTypeId = (int) $queryLeaveTypeId;
        } else {
            return response()->json([
                'message' => 'Provide either employee_control_no, or leave_type_id query parameter.',
            ], 422);
        }

        $employee = $this->findEmployeeByControlNo($controlNo);
        if (! $employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }
        $pulledAccess = $this->assertErmsEmployeeIsPulled((string) $employee->control_no);
        if ($pulledAccess instanceof JsonResponse) {
            return $pulledAccess;
        }

        $resolvedLeaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;
        $leaveType = LeaveType::find($resolvedLeaveTypeId);
        if (! $leaveType) {
            return response()->json(['message' => 'Leave type not found.'], 404);
        }

        $leaveTypeBalanceAccess = $this->assertEmployeeCanAccessLeaveTypeBalance($employee, $leaveType);
        if ($leaveTypeBalanceAccess instanceof JsonResponse) {
            return $leaveTypeBalanceAccess;
        }

        $ctoBalanceHours = null;
        if ($this->isCtoLeaveType($leaveType, (int) $leaveType->id)) {
            $this->syncEmployeeCtoBalance((string) $employee->control_no);
            $ctoSnapshot = $this->cocLedgerService()->syncEmployeeLedger(
                (string) $employee->control_no,
                (int) $leaveType->id,
                null,
                false
            );
            $ctoBalanceHours = isset($ctoSnapshot['availableHours'])
                ? (float) $ctoSnapshot['availableHours']
                : null;
        }

        $balance = $this->findPreferredEmployeeLeaveBalanceRecord((string) $employee->control_no, (int) $leaveType->id);
        if ($balance instanceof LeaveBalance) {
            $balance->loadMissing('accrualHistories');
        }

        $deductionHistoryByType = $this->loadEmployeeLeaveDeductionHistoryByType((string) $employee->control_no, (int) $leaveType->id);
        $cocCreditHistoryByType = $this->loadEmployeeCOCCreditHistoryByType((string) $employee->control_no, (int) $leaveType->id);
        $creditHistoryByType = $this->mergeCreditHistoriesByType(
            $deductionHistoryByType,
            $cocCreditHistoryByType
        );

        return response()->json(array_merge(
            $this->employeeControlNoResponse((string) $employee->control_no),
            $this->formatErmsLeaveBalancePayload(
                $leaveType,
                $balance,
                $creditHistoryByType[(int) $leaveType->id] ?? [],
                $ctoBalanceHours,
                (string) $employee->control_no
            )
        ));
    }

    /**
     * GET /erms/leave-balances/{controlNo}
     * Protected endpoint for loading all leave balances in one request.
     * Also returns the latest Vacation/Sick accrued credits for ERMS leave cards.
     */
    public function ermsGetLeaveBalances(Request $request, string $controlNo): JsonResponse
    {
        if (! preg_match('/^\d+$/', $controlNo)) {
            return response()->json(['message' => 'Invalid control number.'], 422);
        }

        $employee = $this->findEmployeeByControlNo($controlNo);
        if (! $employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }
        $pulledAccess = $this->assertErmsEmployeeIsPulled((string) $employee->control_no);
        if ($pulledAccess instanceof JsonResponse) {
            return $pulledAccess;
        }

        $types = LeaveType::query()
            ->withoutLegacySpecialPrivilegeAliases()
            ->select([
                'id',
                'name',
                'category',
                'accrual_rate',
                'accrual_day_of_month',
                'max_days',
                'is_credit_based',
                'resets_yearly',
                'allowed_status',
            ])
            ->orderBy('name')
            ->get()
            ->filter(fn (LeaveType $leaveType): bool => ! $this->employeeHasResolvedEmploymentStatus($employee)
                || $leaveType->allowsEmploymentStatus($employee->status ?? null))
            ->values();

        $typesByName = $types
            ->keyBy(fn (LeaveType $type) => strtolower(trim((string) $type->name)))
            ->all();

        $this->syncEmployeeCtoBalance((string) $employee->control_no);
        $ctoLeaveTypeId = $this->resolveCtoLeaveTypeId();
        $ctoBalanceHours = null;
        if ($ctoLeaveTypeId !== null) {
            $ctoSnapshot = $this->cocLedgerService()->syncEmployeeLedger(
                (string) $employee->control_no,
                $ctoLeaveTypeId,
                null,
                false
            );
            $ctoBalanceHours = isset($ctoSnapshot['availableHours'])
                ? (float) $ctoSnapshot['availableHours']
                : null;
        }

        $balanceRecordsByType = $this->mapLeaveBalancesByCanonicalTypeId(LeaveBalance::query()
            ->with('accrualHistories')
            ->where('employee_control_no', $employee->control_no)
            ->get()
        );
        $deductionHistoryByType = $this->loadEmployeeLeaveDeductionHistoryByType((string) $employee->control_no);
        $cocCreditHistoryByType = $this->loadEmployeeCOCCreditHistoryByType((string) $employee->control_no);
        $creditHistoryByType = $this->mergeCreditHistoriesByType(
            $deductionHistoryByType,
            $cocCreditHistoryByType
        );

        $balances = $types->map(function (LeaveType $type) use ($employee, $balanceRecordsByType, $creditHistoryByType, $ctoLeaveTypeId, $ctoBalanceHours) {
            $balance = $balanceRecordsByType[(int) $type->id] ?? null;

            return $this->formatErmsLeaveBalancePayload(
                $type,
                $balance instanceof LeaveBalance ? $balance : null,
                $creditHistoryByType[(int) $type->id] ?? [],
                $ctoLeaveTypeId !== null && (int) $type->id === $ctoLeaveTypeId ? $ctoBalanceHours : null,
                (string) $employee->control_no
            );
        })->values();

        return response()->json([
            ...$this->employeeControlNoResponse((string) $employee->control_no),
            'salary' => $employee->rate_mon !== null ? (float) $employee->rate_mon : null,
            'rate_mon' => $employee->rate_mon !== null ? (float) $employee->rate_mon : null,
            'balances' => $balances,
            'latest_accrued_credits' => $this->buildErmsLatestAccruedCreditsPayload(
                $employee,
                $typesByName,
                $balanceRecordsByType,
                $creditHistoryByType
            ),
        ]);
    }

    /**
     * GET /erms/employee-access
     * Resolve whether an employee is allowed to access LMS leave modules.
     */
    public function ermsEmployeeAccess(Request $request): JsonResponse
    {
        $this->mergeEmployeeControlNoInput($request);

        $validated = $request->validate([
            'employee_control_no' => ['nullable', 'string', 'regex:/^\d+$/'],
        ]);

        $controlNo = $this->resolveValidatedEmployeeControlNo($validated);
        if ($controlNo === '') {
            return response()->json([
                'message' => 'The employee_control_no query parameter is required.',
            ], 422);
        }

        $employee = $this->findEmployeeByControlNo($controlNo);
        if (! $employee) {
            return response()->json([
                'message' => 'Employee record not found.',
                ...$this->employeeControlNoResponse($controlNo),
                'is_pulled_employee' => false,
                'is_department_admin_employee' => false,
                'can_access_leave_modules' => false,
            ], 404);
        }

        $isPulledEmployee = $this->isPulledEmployeeControlNo((string) $employee->control_no);
        $isDepartmentAdminEmployee = $this->isDepartmentAdminEmployeeControlNo((string) $employee->control_no);
        $canAccessLeaveModules = $isPulledEmployee || $isDepartmentAdminEmployee;

        return response()->json([
            ...$this->employeeControlNoResponse((string) $employee->control_no),
            'is_pulled_employee' => $isPulledEmployee,
            'is_department_admin_employee' => $isDepartmentAdminEmployee,
            'can_access_leave_modules' => $canAccessLeaveModules,
        ]);
    }

    /**
     * GET /erms/apply-leave
     * Protected endpoint for ERMS/HRPDS personal leave records listing.
     */
    public function ermsIndex(Request $request): JsonResponse
    {
        $this->mergeEmployeeControlNoInput($request);

        $validated = $request->validate([
            'employee_control_no' => ['nullable', 'string', 'regex:/^\d+$/'],
        ]);

        $controlNo = $this->resolveValidatedEmployeeControlNo($validated);
        if ($controlNo === '') {
            return response()->json([
                'message' => 'The employee_control_no query parameter is required.',
            ], 422);
        }

        $employee = $this->findEmployeeByControlNo($controlNo);
        if (! $employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }
        $pulledAccess = $this->assertErmsEmployeeIsPulled((string) $employee->control_no);
        if ($pulledAccess instanceof JsonResponse) {
            return $pulledAccess;
        }

        $applications = LeaveApplication::query()
            ->with(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])
            ->where(fn ($query) => $this->applyApplicationOwnershipFilter($query, $controlNo))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $applications = $this->sortLeaveApplicationsForHrQueue($applications);

        $actorDirectory = $this->buildWorkflowActorDirectory($applications);

        $employeeContext = $this->formatErmsEmployeeContext($employee);
        $leaveTypes = $this->getAllowedErmsLeaveTypesForEmployee($employee);

        return response()->json([
            ...$this->employeeControlNoResponse((string) $employee->control_no),
            'employment_status' => $employeeContext['status'],
            'employment_status_key' => $employeeContext['employment_status_key'],
            'ui_variant' => $employeeContext['ui_variant'],
            'employee' => $employeeContext,
            'leave_types' => $leaveTypes,
            'applications' => $applications
                ->map(fn (LeaveApplication $app) => $this->formatErmsApplication($app, $actorDirectory))
                ->values(),
        ]);
    }

    /**
     * GET /erms/apply-leave/{id}
     * GET /erms/leave-applications/{id}
     * Protected endpoint for ERMS/HRPDS leave application detail payload.
     */
    public function ermsShow(Request $request, int $id): JsonResponse
    {
        $this->mergeEmployeeControlNoInput($request);

        $validated = $request->validate([
            'employee_control_no' => ['nullable', 'string', 'regex:/^\d+$/'],
        ]);

        $controlNo = $this->resolveValidatedEmployeeControlNo($validated);
        if ($controlNo === '') {
            return response()->json([
                'message' => 'The employee_control_no query parameter is required.',
            ], 422);
        }

        $employee = $this->findEmployeeByControlNo($controlNo);
        if (! $employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }
        $pulledAccess = $this->assertErmsEmployeeIsPulled((string) $employee->control_no);
        if ($pulledAccess instanceof JsonResponse) {
            return $pulledAccess;
        }

        $application = LeaveApplication::query()
            ->with(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])
            ->where('id', $id)
            ->where(fn ($query) => $this->applyApplicationOwnershipFilter($query, $controlNo))
            ->first();

        if (! $application) {
            return response()->json(['message' => 'Leave application not found for this employee.'], 404);
        }

        $actorDirectory = $this->buildWorkflowActorDirectory(collect([$application]));
        $leaveBalanceSnapshot = $this->getApplicationLeaveBalanceSnapshot($application);
        $currentLeaveBalance = $this->findLeaveTypeBalanceInSnapshot(
            $leaveBalanceSnapshot,
            (int) $application->leave_type_id
        );
        $applicationPayload = $this->formatErmsApplication($application, $actorDirectory);
        $certificationLeaveCredits = $this->resolveCertificationLeaveCredits(
            $application,
            $leaveBalanceSnapshot
        );

        $applicationPayload['leaveBalance'] = $currentLeaveBalance;
        $applicationPayload['leaveBalances'] = $leaveBalanceSnapshot;
        $applicationPayload['leave_balances'] = $leaveBalanceSnapshot;
        $applicationPayload['employee_leave_balances'] = $leaveBalanceSnapshot;
        $applicationPayload['certificationLeaveCredits'] = $certificationLeaveCredits;
        $applicationPayload['certification_leave_credits'] = $certificationLeaveCredits;

        return response()->json([
            ...$this->employeeControlNoResponse((string) $employee->control_no),
            'application' => $applicationPayload,
        ]);
    }

    /**
     * POST /erms/apply-leave
     * Protected endpoint for ERMS-to-LMS leave application submission.
     */
    public function ermsStore(Request $request): JsonResponse
    {
        $this->normalizeSelectedDatesInput($request);
        $this->normalizeSelectedDatePolicyInput($request);
        $this->mergeEmployeeControlNoInput($request);

        $baseValidated = $request->validate([
            'employee_control_no' => ['required', 'string', 'regex:/^\d+$/'],
            'is_monetization' => ['nullable', 'boolean'],
        ]);

        $controlNo = $this->resolveValidatedEmployeeControlNo($baseValidated);

        $employee = $this->findEmployeeByControlNo($controlNo);

        if (! $employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }
        $pulledAccess = $this->assertErmsEmployeeIsPulled((string) $employee->control_no);
        if ($pulledAccess instanceof JsonResponse) {
            return $pulledAccess;
        }

        $actor = (object) ['id' => (int) ltrim((string) $employee->control_no, '0')];
        $isMonetization = (bool) ($baseValidated['is_monetization'] ?? false);

        if ($isMonetization) {
            return $this->storeMonetization($request, $employee, $actor);
        }

        $isTerminalLeave = $this->isTerminalLeaveTypeId(
            $this->resolveCanonicalLeaveTypeId((int) $request->input('leave_type_id'))
                ?? (int) $request->input('leave_type_id')
        );

        $validated = $request->validate([
            'leave_type_id' => ['required', 'integer', 'exists:tblLeaveTypes,id'],
            'start_date' => $isTerminalLeave ? ['nullable', 'date'] : ['required', 'date'],
            'end_date' => $isTerminalLeave ? ['nullable', 'date'] : ['required', 'date', 'after_or_equal:start_date'],
            'total_days' => ['required', 'numeric', 'min:0.5', 'max:'.($isTerminalLeave ? '999' : '365')],
            'reason' => ['nullable', 'string', 'max:2000'],
            'details_of_leave' => ['nullable', 'string', 'max:2000'],
            'selected_dates' => ['nullable', 'array'],
            'selected_dates.*' => ['date'],
            'selected_date_pay_status' => ['nullable', 'array'],
            'selected_date_pay_status.*' => ['nullable', 'string', 'in:WP,WOP'],
            'selected_date_coverage' => ['nullable', 'array'],
            'selected_date_coverage.*' => ['nullable', 'string', 'in:whole,half'],
            'selected_date_half_day_portion' => ['nullable', 'array'],
            'selected_date_half_day_portion.*' => ['nullable', 'string', 'in:AM,PM'],
            'commutation' => ['nullable', 'string', 'in:Not Requested,Requested'],
            'pay_mode' => ['nullable', 'string', 'in:WP,WOP'],
            'allow_sl_vl_cross_deduction' => ['nullable', 'boolean'],
            'attachment' => ['nullable', 'file', 'max:10240'],
            'attachment_submitted' => ['nullable', 'boolean'],
            'attachment_attached' => ['nullable', 'boolean'],
            'has_attachment' => ['nullable', 'boolean'],
            'with_attachment' => ['nullable', 'boolean'],
            'attachment_reference' => ['nullable', 'string', 'max:500'],
        ]);
        $resolvedDetailsOfLeave = $this->resolveDetailsOfLeaveFromRequest($request, $validated);

        $requestedPayMode = $this->resolveRequestedPayMode(
            $request,
            $validated,
            false,
            LeaveApplication::PAY_MODE_WITH_PAY
        );
        $selectedDatePayStatus = $this->normalizeSelectedDatePayStatusMap(
            array_key_exists('selected_date_pay_status', $validated)
                ? $validated['selected_date_pay_status']
                : $request->input('selected_date_pay_status')
        );
        $selectedDateCoverage = $this->normalizeSelectedDateCoverageMap(
            array_key_exists('selected_date_coverage', $validated)
                ? $validated['selected_date_coverage']
                : $request->input('selected_date_coverage')
        );
        $selectedDateHalfDayPortion = $this->normalizeSelectedDateHalfDayPortionMap(
            array_key_exists('selected_date_half_day_portion', $validated)
                ? $validated['selected_date_half_day_portion']
                : $request->input('selected_date_half_day_portion')
        );
        $resolvedSelectedDates = LeaveApplication::resolveSelectedDates(
            $validated['start_date'] ?? null,
            $validated['end_date'] ?? null,
            is_array($validated['selected_dates'] ?? null) ? $validated['selected_dates'] : null,
            (float) $validated['total_days']
        );
        $selectedDatePayStatus = $this->compactSelectedDatePayStatusMap(
            $selectedDatePayStatus,
            $resolvedSelectedDates,
            $requestedPayMode
        );
        $selectedDateCoverageMetadata = $this->synchronizeSelectedDateCoverageMetadata(
            $selectedDateCoverage,
            $selectedDateHalfDayPortion,
            $resolvedSelectedDates
        );
        $selectedDateCoverage = $selectedDateCoverageMetadata['selectedDateCoverage'];
        $selectedDateHalfDayPortion = $selectedDateCoverageMetadata['selectedDateHalfDayPortion'];
        $validated['leave_type_id'] = $this->resolveCanonicalLeaveTypeId((int) $validated['leave_type_id'])
            ?? (int) $validated['leave_type_id'];
        $leaveType = LeaveType::find((int) $validated['leave_type_id']);
        if (! $leaveType) {
            return response()->json([
                'message' => 'Selected leave type is not available.',
                'errors' => [
                    'leave_type_id' => ['Selected leave type is not available.'],
                ],
            ], 422);
        }

        $attachmentState = $this->resolveAttachmentStateFromRequest($request, $validated);
        $allowSlVlCrossDeduction = false;
        $appliedAllowSlVlCrossDeduction = false;
        $linkedForcedLeaveReservedDays = 0.0;
        $linkedVacationLeaveReservedDays = 0.0;
        $linkedSickLeaveReservedDays = 0.0;
        $policyResolution = $this->applyRegularLeavePolicy(
            $leaveType,
            (float) $validated['total_days'],
            $resolvedSelectedDates,
            $selectedDateCoverage,
            $selectedDatePayStatus,
            $requestedPayMode,
            false,
            (bool) ($attachmentState['attachment_submitted'] ?? false),
            $attachmentState['attachment_reference'] ?? null,
            true,
            $request->input('date_filed') ?? $request->input('dateOfFiling') ?? now(),
            (string) ($validated['start_date'] ?? ''),
            (string) ($validated['end_date'] ?? ''),
            (string) $employee->control_no,
            false,
            $resolvedDetailsOfLeave
        );
        if ($policyResolution instanceof JsonResponse) {
            return $policyResolution;
        }

        $requestedPayMode = $policyResolution['pay_mode'];
        $selectedDatePayStatus = $policyResolution['selected_date_pay_status'];
        $deductibleDays = (float) ($policyResolution['deductible_days'] ?? 0);
        $ctoDeductedHours = (float) ($policyResolution['cto_deducted_hours'] ?? 0);
        $attachmentRequired = (bool) ($policyResolution['attachment_required'] ?? false);
        $attachmentSubmitted = (bool) ($policyResolution['attachment_submitted'] ?? false);
        $attachmentReference = $policyResolution['attachment_reference'] ?? null;

        $duplicateDateValidation = $this->validateNoDuplicateLeaveDates(
            (string) $employee->control_no,
            (string) ($validated['start_date'] ?? ''),
            (string) ($validated['end_date'] ?? ''),
            $resolvedSelectedDates,
            $validated['total_days'],
            null,
            $selectedDateCoverage,
            $selectedDateHalfDayPortion
        );
        if ($duplicateDateValidation instanceof JsonResponse) {
            return $duplicateDateValidation;
        }

        $pendingLeaveTypeValidation = $this->validateNoPendingApplicationForLeaveType(
            (string) $employee->control_no,
            (int) $validated['leave_type_id']
        );
        if ($pendingLeaveTypeValidation instanceof JsonResponse) {
            return $pendingLeaveTypeValidation;
        }

        $eligibility = $this->validateRegularLeaveEligibility(
            (string) $employee->control_no,
            (int) $validated['leave_type_id'],
            (float) $validated['total_days'],
            $requestedPayMode,
            $deductibleDays,
            $ctoDeductedHours > 0 ? $ctoDeductedHours : null,
            false,
            $resolvedSelectedDates,
            $selectedDateCoverage,
            $selectedDatePayStatus,
            (string) ($validated['start_date'] ?? '')
        );
        if ($eligibility instanceof JsonResponse) {
            return $eligibility;
        }
        if (($eligibility['insufficient_balance'] ?? false) === true) {
            if ($this->isCtoLeaveType($leaveType, (int) $validated['leave_type_id'])) {
                return $this->buildInsufficientCtoBalanceResponse($eligibility);
            }

            if (LeaveType::isForcedLeaveType($leaveType, (int) $validated['leave_type_id'])) {
                return $this->buildInsufficientPrimaryLeaveBalanceResponse(
                    $leaveType,
                    (float) ($eligibility['available_balance'] ?? 0.0),
                    (float) ($eligibility['required_balance_days'] ?? $deductibleDays)
                );
            }

            $crossDeductionAvailableCredits = $this->resolveAvailableSlVlCrossDeductionBalanceForControlNo(
                (string) $employee->control_no,
                $leaveType,
                (int) $validated['leave_type_id'],
                false,
                $allowSlVlCrossDeduction
            );
            $allocation = $this->resolveCreditBasedPayAllocation(
                $resolvedSelectedDates,
                $selectedDateCoverage,
                (float) $validated['total_days'],
                (float) ($eligibility['available_balance'] ?? 0.0),
                $selectedDatePayStatus,
                (string) $employee->control_no,
                $leaveType,
                $resolvedDetailsOfLeave,
                $allowSlVlCrossDeduction,
                $crossDeductionAvailableCredits
            );
            $requestedPayMode = $allocation['pay_mode'];
            $selectedDatePayStatus = $allocation['selected_date_pay_status'];
            $deductibleDays = (float) ($allocation['deductible_days'] ?? 0.0);
            $appliedAllowSlVlCrossDeduction = $allowSlVlCrossDeduction
                && $deductibleDays > round(max((float) ($eligibility['available_balance'] ?? 0.0), 0.0), 3) + 1e-9;
            if ($appliedAllowSlVlCrossDeduction) {
                $crossBreakdown = $this->resolveSlVlCrossDeductionBreakdown(
                    $leaveType,
                    (int) $validated['leave_type_id'],
                    false,
                    $deductibleDays,
                    true,
                    $this->resolveSickLeaveTypeId(),
                    $this->resolveVacationLeaveTypeId(),
                    (float) ($eligibility['available_balance'] ?? 0.0),
                    $crossDeductionAvailableCredits,
                    $resolvedSelectedDates,
                    $selectedDatePayStatus,
                    $selectedDateCoverage,
                    (float) $validated['total_days'],
                    (string) $employee->control_no
                );
                $linkedVacationLeaveReservedDays = (float) ($crossBreakdown['linked_vacation_deduction_days'] ?? 0.0);
                $linkedSickLeaveReservedDays = (float) ($crossBreakdown['linked_sick_deduction_days'] ?? 0.0);
            }
        }

        $forcedLeaveTypeId = $this->resolveForcedLeaveTypeId();
        $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
        $reservationDeductibleDays = ($eligibility['has_future_year_resettable'] ?? false) === true
            ? (float) ($eligibility['current_year_days'] ?? 0.0)
            : $deductibleDays;
        $linkedForcedLeaveReservedDays = $this->resolveLeaveTypeForcedLeaveDeductionDays(
            $leaveType,
            (int) $validated['leave_type_id'],
            false,
            $reservationDeductibleDays,
            $forcedLeaveTypeId
        );
        if (LeaveType::isForcedLeaveType($leaveType, (int) $validated['leave_type_id'])) {
            $linkedVacationLeaveReservedDays = round(max($reservationDeductibleDays, 0.0), 3);
        }

        $app = DB::transaction(function () use (
            $validated,
            $employee,
            $actor,
            $requestedPayMode,
            $selectedDatePayStatus,
            $selectedDateCoverage,
            $selectedDateHalfDayPortion,
            $resolvedSelectedDates,
            $deductibleDays,
            $ctoDeductedHours,
            $resolvedDetailsOfLeave,
            $attachmentRequired,
            $attachmentSubmitted,
            $attachmentReference,
            $appliedAllowSlVlCrossDeduction,
            $linkedForcedLeaveReservedDays,
            $linkedVacationLeaveReservedDays,
            $linkedSickLeaveReservedDays
        ) {
            $application = LeaveApplication::create([
                'employee_control_no' => (string) $employee->control_no,
                'leave_type_id' => $validated['leave_type_id'],
                'start_date' => $validated['start_date'] ?? null,
                'end_date' => $validated['end_date'] ?? null,
                'total_days' => $validated['total_days'],
                'deductible_days' => $deductibleDays,
                'cto_deducted_hours' => $this->hasLeaveApplicationCtoHoursColumn() && $ctoDeductedHours > 0 ? $ctoDeductedHours : null,
                'reason' => $validated['reason'] ?? null,
                'details_of_leave' => $resolvedDetailsOfLeave,
                'selected_dates' => $resolvedSelectedDates,
                'selected_date_pay_status' => $selectedDatePayStatus,
                'selected_date_coverage' => $selectedDateCoverage,
                'selected_date_half_day_portion' => $selectedDateHalfDayPortion,
                'commutation' => $validated['commutation'] ?? 'Not Requested',
                'pay_mode' => $requestedPayMode,
                'allow_sl_vl_cross_deduction' => $appliedAllowSlVlCrossDeduction,
                'linked_forced_leave_deducted_days' => $linkedForcedLeaveReservedDays > 0.0 ? $linkedForcedLeaveReservedDays : null,
                'linked_vacation_leave_deducted_days' => $linkedVacationLeaveReservedDays > 0.0 ? $linkedVacationLeaveReservedDays : null,
                'linked_sick_leave_deducted_days' => $linkedSickLeaveReservedDays > 0.0 ? $linkedSickLeaveReservedDays : null,
                'attachment_required' => $attachmentRequired,
                'attachment_submitted' => $attachmentSubmitted,
                'attachment_reference' => $attachmentReference,
                'status' => LeaveApplication::STATUS_PENDING_ADMIN,
            ]);

            LeaveApplicationLog::create([
                'leave_application_id' => $application->id,
                'action' => LeaveApplicationLog::ACTION_SUBMITTED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_EMPLOYEE,
                'performed_by_id' => $actor->id,
                'created_at' => now(),
            ]);

            return $application;
        });

        $app->load('leaveType');
        $admins = DepartmentAdmin::whereHas('department', fn ($q) => $q->where('name', $employee->office))->get();
        foreach ($admins as $deptAdmin) {
            Notification::send(
                $deptAdmin,
                Notification::TYPE_LEAVE_REQUEST,
                'New Leave Application',
                trim(($employee->firstname ?? '').' '.($employee->surname ?? ''))." submitted a {$app->leaveType->name} leave request (".self::formatDays($app->total_days).').',
                $app->id
            );
        }

        return response()->json([
            'message' => 'Leave application submitted successfully.',
            'application' => $this->formatApplication($app->fresh('leaveType')),
        ], 201);
    }

    // ─── Employee: Submit new leave application ──────────────────────

    /**
     * POST /erms/leave-applications/{id}/cancel
     *
     * Protected endpoint for ERMS-to-LMS leave cancellation.
     * Cancels only pending applications owned by the provided employee.
     */
    public function ermsCancel(Request $request, ?int $id = null): JsonResponse
    {
        $routeId = $id;

        $request->merge(array_filter([
            'leave_application_id' => $request->input('leave_application_id')
                ?? $routeId,
        ], static fn ($value) => $value !== null && $value !== ''));

        $this->mergeEmployeeControlNoInput($request);

        $validated = $request->validate([
            'leave_application_id' => ['required', 'integer'],
            'employee_control_no' => ['required', 'string', 'regex:/^\d+$/'],
            'cancellation_reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $applicationId = (int) $validated['leave_application_id'];
        if ($routeId !== null && $applicationId !== $routeId) {
            return response()->json([
                'message' => 'Route ID and payload leave_application_id must match.',
            ], 422);
        }

        $controlNo = $this->resolveValidatedEmployeeControlNo($validated);
        $employee = $this->findEmployeeByControlNo($controlNo);
        if (! $employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }
        $pulledAccess = $this->assertErmsEmployeeIsPulled((string) $employee->control_no);
        if ($pulledAccess instanceof JsonResponse) {
            return $pulledAccess;
        }

        $app = LeaveApplication::query()
            ->with('leaveType')
            ->where('id', $applicationId)
            ->where(fn ($query) => $this->applyApplicationOwnershipFilter($query, $controlNo))
            ->first();

        if (! $app) {
            return response()->json(['message' => 'Leave application not found for this employee.'], 404);
        }

        $cancelableStatuses = [
            LeaveApplication::STATUS_PENDING_ADMIN,
            LeaveApplication::STATUS_PENDING_HR,
        ];

        if (! in_array($app->status, $cancelableStatuses, true)) {
            return response()->json([
                'message' => "Cannot cancel: application status is '{$this->ermsStatusLabel($app->status)}'. Only pending applications can be cancelled.",
            ], 422);
        }

        $reason = trim((string) ($validated['cancellation_reason'] ?? ''));
        $remarks = $reason !== ''
            ? "Cancelled by employee: {$reason}"
            : 'Cancelled by employee';
        $statusBeforeCancel = $app->status;

        $performedById = (int) ltrim((string) $employee->control_no, '0');
        if ($performedById <= 0) {
            $performedById = (int) ($app->employee_control_no ?: 1);
        }

        DB::transaction(function () use ($app, $remarks, $performedById): void {
            $app->update([
                'status' => LeaveApplication::STATUS_CANCELLED,
                'remarks' => $remarks,
            ]);

            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_EMPLOYEE_CANCELLED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_EMPLOYEE,
                'performed_by_id' => $performedById,
                'remarks' => $remarks,
                'created_at' => now(),
            ]);
        });

        $employeeName = trim(($employee->firstname ?? '').' '.($employee->surname ?? ''));
        if ($employeeName === '') {
            $employeeName = 'Employee '.(string) $employee->control_no;
        }
        $leaveTypeName = $app->leaveType?->name ?? 'leave';
        $pendingStage = $statusBeforeCancel === LeaveApplication::STATUS_PENDING_HR
            ? 'pending HR review'
            : 'pending department review';
        $message = "{$employeeName} cancelled a {$leaveTypeName} application ({$pendingStage}).";
        if ($reason !== '') {
            $message .= " Reason: {$reason}";
        }

        $title = 'Leave Application Cancelled by Employee';
        $admins = DepartmentAdmin::whereHas('department', fn ($q) => $q->where('name', $employee->office))->get();
        foreach ($admins as $deptAdmin) {
            Notification::send(
                $deptAdmin,
                Notification::TYPE_LEAVE_CANCELLED,
                $title,
                $message,
                $app->id
            );
        }

        $hrAccounts = HRAccount::all();
        foreach ($hrAccounts as $hrAccount) {
            Notification::send(
                $hrAccount,
                Notification::TYPE_LEAVE_CANCELLED,
                $title,
                $message,
                $app->id
            );
        }

        $application = $app->fresh(['leaveType', 'applicantAdmin.department', 'logs']);
        $actorDirectory = $this->buildWorkflowActorDirectory([$application]);

        return response()->json([
            'message' => 'Leave application cancelled successfully.',
            'application' => $this->formatErmsApplication($application, $actorDirectory),
        ]);
    }

    /**
     * POST /erms/leave-applications/{id}/request-edit
     *
     * Backward-compatible alias for the newer request-update flow.
     */
    public function ermsRequestEdit(Request $request, ?int $id = null): JsonResponse
    {
        return $this->ermsRequestUpdate($request, $id);
    }

    /**
     * POST /erms/leave-applications/{id}/request-cancel
     *
     * Protected endpoint for ERMS-to-LMS cancellation request of
     * already-approved leave applications.
     */
    public function ermsRequestCancel(Request $request, ?int $id = null): JsonResponse
    {
        $routeId = $id;

        $request->merge(array_filter([
            'leave_application_id' => $request->input('leave_application_id')
                ?? $routeId,
        ], static fn ($value) => $value !== null && $value !== ''));

        $this->mergeEmployeeControlNoInput($request);

        $validated = $request->validate([
            'leave_application_id' => ['required', 'integer'],
            'employee_control_no' => ['required', 'string', 'regex:/^\d+$/'],
            'cancellation_reason' => ['nullable', 'string', 'max:2000'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $applicationId = (int) $validated['leave_application_id'];
        if ($routeId !== null && $applicationId !== $routeId) {
            return response()->json([
                'message' => 'Route ID and payload leave_application_id must match.',
            ], 422);
        }

        $controlNo = $this->resolveValidatedEmployeeControlNo($validated);
        $employee = $this->findEmployeeByControlNo($controlNo);
        if (! $employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }
        $pulledAccess = $this->assertErmsEmployeeIsPulled((string) $employee->control_no);
        if ($pulledAccess instanceof JsonResponse) {
            return $pulledAccess;
        }

        $app = LeaveApplication::query()
            ->with('leaveType')
            ->where('id', $applicationId)
            ->where(function ($query) use ($controlNo): void {
                $query->whereIn('employee_control_no', $this->controlNoCandidates($controlNo));
            })
            ->first();

        if (! $app) {
            return response()->json(['message' => 'Leave application not found for this employee.'], 404);
        }

        if ($app->status !== LeaveApplication::STATUS_APPROVED) {
            return response()->json([
                'message' => "Cannot request cancellation: application status is '{$this->ermsStatusLabel($app->status)}'. Only approved applications can request cancellation.",
            ], 422);
        }

        if ($this->hasPendingApprovedUpdateRequest($app)) {
            return response()->json([
                'message' => 'There is already a pending approved leave request action for this application.',
            ], 422);
        }

        $leadTimeValidation = $this->validateApprovedLeaveRequestLeadTime($app, 'cancel');
        if ($leadTimeValidation instanceof JsonResponse) {
            return $leadTimeValidation;
        }

        $requestReason = trim((string) (
            $validated['cancellation_reason']
            ?? $validated['remarks']
            ?? $validated['reason']
            ?? ''
        ));
        $remarksLine = $requestReason !== ''
            ? "Cancellation request submitted by employee. Reason: {$requestReason}"
            : 'Cancellation request submitted by employee.';

        $requestedUpdatePayload = $this->buildRequestedLeaveCancellationPayload($app, $requestReason);

        $performedById = (int) ltrim((string) $employee->control_no, '0');
        if ($performedById <= 0) {
            $performedById = (int) ($app->employee_control_no ?: 1);
        }

        DB::transaction(function () use ($app, $remarksLine, $performedById, $requestedUpdatePayload, $requestReason): void {
            $existingRemarks = trim((string) ($app->remarks ?? ''));
            $updatedRemarks = $existingRemarks === ''
                ? $remarksLine
                : "{$existingRemarks}\n{$remarksLine}";

            $app->update([
                'status' => LeaveApplication::STATUS_PENDING_ADMIN,
                'remarks' => $updatedRemarks,
            ]);

            $pendingRequest = LeaveApplicationUpdateRequest::query()
                ->where('leave_application_id', (int) $app->id)
                ->where('status', LeaveApplicationUpdateRequest::STATUS_PENDING)
                ->whereRaw('UPPER(LTRIM(RTRIM(previous_status))) = ?', [LeaveApplication::STATUS_APPROVED])
                ->latest('id')
                ->first();

            $requestPayload = [
                'employee_control_no' => $this->resolveLeaveApplicationUpdateEmployeeControlNo($app),
                'employee_name' => $this->resolveLeaveApplicationUpdateEmployeeName($app),
                'requested_payload' => $requestedUpdatePayload,
                'requested_reason' => $requestReason !== '' ? $requestReason : null,
                'previous_status' => LeaveApplication::STATUS_APPROVED,
                'requested_by_control_no' => (string) ($app->employee_control_no ?? ''),
                'requested_at' => now(),
            ];

            if ($pendingRequest) {
                $pendingRequest->update($requestPayload);
            } else {
                LeaveApplicationUpdateRequest::create(array_merge($requestPayload, [
                    'leave_application_id' => (int) $app->id,
                    'status' => LeaveApplicationUpdateRequest::STATUS_PENDING,
                ]));
            }

            // Reuse SUBMITTED action because current log schema has no dedicated CANCEL_REQUESTED enum.
            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_SUBMITTED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_EMPLOYEE,
                'performed_by_id' => $performedById,
                'remarks' => $remarksLine,
                'created_at' => now(),
            ]);
        });

        $employeeName = trim(($employee->firstname ?? '').' '.($employee->surname ?? ''));
        if ($employeeName === '') {
            $employeeName = 'Employee '.(string) $employee->control_no;
        }

        $leaveTypeName = $app->leaveType?->name ?? 'leave';
        $message = "{$employeeName} requested cancellation for an approved {$leaveTypeName} application (pending department review).";
        if ($requestReason !== '') {
            $message .= " Reason: {$requestReason}";
        }

        $admins = DepartmentAdmin::whereHas('department', fn ($q) => $q->where('name', $employee->office))->get();
        foreach ($admins as $deptAdmin) {
            Notification::send(
                $deptAdmin,
                Notification::TYPE_LEAVE_EDIT_REQUEST,
                'Approved Leave Cancellation Requested',
                $message,
                $app->id
            );
        }

        return response()->json([
            'message' => 'Leave cancellation request submitted and forwarded to department admin for approval.',
            'application' => $this->formatApplication($app->fresh(['leaveType', 'applicantAdmin.department'])),
        ]);
    }

    /**
     * POST /erms/leave-applications/{id}/withdraw-request
     *
     * Protected endpoint for ERMS-to-LMS employee withdrawal of a pending
     * update or cancellation request for an approved application.
     */
    public function ermsWithdrawRequest(Request $request, ?int $id = null): JsonResponse
    {
        $routeId = $id;

        $request->merge(array_filter([
            'leave_application_id' => $request->input('leave_application_id')
                ?? $routeId,
        ], static fn ($value) => $value !== null && $value !== ''));

        $this->mergeEmployeeControlNoInput($request);

        $validated = $request->validate([
            'leave_application_id' => ['required', 'integer'],
            'employee_control_no' => ['required', 'string', 'regex:/^\d+$/'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $applicationId = (int) $validated['leave_application_id'];
        if ($routeId !== null && $applicationId !== $routeId) {
            return response()->json([
                'message' => 'Route ID and payload leave_application_id must match.',
            ], 422);
        }

        $controlNo = $this->resolveValidatedEmployeeControlNo($validated);
        $employee = $this->findEmployeeByControlNo($controlNo);
        if (! $employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }
        $pulledAccess = $this->assertErmsEmployeeIsPulled((string) $employee->control_no);
        if ($pulledAccess instanceof JsonResponse) {
            return $pulledAccess;
        }

        $app = LeaveApplication::query()
            ->with('leaveType')
            ->where('id', $applicationId)
            ->where(function ($query) use ($controlNo): void {
                $query->whereIn('employee_control_no', $this->controlNoCandidates($controlNo));
            })
            ->first();

        if (! $app) {
            return response()->json(['message' => 'Leave application not found for this employee.'], 404);
        }

        if (! $this->hasPendingApprovedUpdateRequest($app)) {
            return response()->json([
                'message' => 'There is no pending update or cancellation request for this application to withdraw.',
            ], 422);
        }

        $pendingUpdateMeta = $this->resolvePendingUpdateMeta($app);
        $pendingUpdateRequest = $pendingUpdateMeta['request_record'] ?? null;
        $pendingActionType = $this->resolveUpdateRequestActionTypeFromPayload($pendingUpdateMeta['payload'] ?? null);

        $reason = trim((string) (
            $validated['remarks']
            ?? $validated['reason']
            ?? ''
        ));

        $performedById = (int) ltrim((string) $employee->control_no, '0');
        if ($performedById <= 0) {
            $performedById = (int) ($app->employee_control_no ?: 1);
        }

        $previousStatus = strtoupper(trim((string) ($pendingUpdateMeta['previous_status'] ?? '')));
        if (! in_array($previousStatus, [LeaveApplication::STATUS_APPROVED, LeaveApplication::STATUS_PENDING_HR, LeaveApplication::STATUS_PENDING_ADMIN], true)) {
            $previousStatus = LeaveApplication::STATUS_APPROVED;
        }

        DB::transaction(function () use ($app, $pendingUpdateRequest, $previousStatus): void {
            $cleanedRemarks = $this->cleanRequestLinesFromRemarks($app->remarks);

            $app->update([
                'status' => $previousStatus,
                'remarks' => $cleanedRemarks,
            ]);

            // Delete pending update/cancellation request records for this application
            if ($pendingUpdateRequest instanceof LeaveApplicationUpdateRequest) {
                $pendingUpdateRequest->delete();
            }

            LeaveApplicationUpdateRequest::query()
                ->where('leave_application_id', (int) $app->id)
                ->where('status', LeaveApplicationUpdateRequest::STATUS_PENDING)
                ->delete();

            // Delete request submission log entries so status history is completely restored
            LeaveApplicationLog::query()
                ->where('leave_application_id', (int) $app->id)
                ->where(function ($query): void {
                    $query->where('remarks', 'LIKE', '%Cancellation request submitted%')
                        ->orWhere('remarks', 'LIKE', '%Edit request submitted%')
                        ->orWhere('remarks', 'LIKE', '%Update request submitted%')
                        ->orWhere('remarks', 'LIKE', '%Recall request submitted%');
                })
                ->delete();
        });

        $leaveTypeName = $app->leaveType?->name ?? 'leave';
        $requestLabel = $pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
            ? 'cancellation request'
            : ($pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                ? 'recall request'
                : 'update request');

        $application = $app->fresh(['leaveType', 'applicantAdmin.department', 'logs']);
        $actorDirectory = $this->buildWorkflowActorDirectory([$application]);

        return response()->json([
            'message' => "Leave {$requestLabel} cancelled successfully. Application status restored to approved.",
            'application' => $this->formatErmsApplication($application, $actorDirectory),
        ]);
    }

    /**
     * POST /erms/leave-applications/{id}/request-update
     *
     * Protected endpoint for ERMS-to-LMS leave update request.
     * - Pending applications: logs a legacy edit request note.
     * - Approved applications: stores requested updates for admin review, then HR review.
     */
    public function ermsRequestUpdate(Request $request, ?int $id = null): JsonResponse
    {
        $this->normalizeSelectedDatesInput($request);
        $this->normalizeSelectedDatePolicyInput($request);

        $routeId = $id;

        $request->merge(array_filter([
            'leave_application_id' => $request->input('leave_application_id')
                ?? $routeId,
        ], static fn ($value) => $value !== null && $value !== ''));

        $this->mergeEmployeeControlNoInput($request);

        $validated = $request->validate([
            'leave_application_id' => ['required', 'integer'],
            'employee_control_no' => ['required', 'string', 'regex:/^\d+$/'],
            'request_update' => ['nullable', 'boolean'],
            'edit_reason' => ['nullable', 'string', 'max:2000'],
            'update_reason' => ['nullable', 'string', 'max:2000'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'reason_purpose' => ['nullable', 'string', 'max:2000'],
            'details_of_leave' => ['nullable', 'string', 'max:2000'],
            'leave_type_id' => ['nullable', 'integer', 'exists:tblLeaveTypes,id'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'selected_dates' => ['nullable', 'array'],
            'selected_dates.*' => ['date'],
            'selected_date_pay_status' => ['nullable', 'array'],
            'selected_date_pay_status.*' => ['nullable', 'string', 'in:WP,WOP'],
            'selected_date_coverage' => ['nullable', 'array'],
            'selected_date_coverage.*' => ['nullable', 'string', 'in:whole,half'],
            'selected_date_half_day_portion' => ['nullable', 'array'],
            'selected_date_half_day_portion.*' => ['nullable', 'string', 'in:AM,PM'],
            'total_days' => ['nullable', 'numeric', 'min:0.5', 'max:365'],
            'commutation' => ['nullable', 'string', 'in:Not Requested,Requested'],
            'pay_mode' => ['nullable', 'string', 'in:WP,WOP'],
            'allow_sl_vl_cross_deduction' => ['nullable', 'boolean'],
            'attachment' => ['nullable', 'file', 'max:10240'],
            'attachment_submitted' => ['nullable', 'boolean'],
            'attachment_attached' => ['nullable', 'boolean'],
            'has_attachment' => ['nullable', 'boolean'],
            'with_attachment' => ['nullable', 'boolean'],
            'attachment_reference' => ['nullable', 'string', 'max:500'],
            'is_monetization' => ['nullable', 'boolean'],
        ]);

        $applicationId = (int) $validated['leave_application_id'];
        if ($routeId !== null && $applicationId !== $routeId) {
            return response()->json([
                'message' => 'Route ID and payload leave_application_id must match.',
            ], 422);
        }

        $controlNo = $this->resolveValidatedEmployeeControlNo($validated);
        $employee = $this->findEmployeeByControlNo($controlNo);
        if (! $employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }
        $pulledAccess = $this->assertErmsEmployeeIsPulled((string) $employee->control_no);
        if ($pulledAccess instanceof JsonResponse) {
            return $pulledAccess;
        }

        $app = LeaveApplication::query()
            ->with('leaveType')
            ->where('id', $applicationId)
            ->where(function ($query) use ($controlNo): void {
                $query->whereIn('employee_control_no', $this->controlNoCandidates($controlNo));
            })
            ->first();

        if (! $app) {
            return response()->json(['message' => 'Leave application not found for this employee.'], 404);
        }

        $requestReason = trim((string) (
            $validated['edit_reason']
            ?? $validated['update_reason']
            ?? $validated['remarks']
            ?? ''
        ));
        $remarksLine = $requestReason !== ''
            ? "Edit request submitted by employee. Reason: {$requestReason}"
            : 'Edit request submitted by employee.';

        $isApprovedApplication = $app->status === LeaveApplication::STATUS_APPROVED;
        $editableStatuses = [
            LeaveApplication::STATUS_PENDING_ADMIN,
            LeaveApplication::STATUS_PENDING_HR,
        ];

        if (! $isApprovedApplication && ! in_array($app->status, $editableStatuses, true)) {
            return response()->json([
                'message' => "Cannot request edit: application status is '{$this->ermsStatusLabel($app->status)}'. Only pending or approved applications can request edits.",
            ], 422);
        }

        if ($isApprovedApplication) {
            $leadTimeValidation = $this->validateApprovedLeaveRequestLeadTime($app, 'update');
            if ($leadTimeValidation instanceof JsonResponse) {
                return $leadTimeValidation;
            }
        }

        $requestedUpdatePayload = $this->buildRequestedLeaveUpdatePayload($request, $validated, $app);
        if ($requestedUpdatePayload instanceof JsonResponse) {
            return $requestedUpdatePayload;
        }
        $requestedUpdatePayload = $this->withRequestedLeaveActionType(
            $requestedUpdatePayload,
            LeaveApplicationUpdateRequest::ACTION_TYPE_UPDATE
        );

        $hasDataChanges = $this->hasRequestedLeaveUpdateChanges($app, $requestedUpdatePayload);

        if ($isApprovedApplication && ! $hasDataChanges) {
            return response()->json([
                'message' => 'No editable field changes were detected for this approved application.',
            ], 422);
        }

        if ($isApprovedApplication && ! (bool) ($requestedUpdatePayload['is_monetization'] ?? false)) {
            $duplicateDateValidation = $this->validateNoDuplicateLeaveDates(
                (string) $employee->control_no,
                (string) ($requestedUpdatePayload['start_date'] ?? ''),
                (string) ($requestedUpdatePayload['end_date'] ?? ''),
                is_array($requestedUpdatePayload['selected_dates'] ?? null)
                    ? $requestedUpdatePayload['selected_dates']
                    : null,
                $requestedUpdatePayload['total_days'] ?? null,
                (int) $app->id,
                is_array($requestedUpdatePayload['selected_date_coverage'] ?? null)
                    ? $requestedUpdatePayload['selected_date_coverage']
                    : null,
                is_array($requestedUpdatePayload['selected_date_half_day_portion'] ?? null)
                    ? $requestedUpdatePayload['selected_date_half_day_portion']
                    : null
            );
            if ($duplicateDateValidation instanceof JsonResponse) {
                return $duplicateDateValidation;
            }
        }

        $targetLeaveTypeId = $this->resolveCanonicalLeaveTypeId((int) ($requestedUpdatePayload['leave_type_id'] ?? 0))
            ?? (int) ($requestedUpdatePayload['leave_type_id'] ?? 0);
        $targetLeaveType = LeaveType::find($targetLeaveTypeId);
        if (! $targetLeaveType) {
            return response()->json([
                'message' => 'Selected leave type is not available.',
            ], 422);
        }
        $requestedUpdatePayload['leave_type_id'] = $targetLeaveTypeId;

        $currentLeaveTypeId = $this->resolveCanonicalLeaveTypeId((int) ($app->leave_type_id ?? 0))
            ?? (int) ($app->leave_type_id ?? 0);
        $skipEventBasedReuseRule = $currentLeaveTypeId > 0 && $currentLeaveTypeId === $targetLeaveTypeId;
        $leaveTypeRestriction = $this->assertEmployeeCanApplyForLeaveType(
            $employee,
            $targetLeaveType,
            $skipEventBasedReuseRule
        );
        if ($leaveTypeRestriction instanceof JsonResponse) {
            return $leaveTypeRestriction;
        }

        $requestedDays = (float) ($requestedUpdatePayload['total_days'] ?? 0);
        if ($targetLeaveType->max_days && $requestedDays > (float) $targetLeaveType->max_days) {
            return response()->json([
                'message' => "This leave type is limited to {$targetLeaveType->max_days} days per application.",
                'errors' => [
                    'total_days' => ["Maximum of {$targetLeaveType->max_days} days allowed for {$targetLeaveType->name}."],
                ],
            ], 422);
        }

        $performedById = (int) ltrim((string) $employee->control_no, '0');
        if ($performedById <= 0) {
            $performedById = (int) ($app->employee_control_no ?: 1);
        }

        DB::transaction(function () use (
            $app,
            $remarksLine,
            $performedById,
            $isApprovedApplication,
            $requestedUpdatePayload,
            $requestReason
        ): void {
            $existingRemarks = trim((string) ($app->remarks ?? ''));
            $updatedRemarks = $existingRemarks === ''
                ? $remarksLine
                : "{$existingRemarks}\n{$remarksLine}";

            if ($isApprovedApplication) {
                $app->update([
                    'status' => LeaveApplication::STATUS_PENDING_ADMIN,
                    'remarks' => $updatedRemarks,
                ]);

                $pendingRequest = LeaveApplicationUpdateRequest::query()
                    ->where('leave_application_id', (int) $app->id)
                    ->where('status', LeaveApplicationUpdateRequest::STATUS_PENDING)
                    ->whereRaw('UPPER(LTRIM(RTRIM(previous_status))) = ?', [LeaveApplication::STATUS_APPROVED])
                    ->latest('id')
                    ->first();

                $requestPayload = [
                    'employee_control_no' => $this->resolveLeaveApplicationUpdateEmployeeControlNo($app),
                    'employee_name' => $this->resolveLeaveApplicationUpdateEmployeeName($app),
                    'requested_payload' => $requestedUpdatePayload,
                    'requested_reason' => $requestReason !== '' ? $requestReason : null,
                    'previous_status' => LeaveApplication::STATUS_APPROVED,
                    'requested_by_control_no' => (string) ($app->employee_control_no ?? ''),
                    'requested_at' => now(),
                ];

                if ($pendingRequest) {
                    $pendingRequest->update($requestPayload);
                } else {
                    LeaveApplicationUpdateRequest::create(array_merge($requestPayload, [
                        'leave_application_id' => (int) $app->id,
                        'status' => LeaveApplicationUpdateRequest::STATUS_PENDING,
                    ]));
                }
            } else {
                // Legacy behavior for already-pending applications.
                $app->update([
                    'remarks' => $updatedRemarks,
                ]);
            }

            // Reuse SUBMITTED action because current log schema has no dedicated EDIT_REQUESTED enum.
            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_SUBMITTED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_EMPLOYEE,
                'performed_by_id' => $performedById,
                'remarks' => $remarksLine,
                'created_at' => now(),
            ]);
        });

        $employeeName = trim(($employee->firstname ?? '').' '.($employee->surname ?? ''));
        if ($employeeName === '') {
            $employeeName = 'Employee '.(string) $employee->control_no;
        }
        $leaveTypeName = $app->leaveType?->name ?? 'leave';
        $pendingStage = $isApprovedApplication
            ? 'pending department review'
            : ($app->status === LeaveApplication::STATUS_PENDING_HR
                ? 'pending HR review'
                : 'pending department review');
        $message = $isApprovedApplication
            ? "{$employeeName} requested an update to an approved {$leaveTypeName} application ({$pendingStage})."
            : "{$employeeName} requested an edit for a {$leaveTypeName} application ({$pendingStage}).";
        if ($requestReason !== '') {
            $message .= " Reason: {$requestReason}";
        }

        $title = $isApprovedApplication
            ? 'Approved Leave Update Requested'
            : 'Leave Application Edit Requested';

        $admins = DepartmentAdmin::whereHas('department', fn ($q) => $q->where('name', $employee->office))->get();
        foreach ($admins as $deptAdmin) {
            Notification::send(
                $deptAdmin,
                Notification::TYPE_LEAVE_EDIT_REQUEST,
                $title,
                $message,
                $app->id
            );
        }

        if (! $isApprovedApplication) {
            $hrAccounts = HRAccount::all();
            foreach ($hrAccounts as $hrAccount) {
                Notification::send(
                    $hrAccount,
                    Notification::TYPE_LEAVE_EDIT_REQUEST,
                    $title,
                    $message,
                    $app->id
                );
            }
        }

        return response()->json([
            'message' => $isApprovedApplication
                ? 'Leave update request submitted and forwarded to department admin for approval.'
                : 'Leave edit request submitted successfully.',
            'application' => $this->formatApplication($app->fresh(['leaveType', 'applicantAdmin.department'])),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizeSelectedDatesInput($request);
        $this->normalizeSelectedDatePolicyInput($request);

        $account = $request->user();
        if (! is_object($account)) {
            return response()->json(['message' => 'Only employee accounts can submit leave applications.'], 403);
        }

        $this->mergeEmployeeControlNoInput($request);

        $baseValidated = $request->validate([
            'employee_control_no' => ['required', 'string', 'regex:/^\d+$/'],
            'is_monetization' => ['nullable', 'boolean'],
        ]);

        // This system uses ERMS ControlNo as the authoritative employee identifier.
        // Employee records are resolved from HRIS (xPersonal + vwpartitionforseparated).
        $employee = $this->findEmployeeByControlNo($this->resolveValidatedEmployeeControlNo($baseValidated));

        if (! $employee) {
            return response()->json(['error' => 'Employee not found'], 404);
        }

        // Detect monetization request
        $isMonetization = (bool) ($baseValidated['is_monetization'] ?? false);

        if ($isMonetization) {
            return $this->storeMonetization($request, $employee, $account);
        }

        $isTerminalLeave = $this->isTerminalLeaveTypeId(
            $this->resolveCanonicalLeaveTypeId((int) $request->input('leave_type_id'))
                ?? (int) $request->input('leave_type_id')
        );

        $validated = $request->validate([
            'employee_control_no' => ['required', 'string', 'regex:/^\d+$/'],
            'leave_type_id' => ['required', 'integer', 'exists:tblLeaveTypes,id'],
            'start_date' => $isTerminalLeave ? ['nullable', 'date'] : ['required', 'date'],
            'end_date' => $isTerminalLeave ? ['nullable', 'date'] : ['required', 'date', 'after_or_equal:start_date'],
            'total_days' => ['required', 'numeric', 'min:0.5', 'max:'.($isTerminalLeave ? '999' : '365')],
            'reason' => ['nullable', 'string', 'max:2000'],
            'details_of_leave' => ['nullable', 'string', 'max:2000'],
            'selected_dates' => ['nullable', 'array'],
            'selected_dates.*' => ['date'],
            'selected_date_pay_status' => ['nullable', 'array'],
            'selected_date_pay_status.*' => ['nullable', 'string', 'in:WP,WOP'],
            'selected_date_coverage' => ['nullable', 'array'],
            'selected_date_coverage.*' => ['nullable', 'string', 'in:whole,half'],
            'selected_date_half_day_portion' => ['nullable', 'array'],
            'selected_date_half_day_portion.*' => ['nullable', 'string', 'in:AM,PM'],
            'commutation' => ['nullable', 'string', 'in:Not Requested,Requested'],
            'pay_mode' => ['nullable', 'string', 'in:WP,WOP'],
            'allow_sl_vl_cross_deduction' => ['nullable', 'boolean'],
            'attachment' => ['nullable', 'file', 'max:10240'],
            'attachment_submitted' => ['nullable', 'boolean'],
            'attachment_attached' => ['nullable', 'boolean'],
            'has_attachment' => ['nullable', 'boolean'],
            'with_attachment' => ['nullable', 'boolean'],
            'attachment_reference' => ['nullable', 'string', 'max:500'],
        ]);
        $resolvedDetailsOfLeave = $this->resolveDetailsOfLeaveFromRequest($request, $validated);

        $requestedPayMode = $this->resolveRequestedPayMode(
            $request,
            $validated,
            false,
            LeaveApplication::PAY_MODE_WITH_PAY
        );
        $selectedDatePayStatus = $this->normalizeSelectedDatePayStatusMap(
            array_key_exists('selected_date_pay_status', $validated)
                ? $validated['selected_date_pay_status']
                : $request->input('selected_date_pay_status')
        );
        $selectedDateCoverage = $this->normalizeSelectedDateCoverageMap(
            array_key_exists('selected_date_coverage', $validated)
                ? $validated['selected_date_coverage']
                : $request->input('selected_date_coverage')
        );
        $selectedDateHalfDayPortion = $this->normalizeSelectedDateHalfDayPortionMap(
            array_key_exists('selected_date_half_day_portion', $validated)
                ? $validated['selected_date_half_day_portion']
                : $request->input('selected_date_half_day_portion')
        );
        $resolvedSelectedDates = LeaveApplication::resolveSelectedDates(
            $validated['start_date'] ?? null,
            $validated['end_date'] ?? null,
            is_array($validated['selected_dates'] ?? null) ? $validated['selected_dates'] : null,
            (float) $validated['total_days']
        );
        $selectedDatePayStatus = $this->compactSelectedDatePayStatusMap(
            $selectedDatePayStatus,
            $resolvedSelectedDates,
            $requestedPayMode
        );
        $selectedDateCoverageMetadata = $this->synchronizeSelectedDateCoverageMetadata(
            $selectedDateCoverage,
            $selectedDateHalfDayPortion,
            $resolvedSelectedDates
        );
        $selectedDateCoverage = $selectedDateCoverageMetadata['selectedDateCoverage'];
        $selectedDateHalfDayPortion = $selectedDateCoverageMetadata['selectedDateHalfDayPortion'];
        $validated['leave_type_id'] = $this->resolveCanonicalLeaveTypeId((int) $validated['leave_type_id'])
            ?? (int) $validated['leave_type_id'];
        $leaveType = LeaveType::find((int) $validated['leave_type_id']);
        if (! $leaveType) {
            return response()->json([
                'message' => 'Selected leave type is not available.',
                'errors' => [
                    'leave_type_id' => ['Selected leave type is not available.'],
                ],
            ], 422);
        }

        $attachmentState = $this->resolveAttachmentStateFromRequest($request, $validated);
        $allowSlVlCrossDeduction = false;
        $appliedAllowSlVlCrossDeduction = false;
        $linkedForcedLeaveReservedDays = 0.0;
        $linkedVacationLeaveReservedDays = 0.0;
        $linkedSickLeaveReservedDays = 0.0;
        $policyResolution = $this->applyRegularLeavePolicy(
            $leaveType,
            (float) $validated['total_days'],
            $resolvedSelectedDates,
            $selectedDateCoverage,
            $selectedDatePayStatus,
            $requestedPayMode,
            false,
            (bool) ($attachmentState['attachment_submitted'] ?? false),
            $attachmentState['attachment_reference'] ?? null,
            true,
            $request->input('date_filed') ?? $request->input('dateOfFiling') ?? now(),
            (string) ($validated['start_date'] ?? ''),
            (string) ($validated['end_date'] ?? ''),
            (string) $employee->control_no,
            false,
            $resolvedDetailsOfLeave
        );
        if ($policyResolution instanceof JsonResponse) {
            return $policyResolution;
        }

        $requestedPayMode = $policyResolution['pay_mode'];
        $selectedDatePayStatus = $policyResolution['selected_date_pay_status'];
        $deductibleDays = (float) ($policyResolution['deductible_days'] ?? 0);
        $ctoDeductedHours = (float) ($policyResolution['cto_deducted_hours'] ?? 0);
        $attachmentRequired = (bool) ($policyResolution['attachment_required'] ?? false);
        $attachmentSubmitted = (bool) ($policyResolution['attachment_submitted'] ?? false);
        $attachmentReference = $policyResolution['attachment_reference'] ?? null;

        $duplicateDateValidation = $this->validateNoDuplicateLeaveDates(
            (string) $employee->control_no,
            (string) ($validated['start_date'] ?? ''),
            (string) ($validated['end_date'] ?? ''),
            $resolvedSelectedDates,
            $validated['total_days'],
            null,
            $selectedDateCoverage,
            $selectedDateHalfDayPortion
        );
        if ($duplicateDateValidation instanceof JsonResponse) {
            return $duplicateDateValidation;
        }

        $pendingLeaveTypeValidation = $this->validateNoPendingApplicationForLeaveType(
            (string) $employee->control_no,
            (int) $validated['leave_type_id']
        );
        if ($pendingLeaveTypeValidation instanceof JsonResponse) {
            return $pendingLeaveTypeValidation;
        }

        $eligibility = $this->validateRegularLeaveEligibility(
            (string) $employee->control_no,
            (int) $validated['leave_type_id'],
            (float) $validated['total_days'],
            $requestedPayMode,
            $deductibleDays,
            $ctoDeductedHours > 0 ? $ctoDeductedHours : null,
            false,
            $resolvedSelectedDates,
            $selectedDateCoverage,
            $selectedDatePayStatus,
            (string) ($validated['start_date'] ?? '')
        );
        if ($eligibility instanceof JsonResponse) {
            return $eligibility;
        }
        if (($eligibility['insufficient_balance'] ?? false) === true) {
            if ($this->isCtoLeaveType($leaveType, (int) $validated['leave_type_id'])) {
                return $this->buildInsufficientCtoBalanceResponse($eligibility);
            }

            if (LeaveType::isForcedLeaveType($leaveType, (int) $validated['leave_type_id'])) {
                return $this->buildInsufficientPrimaryLeaveBalanceResponse(
                    $leaveType,
                    (float) ($eligibility['available_balance'] ?? 0.0),
                    (float) ($eligibility['required_balance_days'] ?? $deductibleDays)
                );
            }

            $crossDeductionAvailableCredits = $this->resolveAvailableSlVlCrossDeductionBalanceForControlNo(
                (string) $employee->control_no,
                $leaveType,
                (int) $validated['leave_type_id'],
                false,
                $allowSlVlCrossDeduction
            );
            $allocation = $this->resolveCreditBasedPayAllocation(
                $resolvedSelectedDates,
                $selectedDateCoverage,
                (float) $validated['total_days'],
                (float) ($eligibility['available_balance'] ?? 0.0),
                $selectedDatePayStatus,
                (string) $employee->control_no,
                $leaveType,
                $resolvedDetailsOfLeave,
                $allowSlVlCrossDeduction,
                $crossDeductionAvailableCredits
            );
            $requestedPayMode = $allocation['pay_mode'];
            $selectedDatePayStatus = $allocation['selected_date_pay_status'];
            $deductibleDays = (float) ($allocation['deductible_days'] ?? 0.0);
            $appliedAllowSlVlCrossDeduction = $allowSlVlCrossDeduction
                && $deductibleDays > round(max((float) ($eligibility['available_balance'] ?? 0.0), 0.0), 3) + 1e-9;
            if ($appliedAllowSlVlCrossDeduction) {
                $crossBreakdown = $this->resolveSlVlCrossDeductionBreakdown(
                    $leaveType,
                    (int) $validated['leave_type_id'],
                    false,
                    $deductibleDays,
                    true,
                    $this->resolveSickLeaveTypeId(),
                    $this->resolveVacationLeaveTypeId(),
                    (float) ($eligibility['available_balance'] ?? 0.0),
                    $crossDeductionAvailableCredits,
                    $resolvedSelectedDates,
                    $selectedDatePayStatus,
                    $selectedDateCoverage,
                    (float) $validated['total_days'],
                    (string) $employee->control_no
                );
                $linkedVacationLeaveReservedDays = (float) ($crossBreakdown['linked_vacation_deduction_days'] ?? 0.0);
                $linkedSickLeaveReservedDays = (float) ($crossBreakdown['linked_sick_deduction_days'] ?? 0.0);
            }
        }

        $forcedLeaveTypeId = $this->resolveForcedLeaveTypeId();
        $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
        $reservationDeductibleDays = ($eligibility['has_future_year_resettable'] ?? false) === true
            ? (float) ($eligibility['current_year_days'] ?? 0.0)
            : $deductibleDays;
        $linkedForcedLeaveReservedDays = $this->resolveLeaveTypeForcedLeaveDeductionDays(
            $leaveType,
            (int) $validated['leave_type_id'],
            false,
            $reservationDeductibleDays,
            $forcedLeaveTypeId
        );
        if (LeaveType::isForcedLeaveType($leaveType, (int) $validated['leave_type_id'])) {
            $linkedVacationLeaveReservedDays = round(max($reservationDeductibleDays, 0.0), 3);
        }

        $app = DB::transaction(function () use (
            $validated,
            $employee,
            $account,
            $requestedPayMode,
            $selectedDatePayStatus,
            $selectedDateCoverage,
            $selectedDateHalfDayPortion,
            $resolvedSelectedDates,
            $deductibleDays,
            $ctoDeductedHours,
            $resolvedDetailsOfLeave,
            $attachmentRequired,
            $attachmentSubmitted,
            $attachmentReference,
            $appliedAllowSlVlCrossDeduction,
            $linkedForcedLeaveReservedDays,
            $linkedVacationLeaveReservedDays,
            $linkedSickLeaveReservedDays
        ) {
            $application = LeaveApplication::create([
                'employee_control_no' => (string) $employee->control_no,
                'leave_type_id' => $validated['leave_type_id'],
                'start_date' => $validated['start_date'] ?? null,
                'end_date' => $validated['end_date'] ?? null,
                'total_days' => $validated['total_days'],
                'deductible_days' => $deductibleDays,
                'cto_deducted_hours' => $this->hasLeaveApplicationCtoHoursColumn() && $ctoDeductedHours > 0 ? $ctoDeductedHours : null,
                'reason' => $validated['reason'] ?? null,
                'details_of_leave' => $resolvedDetailsOfLeave,
                'selected_dates' => $resolvedSelectedDates,
                'selected_date_pay_status' => $selectedDatePayStatus,
                'selected_date_coverage' => $selectedDateCoverage,
                'selected_date_half_day_portion' => $selectedDateHalfDayPortion,
                'commutation' => $validated['commutation'] ?? 'Not Requested',
                'pay_mode' => $requestedPayMode,
                'allow_sl_vl_cross_deduction' => $appliedAllowSlVlCrossDeduction,
                'linked_forced_leave_deducted_days' => $linkedForcedLeaveReservedDays > 0.0 ? $linkedForcedLeaveReservedDays : null,
                'linked_vacation_leave_deducted_days' => $linkedVacationLeaveReservedDays > 0.0 ? $linkedVacationLeaveReservedDays : null,
                'linked_sick_leave_deducted_days' => $linkedSickLeaveReservedDays > 0.0 ? $linkedSickLeaveReservedDays : null,
                'attachment_required' => $attachmentRequired,
                'attachment_submitted' => $attachmentSubmitted,
                'attachment_reference' => $attachmentReference,
                'status' => LeaveApplication::STATUS_PENDING_ADMIN,
            ]);

            LeaveApplicationLog::create([
                'leave_application_id' => $application->id,
                'action' => LeaveApplicationLog::ACTION_SUBMITTED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_EMPLOYEE,
                'performed_by_id' => $account->id,
                'created_at' => now(),
            ]);

            return $application;
        });

        // Notify department admins about the new application
        $app->load('leaveType');
        $admins = DepartmentAdmin::whereHas('department', fn ($q) => $q->where('name', $employee->office))->get();
        foreach ($admins as $deptAdmin) {
            Notification::send(
                $deptAdmin,
                Notification::TYPE_LEAVE_REQUEST,
                'New Leave Application',
                trim(($employee->firstname ?? '').' '.($employee->surname ?? ''))." submitted a {$app->leaveType->name} leave request (".self::formatDays($app->total_days).').',
                $app->id
            );
        }

        return response()->json([
            'message' => 'Leave application submitted successfully.',
            'application' => $this->formatApplication($app->fresh('leaveType')),
        ], 201);
    }

    // ─── Employee: Submit monetization of leave credits ──────────────

    /**
     * Handle monetization submission with specific validation rules.
     * City Hall of Tagum policy: Vacation Leave or Sick Leave only, at least 15 credits available,
     * and a minimum request of 10 days.
     */
    private function storeMonetization(Request $request, object $employee, object $account): JsonResponse
    {
        $this->mergeEmployeeControlNoInput($request);

        $validated = $request->validate([
            'employee_control_no' => ['required', 'string', 'regex:/^\d+$/'],
            'leave_type_id' => ['required', 'integer', 'exists:tblLeaveTypes,id'],
            'total_days' => ['required', 'numeric', 'min:'.LeaveApplication::MONETIZATION_MINIMUM_REQUEST_DAYS, 'max:999'],
            'monetization_leave_credits' => ['nullable', 'array', 'min:1', 'max:2'],
            'monetization_leave_credits.*.leave_type_id' => ['required_with:monetization_leave_credits', 'integer', 'exists:tblLeaveTypes,id'],
            'monetization_leave_credits.*.days' => ['required_with:monetization_leave_credits', 'numeric', 'min:0', 'max:999'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'details_of_leave' => ['nullable', 'string', 'max:2000'],
            'salary' => ['nullable', 'numeric', 'min:0'],
            'attachment' => ['nullable', 'file', 'max:10240'],
            'attachment_submitted' => ['nullable', 'boolean'],
            'attachment_attached' => ['nullable', 'boolean'],
            'has_attachment' => ['nullable', 'boolean'],
            'with_attachment' => ['nullable', 'boolean'],
            'attachment_reference' => ['nullable', 'string', 'max:500'],
        ]);

        // Validate that the selected leave type is either Vacation Leave or Sick Leave
        $leaveType = LeaveType::find($validated['leave_type_id']);
        $leaveTypeRestriction = $leaveType
            ? $this->assertEmployeeCanApplyForLeaveType($employee, $leaveType)
            : null;
        if ($leaveTypeRestriction instanceof JsonResponse) {
            return $leaveTypeRestriction;
        }

        $monetizationComponents = $this->normalizeMonetizationLeaveCreditComponents($validated, $leaveType);
        if ($monetizationComponents instanceof JsonResponse) {
            return $monetizationComponents;
        }

        $requestedDays = $this->sumMonetizationComponentDays($monetizationComponents);
        $monetizationBalanceRestriction = $this->validateMonetizationComponentBalances(
            (string) $employee->control_no,
            $monetizationComponents
        );
        if ($monetizationBalanceRestriction instanceof JsonResponse) {
            return $monetizationBalanceRestriction;
        }

        $attachmentState = $this->resolveAttachmentStateFromRequest($request, $validated);
        $attachmentRequired = $this->monetizationComponentsRequireAttachment($monetizationComponents);
        if ($attachmentRequired && ! (bool) ($attachmentState['attachment_submitted'] ?? false)) {
            $requiredDocumentMessage = 'Supporting attachment is required when Vacation Leave or Sick Leave monetization exceeds 10 days.';

            return response()->json([
                'message' => $requiredDocumentMessage,
                'errors' => [
                    'attachment' => [$requiredDocumentMessage],
                ],
            ], 422);
        }

        // Compute equivalent amount if salary provided
        $equivalentAmount = null;
        $salary = $request->input('salary');
        if ($salary && is_numeric($salary) && (float) $salary > 0) {
            $dailyRate = (float) $salary / 22;
            $equivalentAmount = round($requestedDays * $dailyRate, 2);
        }

        $primaryLeaveTypeId = $this->resolvePrimaryMonetizationLeaveTypeId(
            $monetizationComponents,
            (int) $validated['leave_type_id']
        );
        $monetizationPayload = $this->serializeMonetizationLeaveCreditComponents($monetizationComponents);

        $app = DB::transaction(function () use (
            $validated,
            $employee,
            $account,
            $equivalentAmount,
            $primaryLeaveTypeId,
            $requestedDays,
            $monetizationPayload,
            $attachmentRequired,
            $attachmentState
        ) {
            $application = LeaveApplication::create([
                'employee_control_no' => (string) $employee->control_no,
                'leave_type_id' => $primaryLeaveTypeId,
                'start_date' => null,
                'end_date' => null,
                'total_days' => $requestedDays,
                'deductible_days' => $requestedDays,
                'reason' => $validated['reason'] ?? null,
                'details_of_leave' => $validated['details_of_leave'] ?? null,
                'status' => LeaveApplication::STATUS_PENDING_ADMIN,
                'is_monetization' => true,
                'commutation' => LeaveApplication::MONETIZATION_REQUIRED_COMMUTATION,
                'pay_mode' => LeaveApplication::PAY_MODE_WITH_PAY,
                'equivalent_amount' => $equivalentAmount,
                'monetization_leave_credits' => $monetizationPayload,
                'attachment_required' => $attachmentRequired,
                'attachment_submitted' => (bool) ($attachmentState['attachment_submitted'] ?? false),
                'attachment_reference' => $attachmentState['attachment_reference'] ?? null,
            ]);

            LeaveApplicationLog::create([
                'leave_application_id' => $application->id,
                'action' => LeaveApplicationLog::ACTION_SUBMITTED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_EMPLOYEE,
                'performed_by_id' => $account->id,
                'created_at' => now(),
            ]);

            return $application;
        });

        // Notify department admins
        $app->load('leaveType');
        $monetizationLabel = $this->formatMonetizationComponentsLabel($monetizationComponents);
        $admins = DepartmentAdmin::whereHas('department', fn ($q) => $q->where('name', $employee->office))->get();
        foreach ($admins as $deptAdmin) {
            Notification::send(
                $deptAdmin,
                Notification::TYPE_LEAVE_REQUEST,
                'Monetization Request',
                trim(($employee->firstname ?? '').' '.($employee->surname ?? ''))." submitted a monetization request for {$monetizationLabel} (".self::formatDays($app->total_days).').',
                $app->id
            );
        }

        return response()->json([
            'message' => 'Monetization request submitted successfully.',
            'application' => $this->formatApplication($app->fresh('leaveType')),
            'equivalent_amount' => $equivalentAmount,
        ], 201);
    }

    // ─── Employee: View own single application ───────────────────────

    public function show(Request $request, LeaveApplication $leaveApplication): JsonResponse
    {
        $account = $request->user();
        $controlNo = $account->employee_control_no ?? $account->erms_control_no ?? $account->employee_id ?? null;
        if (! is_object($account) || $controlNo === null) {
            return response()->json(['message' => 'Only employee accounts can view leave applications.'], 403);
        }

        $allowedControlNos = $this->controlNoCandidates((string) $controlNo);
        if (! in_array((string) ($leaveApplication->employee_control_no ?? ''), $allowedControlNos, true)) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        $leaveApplication->load(['leaveType', 'logs']);

        return response()->json([
            'application' => $this->formatApplication($leaveApplication),
        ]);
    }

    // ═══════════════════════════════════════════════════════════════════
    //  ADMIN ACTIONS
    // ═══════════════════════════════════════════════════════════════════

    /**
     * List visible applications for the admin's department.
     * Pending items are still prioritized by queue sorting.
     */
    public function adminIndex(Request $request): JsonResponse
    {
        $admin = $request->user();
        if (! $admin instanceof DepartmentAdmin) {
            return response()->json(['message' => 'Only department admins can access this endpoint.'], 403);
        }

        $deptName = $admin->department?->name;
        $departmentEmployeeControlNos = $this->findDepartmentEmployeeControlNos(
            $deptName,
            null,
            $admin->department_id !== null ? (int) $admin->department_id : null
        );
        $departmentAdminIds = $admin->department_id !== null
            ? DepartmentAdmin::query()
                ->where('department_id', $admin->department_id)
                ->pluck('id')
                ->map(fn ($value) => (int) $value)
                ->values()
                ->all()
            : [];

        $applications = LeaveApplication::with(['leaveType', 'applicantAdmin.department', 'updateRequests', 'logs'])
            ->whereIn('status', [
                LeaveApplication::STATUS_PENDING_ADMIN,
                LeaveApplication::STATUS_PENDING_HR,
                LeaveApplication::STATUS_APPROVED,
                LeaveApplication::STATUS_REJECTED,
                LeaveApplication::STATUS_RECALLED,
                LeaveApplication::STATUS_CANCELLED,
            ])
            ->where(function ($query) use ($departmentEmployeeControlNos, $admin, $departmentAdminIds): void {
                $hasVisibilityConstraint = false;

                if ($departmentEmployeeControlNos !== []) {
                    $this->whereInEmployeeControlNos($query, $departmentEmployeeControlNos);
                    $hasVisibilityConstraint = true;
                }

                if ($admin->department_id !== null) {
                    $selfDepartmentVisibility = function ($selfScopedQuery) use ($admin): void {
                        $selfScopedQuery
                            ->where(function ($employeeControlNoQuery): void {
                                $employeeControlNoQuery
                                    ->whereNull('employee_control_no')
                                    ->orWhere('employee_control_no', '');
                            })
                            ->whereHas('applicantAdmin', fn ($nestedQuery) => $nestedQuery->where('department_id', $admin->department_id));
                    };

                    if ($hasVisibilityConstraint) {
                        $query->orWhere($selfDepartmentVisibility);
                    } else {
                        $query->where($selfDepartmentVisibility);
                    }
                    $hasVisibilityConstraint = true;
                }

                if ($departmentAdminIds !== []) {
                    $selfAdminVisibility = function ($selfScopedQuery) use ($departmentAdminIds): void {
                        $selfScopedQuery
                            ->where(function ($employeeControlNoQuery): void {
                                $employeeControlNoQuery
                                    ->whereNull('employee_control_no')
                                    ->orWhere('employee_control_no', '');
                            })
                            ->whereIn('admin_id', $departmentAdminIds);
                    };

                    if ($hasVisibilityConstraint) {
                        $query->orWhere($selfAdminVisibility);
                    } else {
                        $query->where($selfAdminVisibility);
                    }
                    $hasVisibilityConstraint = true;
                }

                if (! $hasVisibilityConstraint) {
                    $query->whereRaw('1 = 0');
                }
            })
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $applications = $this->sortLeaveApplicationsForHrQueue($applications);

        $controlNos = $applications->pluck('employee_control_no')
            ->filter(fn ($no) => ! empty(trim((string) $no)))
            ->map(fn ($no) => $this->normalizeControlNo((string) $no))
            ->unique()
            ->values()
            ->all();

        $employeeDirectory = HrisEmployee::directoryByControlNos($controlNos);
        $actorDirectory = $this->buildWorkflowActorDirectory($applications, $employeeDirectory);

        return response()->json([
            'applications' => $applications->map(fn ($app) => $this->formatApplication($app, $actorDirectory, true, $employeeDirectory)),
        ]);
    }

    private function isCancelledForHrQueue(LeaveApplication $application): bool
    {
        if ($application->status === LeaveApplication::STATUS_CANCELLED) {
            return true;
        }

        if ($this->isCancelledRemark($application->remarks)) {
            return true;
        }

        if ($application->relationLoaded('logs')) {
            return $application->logs
                ->filter(fn ($log) => $log instanceof LeaveApplicationLog)
                ->contains(fn (LeaveApplicationLog $log): bool => $this->isCancelledRemark($log->remarks));
        }

        return false;
    }

    private function isRejectedBeforeHrQueue(LeaveApplication $application): bool
    {
        if ($application->status !== LeaveApplication::STATUS_REJECTED) {
            return false;
        }

        if ((int) ($application->hr_id ?? 0) > 0) {
            return false;
        }

        if ($application->relationLoaded('logs')) {
            return ! $application->logs
                ->filter(fn ($log) => $log instanceof LeaveApplicationLog)
                ->contains(
                    fn (LeaveApplicationLog $log): bool => $log->action === LeaveApplicationLog::ACTION_HR_REJECTED
                        && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
                );
        }

        return true;
    }

    public function adminShow(Request $request, int $id): JsonResponse
    {
        $admin = $request->user();
        if (! $admin instanceof DepartmentAdmin) {
            return response()->json(['message' => 'Only department admins can access this endpoint.'], 403);
        }

        $admin->loadMissing('department');
        $application = LeaveApplication::query()
            ->with(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])
            ->find($id);

        if (! $application) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        if (! $this->adminCanManageApplication($admin, $application)) {
            return response()->json(['message' => 'You can only view applications from your department.'], 403);
        }

        $actorDirectory = $this->buildWorkflowActorDirectory([$application]);
        $workflowPayload = $this->formatErmsApplication($application, $actorDirectory);
        $detailPayload = $this->formatApplication($application);

        return response()->json([
            'application' => array_replace($workflowPayload, $detailPayload),
        ]);
    }

    public function adminViewAttachment(Request $request, int $id)
    {
        $admin = $request->user();
        if (! $admin instanceof DepartmentAdmin) {
            return response()->json(['message' => 'Only department admins can access this endpoint.'], 403);
        }

        $admin->loadMissing('department');
        $application = LeaveApplication::query()
            ->find($id);
        if (! $application) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        if (! $this->adminCanManageApplication($admin, $application)) {
            return response()->json(['message' => 'You can only view attachments from your department.'], 403);
        }

        return $this->streamApplicationAttachment($application);
    }

    /**
     * Admin approves → status becomes PENDING_HR.
     */
    public function adminApprove(Request $request, int $id): JsonResponse
    {
        $admin = $request->user();
        if (! $admin instanceof DepartmentAdmin) {
            return response()->json(['message' => 'Only department admins can approve applications.'], 403);
        }

        $request->validate([
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $admin->loadMissing('department');
        $app = LeaveApplication::find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        // Security: admin can only act on their own department's applications.
        if (! $this->adminCanManageApplication($admin, $app)) {
            return response()->json(['message' => 'You can only manage applications from your department.'], 403);
        }

        // Prevent double approval
        if ($app->status !== LeaveApplication::STATUS_PENDING_ADMIN) {
            return response()->json(['message' => "Cannot approve: application status is '{$app->status}', expected 'PENDING_ADMIN'."], 422);
        }

        $isPendingApprovedUpdateRequest = $this->hasPendingApprovedUpdateRequest($app);
        $pendingApprovedActionType = $this->resolvePendingApprovedUpdateActionType($app);

        DB::transaction(function () use (
            $app,
            $admin,
            $request,
            $isPendingApprovedUpdateRequest,
            $pendingApprovedActionType
        ) {
            $updateAttributes = [
                'status' => LeaveApplication::STATUS_PENDING_HR,
                'admin_id' => $admin->id,
                'remarks' => $request->input('remarks'),
            ];
            if (! $isPendingApprovedUpdateRequest) {
                $updateAttributes['admin_approved_at'] = now();
            }

            $app->update($updateAttributes);

            $logRemarks = $request->input('remarks');
            if ($this->trimNullableString($logRemarks) === null && $isPendingApprovedUpdateRequest) {
                $logRemarks = $pendingApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                    ? 'Approved leave cancellation request and forwarded to HR.'
                    : (
                        $pendingApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                            ? 'Approved leave recall request and forwarded to HR.'
                            : 'Approved leave update request and forwarded to HR.'
                    );
            }

            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_ADMIN_APPROVED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_ADMIN,
                'performed_by_id' => $admin->id,
                'remarks' => $logRemarks,
                'created_at' => now(),
            ]);
        });

        // Notify the employee that admin approved
        $app->load(['leaveType']);
        $isMonetization = (bool) $app->is_monetization;
        $actionLabel = $isMonetization ? 'monetization request' : 'leave application';
        $titleLabel = $isMonetization ? 'Monetization' : 'Leave';
        $employeeName = $this->resolveEmployeeDisplayName($app);
        $notificationType = $isPendingApprovedUpdateRequest
            ? Notification::TYPE_LEAVE_EDIT_REQUEST
            : Notification::TYPE_LEAVE_REQUEST;
        $notificationTitle = $isPendingApprovedUpdateRequest
            ? ($pendingApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                ? "{$titleLabel} Cancellation Request Pending HR Review"
                : (
                    $pendingApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                        ? "{$titleLabel} Recall Request Pending HR Review"
                        : "{$titleLabel} Edit Request Pending HR Review"
                ))
            : "{$titleLabel} Application Pending HR Review";
        $notificationMessage = $isPendingApprovedUpdateRequest
            ? ($pendingApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                ? "{$employeeName} submitted a cancellation request for an approved {$app->leaveType->name} {$actionLabel}. The request has been approved by department admin and awaits your review."
                : (
                    $pendingApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                        ? "{$employeeName} submitted a recall request for an approved {$app->leaveType->name} {$actionLabel}. The request has been approved by department admin and awaits your review."
                        : "{$employeeName} submitted an update request for an approved {$app->leaveType->name} {$actionLabel}. The request has been approved by department admin and awaits your review."
                ))
            : "{$employeeName} submitted a {$app->leaveType->name} {$actionLabel} (".self::formatDays($app->total_days).') that has been approved by admin and awaits your review.';

        // Notify all HR accounts about the new pending application
        $hrAccounts = HRAccount::all();
        foreach ($hrAccounts as $hrAccount) {
            Notification::send(
                $hrAccount,
                $notificationType,
                $notificationTitle,
                $notificationMessage,
                $app->id
            );
        }

        return response()->json([
            'message' => $isPendingApprovedUpdateRequest
                ? ($pendingApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                    ? 'Leave cancellation request approved by admin. Forwarded to HR for final approval.'
                    : (
                        $pendingApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                            ? 'Leave recall request approved by admin. Forwarded to HR for final approval.'
                            : 'Leave update request approved by admin. Forwarded to HR for final approval.'
                    ))
                : 'Application approved by admin. Forwarded to HR.',
            'application' => $this->formatApplication($app->fresh('leaveType')),
        ]);
    }

    /**
     * Admin rejects → status becomes REJECTED.
     */
    public function adminReject(Request $request, int $id): JsonResponse
    {
        $admin = $request->user();
        if (! $admin instanceof DepartmentAdmin) {
            return response()->json(['message' => 'Only department admins can reject applications.'], 403);
        }

        $request->validate([
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $admin->loadMissing('department');
        $app = LeaveApplication::find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        if (! $this->adminCanManageApplication($admin, $app)) {
            return response()->json(['message' => 'You can only manage applications from your department.'], 403);
        }

        if (! in_array($app->status, [
            LeaveApplication::STATUS_PENDING_ADMIN,
            LeaveApplication::STATUS_PENDING_HR,
        ], true)) {
            return response()->json([
                'message' => "Cannot reject: application status is '{$app->status}'. Expected 'PENDING_ADMIN' or 'PENDING_HR'.",
            ], 422);
        }

        if ($this->hasPendingApprovedUpdateRequest($app)) {
            return $this->adminRejectPendingUpdateRequest($request, $app, $admin);
        }

        $remarks = $request->input('remarks');
        $status = $this->adminRejectStatusForRemarks($remarks);
        $action = $this->adminRejectLogActionForRemarks($remarks);

        DB::transaction(function () use ($app, $admin, $remarks, $status, $action): void {
            $app->update([
                'status' => $status,
                'admin_id' => $admin->id,
                'remarks' => $remarks,
            ]);

            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => $action,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_ADMIN,
                'performed_by_id' => $admin->id,
                'remarks' => $remarks,
                'created_at' => now(),
            ]);
        });

        // Notify the employee that admin rejected
        $app->load('leaveType');

        return response()->json([
            'message' => $status === LeaveApplication::STATUS_CANCELLED
                ? 'Application cancelled by admin.'
                : 'Application rejected by admin.',
            'application' => $this->formatApplication($app->fresh('leaveType')),
        ]);
    }

    public function adminRequestRecall(Request $request, int $id): JsonResponse
    {
        $admin = $request->user();
        if (! $admin instanceof DepartmentAdmin) {
            return response()->json(['message' => 'Only department admins can request recalls.'], 403);
        }

        $validated = $request->validate([
            'recall_reason' => ['required', 'string', 'max:2000'],
            'recall_selected_dates' => ['required', 'array', 'min:1'],
            'recall_selected_dates.*' => ['required', 'date'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $admin->loadMissing('department');

        $app = LeaveApplication::with(['leaveType', 'applicantAdmin'])->find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        if (! $this->adminCanManageApplication($admin, $app)) {
            return response()->json(['message' => 'You can only manage applications from your department.'], 403);
        }

        if ((bool) $app->is_monetization) {
            return response()->json([
                'message' => 'Monetization requests cannot be recalled.',
            ], 422);
        }

        if ($app->status !== LeaveApplication::STATUS_APPROVED) {
            return response()->json([
                'message' => "Cannot request recall: application status is '{$app->status}', expected 'APPROVED'.",
            ], 422);
        }

        if ($this->hasPendingApprovedUpdateRequest($app)) {
            return response()->json([
                'message' => 'There is already a pending approved leave request action for this application.',
            ], 422);
        }

        $leaveType = $app->leaveType ?? LeaveType::find((int) $app->leave_type_id);
        if (! $leaveType) {
            return response()->json([
                'message' => 'Selected leave type is no longer available.',
            ], 422);
        }
        $app->setRelation('leaveType', $leaveType);

        $forcedLeaveTypeId = $this->resolveForcedLeaveTypeId();
        $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
        $normalizedLeaveTypeName = strtolower(trim((string) $leaveType->name));
        $isRecallableLeaveType = ($forcedLeaveTypeId !== null && (int) $app->leave_type_id === $forcedLeaveTypeId)
            || ($vacationLeaveTypeId !== null && (int) $app->leave_type_id === $vacationLeaveTypeId)
            || in_array($normalizedLeaveTypeName, ['mandatory / forced leave', 'vacation leave'], true);
        if (! $isRecallableLeaveType) {
            return response()->json([
                'message' => 'Only Vacation Leave and Mandatory / Forced Leave applications can be recalled.',
            ], 422);
        }

        $selectedRecallDateKeys = $this->resolveValidatedRecallSelectedDateKeys(
            $app,
            is_array($validated['recall_selected_dates'] ?? null)
                ? $validated['recall_selected_dates']
                : []
        );
        if ($selectedRecallDateKeys === null || $selectedRecallDateKeys === []) {
            return response()->json([
                'message' => 'Selected recall dates must match the application leave dates.',
            ], 422);
        }

        $reason = trim((string) ($validated['recall_reason'] ?? $validated['remarks'] ?? ''));
        $remarksLine = $reason !== ''
            ? "Recall request submitted by department admin. Reason: {$reason}"
            : 'Recall request submitted by department admin.';

        $requestedUpdatePayload = $this->buildRequestedLeaveRecallPayload(
            $app,
            $reason,
            $selectedRecallDateKeys
        );

        $requestedByControlNo = trim((string) (
            $admin->employee_control_no
            ?? $admin->control_no
            ?? $admin->employee_id
            ?? $app->employee_control_no
            ?? ''
        ));

        DB::transaction(function () use (
            $app,
            $admin,
            $remarksLine,
            $requestedUpdatePayload,
            $reason,
            $requestedByControlNo
        ): void {
            $existingRemarks = trim((string) ($app->remarks ?? ''));
            $updatedRemarks = $existingRemarks === ''
                ? $remarksLine
                : "{$existingRemarks}\n{$remarksLine}";

            $app->update([
                'status' => LeaveApplication::STATUS_PENDING_HR,
                'admin_id' => $admin->id,
                'remarks' => $updatedRemarks,
            ]);

            $pendingRequest = LeaveApplicationUpdateRequest::query()
                ->where('leave_application_id', (int) $app->id)
                ->where('status', LeaveApplicationUpdateRequest::STATUS_PENDING)
                ->whereRaw('UPPER(LTRIM(RTRIM(previous_status))) = ?', [LeaveApplication::STATUS_APPROVED])
                ->latest('id')
                ->first();

            $requestPayload = [
                'employee_control_no' => $this->resolveLeaveApplicationUpdateEmployeeControlNo($app),
                'employee_name' => $this->resolveLeaveApplicationUpdateEmployeeName($app),
                'requested_payload' => $requestedUpdatePayload,
                'requested_reason' => $reason !== '' ? $reason : null,
                'previous_status' => LeaveApplication::STATUS_APPROVED,
                'requested_by_control_no' => $requestedByControlNo !== '' ? $requestedByControlNo : (string) ($app->employee_control_no ?? ''),
                'requested_at' => now(),
            ];

            if ($pendingRequest) {
                $pendingRequest->update($requestPayload);
            } else {
                LeaveApplicationUpdateRequest::create(array_merge($requestPayload, [
                    'leave_application_id' => (int) $app->id,
                    'status' => LeaveApplicationUpdateRequest::STATUS_PENDING,
                ]));
            }

            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_SUBMITTED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_ADMIN,
                'performed_by_id' => $admin->id,
                'remarks' => $remarksLine,
                'created_at' => now(),
            ]);
        });

        $employeeName = $this->resolveEmployeeDisplayName($app);
        $message = "{$employeeName} requested a recall for an approved {$leaveType->name} leave application.";
        if ($reason !== '') {
            $message .= " Reason: {$reason}";
        }

        $hrAccounts = HRAccount::all();
        foreach ($hrAccounts as $hrAccount) {
            Notification::send(
                $hrAccount,
                Notification::TYPE_LEAVE_EDIT_REQUEST,
                'Recall Request Pending HR Review',
                $message,
                $app->id
            );
        }

        return response()->json([
            'message' => 'Recall request submitted and forwarded to HR for approval.',
            'application' => $this->formatApplication($app->fresh(['leaveType', 'applicantAdmin'])),
        ]);
    }

    /**
     * Admin withdraws/cancels their pending recall request.
     * Application reverts back to APPROVED status.
     */
    public function adminCancelRecall(Request $request, int $id): JsonResponse
    {
        $admin = $request->user();
        if (! $admin instanceof DepartmentAdmin) {
            return response()->json(['message' => 'Only department admins can cancel recall requests.'], 403);
        }

        $request->validate([
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $admin->loadMissing('department');
        $app = LeaveApplication::with('leaveType')->find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        if (! $this->adminCanManageApplication($admin, $app)) {
            return response()->json(['message' => 'You can only manage applications from your department.'], 403);
        }

        if ($app->status !== LeaveApplication::STATUS_PENDING_HR) {
            return response()->json([
                'message' => "Cannot withdraw recall request: application status is '{$app->status}', expected 'PENDING_HR'.",
            ], 422);
        }

        $pendingUpdateMeta = $this->resolvePendingUpdateMeta($app);
        $pendingUpdateRequest = $pendingUpdateMeta['request_record'] ?? null;
        $pendingActionType = $this->resolveUpdateRequestActionTypeFromPayload($pendingUpdateMeta['payload'] ?? null);

        if ($pendingActionType !== LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL && ! ($pendingUpdateRequest instanceof LeaveApplicationUpdateRequest)) {
            return response()->json([
                'message' => 'This application does not have an active pending recall request to withdraw.',
            ], 422);
        }

        $reason = trim((string) $request->input('remarks', ''));
        $withdrawnRemarksLine = $reason !== ''
            ? "Recall request withdrawn by department admin. Reason: {$reason}"
            : 'Recall request withdrawn by department admin.';

        DB::transaction(function () use (
            $app,
            $admin,
            $pendingUpdateRequest,
            $withdrawnRemarksLine
        ): void {
            $cleanedRemarks = $this->cleanRequestLinesFromRemarks($app->remarks);

            $app->update([
                'status' => LeaveApplication::STATUS_APPROVED,
                'admin_id' => $admin->id,
                'remarks' => $cleanedRemarks,
            ]);

            if ($pendingUpdateRequest instanceof LeaveApplicationUpdateRequest) {
                $pendingUpdateRequest->update([
                    'status' => LeaveApplicationUpdateRequest::STATUS_REJECTED,
                    'reviewed_at' => now(),
                    'review_remarks' => $withdrawnRemarksLine,
                ]);
            }

            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_ADMIN_CANCELLED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_ADMIN,
                'performed_by_id' => $admin->id,
                'remarks' => $withdrawnRemarksLine,
                'created_at' => now(),
            ]);
        });

        $employeeName = $this->resolveEmployeeDisplayName($app);
        $notifyMessage = "Recall request for {$employeeName} ({$app->leaveType?->name}) was withdrawn by department admin.";
        $hrAccounts = HRAccount::all();
        foreach ($hrAccounts as $hrAccount) {
            Notification::send(
                $hrAccount,
                Notification::TYPE_LEAVE_EDIT_REQUEST,
                'Recall Request Withdrawn',
                $notifyMessage,
                $app->id
            );
        }

        return response()->json([
            'message' => 'Recall request withdrawn successfully. Application restored to Approved.',
            'application' => $this->formatApplication($app->fresh(['leaveType', 'applicantAdmin'])),
        ]);
    }

    // ═══════════════════════════════════════════════════════════════════
    //  HR ACTIONS
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Export Received Applications for HR module within a specific date range.
     */
    public function exportReceivedApplications(Request $request): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can access this endpoint.'], 403);
        }

        $validated = $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);

        $fromDate = $validated['from_date'] ?? now()->toDateString();
        $toDate = $validated['to_date'] ?? now()->toDateString();
        $start = $fromDate.' 00:00:00';
        $end = $toDate.' 23:59:59';

        $applications = LeaveApplication::query()
            ->select([
                'id',
                'applicant_admin_id',
                'employee_control_no',
                'employee_name',
                'leave_type_id',
                'start_date',
                'end_date',
                'selected_dates',
                'total_days',
                'status',
                'remarks',
                'hr_id',
                'created_at',
            ])
            ->with([
                'leaveType:id,name',
                'applicantAdmin:id,department_id,employee_control_no,full_name',
                'applicantAdmin.department:id,name',
                'updateRequests:id,leave_application_id,requested_payload,requested_reason,previous_status,requested_by_control_no,requested_at,status,reviewed_at,review_remarks',
                'logs:id,leave_application_id,action,performed_by_type,performed_by_id,remarks,created_at',
            ])
            ->whereHas('logs', function ($q) use ($start, $end) {
                $q->where('action', LeaveApplicationLog::ACTION_HR_RECEIVED)
                    ->whereBetween('created_at', [$start, $end]);
            })
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return response()->json([
            'applications' => $applications->map(fn (LeaveApplication $app) => $this->formatApplication($app)),
        ]);
    }

    /**
     * Export Released Applications for HR module within a specific date range.
     */
    public function exportReleasedApplications(Request $request): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can access this endpoint.'], 403);
        }

        $validated = $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);

        $fromDate = $validated['from_date'] ?? now()->toDateString();
        $toDate = $validated['to_date'] ?? now()->toDateString();
        $start = $fromDate.' 00:00:00';
        $end = $toDate.' 23:59:59';

        $applications = LeaveApplication::query()
            ->select([
                'id',
                'applicant_admin_id',
                'employee_control_no',
                'employee_name',
                'leave_type_id',
                'start_date',
                'end_date',
                'selected_dates',
                'total_days',
                'status',
                'remarks',
                'hr_id',
                'created_at',
            ])
            ->with([
                'leaveType:id,name',
                'applicantAdmin:id,department_id,employee_control_no,full_name',
                'applicantAdmin.department:id,name',
                'updateRequests:id,leave_application_id,requested_payload,requested_reason,previous_status,requested_by_control_no,requested_at,status,reviewed_at,review_remarks',
                'logs:id,leave_application_id,action,performed_by_type,performed_by_id,remarks,created_at',
            ])
            ->whereHas('logs', function ($q) use ($start, $end) {
                $q->where('action', LeaveApplicationLog::ACTION_HR_RELEASED)
                    ->whereBetween('created_at', [$start, $end]);
            })
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return response()->json([
            'applications' => $applications->map(fn (LeaveApplication $app) => $this->formatApplication($app)),
        ]);
    }

    /**
     * List cancelled applications for HR module.
     * Supports tabs: 'ALL', 'APPROVED_CANCELLATION', 'EMPLOYEE_CANCELLED'.
     */
    public function hrCancelledApplications(Request $request): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can access this endpoint.'], 403);
        }

        $validated = $request->validate([
            'tab' => ['nullable', 'string', 'in:ALL,APPROVED_CANCELLATION,EMPLOYEE_CANCELLED'],
            'search' => ['nullable', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:255'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $tab = strtoupper(trim((string) ($validated['tab'] ?? 'ALL')));
        $perPage = (int) ($validated['per_page'] ?? 10);
        $requestedPage = (int) ($validated['page'] ?? 1);
        $searchTokens = $this->tokenizeHrApplicationSearch($validated['search'] ?? null);
        $department = trim((string) ($validated['department'] ?? ''));
        $fromDate = $validated['from_date'] ?? null;
        $toDate = $validated['to_date'] ?? null;

        $updatesTable = (new LeaveApplicationUpdateRequest)->getTable();
        $appsTable = (new LeaveApplication)->getTable();
        $logsTable = (new LeaveApplicationLog)->getTable();

        $approvedCancelCondition = function ($q) use ($updatesTable, $appsTable, $logsTable): void {
            $q->where(function ($sub): void {
                $sub->where('remarks', 'LIKE', '%approved leave cancellation%')
                    ->orWhere('remarks', 'LIKE', '%Cancelled via approved%');
            })->orWhereExists(function ($reqQuery) use ($updatesTable, $appsTable): void {
                $reqQuery->select(\Illuminate\Support\Facades\DB::raw(1))
                    ->from("{$updatesTable} as req")
                    ->whereColumn('req.leave_application_id', "{$appsTable}.id")
                    ->where('req.status', LeaveApplicationUpdateRequest::STATUS_APPROVED)
                    ->where(function ($sub): void {
                        $sub->where('req.requested_payload', 'LIKE', '%REQUEST_CANCEL%')
                            ->orWhere('req.requested_payload', 'LIKE', '%REQUEST_CANCELLATION%')
                            ->orWhere('req.requested_payload', 'LIKE', '%"cancel_leave":true%')
                            ->orWhere('req.requested_payload', 'LIKE', '%"request_kind":"cancel"%');
                    });
            })->orWhereExists(function ($logQuery) use ($logsTable, $appsTable): void {
                $logQuery->select(\Illuminate\Support\Facades\DB::raw(1))
                    ->from("{$logsTable} as log")
                    ->whereColumn('log.leave_application_id', "{$appsTable}.id")
                    ->where('log.action', LeaveApplicationLog::ACTION_HR_APPROVED)
                    ->where('log.remarks', 'LIKE', '%cancel%');
            });
        };

        $baseQuery = LeaveApplication::query()
            ->where('status', LeaveApplication::STATUS_CANCELLED);

        if ($searchTokens !== []) {
            $baseQuery->where(function ($q) use ($searchTokens): void {
                foreach ($searchTokens as $token) {
                    $likeToken = "%{$token}%";
                    $q->where(function ($sub) use ($likeToken): void {
                        $sub->where('id', 'like', $likeToken)
                            ->orWhere('employee_control_no', 'like', $likeToken)
                            ->orWhere('employee_name', 'like', $likeToken)
                            ->orWhere('total_days', 'like', $likeToken)
                            ->orWhere('remarks', 'like', $likeToken)
                            ->orWhereHas('applicantAdmin', function ($qAdmin) use ($likeToken): void {
                                $qAdmin->where('full_name', 'like', $likeToken)
                                    ->orWhereHas('department', function ($qDept) use ($likeToken): void {
                                        $qDept->where('name', 'like', $likeToken);
                                    });
                            })
                            ->orWhereHas('leaveType', function ($qType) use ($likeToken): void {
                                $qType->where('name', 'like', $likeToken);
                            });
                    });
                }
            });
        }

        if ($department !== '') {
            $baseQuery->whereHas('applicantAdmin.department', function ($q) use ($department): void {
                $q->where('name', $department);
            });
        }

        if ($fromDate && $toDate) {
            $baseQuery->where(function ($q) use ($fromDate, $toDate): void {
                $q->whereBetween('updated_at', [$fromDate.' 00:00:00', $toDate.' 23:59:59'])
                    ->orWhereBetween('created_at', [$fromDate.' 00:00:00', $toDate.' 23:59:59']);
            });
        }

        $totalAll = (clone $baseQuery)->count();
        $totalApproved = (clone $baseQuery)->where($approvedCancelCondition)->count();
        $totalPendingCancelled = (clone $baseQuery)->whereNot($approvedCancelCondition)->count();

        $listQuery = clone $baseQuery;
        if ($tab === 'APPROVED_CANCELLATION') {
            $listQuery->where($approvedCancelCondition);
        } elseif ($tab === 'EMPLOYEE_CANCELLED') {
            $listQuery->whereNot($approvedCancelCondition);
        }

        $listQuery->orderByDesc('updated_at')->orderByDesc('id');

        \Illuminate\Support\Facades\DB::unprepared('SET TRANSACTION ISOLATION LEVEL READ UNCOMMITTED');
        try {
            $paginator = $listQuery->paginate($perPage, ['*'], 'page', $requestedPage);
            $pageApplications = $paginator->getCollection();
        } finally {
            \Illuminate\Support\Facades\DB::unprepared('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        $pageApplications->load([
            'leaveType',
            'applicantAdmin.department',
            'updateRequests',
            'logs',
        ]);

        $actorDirectory = $this->buildWorkflowActorDirectory($pageApplications);

        $formatted = $pageApplications->map(function (LeaveApplication $app) use ($actorDirectory): array {
            $formattedApp = $this->formatApplication($app, $actorDirectory);
            $cancellationType = $this->resolveApplicationCancellationType($app);
            $cancellationDetails = $this->resolveApplicationCancellationDetails($app, $cancellationType);

            return array_merge($formattedApp, [
                'cancellation_type' => $cancellationType,
                'cancellation_type_label' => $cancellationType === 'APPROVED_CANCELLATION'
                    ? 'Approved Cancellation'
                    : 'Cancelled While Pending',
                'cancellation_date' => $cancellationDetails['date'],
                'cancellation_actor' => $cancellationDetails['actor'],
                'cancellation_reason' => $cancellationDetails['reason'],
            ]);
        });

        return response()->json([
            'applications' => $formatted->all(),
            'counts' => [
                'all' => $totalAll,
                'approved_cancellations' => $totalApproved,
                'employee_cancelled' => $totalPendingCancelled,
            ],
            'pagination' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * Export Cancelled Applications for HR module within a specific date range / filter.
     */
    public function exportCancelledApplications(Request $request): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can access this endpoint.'], 403);
        }

        $validated = $request->validate([
            'tab' => ['nullable', 'string', 'in:ALL,APPROVED_CANCELLATION,EMPLOYEE_CANCELLED'],
            'search' => ['nullable', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:255'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
        ]);

        $tab = strtoupper(trim((string) ($validated['tab'] ?? 'ALL')));
        $searchTokens = $this->tokenizeHrApplicationSearch($validated['search'] ?? null);
        $department = trim((string) ($validated['department'] ?? ''));
        $fromDate = $validated['from_date'] ?? null;
        $toDate = $validated['to_date'] ?? null;

        $updatesTable = (new LeaveApplicationUpdateRequest)->getTable();
        $appsTable = (new LeaveApplication)->getTable();
        $logsTable = (new LeaveApplicationLog)->getTable();

        $approvedCancelCondition = function ($q) use ($updatesTable, $appsTable, $logsTable): void {
            $q->where(function ($sub): void {
                $sub->where('remarks', 'LIKE', '%approved leave cancellation%')
                    ->orWhere('remarks', 'LIKE', '%Cancelled via approved%');
            })->orWhereExists(function ($reqQuery) use ($updatesTable, $appsTable): void {
                $reqQuery->select(\Illuminate\Support\Facades\DB::raw(1))
                    ->from("{$updatesTable} as req")
                    ->whereColumn('req.leave_application_id', "{$appsTable}.id")
                    ->where('req.status', LeaveApplicationUpdateRequest::STATUS_APPROVED)
                    ->where(function ($sub): void {
                        $sub->where('req.requested_payload', 'LIKE', '%REQUEST_CANCEL%')
                            ->orWhere('req.requested_payload', 'LIKE', '%REQUEST_CANCELLATION%')
                            ->orWhere('req.requested_payload', 'LIKE', '%"cancel_leave":true%')
                            ->orWhere('req.requested_payload', 'LIKE', '%"request_kind":"cancel"%');
                    });
            })->orWhereExists(function ($logQuery) use ($logsTable, $appsTable): void {
                $logQuery->select(\Illuminate\Support\Facades\DB::raw(1))
                    ->from("{$logsTable} as log")
                    ->whereColumn('log.leave_application_id', "{$appsTable}.id")
                    ->where('log.action', LeaveApplicationLog::ACTION_HR_APPROVED)
                    ->where('log.remarks', 'LIKE', '%cancel%');
            });
        };

        $query = LeaveApplication::query()
            ->where('status', LeaveApplication::STATUS_CANCELLED);

        if ($searchTokens !== []) {
            $query->where(function ($q) use ($searchTokens): void {
                foreach ($searchTokens as $token) {
                    $likeToken = "%{$token}%";
                    $q->where(function ($sub) use ($likeToken): void {
                        $sub->where('id', 'like', $likeToken)
                            ->orWhere('employee_control_no', 'like', $likeToken)
                            ->orWhere('employee_name', 'like', $likeToken)
                            ->orWhere('total_days', 'like', $likeToken)
                            ->orWhere('remarks', 'like', $likeToken)
                            ->orWhereHas('applicantAdmin', function ($qAdmin) use ($likeToken): void {
                                $qAdmin->where('full_name', 'like', $likeToken)
                                    ->orWhereHas('department', function ($qDept) use ($likeToken): void {
                                        $qDept->where('name', 'like', $likeToken);
                                    });
                            })
                            ->orWhereHas('leaveType', function ($qType) use ($likeToken): void {
                                $qType->where('name', 'like', $likeToken);
                            });
                    });
                }
            });
        }

        if ($department !== '') {
            $query->whereHas('applicantAdmin.department', function ($q) use ($department): void {
                $q->where('name', $department);
            });
        }

        if ($fromDate && $toDate) {
            $query->where(function ($q) use ($fromDate, $toDate): void {
                $q->whereBetween('updated_at', [$fromDate.' 00:00:00', $toDate.' 23:59:59'])
                    ->orWhereBetween('created_at', [$fromDate.' 00:00:00', $toDate.' 23:59:59']);
            });
        }

        if ($tab === 'APPROVED_CANCELLATION') {
            $query->where($approvedCancelCondition);
        } elseif ($tab === 'EMPLOYEE_CANCELLED') {
            $query->whereNot($approvedCancelCondition);
        }

        \Illuminate\Support\Facades\DB::unprepared('SET TRANSACTION ISOLATION LEVEL READ UNCOMMITTED');
        try {
            $applications = $query
                ->with([
                    'leaveType',
                    'applicantAdmin.department',
                    'updateRequests',
                    'logs',
                ])
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->limit(1000)
                ->get();
        } finally {
            \Illuminate\Support\Facades\DB::unprepared('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        $actorDirectory = $this->buildWorkflowActorDirectory($applications);

        $formatted = $applications->map(function (LeaveApplication $app) use ($actorDirectory): array {
            $formattedApp = $this->formatApplication($app, $actorDirectory);
            $cancellationType = $this->resolveApplicationCancellationType($app);
            $cancellationDetails = $this->resolveApplicationCancellationDetails($app, $cancellationType);

            return array_merge($formattedApp, [
                'cancellation_type' => $cancellationType,
                'cancellation_type_label' => $cancellationType === 'APPROVED_CANCELLATION'
                    ? 'Approved Cancellation'
                    : 'Cancelled While Pending',
                'cancellation_date' => $cancellationDetails['date'],
                'cancellation_actor' => $cancellationDetails['actor'],
                'cancellation_reason' => $cancellationDetails['reason'],
            ]);
        });

        return response()->json([
            'applications' => $formatted->all(),
        ]);
    }

    /**
     * Resolve the cancellation category for a cancelled application.
     * Returns 'APPROVED_CANCELLATION' or 'EMPLOYEE_CANCELLED'.
     */
    private function resolveApplicationCancellationType(LeaveApplication $app): string
    {
        if ($app->relationLoaded('updateRequests')) {
            $approvedCancelRequest = $app->updateRequests->first(function (LeaveApplicationUpdateRequest $req): bool {
                if ($req->status !== LeaveApplicationUpdateRequest::STATUS_APPROVED) {
                    return false;
                }
                $payload = $req->requested_payload;
                $actionType = is_array($payload) ? ($payload['action_type'] ?? '') : '';
                $cancelLeave = is_array($payload) ? (bool) ($payload['cancel_leave'] ?? false) : false;
                $requestKind = is_array($payload) ? ($payload['request_kind'] ?? '') : '';

                return $actionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                    || $cancelLeave
                    || $requestKind === 'cancel';
            });
            if ($approvedCancelRequest !== null) {
                return 'APPROVED_CANCELLATION';
            }
        }

        $remarks = trim((string) ($app->remarks ?? ''));
        if (preg_match('/(?:approved\s+leave\s+cancellation|cancelled\s+via\s+approved)/i', $remarks)) {
            return 'APPROVED_CANCELLATION';
        }

        if ($app->relationLoaded('logs')) {
            $hasHrApprovedCancel = $app->logs->contains(function (LeaveApplicationLog $log): bool {
                return $log->action === LeaveApplicationLog::ACTION_HR_APPROVED
                    && preg_match('/cancel/i', (string) ($log->remarks ?? ''));
            });
            if ($hasHrApprovedCancel) {
                return 'APPROVED_CANCELLATION';
            }
        }

        return 'EMPLOYEE_CANCELLED';
    }

    /**
     * Resolve cancellation timestamp, actor, and reason.
     *
     * @return array{date: ?string, actor: string, reason: string}
     */
    private function resolveApplicationCancellationDetails(LeaveApplication $app, string $type): array
    {
        $date = null;
        $actor = '';
        $reason = '';

        if ($type === 'APPROVED_CANCELLATION') {
            if ($app->relationLoaded('updateRequests')) {
                $approvedReq = $app->updateRequests->first(function (LeaveApplicationUpdateRequest $req): bool {
                    return $req->status === LeaveApplicationUpdateRequest::STATUS_APPROVED;
                });
                if ($approvedReq) {
                    $date = $approvedReq->reviewed_at?->toIso8601String() ?? $approvedReq->updated_at?->toIso8601String();
                    $reason = (string) ($approvedReq->requested_reason ?? '');
                    if ($approvedReq->relationLoaded('reviewedByHr') && $approvedReq->reviewedByHr) {
                        $actor = (string) ($approvedReq->reviewedByHr->name ?? $approvedReq->reviewedByHr->username ?? 'HR Admin');
                    } else {
                        $actor = 'HR Admin';
                    }
                }
            }
            if (! $date && $app->relationLoaded('logs')) {
                $hrLog = $app->logs->first(function (LeaveApplicationLog $log): bool {
                    return $log->action === LeaveApplicationLog::ACTION_HR_APPROVED;
                });
                if ($hrLog) {
                    $date = $hrLog->created_at?->toIso8601String();
                }
            }
        } else {
            if ($app->relationLoaded('logs')) {
                $empLog = $app->logs->first(function (LeaveApplicationLog $log): bool {
                    return $log->action === LeaveApplicationLog::ACTION_EMPLOYEE_CANCELLED;
                });
                if ($empLog) {
                    $date = $empLog->created_at?->toIso8601String();
                    $actor = 'Employee';
                }
            }
        }

        if (! $date) {
            $date = $app->updated_at?->toIso8601String() ?? $app->created_at?->toIso8601String();
        }

        if ($reason === '') {
            $remarks = (string) ($app->remarks ?? '');
            if (preg_match('/(?:Reason:\s*|Cancelled by employee:\s*|Cancellation request submitted by employee\.\s*Reason:\s*)(.+)$/i', $remarks, $matches)) {
                $reason = trim($matches[1]);
            } elseif ($remarks !== '') {
                $reason = $remarks;
            }
        }

        if ($actor === '') {
            $actor = $type === 'APPROVED_CANCELLATION' ? 'HR / Department Admin' : 'Employee';
        }

        return [
            'date' => $date,
            'actor' => $actor,
            'reason' => $reason,
        ];
    }

    /**
     * List PENDING_HR applications (all departments).
     */
    public function hrIndex(HrLeaveApplicationIndexRequest $request): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can access this endpoint.'], 403);
        }

        $validated = $request->validated();
        $perPage = (int) ($validated['per_page'] ?? 10);
        $requestedPage = (int) ($validated['page'] ?? 1);
        $searchTokens = $this->tokenizeHrApplicationSearch($validated['search'] ?? null);
        $employmentType = trim((string) ($validated['employment_type'] ?? ''));

        $accessControl = app(\App\Services\HrAccessControlService::class);
        $hasApplicationsModule = $accessControl->hasModuleAccess($hr, \App\Services\HrAccessControlService::MODULE_APPLICATIONS);
        $hasReceivingModule = $accessControl->hasModuleAccess($hr, \App\Services\HrAccessControlService::MODULE_RECEIVING);
        $hasReleasingModule = $accessControl->hasModuleAccess($hr, \App\Services\HrAccessControlService::MODULE_RELEASING);

        if ($hasReceivingModule && ! $hasApplicationsModule && ! $hasReleasingModule) {
            $pendingReceiveOnly = true;
            $pendingReleaseOnly = false;
        } elseif ($hasReleasingModule && ! $hasApplicationsModule && ! $hasReceivingModule) {
            $pendingReceiveOnly = false;
            $pendingReleaseOnly = true;
        } else {
            $pendingReceiveOnly = filter_var($validated['pending_receive'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $pendingReleaseOnly = filter_var($validated['pending_release'] ?? false, FILTER_VALIDATE_BOOLEAN);
        }

        $query = LeaveApplication::query();

        // 1. Base Status Filtering
        if ($pendingReceiveOnly) {
            $query->where('status', LeaveApplication::STATUS_PENDING_HR);
        } elseif ($pendingReleaseOnly) {
            $query->whereIn('status', [LeaveApplication::STATUS_APPROVED, LeaveApplication::STATUS_PENDING_HR]);
        } else {
            $query->whereIn('status', [
                LeaveApplication::STATUS_PENDING_ADMIN,
                LeaveApplication::STATUS_PENDING_HR,
                LeaveApplication::STATUS_APPROVED,
                LeaveApplication::STATUS_REJECTED,
                LeaveApplication::STATUS_RECALLED,
                LeaveApplication::STATUS_CANCELLED,
            ]);
        }

        // 2. Subquery Filtering (Replacing PHP memory filtering)

        $logsTable = (new LeaveApplicationLog)->getTable();
        $updatesTable = (new LeaveApplicationUpdateRequest)->getTable();
        $appsTable = (new LeaveApplication)->getTable();

        // isPendingRelease & isPendingReceive Logic
        $cycleStatuses = [LeaveApplicationUpdateRequest::STATUS_PENDING, LeaveApplicationUpdateRequest::STATUS_APPROVED];
        $cycleSubquerySql = "lal.created_at > COALESCE((SELECT MAX(requested_at) FROM {$updatesTable} req WHERE req.leave_application_id = {$appsTable}.id AND req.status IN (?, ?) AND req.requested_payload NOT LIKE '%\"request_kind\":\"HR_APPLICATION_EDIT\"%'), '1970-01-01')";

        if ($pendingReleaseOnly) {
            $query->whereExists(function ($sub) use ($logsTable, $appsTable, $cycleSubquerySql, $cycleStatuses) {
                $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                    ->from("{$logsTable} as lal")
                    ->whereColumn('lal.leave_application_id', "{$appsTable}.id")
                    ->where('lal.action', LeaveApplicationLog::ACTION_HR_RECEIVED)
                    ->whereRaw($cycleSubquerySql, $cycleStatuses);
            })
                ->whereExists(function ($sub) use ($logsTable, $appsTable) {
                    $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                        ->from("{$logsTable} as lal")
                        ->whereColumn('lal.leave_application_id', "{$appsTable}.id")
                        ->where('lal.action', LeaveApplicationLog::ACTION_CMO_CBMO_REVIEWED);
                })
                ->whereNotExists(function ($sub) use ($logsTable, $appsTable, $cycleSubquerySql, $cycleStatuses) {
                    $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                        ->from("{$logsTable} as lal")
                        ->whereColumn('lal.leave_application_id', "{$appsTable}.id")
                        ->where('lal.action', LeaveApplicationLog::ACTION_HR_RELEASED)
                        ->whereRaw($cycleSubquerySql, $cycleStatuses);
                });
        } elseif ($pendingReceiveOnly) {
            $query->whereNotExists(function ($sub) use ($logsTable, $appsTable, $cycleSubquerySql, $cycleStatuses) {
                $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                    ->from("{$logsTable} as lal")
                    ->whereColumn('lal.leave_application_id', "{$appsTable}.id")
                    ->where('lal.action', LeaveApplicationLog::ACTION_HR_RECEIVED)
                    ->whereRaw($cycleSubquerySql, $cycleStatuses);
            });
        } else {
            $query->where(function ($q) use ($logsTable, $appsTable, $cycleSubquerySql, $cycleStatuses) {
                $q->where('status', '!=', LeaveApplication::STATUS_PENDING_HR)
                    ->orWhereExists(function ($sub) use ($logsTable, $appsTable, $cycleSubquerySql, $cycleStatuses) {
                        $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                            ->from("{$logsTable} as lal")
                            ->whereColumn('lal.leave_application_id', "{$appsTable}.id")
                            ->where('lal.action', LeaveApplicationLog::ACTION_HR_RECEIVED)
                            ->whereRaw($cycleSubquerySql, $cycleStatuses);
                    });
            });

            // Exclude pending release applications (must only display in Releasing module)
            $query->whereNot(function ($q) use ($logsTable, $appsTable, $cycleSubquerySql, $cycleStatuses) {
                $q->where('status', LeaveApplication::STATUS_APPROVED)
                    ->whereExists(function ($sub) use ($logsTable, $appsTable, $cycleSubquerySql, $cycleStatuses) {
                        $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                            ->from("{$logsTable} as lal")
                            ->whereColumn('lal.leave_application_id', "{$appsTable}.id")
                            ->where('lal.action', LeaveApplicationLog::ACTION_HR_RECEIVED)
                            ->whereRaw($cycleSubquerySql, $cycleStatuses);
                    })
                    ->whereExists(function ($sub) use ($logsTable, $appsTable) {
                        $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                            ->from("{$logsTable} as lal")
                            ->whereColumn('lal.leave_application_id', "{$appsTable}.id")
                            ->where('lal.action', LeaveApplicationLog::ACTION_CMO_CBMO_REVIEWED);
                    })
                    ->whereNotExists(function ($sub) use ($logsTable, $appsTable, $cycleSubquerySql, $cycleStatuses) {
                        $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                            ->from("{$logsTable} as lal")
                            ->whereColumn('lal.leave_application_id', "{$appsTable}.id")
                            ->where('lal.action', LeaveApplicationLog::ACTION_HR_RELEASED)
                            ->whereRaw($cycleSubquerySql, $cycleStatuses);
                    });
            });
        }

        // isCancelledForHrQueue Logic
        $query->where(function ($q) use ($logsTable, $appsTable) {
            $q->where('status', '!=', LeaveApplication::STATUS_CANCELLED)
                ->where(function ($q2) {
                    $q2->whereNull('remarks')->orWhere('remarks', 'NOT LIKE', 'cancelled%');
                })
                ->whereNotExists(function ($sub) use ($logsTable, $appsTable) {
                    $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                        ->from("{$logsTable} as lal")
                        ->whereColumn('lal.leave_application_id', "{$appsTable}.id")
                        ->where('lal.remarks', 'LIKE', 'cancelled%');
                });
        });

        // isRejectedBeforeHrQueue Logic
        $query->whereNot(function ($q) use ($logsTable, $appsTable) {
            $q->where('status', LeaveApplication::STATUS_REJECTED)
                ->where(function ($q2) {
                    $q2->whereNull('hr_id')->orWhere('hr_id', '<=', 0);
                })
                ->whereNotExists(function ($sub) use ($logsTable, $appsTable) {
                    $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                        ->from("{$logsTable} as lal")
                        ->whereColumn('lal.leave_application_id', "{$appsTable}.id")
                        ->where('lal.action', LeaveApplicationLog::ACTION_HR_REJECTED)
                        ->whereRaw('UPPER(lal.performed_by_type) = ?', [LeaveApplicationLog::PERFORMER_HR]);
                });
        });

        // hasPendingApprovedUpdateRequest Logic (for PENDING_ADMIN)
        $query->whereNot(function ($q) use ($updatesTable, $appsTable) {
            $q->where('status', LeaveApplication::STATUS_PENDING_ADMIN)
                ->whereNotExists(function ($sub) use ($updatesTable, $appsTable) {
                    $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                        ->from("{$updatesTable} as req")
                        ->whereColumn('req.leave_application_id', "{$appsTable}.id")
                        ->where('req.status', LeaveApplicationUpdateRequest::STATUS_PENDING);
                });
        });

        // 3. Search Tokens (Replacing matchesHrApplicationFilters)
        if ($searchTokens !== []) {
            $query->where(function ($q) use ($searchTokens) {
                foreach ($searchTokens as $token) {
                    $q->where(function ($sub) use ($token) {
                        $likeToken = "%{$token}%";
                        $sub->where('id', 'like', $likeToken)
                            ->orWhere('employee_control_no', 'like', $likeToken)
                            ->orWhere('employee_name', 'like', $likeToken)
                            ->orWhere('status', 'like', $likeToken)
                            ->orWhere('total_days', 'like', $likeToken)
                            ->orWhereHas('applicantAdmin', function ($qAdmin) use ($likeToken) {
                                $qAdmin->where('full_name', 'like', $likeToken)
                                    ->orWhereHas('department', function ($qDept) use ($likeToken) {
                                        $qDept->where('name', 'like', $likeToken);
                                    });
                            })
                            ->orWhereHas('leaveType', function ($qType) use ($likeToken) {
                                $qType->where('name', 'like', $likeToken);
                            });
                    });
                }
            });
        }

        // Note: Employment Type filter involves external HRIS data which is hard to query in SQL without a join.
        // It's applied after pagination below if needed, though mostly obsolete if search narrows results.

        // 4. Database-level Sorting (Approximating sortLeaveApplicationsForHrQueue)
        $query->orderByRaw("
            CASE
                WHEN status IN ('PENDING_HR', 'PENDING_ADMIN') OR status LIKE '%PENDING%' THEN 1
                WHEN status = 'APPROVED' THEN 2
                WHEN status = 'REJECTED' THEN 3
                WHEN status = 'RECALLED' THEN 4
                ELSE 5
            END ASC
        ")->orderBy('created_at', 'ASC')->orderBy('id', 'ASC');

        // 5. Database Pagination
        \Illuminate\Support\Facades\DB::unprepared('SET TRANSACTION ISOLATION LEVEL READ UNCOMMITTED');
        try {
            $paginator = $query->paginate($perPage, ['*'], 'page', $requestedPage);
            $pageApplications = $paginator->getCollection();
        } finally {
            \Illuminate\Support\Facades\DB::unprepared('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        // 6. Late Eager Loading
        $pageApplications->load(['leaveType', 'applicantAdmin.department', 'updateRequests', 'logs']);

        // 7. Process HRIS Directory and Employment Type for the paginated slice
        HrisEmployee::directoryByControlNos(
            $pageApplications
                ->pluck('employee_control_no')
                ->filter()
                ->unique()
                ->values()
                ->all()
        );

        if ($employmentType !== '') {
            $pageApplications = $pageApplications->filter(function (LeaveApplication $application) use ($employmentType) {
                $employee = $this->resolveApplicationEmployee($application);

                return LeaveType::normalizeEmploymentStatusKey($employee?->status) === $employmentType;
            })->values();
        }

        $formattedApplications = $pageApplications
            ->map(fn (LeaveApplication $app): array => $this->formatApplication($app))
            ->values();

        return response()->json([
            'applications' => $formattedApplications,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function tokenizeHrApplicationSearch(mixed $search): array
    {
        $normalizedSearch = $this->normalizeHrApplicationSearchValue($search);
        if ($normalizedSearch === '') {
            return [];
        }

        return array_values(array_filter(explode(' ', $normalizedSearch)));
    }

    /**
     * @param  array<int, string>  $searchTokens
     */
    private function matchesHrApplicationFilters(
        LeaveApplication $application,
        array $searchTokens,
        string $employmentType
    ): bool {
        $employee = $this->resolveApplicationEmployee($application);

        if (
            $employmentType !== ''
            && LeaveType::normalizeEmploymentStatusKey($employee?->status) !== $employmentType
        ) {
            return false;
        }

        if ($searchTokens === []) {
            return true;
        }

        $queueMeta = $this->resolveLeaveHrQueueMeta($application);
        $selectedDates = collect($application->resolvedSelectedDates() ?? [])
            ->flatMap(fn (string $date): array => [
                $date,
                \Carbon\CarbonImmutable::parse($date)->format('F j Y'),
            ])
            ->all();
        $searchableValues = [
            'application',
            $application->id,
            $application->employee_control_no,
            $application->employee_name,
            $application->applicantAdmin?->full_name,
            $this->formatEmployeeFullName($employee),
            $employee?->office,
            $employee?->officeAcronym,
            $application->applicantAdmin?->department?->name,
            $application->leaveType?->name,
            $application->status,
            $this->statusToFrontend((string) $application->status),
            $queueMeta['group_status'] ?? null,
            $queueMeta['stage_key'] ?? null,
            $this->hrQueueStageSearchLabel((string) ($queueMeta['stage_key'] ?? '')),
            $application->total_days,
            self::formatDays($application->total_days),
            $application->created_at?->toDateString(),
            $application->created_at?->format('F j Y'),
            $application->start_date?->toDateString(),
            $application->start_date?->format('F j Y'),
            $application->end_date?->toDateString(),
            $application->end_date?->format('F j Y'),
            ...$selectedDates,
        ];
        $haystack = $this->normalizeHrApplicationSearchValue(implode(' ', array_filter(
            $searchableValues,
            static fn (mixed $value): bool => $value !== null && $value !== ''
        )));

        foreach ($searchTokens as $searchToken) {
            if (! str_contains($haystack, $searchToken)) {
                return false;
            }
        }

        return true;
    }

    private function normalizeHrApplicationSearchValue(mixed $value): string
    {
        $normalized = mb_strtolower(trim((string) ($value ?? '')));
        $normalized = preg_replace('/[^a-z0-9]+/u', ' ', $normalized);

        return is_string($normalized) ? trim($normalized) : '';
    }

    private function hrQueueStageSearchLabel(string $stageKey): string
    {
        return match ($stageKey) {
            'PENDING_ADMIN', 'PENDING_ADMIN_REVIEW' => 'Department Recommendation',
            'PENDING_HR_RECEIVE' => 'Pending Receive Pending Update Receive',
            'PENDING_HR_REVIEW' => 'CHRMO Certification Pending Update Review',
            'PENDING_CMO_CBMO_REVIEW' => 'CMO CVMO Review',
            'PENDING_RELEASE' => 'Pending Release Pending Update Release',
            default => '',
        };
    }

    private function hasHrReceivedForQueue(LeaveApplication $application): bool
    {
        $cycleRequestedAt = $this->hasPendingApprovedUpdateRequest($application)
            ? $this->resolvePendingApprovedUpdateCycleRequestedAt($application)
            : null;

        return $this->resolveLatestHrActionLogForCycle(
            $application,
            LeaveApplicationLog::ACTION_HR_RECEIVED,
            $cycleRequestedAt
        ) instanceof LeaveApplicationLog;
    }

    private function hasHrReleasedForQueue(LeaveApplication $application): bool
    {
        return $this->resolveLatestHrActionLogForCycle(
            $application,
            LeaveApplicationLog::ACTION_HR_RELEASED,
            $this->resolveLatestApprovedUpdateCycleRequestedAt($application)
        ) instanceof LeaveApplicationLog;
    }

    private function hasCmoCbmoReviewedForQueue(LeaveApplication $application): bool
    {
        return $this->resolveLatestHrActionLogForCycle(
            $application,
            LeaveApplicationLog::ACTION_CMO_CBMO_REVIEWED,
            $this->resolveLatestApprovedUpdateCycleRequestedAt($application)
        ) instanceof LeaveApplicationLog;
    }

    private function resolveLeaveQueueCreatedTimestamp(LeaveApplication $application): int
    {
        $createdAt = $application->created_at;
        if ($createdAt instanceof \DateTimeInterface) {
            return (int) $createdAt->getTimestamp();
        }

        $rawCreatedAt = trim((string) ($createdAt ?? ''));
        if ($rawCreatedAt !== '') {
            $parsed = strtotime($rawCreatedAt);
            if ($parsed !== false) {
                return (int) $parsed;
            }
        }

        return PHP_INT_MAX;
    }

    private function resolveLeaveHrQueueMeta(LeaveApplication $application): array
    {
        $rawStatus = strtoupper(trim((string) ($application->status ?? '')));
        $groupStatus = self::QUEUE_GROUP_OTHER;
        $stageKey = '';

        if ($rawStatus === LeaveApplication::STATUS_PENDING_HR) {
            $groupStatus = self::QUEUE_GROUP_PENDING;
            $stageKey = $this->hasHrReceivedForQueue($application)
                ? 'PENDING_HR_REVIEW'
                : 'PENDING_HR_RECEIVE';
        } elseif ($rawStatus === LeaveApplication::STATUS_PENDING_ADMIN) {
            $groupStatus = self::QUEUE_GROUP_PENDING;
            $stageKey = $this->hasPendingApprovedUpdateRequest($application)
                ? 'PENDING_ADMIN_REVIEW'
                : 'PENDING_ADMIN';
        } elseif ($rawStatus === LeaveApplication::STATUS_APPROVED) {
            if ($this->hasHrReleasedForQueue($application)) {
                $groupStatus = self::QUEUE_GROUP_APPROVED;
            } elseif (! $this->hasCmoCbmoReviewedForQueue($application)) {
                $groupStatus = self::QUEUE_GROUP_PENDING;
                $stageKey = 'PENDING_CMO_CBMO_REVIEW';
            } else {
                $groupStatus = self::QUEUE_GROUP_PENDING;
                $stageKey = 'PENDING_RELEASE';
            }
        } elseif ($rawStatus === LeaveApplication::STATUS_REJECTED) {
            $groupStatus = self::QUEUE_GROUP_REJECTED;
        } elseif ($rawStatus === LeaveApplication::STATUS_RECALLED) {
            $groupStatus = self::QUEUE_GROUP_RECALLED;
        } elseif (str_contains($rawStatus, 'PENDING')) {
            $groupStatus = self::QUEUE_GROUP_PENDING;
            $stageKey = 'PENDING';
        }

        $groupPriority = self::QUEUE_GROUP_PRIORITY[$groupStatus] ?? self::QUEUE_GROUP_PRIORITY[self::QUEUE_GROUP_OTHER];
        $stagePriority = $groupStatus === self::QUEUE_GROUP_PENDING
            ? (self::QUEUE_STAGE_PRIORITY[$stageKey !== '' ? $stageKey : 'PENDING'] ?? self::QUEUE_STAGE_PRIORITY['PENDING'])
            : self::QUEUE_NON_PENDING_STAGE_PRIORITY;

        return [
            'group_status' => $groupStatus,
            'group_priority' => $groupPriority,
            'stage_key' => $stageKey,
            'stage_priority' => $stagePriority,
            'created_at_timestamp' => $this->resolveLeaveQueueCreatedTimestamp($application),
        ];
    }

    private function sortLeaveApplicationsForHrQueue(Collection $applications): Collection
    {
        return $applications
            ->sort(function (LeaveApplication $left, LeaveApplication $right): int {
                $leftQueueMeta = $this->resolveLeaveHrQueueMeta($left);
                $rightQueueMeta = $this->resolveLeaveHrQueueMeta($right);
                $leftGroupStatus = (string) $leftQueueMeta['group_status'];
                $rightGroupStatus = (string) $rightQueueMeta['group_status'];

                $groupPriorityDiff = ((int) $leftQueueMeta['group_priority']) <=> ((int) $rightQueueMeta['group_priority']);
                if ($groupPriorityDiff !== 0) {
                    return $groupPriorityDiff;
                }

                if (
                    $leftGroupStatus === self::QUEUE_GROUP_PENDING
                    && $rightGroupStatus === self::QUEUE_GROUP_PENDING
                ) {
                    $stagePriorityDiff = ((int) $leftQueueMeta['stage_priority']) <=> ((int) $rightQueueMeta['stage_priority']);
                    if ($stagePriorityDiff !== 0) {
                        return $stagePriorityDiff;
                    }
                }

                $createdAtDiff = ((int) $leftQueueMeta['created_at_timestamp']) <=> ((int) $rightQueueMeta['created_at_timestamp']);
                if ($createdAtDiff !== 0) {
                    $isLifoGroup = in_array($leftGroupStatus, [
                        self::QUEUE_GROUP_APPROVED,
                        self::QUEUE_GROUP_REJECTED,
                        self::QUEUE_GROUP_RECALLED,
                    ], true)
                        && $leftGroupStatus === $rightGroupStatus;

                    return $isLifoGroup ? (-1 * $createdAtDiff) : $createdAtDiff;
                }

                $idDiff = ((int) ($left->id ?? 0)) <=> ((int) ($right->id ?? 0));
                if ($idDiff === 0) {
                    return 0;
                }

                $isLifoGroup = in_array($leftGroupStatus, [
                    self::QUEUE_GROUP_APPROVED,
                    self::QUEUE_GROUP_REJECTED,
                    self::QUEUE_GROUP_RECALLED,
                ], true)
                    && $leftGroupStatus === $rightGroupStatus;

                return $isLifoGroup ? (-1 * $idDiff) : $idDiff;
            })
            ->values();
    }

    public function hrShow(Request $request, int $id): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can access this endpoint.'], 403);
        }

        $application = LeaveApplication::query()
            ->with(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])
            ->where(function ($query): void {
                $query
                    ->where('status', '!=', LeaveApplication::STATUS_PENDING_ADMIN)
                    ->orWhere(function ($nestedQuery): void {
                        $nestedQuery
                            ->where('status', LeaveApplication::STATUS_PENDING_ADMIN)
                            ->whereHas('updateRequests', function ($updateRequestQuery): void {
                                $updateRequestQuery
                                    ->where('status', LeaveApplicationUpdateRequest::STATUS_PENDING)
                                    ->whereRaw(
                                        'UPPER(LTRIM(RTRIM(COALESCE(previous_status, ?)))) = ?',
                                        ['', LeaveApplication::STATUS_APPROVED]
                                    );
                            });
                    });
            })
            ->find($id);

        if (! $application) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        $actorDirectory = $this->buildWorkflowActorDirectory([$application]);
        $workflowPayload = $this->formatErmsApplication($application, $actorDirectory);
        $detailPayload = $this->formatApplication($application, $actorDirectory);

        return response()->json([
            'application' => array_replace($workflowPayload, $detailPayload),
        ]);
    }

    public function hrVerifyDocument(HrVerifyLeaveApplicationDocumentRequest $request): JsonResponse
    {
        $decodedToken = $this->documentVerificationService->decode((string) $request->validated('token'));
        if ($decodedToken === null) {
            return response()->json([
                'message' => 'The leave application QR code is invalid or has been altered.',
                'verification' => [
                    'status' => 'invalid',
                    'token_valid' => false,
                    'document_current' => false,
                    'can_receive' => false,
                ],
            ], 422);
        }

        $application = LeaveApplication::query()
            ->with(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])
            ->find($decodedToken['application_id']);

        if (! $application) {
            return response()->json([
                'message' => 'The verified QR code refers to a leave application that no longer exists.',
                'verification' => [
                    'status' => 'not_found',
                    'token_valid' => true,
                    'document_current' => false,
                    'can_receive' => false,
                ],
            ], 404);
        }

        $documentCurrent = $this->documentVerificationService->isCurrent(
            $application,
            $decodedToken['fingerprint']
        );
        $receivedLog = $application->logs->first(
            fn (LeaveApplicationLog $log): bool => $log->action === LeaveApplicationLog::ACTION_HR_RECEIVED
                && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
        );
        $releasedLog = $application->logs->first(
            fn (LeaveApplicationLog $log): bool => $log->action === LeaveApplicationLog::ACTION_HR_RELEASED
                && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
        );
        $cmoCbmoReviewedLog = $application->logs->first(
            fn (LeaveApplicationLog $log): bool => $log->action === LeaveApplicationLog::ACTION_CMO_CBMO_REVIEWED
                && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
        );
        $canReceiveByStatus = $application->status !== LeaveApplication::STATUS_PENDING_ADMIN
            || $this->isPendingApprovedUpdateRequest($application);
        $isCancelled = $application->status === LeaveApplication::STATUS_CANCELLED
            || $application->logs->contains(
                fn (LeaveApplicationLog $log): bool => $this->isCancelledRemark($log->remarks)
            ) || $this->isCancelledRemark($application->remarks);
        $currentVerification = $this->documentVerificationService->issue($application);
        $actorDirectory = $this->buildWorkflowActorDirectory([$application]);

        $canRelease = $documentCurrent
            && $releasedLog === null
            && $receivedLog !== null
            && $cmoCbmoReviewedLog !== null
            && $canReceiveByStatus
            && ! $isCancelled;

        return response()->json([
            'message' => $documentCurrent
                ? 'The QR code is valid. Compare the printed form with the official application details before receiving or releasing it.'
                : 'The QR code is authentic, but the printed form is no longer the current application version.',
            'verification' => [
                'status' => $documentCurrent ? 'verified' : 'outdated',
                'token_valid' => true,
                'document_current' => $documentCurrent,
                'scanned_reference' => $this->documentVerificationService->reference(
                    (int) $decodedToken['application_id'],
                    (string) $decodedToken['fingerprint']
                ),
                'current_reference' => $currentVerification['reference'],
                'format_version' => $decodedToken['format_version'],
                'already_received' => $receivedLog !== null,
                'already_released' => $releasedLog !== null,
                'has_cmo_cbmo_review' => $cmoCbmoReviewedLog !== null,
                'can_receive' => $documentCurrent && $receivedLog === null && $canReceiveByStatus && ! $isCancelled,
                'can_release' => $canRelease,
                'checked_at' => now()->toIso8601String(),
            ],
            'application' => $this->formatErmsApplication($application, $actorDirectory),
        ]);
    }

    public function hrViewAttachment(Request $request, int $id)
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can access this endpoint.'], 403);
        }

        $application = LeaveApplication::query()
            ->where(function ($query): void {
                $query
                    ->where('status', '!=', LeaveApplication::STATUS_PENDING_ADMIN)
                    ->orWhere(function ($nestedQuery): void {
                        $nestedQuery
                            ->where('status', LeaveApplication::STATUS_PENDING_ADMIN)
                            ->whereHas('updateRequests', function ($updateRequestQuery): void {
                                $updateRequestQuery
                                    ->where('status', LeaveApplicationUpdateRequest::STATUS_PENDING)
                                    ->whereRaw(
                                        'UPPER(LTRIM(RTRIM(COALESCE(previous_status, ?)))) = ?',
                                        ['', LeaveApplication::STATUS_APPROVED]
                                    );
                            });
                    });
            })
            ->find($id);
        if (! $application) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        return $this->streamApplicationAttachment($application);
    }

    public function hrApplicationEditRequests(Request $request): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can view application edit requests.'], 403);
        }

        if (! $this->isHrAccessControlOwner($hr)) {
            return response()->json(['message' => 'Only HR Admin accounts can view application edit requests.'], 403);
        }

        $status = strtoupper(trim((string) $request->query('status', LeaveApplicationUpdateRequest::STATUS_PENDING)));
        $allowedStatuses = [
            LeaveApplicationUpdateRequest::STATUS_PENDING,
            LeaveApplicationUpdateRequest::STATUS_APPROVED,
            LeaveApplicationUpdateRequest::STATUS_REJECTED,
            'ALL',
        ];
        if (! in_array($status, $allowedStatuses, true)) {
            $status = LeaveApplicationUpdateRequest::STATUS_PENDING;
        }

        $query = LeaveApplicationUpdateRequest::query()
            ->with(['leaveApplication.leaveType', 'reviewedByHr'])
            ->latest('id');

        if ($status !== 'ALL') {
            $query->where('status', $status);
        }

        $requests = $query
            ->limit(500)
            ->get()
            ->filter(fn (LeaveApplicationUpdateRequest $editRequest): bool => $this->isHrApplicationEditRequestRecord($editRequest))
            ->values();

        return response()->json([
            'requests' => $requests
                ->map(fn (LeaveApplicationUpdateRequest $editRequest): array => $this->formatHrApplicationEditRequest($editRequest))
                ->all(),
            'count' => $requests->count(),
        ]);
    }

    public function hrSaveApplicationEdit(Request $request, int $id): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can edit leave applications.'], 403);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'pay_status_rows' => ['nullable', 'array', 'min:1'],
            'payStatusRows' => ['nullable', 'array', 'min:1'],
            'selected_dates' => ['nullable', 'array', 'min:1'],
            'selectedDates' => ['nullable', 'array', 'min:1'],
            'selected_date_pay_status' => ['nullable', 'array'],
            'selectedDatePayStatus' => ['nullable', 'array'],
            'selected_date_coverage' => ['nullable', 'array'],
            'selectedDateCoverage' => ['nullable', 'array'],
            'selected_date_half_day_portion' => ['nullable', 'array'],
            'selectedDateHalfDayPortion' => ['nullable', 'array'],
            'deductible_days_by_date' => ['nullable', 'array'],
            'without_pay_days_by_date' => ['nullable', 'array'],
            'allow_sl_vl_cross_deduction' => ['nullable', 'boolean'],
        ]);

        $app = LeaveApplication::query()
            ->with(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])
            ->find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        if (! in_array($app->status, [LeaveApplication::STATUS_PENDING_HR, LeaveApplication::STATUS_APPROVED], true)) {
            return response()->json([
                'message' => 'Only Pending HR and Approved applications can be edited by HR.',
            ], 422);
        }

        if ((bool) $app->is_monetization) {
            return response()->json([
                'message' => 'Monetization applications are not supported by this edit form.',
            ], 422);
        }

        $normalizedPayload = $this->normalizeHrApplicationEditPayload($request->input(), $app);
        if ($normalizedPayload instanceof JsonResponse) {
            return $normalizedPayload;
        }

        $reason = $this->trimNullableString($validated['reason'] ?? null);

        $existingPendingHrStaffEditRequest = LeaveApplicationUpdateRequest::query()
            ->where('leave_application_id', (int) $app->id)
            ->where('status', LeaveApplicationUpdateRequest::STATUS_PENDING)
            ->latest('id')
            ->get()
            ->first(fn (LeaveApplicationUpdateRequest $editRequest): bool => $this->isHrApplicationEditRequestRecord($editRequest));

        if ($existingPendingHrStaffEditRequest instanceof LeaveApplicationUpdateRequest) {
            return response()->json([
                'message' => 'This application already has a pending HR staff edit request. Please approve or reject it first.',
            ], 422);
        }

        $pendingEmployeeUpdateRequest = LeaveApplicationUpdateRequest::query()
            ->where('leave_application_id', (int) $app->id)
            ->where('status', LeaveApplicationUpdateRequest::STATUS_PENDING)
            ->latest('id')
            ->get()
            ->first(fn (LeaveApplicationUpdateRequest $editRequest): bool => ! $this->isHrApplicationEditRequestRecord($editRequest));

        if ($pendingEmployeeUpdateRequest instanceof LeaveApplicationUpdateRequest) {
            return response()->json([
                'message' => 'This application has a pending employee update request. Please review the update request first.',
            ], 422);
        }

        if ($this->isHrAccessControlOwner($hr)) {
            $applied = $this->applyHrApplicationEdit(
                $app,
                $hr,
                $normalizedPayload,
                $reason,
                null,
                $this->trimNullableString($validated['remarks'] ?? null)
            );

            if ($applied instanceof JsonResponse) {
                return $applied;
            }

            return response()->json([
                'message' => 'Application edit applied successfully.',
                'application' => $this->formatApplication($applied->fresh(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])),
            ]);
        }

        $editRequest = DB::transaction(function () use ($app, $hr, $normalizedPayload, $reason): LeaveApplicationUpdateRequest {
            $payload = $this->withHrApplicationEditRequestMeta($normalizedPayload);

            $editRequest = LeaveApplicationUpdateRequest::create([
                'leave_application_id' => $app->id,
                'employee_control_no' => $app->employee_control_no,
                'employee_name' => $this->resolveEmployeeDisplayName($app),
                'requested_payload' => $payload,
                'requested_reason' => $reason,
                'previous_status' => $app->status,
                'requested_by_control_no' => $this->formatHrEditRequestActor($hr),
                'requested_at' => now(),
                'status' => LeaveApplicationUpdateRequest::STATUS_PENDING,
            ]);

            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_HR_APPLICATION_EDIT_REQUESTED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                'performed_by_id' => $hr->id,
                'remarks' => $reason ?? 'HR application override.',
                'created_at' => now(),
            ]);

            return $editRequest;
        });

        $editRequest->load(['leaveApplication.leaveType', 'reviewedByHr']);

        return response()->json([
            'message' => 'Application edit request submitted for HR Admin approval.',
            'edit_request' => $this->formatHrApplicationEditRequest($editRequest),
        ], 201);
    }

    public function hrApproveApplicationEditRequest(Request $request, int $id): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can approve application edit requests.'], 403);
        }

        if (! $this->isHrAccessControlOwner($hr)) {
            return response()->json(['message' => 'Only HR Admin accounts can approve application edit requests.'], 403);
        }

        $validated = $request->validate([
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $editRequest = LeaveApplicationUpdateRequest::query()
            ->with(['leaveApplication.leaveType', 'reviewedByHr'])
            ->find($id);
        if (! $editRequest || ! $this->isHrApplicationEditRequestRecord($editRequest)) {
            return response()->json(['message' => 'Application edit request not found.'], 404);
        }

        if (strtoupper(trim((string) $editRequest->status)) !== LeaveApplicationUpdateRequest::STATUS_PENDING) {
            return response()->json(['message' => 'Only pending application edit requests can be approved.'], 422);
        }

        $app = $editRequest->leaveApplication;
        if (! $app instanceof LeaveApplication) {
            return response()->json(['message' => 'Leave application for this edit request no longer exists.'], 404);
        }

        if (! in_array($app->status, [LeaveApplication::STATUS_PENDING_HR, LeaveApplication::STATUS_APPROVED], true)) {
            return response()->json([
                'message' => 'Only Pending HR and Approved applications can receive an approved HR edit.',
            ], 422);
        }

        $normalizedPayload = $this->normalizeHrApplicationEditPayload(
            is_array($editRequest->requested_payload) ? $editRequest->requested_payload : [],
            $app
        );
        if ($normalizedPayload instanceof JsonResponse) {
            return $normalizedPayload;
        }

        $applied = $this->applyHrApplicationEdit(
            $app,
            $hr,
            $normalizedPayload,
            $this->trimNullableString($editRequest->requested_reason) ?? 'Approved HR staff edit request.',
            $editRequest,
            $this->trimNullableString($validated['remarks'] ?? null)
        );

        if ($applied instanceof JsonResponse) {
            return $applied;
        }

        $editRequest->refresh()->load(['leaveApplication.leaveType', 'reviewedByHr']);

        return response()->json([
            'message' => 'Application edit request approved and applied.',
            'edit_request' => $this->formatHrApplicationEditRequest($editRequest),
            'application' => $this->formatApplication($applied->fresh(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])),
        ]);
    }

    public function hrRejectApplicationEditRequest(Request $request, int $id): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can reject application edit requests.'], 403);
        }

        if (! $this->isHrAccessControlOwner($hr)) {
            return response()->json(['message' => 'Only HR Admin accounts can reject application edit requests.'], 403);
        }

        $validated = $request->validate([
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $editRequest = LeaveApplicationUpdateRequest::query()
            ->with(['leaveApplication.leaveType', 'reviewedByHr'])
            ->find($id);
        if (! $editRequest || ! $this->isHrApplicationEditRequestRecord($editRequest)) {
            return response()->json(['message' => 'Application edit request not found.'], 404);
        }

        if (strtoupper(trim((string) $editRequest->status)) !== LeaveApplicationUpdateRequest::STATUS_PENDING) {
            return response()->json(['message' => 'Only pending application edit requests can be rejected.'], 422);
        }

        DB::transaction(function () use ($editRequest, $hr, $validated): void {
            $editRequest->update([
                'status' => LeaveApplicationUpdateRequest::STATUS_REJECTED,
                'reviewed_by_hr_id' => $hr->id,
                'reviewed_at' => now(),
                'review_remarks' => $this->trimNullableString($validated['remarks'] ?? null),
            ]);

            LeaveApplicationLog::create([
                'leave_application_id' => $editRequest->leave_application_id,
                'action' => LeaveApplicationLog::ACTION_HR_APPLICATION_EDIT_REQUEST_REJECTED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                'performed_by_id' => $hr->id,
                'remarks' => $this->trimNullableString($validated['remarks'] ?? null) ?? 'Rejected HR staff edit request.',
                'created_at' => now(),
            ]);
        });

        $editRequest->refresh()->load(['leaveApplication.leaveType', 'reviewedByHr']);

        return response()->json([
            'message' => 'Application edit request rejected.',
            'edit_request' => $this->formatHrApplicationEditRequest($editRequest),
        ]);
    }

    /**
     * HR may override WP/WOP only during the initial CHRMO certification stage.
     */
    public function hrUpdatePayStatus(Request $request, int $id): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can override pay status.'], 403);
        }

        $validated = $request->validate([
            'pay_mode' => ['nullable', 'string', 'in:WP,WOP'],
            'allow_sl_vl_cross_deduction' => ['nullable', 'boolean'],
            'selected_date_pay_status' => ['nullable', 'array'],
            'selected_date_pay_status.*' => ['nullable', 'string', 'in:WP,WOP'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $app = LeaveApplication::query()
            ->with(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])
            ->find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        if ($app->status !== LeaveApplication::STATUS_PENDING_HR || $this->hasPendingApprovedUpdateRequest($app)) {
            return response()->json([
                'message' => 'WOP/WP can only be overridden during CHRMO Certification before final approval.',
            ], 422);
        }

        if ((bool) $app->is_monetization) {
            return response()->json([
                'message' => 'Monetization applications must remain with pay.',
            ], 422);
        }

        $leaveType = $app->leaveType ?? LeaveType::find((int) $app->leave_type_id);
        if (! $leaveType) {
            return response()->json([
                'message' => 'Selected leave type is no longer available.',
            ], 422);
        }
        $app->setRelation('leaveType', $leaveType);

        $selectedDates = $app->resolvedSelectedDates();
        if (! is_array($selectedDates) || $selectedDates === []) {
            return response()->json([
                'message' => 'This application has no selected dates available for pay status override.',
            ], 422);
        }

        $requestedPayStatus = $this->normalizeSelectedDatePayStatusMap(
            array_key_exists('selected_date_pay_status', $validated)
                ? $validated['selected_date_pay_status']
                : $request->input('selected_date_pay_status')
        );
        $requestedAllowSlVlCrossDeduction = $this->resolveRequestSlVlCrossDeductionFlag(
            $request,
            $validated,
            (bool) ($app->allow_sl_vl_cross_deduction ?? false)
        );
        $requestedPayMode = $this->resolveRequestedPayMode(
            $request,
            $validated,
            false,
            $app->pay_mode ?? LeaveApplication::PAY_MODE_WITH_PAY
        );
        $requestedPayStatus = $this->compactSelectedDatePayStatusMap(
            $requestedPayStatus,
            $selectedDates,
            $requestedPayMode
        );

        $policyResolution = $this->applyRegularLeavePolicy(
            $leaveType,
            (float) $app->total_days,
            $selectedDates,
            is_array($app->selected_date_coverage) ? $app->selected_date_coverage : null,
            $requestedPayStatus,
            $requestedPayMode,
            false,
            (bool) ($app->attachment_submitted ?? false),
            $this->trimNullableString($app->attachment_reference ?? null),
            false,
            $app->created_at ?? null,
            $app->start_date?->toDateString(),
            $app->end_date?->toDateString(),
            (string) ($app->employee_control_no ?? ''),
            true,
            $this->trimNullableString($app->details_of_leave ?? null)
        );
        if ($policyResolution instanceof JsonResponse) {
            return $policyResolution;
        }

        $requestedPayMode = $policyResolution['pay_mode'];
        $requestedPayStatus = $policyResolution['selected_date_pay_status'];
        $deductibleDays = (float) ($policyResolution['deductible_days'] ?? 0.0);
        $ctoDeductedHours = ($policyResolution['cto_deducted_hours'] ?? null) !== null
            ? (float) $policyResolution['cto_deducted_hours']
            : null;
        $resolvedAllowSlVlCrossDeduction = false;
        $linkedForcedLeaveReservedDays = 0.0;
        $linkedVacationLeaveReservedDays = 0.0;
        $linkedSickLeaveReservedDays = 0.0;
        $sourcePayMode = $this->normalizePayMode($app->pay_mode ?? null, false);
        $sourceDeductibleDays = $this->resolveApplicationDeductibleDays($app);
        $sourceDeductsBalance = $this->applicationDeductsEmployeeBalance(
            false,
            $leaveType,
            $sourcePayMode
        );
        $sourcePrimaryDeduction = $sourceDeductsBalance
            ? $this->resolveStoredPrimaryLeaveDeduction($app, $leaveType, $sourceDeductibleDays)
            : 0.0;
        $sourceLinkedVacationDeduction = $sourceDeductsBalance
            ? $this->resolveStoredLinkedVacationLeaveDeduction($app, $leaveType, $sourceDeductibleDays)
            : 0.0;
        $sourceLinkedSickDeduction = $sourceDeductsBalance
            ? $this->resolveStoredLinkedSickLeaveDeduction($app)
            : 0.0;
        $effectivePrimaryAvailableBalance = $this->resolvePendingTrackedLeaveBalanceAvailableToApplication(
            $app,
            (int) $app->leave_type_id,
            $sourcePrimaryDeduction
        );

        $eligibility = $this->validateRegularLeaveEligibility(
            (string) ($app->employee_control_no ?? ''),
            (int) $app->leave_type_id,
            (float) $app->total_days,
            $requestedPayMode,
            $deductibleDays,
            $ctoDeductedHours !== null && $ctoDeductedHours > 0.0
                ? $ctoDeductedHours
                : null
        );
        if ($eligibility instanceof JsonResponse) {
            return $eligibility;
        }

        if (($eligibility['insufficient_balance'] ?? false) === true) {
            if ($this->isCtoLeaveType($leaveType, (int) $app->leave_type_id)) {
                return $this->buildInsufficientCtoBalanceResponse($eligibility);
            }

            if (LeaveType::isForcedLeaveType($leaveType, (int) $app->leave_type_id)) {
                if ($deductibleDays > $effectivePrimaryAvailableBalance + 1e-9) {
                    return $this->buildInsufficientPrimaryLeaveBalanceResponse(
                        $leaveType,
                        $effectivePrimaryAvailableBalance,
                        $deductibleDays
                    );
                }
            } elseif ($deductibleDays <= $effectivePrimaryAvailableBalance + 1e-9) {
                // This override is reusing credits already reserved by the same pending application.
            } else {
                $sickLeaveTypeId = $this->resolveSickLeaveTypeId();
                $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
                $linkedLeaveTypeId = $this->resolveSlVlCrossDeductionTargetLeaveTypeId(
                    $leaveType,
                    (int) $app->leave_type_id,
                    false,
                    true,
                    $sickLeaveTypeId,
                    $vacationLeaveTypeId
                );

                $canCrossDeduct = $linkedLeaveTypeId !== null && (
                    $requestedAllowSlVlCrossDeduction
                    || ! $request->has('allow_sl_vl_cross_deduction')
                    || (bool) ($app->allow_sl_vl_cross_deduction ?? false)
                );

                if (! $canCrossDeduct) {
                    return $this->buildInsufficientPrimaryLeaveBalanceResponse(
                        $leaveType,
                        $effectivePrimaryAvailableBalance,
                        $deductibleDays
                    );
                }

                $crossDeductionAvailableCredits = $linkedLeaveTypeId === $vacationLeaveTypeId
                    ? $this->resolvePendingTrackedLeaveBalanceAvailableToApplication(
                        $app,
                        $vacationLeaveTypeId,
                        $sourceLinkedVacationDeduction
                    )
                    : (
                        $linkedLeaveTypeId === $sickLeaveTypeId
                            ? $this->resolvePendingTrackedLeaveBalanceAvailableToApplication(
                                $app,
                                $sickLeaveTypeId,
                                $sourceLinkedSickDeduction
                            )
                            : 0.0
                    );
                $allocation = $this->resolveCreditBasedPayAllocation(
                    $selectedDates,
                    is_array($app->selected_date_coverage) ? $app->selected_date_coverage : null,
                    (float) $app->total_days,
                    $effectivePrimaryAvailableBalance,
                    $requestedPayStatus,
                    (string) ($app->employee_control_no ?? ''),
                    $leaveType,
                    $this->trimNullableString($app->details_of_leave ?? null),
                    $canCrossDeduct,
                    $crossDeductionAvailableCredits
                );

                if (
                    ($allocation['pay_mode'] ?? LeaveApplication::PAY_MODE_WITH_PAY) !== $requestedPayMode
                    || (($allocation['selected_date_pay_status'] ?? null) !== $requestedPayStatus)
                    || abs((float) ($allocation['deductible_days'] ?? 0.0) - $deductibleDays) > 0.0005
                ) {
                    return $this->buildInsufficientPrimaryLeaveBalanceResponse(
                        $leaveType,
                        $effectivePrimaryAvailableBalance,
                        $deductibleDays
                    );
                }

                $requestedPayMode = $allocation['pay_mode'];
                $requestedPayStatus = $allocation['selected_date_pay_status'];
                $deductibleDays = (float) ($allocation['deductible_days'] ?? 0.0);
                $resolvedAllowSlVlCrossDeduction = $canCrossDeduct
                    && $deductibleDays > $effectivePrimaryAvailableBalance + 1e-9;

                if ($resolvedAllowSlVlCrossDeduction) {
                    $crossBreakdown = $this->resolveSlVlCrossDeductionBreakdown(
                        $leaveType,
                        (int) $app->leave_type_id,
                        false,
                        $deductibleDays,
                        true,
                        $sickLeaveTypeId,
                        $vacationLeaveTypeId,
                        $effectivePrimaryAvailableBalance,
                        $crossDeductionAvailableCredits,
                        $selectedDates,
                        $requestedPayStatus,
                        is_array($app->selected_date_coverage) ? $app->selected_date_coverage : null,
                        (float) $app->total_days,
                        (string) ($app->employee_control_no ?? '')
                    );
                    $linkedVacationLeaveReservedDays = (float) ($crossBreakdown['linked_vacation_deduction_days'] ?? 0.0);
                    $linkedSickLeaveReservedDays = (float) ($crossBreakdown['linked_sick_deduction_days'] ?? 0.0);
                }
            }
        }

        $forcedLeaveTypeId = $this->resolveForcedLeaveTypeId();
        $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
        $linkedForcedLeaveReservedDays = $this->resolveLeaveTypeForcedLeaveDeductionDays(
            $leaveType,
            (int) $app->leave_type_id,
            false,
            $deductibleDays,
            $forcedLeaveTypeId
        );
        if (LeaveType::isForcedLeaveType($leaveType, (int) $app->leave_type_id)) {
            $linkedVacationLeaveReservedDays = round(max($deductibleDays, 0.0), 3);
        } elseif (! $resolvedAllowSlVlCrossDeduction) {
            $linkedVacationLeaveReservedDays = $this->resolveLeaveTypeVacationLeaveDeductionDays(
                $leaveType,
                (int) $app->leave_type_id,
                false,
                (float) ($app->total_days ?? $deductibleDays),
                $deductibleDays,
                $forcedLeaveTypeId,
                $vacationLeaveTypeId,
                $effectivePrimaryAvailableBalance
            );
        }

        DB::transaction(function () use (
            $app,
            $hr,
            $request,
            $requestedPayMode,
            $requestedPayStatus,
            $deductibleDays,
            $ctoDeductedHours,
            $resolvedAllowSlVlCrossDeduction,
            $linkedForcedLeaveReservedDays,
            $linkedVacationLeaveReservedDays,
            $linkedSickLeaveReservedDays
        ): void {
            $app->update([
                'pay_mode' => $requestedPayMode,
                'selected_date_pay_status' => $requestedPayStatus,
                'deductible_days' => $deductibleDays,
                'cto_deducted_hours' => $this->hasLeaveApplicationCtoHoursColumn()
                    ? $ctoDeductedHours
                    : null,
                'allow_sl_vl_cross_deduction' => $resolvedAllowSlVlCrossDeduction,
                'linked_forced_leave_deducted_days' => $linkedForcedLeaveReservedDays > 0.0
                    ? $linkedForcedLeaveReservedDays
                    : null,
                'linked_vacation_leave_deducted_days' => $linkedVacationLeaveReservedDays > 0.0
                    ? $linkedVacationLeaveReservedDays
                    : null,
                'linked_sick_leave_deducted_days' => $linkedSickLeaveReservedDays > 0.0
                    ? $linkedSickLeaveReservedDays
                    : null,
            ]);

            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_HR_PAY_STATUS_OVERRIDDEN,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                'performed_by_id' => $hr->id,
                'remarks' => $request->input('remarks') ?: 'HR updated the application pay status.',
                'created_at' => now(),
            ]);
        });

        $freshApplication = $app->fresh(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests']);
        $actorDirectory = $freshApplication
            ? $this->buildWorkflowActorDirectory([$freshApplication])
            : [];

        return response()->json([
            'message' => 'Application pay status updated.',
            'application' => $freshApplication
                ? array_replace(
                    $this->formatErmsApplication($freshApplication, $actorDirectory),
                    $this->formatApplication($freshApplication)
                )
                : null,
        ]);
    }

    /**
     * HR confirms the hard-copy leave application form was received.
     * This action is informational only and does not change approval status.
     */
    public function hrReceive(Request $request, int $id): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can confirm received applications.'], 403);
        }

        $validated = $request->validate([
            'remarks' => ['nullable', 'string', 'max:2000'],
            'verification_token' => ['nullable', 'string', 'max:255'],
        ]);

        $verificationToken = trim((string) ($validated['verification_token'] ?? ''));
        $decodedToken = null;
        if ($verificationToken !== '') {
            $decodedToken = $this->documentVerificationService->decode($verificationToken);
            if ($decodedToken === null || (int) $decodedToken['application_id'] !== $id) {
                return response()->json([
                    'message' => 'Scan and verify the QR code from this leave application form before receiving it.',
                ], 422);
            }
        }

        $app = LeaveApplication::query()
            ->with(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])
            ->find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        if ($decodedToken !== null && ! $this->documentVerificationService->isCurrent($app, (string) $decodedToken['fingerprint'])) {
            return response()->json([
                'message' => 'This printed form is outdated. Print the current leave application form and scan its QR code.',
            ], 422);
        }

        $isCancelled = $app->status === LeaveApplication::STATUS_CANCELLED
            || $app->logs->contains(
                fn (LeaveApplicationLog $log): bool => $this->isCancelledRemark($log->remarks)
            ) || $this->isCancelledRemark($app->remarks);
        if ($isCancelled) {
            return response()->json([
                'message' => 'Cannot mark as received: application is cancelled.',
            ], 422);
        }

        $isPendingApprovedUpdateRequest = $this->isPendingApprovedUpdateRequest($app);
        if ($app->status === LeaveApplication::STATUS_PENDING_ADMIN && ! $isPendingApprovedUpdateRequest) {
            return response()->json([
                'message' => "Cannot mark as received: application status is '{$app->status}'.",
            ], 422);
        }

        $receivedLog = $app->logs->first(
            fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_HR_RECEIVED
                && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
        );

        if (! $receivedLog) {
            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_HR_RECEIVED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                'performed_by_id' => $hr->id,
                'remarks' => $request->input('remarks') ?: 'Received hard copy leave application form.',
                'created_at' => now(),
            ]);
            $app->load('logs');
        }

        $actorDirectory = $this->buildWorkflowActorDirectory([$app]);

        return response()->json([
            'message' => $receivedLog
                ? 'Hard-copy receipt was already confirmed for this application.'
                : 'Hard-copy receipt confirmed.',
            'application' => $this->formatErmsApplication($app, $actorDirectory),
        ]);
    }

    /**
     * HR confirms the hard-copy leave application form was released.
     * This action is informational only and does not change approval status.
     */
    public function hrRelease(Request $request, int $id): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can confirm released applications.'], 403);
        }

        $validated = $request->validate([
            'remarks' => ['nullable', 'string', 'max:2000'],
            'verification_token' => ['nullable', 'string', 'max:255'],
        ]);

        $verificationToken = trim((string) ($validated['verification_token'] ?? ''));
        $decodedToken = null;
        if ($verificationToken !== '') {
            $decodedToken = $this->documentVerificationService->decode($verificationToken);
            if ($decodedToken === null || (int) $decodedToken['application_id'] !== $id) {
                return response()->json([
                    'message' => 'Scan and verify the QR code from this leave application form before releasing it.',
                ], 422);
            }
        }

        $app = LeaveApplication::query()
            ->with(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])
            ->find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        if ($decodedToken !== null && ! $this->documentVerificationService->isCurrent($app, (string) $decodedToken['fingerprint'])) {
            return response()->json([
                'message' => 'This printed form is outdated. Print the current leave application form and scan its QR code.',
            ], 422);
        }

        $isCancelled = $app->status === LeaveApplication::STATUS_CANCELLED
            || $app->logs->contains(
                fn (LeaveApplicationLog $log): bool => $this->isCancelledRemark($log->remarks)
            ) || $this->isCancelledRemark($app->remarks);
        if ($isCancelled) {
            return response()->json([
                'message' => 'Cannot mark as released: application is cancelled.',
            ], 422);
        }

        $isPendingApprovedUpdateRequest = $this->isPendingApprovedUpdateRequest($app);
        if ($app->status === LeaveApplication::STATUS_PENDING_ADMIN && ! $isPendingApprovedUpdateRequest) {
            return response()->json([
                'message' => "Cannot mark as released: application status is '{$app->status}'.",
            ], 422);
        }

        $releasedLog = $app->logs->first(
            fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_HR_RELEASED
                && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
        );

        if (! $releasedLog) {
            $receivedLog = $app->logs->first(
                fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_HR_RECEIVED
                    && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
            );

            if (! $receivedLog) {
                return response()->json([
                    'message' => 'Cannot mark as released before confirming receipt of the hard-copy application.',
                ], 422);
            }

            $cmoCbmoReviewedLog = $app->logs->first(
                fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_CMO_CBMO_REVIEWED
                    && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
            );

            if (! $cmoCbmoReviewedLog) {
                return response()->json([
                    'message' => 'Cannot mark as released before completing CMO/CVMO review.',
                ], 422);
            }

            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_HR_RELEASED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                'performed_by_id' => $hr->id,
                'remarks' => $request->input('remarks') ?: 'Released hard copy leave application form.',
                'created_at' => now(),
            ]);
            $app->load('logs');
        }

        $actorDirectory = $this->buildWorkflowActorDirectory([$app]);

        return response()->json([
            'message' => $releasedLog
                ? 'Hard-copy release was already confirmed for this application.'
                : 'Hard-copy release confirmed.',
            'application' => $this->formatErmsApplication($app, $actorDirectory),
        ]);
    }

    public function hrUndoReceive(Request $request, int $id): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can undo received applications.'], 403);
        }

        $app = LeaveApplication::query()
            ->with(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])
            ->find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        $cycleRequestedAt = $this->resolveCurrentHrDocumentCycleRequestedAt($app);
        $releasedLog = $this->resolveLatestHrActionLogForCycle(
            $app,
            LeaveApplicationLog::ACTION_HR_RELEASED,
            $cycleRequestedAt
        );
        if ($releasedLog instanceof LeaveApplicationLog) {
            return response()->json([
                'message' => 'Cannot undo receipt after release. Undo the release first.',
            ], 422);
        }

        $reviewedLog = $this->resolveLatestHrActionLogForCycle(
            $app,
            LeaveApplicationLog::ACTION_CMO_CBMO_REVIEWED,
            $cycleRequestedAt
        );
        if ($reviewedLog instanceof LeaveApplicationLog) {
            return response()->json([
                'message' => 'Cannot undo receipt after CMO/CVMO review has been completed.',
            ], 422);
        }

        $receivedLog = $this->resolveLatestHrActionLogForCycle(
            $app,
            LeaveApplicationLog::ACTION_HR_RECEIVED,
            $cycleRequestedAt
        );

        if ($receivedLog instanceof LeaveApplicationLog) {
            $receivedLog->delete();
            $app->load('logs');
        }

        $actorDirectory = $this->buildWorkflowActorDirectory([$app]);

        return response()->json([
            'message' => $receivedLog instanceof LeaveApplicationLog
                ? 'Hard-copy receipt was undone.'
                : 'Hard-copy receipt is not currently confirmed for this application.',
            'application' => $this->formatErmsApplication($app, $actorDirectory),
        ]);
    }

    public function hrUndoRelease(Request $request, int $id): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can undo released applications.'], 403);
        }

        $app = LeaveApplication::query()
            ->with(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])
            ->find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        $releasedLog = $this->resolveLatestHrActionLogForCycle(
            $app,
            LeaveApplicationLog::ACTION_HR_RELEASED,
            $this->resolveCurrentHrDocumentCycleRequestedAt($app)
        );

        if ($releasedLog instanceof LeaveApplicationLog) {
            $releasedLog->delete();
            $app->load('logs');
        }

        $actorDirectory = $this->buildWorkflowActorDirectory([$app]);

        return response()->json([
            'message' => $releasedLog instanceof LeaveApplicationLog
                ? 'Hard-copy release was undone.'
                : 'Hard-copy release is not currently confirmed for this application.',
            'application' => $this->formatErmsApplication($app, $actorDirectory),
        ]);
    }

    /**
     * HR records CMO/CVMO review after HR certification and before release.
     */
    public function hrCmoCbmoReview(Request $request, int $id): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can confirm CMO/CVMO review.'], 403);
        }

        $request->validate([
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $app = LeaveApplication::query()
            ->with(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])
            ->find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        if ($app->status !== LeaveApplication::STATUS_APPROVED) {
            return response()->json([
                'message' => "Cannot complete CMO/CVMO review: application status is '{$app->status}'.",
            ], 422);
        }

        $receivedLog = $app->logs->first(
            fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_HR_RECEIVED
                && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
        );

        if (! $receivedLog) {
            return response()->json([
                'message' => 'Cannot complete CMO/CVMO review before confirming receipt of the hard-copy application.',
            ], 422);
        }

        $reviewedLog = $app->logs->first(
            fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_CMO_CBMO_REVIEWED
                && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
        );

        if (! $reviewedLog) {
            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_CMO_CBMO_REVIEWED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                'performed_by_id' => $hr->id,
                'remarks' => $request->input('remarks') ?: 'CMO/CVMO review completed.',
                'created_at' => now(),
            ]);
            $app->load('logs');
            $this->smsGatewayService()->sendLeaveReadyForReleaseMessage($app);
        }

        $actorDirectory = $this->buildWorkflowActorDirectory([$app]);

        return response()->json([
            'message' => $reviewedLog
                ? 'CMO/CVMO review was already completed for this application.'
                : 'CMO/CVMO review completed.',
            'application' => $this->formatErmsApplication($app, $actorDirectory),
        ]);
    }

    /**
     * HR records batch/bulk CMO/CVMO review for multiple leave applications.
     */
    public function hrBulkCmoCbmoReview(Request $request): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can confirm CMO/CVMO review.'], 403);
        }

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['required', 'integer', 'min:1'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $ids = array_values(array_unique(array_filter(array_map('intval', $validated['ids']))));
        if (empty($ids)) {
            return response()->json(['message' => 'No valid application IDs provided.'], 422);
        }

        $remarks = trim((string) ($validated['remarks'] ?? '')) ?: 'CMO/CVMO review completed.';

        $applications = LeaveApplication::query()
            ->with(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])
            ->whereIn('id', $ids)
            ->get();

        $processedIds = [];
        $skippedCount = 0;
        $now = now();

        foreach ($applications as $app) {
            if ($app->status !== LeaveApplication::STATUS_APPROVED) {
                $skippedCount++;

                continue;
            }

            $receivedLog = $app->logs->first(
                fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_HR_RECEIVED
                    && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
            );

            if (! $receivedLog) {
                $skippedCount++;

                continue;
            }

            $reviewedLog = $app->logs->first(
                fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_CMO_CBMO_REVIEWED
                    && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
            );

            if ($reviewedLog) {
                $processedIds[] = (int) $app->id;

                continue;
            }

            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_CMO_CBMO_REVIEWED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                'performed_by_id' => $hr->id,
                'remarks' => $remarks,
                'created_at' => $now,
            ]);

            $app->load('logs');
            $this->smsGatewayService()->sendLeaveReadyForReleaseMessage($app);
            $processedIds[] = (int) $app->id;
        }

        $processedCount = count($processedIds);
        $actorDirectory = $this->buildWorkflowActorDirectory($applications);
        $formattedApplications = $applications->map(fn (LeaveApplication $application) => $this->formatErmsApplication($application, $actorDirectory))->values();

        return response()->json([
            'message' => "Successfully processed {$processedCount} leave application(s) for CMO/CVMO review.",
            'processed_count' => $processedCount,
            'skipped_count' => $skippedCount,
            'processed_ids' => $processedIds,
            'applications' => $formattedApplications,
        ]);
    }

    /**
     * HR confirms batch/bulk release of multiple leave applications.
     */
    public function hrBulkRelease(Request $request): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can confirm released applications.'], 403);
        }

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['required', 'integer', 'min:1'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $ids = array_values(array_unique(array_filter(array_map('intval', $validated['ids']))));
        if (empty($ids)) {
            return response()->json(['message' => 'No valid application IDs provided.'], 422);
        }

        $remarks = trim((string) ($validated['remarks'] ?? '')) ?: 'Released hard copy leave application form.';

        $applications = LeaveApplication::query()
            ->with(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])
            ->whereIn('id', $ids)
            ->get();

        $processedIds = [];
        $skippedCount = 0;
        $now = now();

        foreach ($applications as $app) {
            $isCancelled = $app->status === LeaveApplication::STATUS_CANCELLED
                || $app->logs->contains(
                    fn (LeaveApplicationLog $log): bool => $this->isCancelledRemark($log->remarks)
                ) || $this->isCancelledRemark($app->remarks);
            if ($isCancelled) {
                $skippedCount++;

                continue;
            }

            $isPendingApprovedUpdateRequest = $this->isPendingApprovedUpdateRequest($app);
            if ($app->status === LeaveApplication::STATUS_PENDING_ADMIN && ! $isPendingApprovedUpdateRequest) {
                $skippedCount++;

                continue;
            }

            if ($this->hasPendingApprovedUpdateRequest($app)) {
                $cycleRequestedAt = $this->resolveLatestApprovedUpdateCycleRequestedAt($app);
                if (! $cycleRequestedAt) {
                    $skippedCount++;

                    continue;
                }

                $releasedLog = $this->resolveLatestHrActionLogForCycle(
                    $app,
                    LeaveApplicationLog::ACTION_HR_RELEASED,
                    $cycleRequestedAt
                );

                if ($releasedLog) {
                    $processedIds[] = (int) $app->id;

                    continue;
                }

                $receivedLog = $this->resolveLatestHrActionLogForCycle(
                    $app,
                    LeaveApplicationLog::ACTION_HR_RECEIVED,
                    $cycleRequestedAt
                );

                if (! $receivedLog) {
                    $skippedCount++;

                    continue;
                }

                $pendingActionType = $this->resolveLatestApprovedUpdateActionType($app);

                LeaveApplicationLog::create([
                    'leave_application_id' => $app->id,
                    'action' => LeaveApplicationLog::ACTION_HR_RELEASED,
                    'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                    'performed_by_id' => $hr->id,
                    'remarks' => $pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                        ? 'Released leave cancellation request form.'
                        : (
                            $pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                                ? 'Released leave recall request form.'
                                : 'Released updated hard copy leave application form.'
                        ),
                    'created_at' => $now,
                ]);

                $app->load('logs');
                $processedIds[] = (int) $app->id;

                continue;
            }

            $releasedLog = $app->logs->first(
                fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_HR_RELEASED
                    && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
            );

            if ($releasedLog) {
                $processedIds[] = (int) $app->id;

                continue;
            }

            $receivedLog = $app->logs->first(
                fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_HR_RECEIVED
                    && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
            );

            if (! $receivedLog) {
                $skippedCount++;

                continue;
            }

            $cmoCbmoReviewedLog = $app->logs->first(
                fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_CMO_CBMO_REVIEWED
                    && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
            );

            if (! $cmoCbmoReviewedLog) {
                $skippedCount++;

                continue;
            }

            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_HR_RELEASED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                'performed_by_id' => $hr->id,
                'remarks' => $remarks,
                'created_at' => $now,
            ]);

            $app->load('logs');
            $processedIds[] = (int) $app->id;
        }

        $processedCount = count($processedIds);
        $actorDirectory = $this->buildWorkflowActorDirectory($applications);
        $formattedApplications = $applications->map(fn (LeaveApplication $application) => $this->formatErmsApplication($application, $actorDirectory))->values();

        return response()->json([
            'message' => "Successfully released {$processedCount} leave application(s).",
            'processed_count' => $processedCount,
            'skipped_count' => $skippedCount,
            'processed_ids' => $processedIds,
            'applications' => $formattedApplications,
        ]);
    }

    /**
     * HR confirms receipt of the updated hard-copy leave application form
     * for the active approved-update request cycle.
     */
    public function hrReceiveUpdate(Request $request, int $id): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can confirm received applications.'], 403);
        }

        $request->validate([
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $app = LeaveApplication::query()
            ->with(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])
            ->find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        if (! $this->isPendingApprovedUpdateRequest($app)) {
            return response()->json([
                'message' => 'Cannot mark updated copy as received: application is not in pending approved-update review.',
            ], 422);
        }

        $cycleRequestedAt = $this->resolvePendingApprovedUpdateCycleRequestedAt($app);
        if (! $cycleRequestedAt) {
            return response()->json([
                'message' => 'Cannot locate the pending approved update-request cycle for this application.',
            ], 422);
        }
        $pendingActionType = $this->resolvePendingApprovedUpdateActionType($app);

        $receivedLog = $this->resolveLatestHrActionLogForCycle(
            $app,
            LeaveApplicationLog::ACTION_HR_RECEIVED,
            $cycleRequestedAt,
        );

        if (! $receivedLog) {
            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_HR_RECEIVED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                'performed_by_id' => $hr->id,
                'remarks' => $request->input('remarks') ?: (
                    $pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                        ? 'Received leave cancellation request form.'
                        : (
                            $pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                                ? 'Received leave recall request form.'
                                : 'Received updated hard copy leave application form.'
                        )
                ),
                'created_at' => now(),
            ]);
            $app->load('logs');
        }

        $actorDirectory = $this->buildWorkflowActorDirectory([$app]);

        return response()->json([
            'message' => $receivedLog
                ? ($pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                    ? 'Cancellation request hard-copy receipt was already confirmed.'
                    : (
                        $pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                            ? 'Recall request hard-copy receipt was already confirmed.'
                            : 'Updated hard-copy receipt was already confirmed for this update request.'
                    ))
                : ($pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                    ? 'Cancellation request hard-copy receipt confirmed.'
                    : (
                        $pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                            ? 'Recall request hard-copy receipt confirmed.'
                            : 'Updated hard-copy receipt confirmed.'
                    )),
            'application' => $this->formatErmsApplication($app, $actorDirectory),
        ]);
    }

    /**
     * HR confirms release of the updated hard-copy leave application form
     * for the latest approved update-request cycle.
     */
    public function hrReleaseUpdate(Request $request, int $id): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can confirm released applications.'], 403);
        }

        $request->validate([
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $app = LeaveApplication::query()
            ->with(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests'])
            ->find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        $latestApprovedActionType = $this->resolveLatestApprovedUpdateActionType($app);
        $allowedStatuses = $latestApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
            ? [LeaveApplication::STATUS_REJECTED, LeaveApplication::STATUS_APPROVED]
            : (
                $latestApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                    ? [LeaveApplication::STATUS_APPROVED, LeaveApplication::STATUS_RECALLED]
                    : [LeaveApplication::STATUS_APPROVED]
            );
        if (! in_array($app->status, $allowedStatuses, true)) {
            return response()->json([
                'message' => $latestApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                    ? "Cannot mark cancellation request copy as released: application status is '{$app->status}'."
                    : (
                        $latestApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                            ? "Cannot mark recall request copy as released: application status is '{$app->status}'."
                            : "Cannot mark updated copy as released: application status is '{$app->status}'."
                    ),
            ], 422);
        }

        $cycleRequestedAt = $this->resolveLatestApprovedUpdateCycleRequestedAt($app);
        if (! $cycleRequestedAt) {
            return response()->json([
                'message' => 'Cannot locate the latest approved update-request cycle for this application.',
            ], 422);
        }

        $releasedLog = $this->resolveLatestHrActionLogForCycle(
            $app,
            LeaveApplicationLog::ACTION_HR_RELEASED,
            $cycleRequestedAt,
        );

        if (! $releasedLog) {
            $receivedLog = $this->resolveLatestHrActionLogForCycle(
                $app,
                LeaveApplicationLog::ACTION_HR_RECEIVED,
                $cycleRequestedAt,
            );

            if (! $receivedLog) {
                return response()->json([
                    'message' => $latestApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                        ? 'Cannot mark cancellation request copy as released before confirming cancellation request hard-copy receipt.'
                        : (
                            $latestApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                                ? 'Cannot mark recall request copy as released before confirming recall request hard-copy receipt.'
                                : 'Cannot mark updated copy as released before confirming updated hard-copy receipt.'
                        ),
                ], 422);
            }

            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_HR_RELEASED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                'performed_by_id' => $hr->id,
                'remarks' => $request->input('remarks') ?: (
                    $latestApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                        ? 'Released leave cancellation request form.'
                        : (
                            $latestApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                                ? 'Released leave recall request form.'
                                : 'Released updated hard copy leave application form.'
                        )
                ),
                'created_at' => now(),
            ]);
            $app->load('logs');
        }

        $actorDirectory = $this->buildWorkflowActorDirectory([$app]);

        return response()->json([
            'message' => $releasedLog
                ? ($latestApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                    ? 'Cancellation request hard-copy release was already confirmed.'
                    : (
                        $latestApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                            ? 'Recall request hard-copy release was already confirmed.'
                            : 'Updated hard-copy release was already confirmed for this update request.'
                    ))
                : ($latestApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                    ? 'Cancellation request hard-copy release confirmed.'
                    : (
                        $latestApprovedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                            ? 'Recall request hard-copy release confirmed.'
                            : 'Updated hard-copy release confirmed.'
                    )),
            'application' => $this->formatErmsApplication($app, $actorDirectory),
        ]);
    }

    /**
     * HR approves → status becomes APPROVED.
     * If leave type is credit-based OR is monetization, deduct from leave_balances inside a transaction.
     */
    public function hrApprove(Request $request, int $id): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can approve applications.'], 403);
        }

        $request->validate([
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $app = LeaveApplication::with('leaveType')->find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        if ($app->status !== LeaveApplication::STATUS_PENDING_HR) {
            return response()->json(['message' => "Cannot approve: application status is '{$app->status}', expected 'PENDING_HR'."], 422);
        }

        if ($this->isPendingApprovedUpdateRequest($app)) {
            return $this->hrApprovePendingUpdateRequest($request, $app, $hr);
        }

        $leaveType = $app->leaveType ?? LeaveType::find((int) $app->leave_type_id);
        if (! $leaveType) {
            return response()->json([
                'message' => 'Selected leave type is no longer available.',
            ], 422);
        }
        $app->setRelation('leaveType', $leaveType);

        $policyResolution = $this->applyRegularLeavePolicy(
            $leaveType,
            (float) $app->total_days,
            $app->resolvedSelectedDates(),
            is_array($app->selected_date_coverage) ? $app->selected_date_coverage : null,
            is_array($app->selected_date_pay_status) ? $app->selected_date_pay_status : null,
            $app->pay_mode ?? LeaveApplication::PAY_MODE_WITH_PAY,
            (bool) $app->is_monetization,
            (bool) ($app->attachment_submitted ?? false),
            $this->trimNullableString($app->attachment_reference ?? null),
            true,
            $app->created_at ?? null,
            $app->start_date?->toDateString(),
            $app->end_date?->toDateString(),
            (string) ($app->employee_control_no ?? ''),
            true,
            $this->trimNullableString($app->details_of_leave ?? null)
        );
        if ($policyResolution instanceof JsonResponse) {
            return $policyResolution;
        }

        $normalizedPayMode = $policyResolution['pay_mode'];
        $resolvedSelectedDatePayStatus = $policyResolution['selected_date_pay_status'];
        $daysToDeduct = (float) ($policyResolution['deductible_days'] ?? 0);
        $ctoDeductedHours = (float) ($policyResolution['cto_deducted_hours'] ?? 0);
        if (! (bool) $app->is_monetization && $this->applicationHasHrSelectedDateLedgerValues($app)) {
            $normalizedPayMode = $this->normalizePayMode($app->pay_mode ?? LeaveApplication::PAY_MODE_WITH_PAY, false);
            $resolvedSelectedDatePayStatus = is_array($app->selected_date_pay_status)
                ? $app->selected_date_pay_status
                : null;
            $daysToDeduct = $this->resolveApplicationDeductibleDays($app);
            $ctoDeductedHours = $this->isCtoLeaveType($leaveType, (int) $app->leave_type_id)
                ? $this->resolveCtoDeductedHours($daysToDeduct)
                : 0.0;
        }
        $attachmentRequired = (bool) ($policyResolution['attachment_required'] ?? false);
        $attachmentSubmitted = (bool) ($policyResolution['attachment_submitted'] ?? false);
        $attachmentReference = $policyResolution['attachment_reference'] ?? null;
        if ((bool) $app->is_monetization) {
            $attachmentRequired = (bool) ($app->attachment_required ?? false);
            $attachmentSubmitted = (bool) ($app->attachment_submitted ?? false);
            $attachmentReference = $this->trimNullableString($app->attachment_reference ?? null);
        }

        $forcedLeaveTypeId = $this->resolveForcedLeaveTypeId();
        $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
        $shouldDeductForcedLeave = $this->shouldDeductForcedLeaveWithVacation($app, $forcedLeaveTypeId);
        $shouldDeductVacationLeave = $this->shouldDeductVacationLeaveWithForced(
            $app,
            $forcedLeaveTypeId,
            $vacationLeaveTypeId
        );
        $isForcedLeaveApplication = $forcedLeaveTypeId !== null
            && ($this->resolveCanonicalLeaveTypeId((int) $app->leave_type_id) ?? (int) $app->leave_type_id) === $forcedLeaveTypeId;
        $usesVacationLeaveTopUpForScheduleExcess = $this->shouldLeaveTypeUseVacationLeaveTopUpForScheduleExcess(
            $leaveType,
            (int) $app->leave_type_id,
            (bool) $app->is_monetization,
            $vacationLeaveTypeId
        );
        $requestedTotalDays = round((float) ($app->total_days ?? $daysToDeduct), 2);
        $requiredPrimaryLeaveDays = $this->resolvePrimaryLeaveTrackedDeductionDays(
            $leaveType,
            (int) $app->leave_type_id,
            (bool) $app->is_monetization,
            $requestedTotalDays,
            $daysToDeduct,
            $forcedLeaveTypeId,
            $vacationLeaveTypeId
        );
        $requiredVacationLeaveDays = 0.0;
        $requiredLinkedSickLeaveDays = 0.0;
        $storedSlVlCrossDeductionBreakdown = $this->resolveStoredSlVlCrossDeductionBreakdown(
            $app,
            $leaveType,
            $daysToDeduct
        );
        if (is_array($storedSlVlCrossDeductionBreakdown)) {
            $requiredPrimaryLeaveDays = (float) ($storedSlVlCrossDeductionBreakdown['primary_deduction_days'] ?? $requiredPrimaryLeaveDays);
            $requiredVacationLeaveDays = (float) ($storedSlVlCrossDeductionBreakdown['linked_vacation_deduction_days'] ?? 0.0);
            $requiredLinkedSickLeaveDays = (float) ($storedSlVlCrossDeductionBreakdown['linked_sick_deduction_days'] ?? 0.0);
        } else {
            $requiredVacationLeaveDays = $this->resolveLeaveTypeVacationLeaveDeductionDays(
                $leaveType,
                (int) $app->leave_type_id,
                (bool) $app->is_monetization,
                $requestedTotalDays,
                $daysToDeduct,
                $forcedLeaveTypeId,
                $vacationLeaveTypeId
            );
        }

        // Determine if balance deduction is needed
        $needsDeduction = $this->applicationDeductsEmployeeBalance(
            (bool) $app->is_monetization,
            $leaveType,
            $normalizedPayMode
        ) && $daysToDeduct > 0;
        $isCtoDeduction = $this->isCtoLeaveType($leaveType, (int) $app->leave_type_id);
        $futureYearService = $this->futureYearLeaveService();
        $ownerControlNoForFutureYear = $this->resolveApplicationBalanceOwnerControlNo($app);
        $futureYearSplit = [
            'current_year_days' => $daysToDeduct,
            'future_days_by_year' => [],
            'has_future_year' => false,
        ];
        if (
            $needsDeduction
            && ! (bool) $app->is_monetization
            && $ownerControlNoForFutureYear !== null
            && $futureYearService->isResettableYearly($leaveType)
        ) {
            $activeBalanceYear = $futureYearService->resolveActiveBalanceYear(
                $ownerControlNoForFutureYear,
                $this->resolveCanonicalLeaveTypeId((int) $app->leave_type_id) ?? (int) $app->leave_type_id
            );
            $futureYearSplit = $futureYearService->splitDeductibleDaysByYear(
                $app->resolvedSelectedDates(),
                is_array($app->selected_date_coverage) ? $app->selected_date_coverage : null,
                $resolvedSelectedDatePayStatus,
                $daysToDeduct,
                $app->start_date?->toDateString(),
                $activeBalanceYear
            );
        }
        $immediateDaysToDeduct = (float) ($futureYearSplit['current_year_days'] ?? $daysToDeduct);
        $futureDaysByYear = is_array($futureYearSplit['future_days_by_year'] ?? null)
            ? $futureYearSplit['future_days_by_year']
            : [];
        $hasFutureYearDeferred = $futureDaysByYear !== [];
        if ($hasFutureYearDeferred && $ownerControlNoForFutureYear !== null) {
            foreach ($futureDaysByYear as $futureYear => $futureDays) {
                $availableFutureQuota = $futureYearService->getAvailableQuotaForFutureYear(
                    $ownerControlNoForFutureYear,
                    $leaveType,
                    (int) $futureYear,
                    (int) $app->id
                );
                if ($availableFutureQuota + 1e-9 < (float) $futureDays) {
                    return response()->json([
                        'message' => "Insufficient {$leaveType->name} credits for {$futureYear}. Available for {$futureYear}: "
                            .self::formatDays($availableFutureQuota)
                            .', Requested: '
                            .self::formatDays((float) $futureDays)
                            .'.',
                    ], 422);
                }
            }

            $requiredPrimaryLeaveDays = $isForcedLeaveApplication ? 0.0 : $immediateDaysToDeduct;
            if ($isForcedLeaveApplication) {
                $requiredVacationLeaveDays = round(max($daysToDeduct, 0.0), 3);
            }
        }

        if ($needsDeduction && $app->employee_control_no && $isCtoDeduction) {
            $this->syncEmployeeCtoBalance((string) $app->employee_control_no);
        }

        if ((bool) $app->is_monetization) {
            $monetizationPolicyRestriction = $this->validateMonetizationPolicyRules(
                $leaveType,
                (float) ($app->total_days ?? 0.0)
            );
            if ($monetizationPolicyRestriction instanceof JsonResponse) {
                return $monetizationPolicyRestriction;
            }

            $monetizationBalanceRestriction = $this->validateStoredMonetizationComponentBalances($app, $leaveType);
            if ($monetizationBalanceRestriction instanceof JsonResponse) {
                return $monetizationBalanceRestriction;
            }
        }

        if ($needsDeduction && ! (bool) $app->is_monetization) {
            if ($app->employee_control_no) {
                // Lock the selected leave type balance before approval to catch stale balances.
                $deductTypeId = $this->resolveCanonicalLeaveTypeId((int) $app->leave_type_id)
                    ?? (int) $app->leave_type_id;

                $balance = $this->findPreferredEmployeeLeaveBalanceRecord(
                    (string) $app->employee_control_no,
                    $deductTypeId
                );
                $currentBalance = $balance ? (float) $balance->balance : 0.0;
                if ($isForcedLeaveApplication) {
                    $requiredVacationLeaveDays = round(max($daysToDeduct, 0.0), 3);
                    $requiredPrimaryLeaveDays = 0.0;
                } elseif ($usesVacationLeaveTopUpForScheduleExcess && ! $hasFutureYearDeferred) {
                    $requiredVacationLeaveDays = round(max($daysToDeduct - max($currentBalance, 0.0), 0.0), 3);
                    $requiredPrimaryLeaveDays = round(max($daysToDeduct - $requiredVacationLeaveDays, 0.0), 3);
                }

                if (
                    ! $usesVacationLeaveTopUpForScheduleExcess
                    && $requiredPrimaryLeaveDays > 0.0
                    && (! $balance || (float) $balance->balance < $requiredPrimaryLeaveDays)
                ) {
                    if ($usesVacationLeaveTopUpForScheduleExcess) {
                        return $this->buildInsufficientPrimaryLeaveBalanceResponse(
                            $leaveType,
                            $currentBalance,
                            $requiredPrimaryLeaveDays,
                            true
                        );
                    }

                    $label = $app->is_monetization ? 'monetization' : 'leave';

                    return response()->json([
                        'message' => "Insufficient leave balance for {$label}. Current: "
                            .self::formatDays($currentBalance)
                            .', Requested: '
                            .self::formatDays($requiredPrimaryLeaveDays)
                        .'.',
                    ], 422);
                }

                if ($isForcedLeaveApplication && $vacationLeaveTypeId === null) {
                    return $this->buildRequiredForcedLeaveVacationBalanceResponse(0.0);
                }

                if (($requiredVacationLeaveDays > 0.0 || $isForcedLeaveApplication) && $vacationLeaveTypeId !== null) {
                    $vacationBalance = $this->findPreferredEmployeeLeaveBalanceRecord(
                        (string) $app->employee_control_no,
                        $vacationLeaveTypeId
                    );
                    $currentVacationBalance = $vacationBalance ? (float) $vacationBalance->balance : 0.0;
                    $deferredReservedVl = $this->futureYearLeaveService()->getReservedDeferredVacationDays(
                        (string) ($ownerControlNoForFutureYear ?? $app->employee_control_no),
                        $vacationLeaveTypeId,
                        (int) $app->id
                    );
                    $effectiveVacationBalance = max(round($currentVacationBalance - $deferredReservedVl, 3), 0.0);
                    if ($isForcedLeaveApplication && $effectiveVacationBalance <= 0.0) {
                        return $this->buildRequiredForcedLeaveVacationBalanceResponse($effectiveVacationBalance);
                    }

                    if ($effectiveVacationBalance + 1e-9 < $requiredVacationLeaveDays) {
                        if ($usesVacationLeaveTopUpForScheduleExcess) {
                            return $this->buildInsufficientVacationLeaveTopUpResponse(
                                $leaveType,
                                $effectiveVacationBalance,
                                $requiredVacationLeaveDays
                            );
                        }

                        return $this->buildInsufficientLinkedVacationLeaveBalanceResponse(
                            $leaveType,
                            $effectiveVacationBalance,
                            $requiredVacationLeaveDays
                        );
                    }
                }

                if ($requiredLinkedSickLeaveDays > 0.0) {
                    $sickLeaveTypeId = $this->resolveSickLeaveTypeId();
                    $sickBalance = $sickLeaveTypeId !== null
                        ? $this->findPreferredEmployeeLeaveBalanceRecord(
                            (string) $app->employee_control_no,
                            $sickLeaveTypeId
                        )
                        : null;
                    $currentSickBalance = $sickBalance ? (float) $sickBalance->balance : 0.0;
                    if ($currentSickBalance + 1e-9 < $requiredLinkedSickLeaveDays) {
                        return response()->json([
                            'message' => 'Insufficient Sick Leave balance for leave approval.'
                                .' Current: '.self::formatDays($currentSickBalance)
                                .', Required: '.self::formatDays($requiredLinkedSickLeaveDays).'.',
                        ], 422);
                    }
                }
            } elseif ($app->applicant_admin_id) {
                $balance = $this->findAdminEmployeeLeaveBalance(
                    (int) $app->applicant_admin_id,
                    (int) $app->leave_type_id
                );
                $currentBalance = $balance ? (float) $balance->balance : 0.0;
                if ($isForcedLeaveApplication) {
                    $requiredVacationLeaveDays = round(max($daysToDeduct, 0.0), 3);
                    $requiredPrimaryLeaveDays = 0.0;
                } elseif ($usesVacationLeaveTopUpForScheduleExcess && ! $hasFutureYearDeferred) {
                    $requiredVacationLeaveDays = round(max($daysToDeduct - max($currentBalance, 0.0), 0.0), 3);
                    $requiredPrimaryLeaveDays = round(max($daysToDeduct - $requiredVacationLeaveDays, 0.0), 3);
                }

                if (
                    ! $usesVacationLeaveTopUpForScheduleExcess
                    && $requiredPrimaryLeaveDays > 0.0
                    && (! $balance || (float) $balance->balance < $requiredPrimaryLeaveDays)
                ) {
                    if ($usesVacationLeaveTopUpForScheduleExcess) {
                        return $this->buildInsufficientPrimaryLeaveBalanceResponse(
                            $leaveType,
                            $currentBalance,
                            $requiredPrimaryLeaveDays,
                            true
                        );
                    }

                    return response()->json([
                        'message' => 'Insufficient leave balance. Current: '
                            .self::formatDays($currentBalance)
                            .', Requested: '
                            .self::formatDays($requiredPrimaryLeaveDays)
                        .'.',
                    ], 422);
                }

                if ($isForcedLeaveApplication && $vacationLeaveTypeId === null) {
                    return $this->buildRequiredForcedLeaveVacationBalanceResponse(0.0);
                }

                if (($requiredVacationLeaveDays > 0.0 || $isForcedLeaveApplication) && $vacationLeaveTypeId !== null) {
                    $vacationBalance = $this->findAdminEmployeeLeaveBalance(
                        (int) $app->applicant_admin_id,
                        $vacationLeaveTypeId
                    );
                    $currentVacationBalance = $vacationBalance ? (float) $vacationBalance->balance : 0.0;
                    $deferredReservedVl = $this->futureYearLeaveService()->getReservedDeferredVacationDays(
                        (string) ($ownerControlNoForFutureYear ?? $app->employee_control_no),
                        $vacationLeaveTypeId,
                        (int) $app->id
                    );
                    $effectiveVacationBalance = max(round($currentVacationBalance - $deferredReservedVl, 3), 0.0);
                    if ($isForcedLeaveApplication && $effectiveVacationBalance <= 0.0) {
                        return $this->buildRequiredForcedLeaveVacationBalanceResponse($effectiveVacationBalance);
                    }

                    if ($effectiveVacationBalance + 1e-9 < $requiredVacationLeaveDays) {
                        if ($usesVacationLeaveTopUpForScheduleExcess) {
                            return $this->buildInsufficientVacationLeaveTopUpResponse(
                                $leaveType,
                                $effectiveVacationBalance,
                                $requiredVacationLeaveDays
                            );
                        }

                        return $this->buildInsufficientLinkedVacationLeaveBalanceResponse(
                            $leaveType,
                            $effectiveVacationBalance,
                            $requiredVacationLeaveDays
                        );
                    }
                }

                if ($requiredLinkedSickLeaveDays > 0.0) {
                    $sickLeaveTypeId = $this->resolveSickLeaveTypeId();
                    $sickBalance = $sickLeaveTypeId !== null
                        ? $this->findAdminEmployeeLeaveBalance(
                            (int) $app->applicant_admin_id,
                            $sickLeaveTypeId
                        )
                        : null;
                    $currentSickBalance = $sickBalance ? (float) $sickBalance->balance : 0.0;
                    if ($currentSickBalance + 1e-9 < $requiredLinkedSickLeaveDays) {
                        return response()->json([
                            'message' => 'Insufficient Sick Leave balance for leave approval.'
                                .' Current: '.self::formatDays($currentSickBalance)
                                .', Required: '.self::formatDays($requiredLinkedSickLeaveDays).'.',
                        ], 422);
                    }
                }

                if ($app->is_monetization) {
                    $monetizationBalanceRestriction = $this->validateMonetizationBalanceRules(
                        (float) $balance->balance,
                        (float) ($app->total_days ?? 0.0)
                    );
                    if ($monetizationBalanceRestriction instanceof JsonResponse) {
                        return $monetizationBalanceRestriction;
                    }
                }
            }
        }

        $balanceConflictError = 'HR_APPROVAL_BALANCE_CONFLICT';
        $linkedForcedLeaveDeductedDays = 0.0;
        $linkedVacationLeaveDeductedDays = 0.0;
        $linkedSickLeaveDeductedDays = 0.0;

        try {
            DB::transaction(function () use (
                $app,
                $hr,
                $request,
                $needsDeduction,
                $balanceConflictError,
                $forcedLeaveTypeId,
                $vacationLeaveTypeId,
                $shouldDeductForcedLeave,
                $shouldDeductVacationLeave,
                $daysToDeduct,
                $immediateDaysToDeduct,
                $futureDaysByYear,
                $futureYearService,
                $ownerControlNoForFutureYear,
                $isForcedLeaveApplication,
                $requestedTotalDays,
                $ctoDeductedHours,
                $isCtoDeduction,
                $normalizedPayMode,
                $resolvedSelectedDatePayStatus,
                $attachmentRequired,
                $attachmentSubmitted,
                $attachmentReference,
                &$linkedForcedLeaveDeductedDays,
                &$linkedVacationLeaveDeductedDays,
                &$linkedSickLeaveDeductedDays
            ) {
                // Deduct balance for credit-based leave types and monetization.
                // Locking the exact target row avoids race conditions and cross-row side effects.
                if ($needsDeduction && $immediateDaysToDeduct > 0.0) {
                    $linkedDeductions = $this->deductApplicationTrackedBalances(
                        $app,
                        (int) $app->leave_type_id,
                        $immediateDaysToDeduct,
                        $requestedTotalDays,
                        $isCtoDeduction,
                        $shouldDeductForcedLeave,
                        $forcedLeaveTypeId,
                        $shouldDeductVacationLeave,
                        $vacationLeaveTypeId,
                        (bool) ($app->allow_sl_vl_cross_deduction ?? false),
                        $this->resolveSickLeaveTypeId(),
                        $balanceConflictError,
                        true
                    );
                    $linkedForcedLeaveDeductedDays = (float) ($linkedDeductions['linked_forced_leave_deducted_days'] ?? 0.0);
                    $linkedVacationLeaveDeductedDays = (float) ($linkedDeductions['linked_vacation_leave_deducted_days'] ?? 0.0);
                    $linkedSickLeaveDeductedDays = (float) ($linkedDeductions['linked_sick_leave_deducted_days'] ?? 0.0);
                }

                if ($needsDeduction && $futureDaysByYear !== [] && $ownerControlNoForFutureYear !== null) {
                    $canonicalPrimaryTypeId = $this->resolveCanonicalLeaveTypeId((int) $app->leave_type_id) ?? (int) $app->leave_type_id;
                    $futureYearService->recordPendingDeferredDeductions(
                        $app,
                        $ownerControlNoForFutureYear,
                        $canonicalPrimaryTypeId,
                        $futureDaysByYear,
                        $isForcedLeaveApplication,
                        $vacationLeaveTypeId
                    );
                }

                $app->update([
                    'status' => LeaveApplication::STATUS_APPROVED,
                    'hr_id' => $hr->id,
                    'hr_approved_at' => now(),
                    'remarks' => $request->input('remarks'),
                    'pay_mode' => $normalizedPayMode,
                    'selected_date_pay_status' => $resolvedSelectedDatePayStatus,
                    'deductible_days' => $daysToDeduct,
                    'cto_deducted_hours' => $this->hasLeaveApplicationCtoHoursColumn() && $isCtoDeduction && $ctoDeductedHours > 0 ? $ctoDeductedHours : null,
                    'linked_forced_leave_deducted_days' => $linkedForcedLeaveDeductedDays,
                    'linked_vacation_leave_deducted_days' => $linkedVacationLeaveDeductedDays,
                    'linked_sick_leave_deducted_days' => $linkedSickLeaveDeductedDays,
                    'attachment_required' => $attachmentRequired,
                    'attachment_submitted' => $attachmentSubmitted,
                    'attachment_reference' => $attachmentReference,
                ]);
                $this->lockCertificationLeaveCreditsSnapshot($app);

                LeaveApplicationLog::create([
                    'leave_application_id' => $app->id,
                    'action' => LeaveApplicationLog::ACTION_HR_APPROVED,
                    'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                    'performed_by_id' => $hr->id,
                    'remarks' => $request->input('remarks'),
                    'created_at' => now(),
                ]);
            });
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() !== $balanceConflictError) {
                throw $exception;
            }

            if ((bool) $app->is_monetization) {
                $monetizationBalanceRestriction = $this->validateStoredMonetizationComponentBalances($app, $leaveType);
                if ($monetizationBalanceRestriction instanceof JsonResponse) {
                    return $monetizationBalanceRestriction;
                }

                return response()->json([
                    'message' => 'Unable to approve monetization because leave balances changed. Please review the current balances and try again.',
                ], 422);
            }

            if ($app->employee_control_no) {
                if ($isCtoDeduction) {
                    $this->syncEmployeeCtoBalance((string) $app->employee_control_no);
                }

                $currentBalance = (float) (
                    $this->findPreferredEmployeeLeaveBalanceRecord(
                        (string) $app->employee_control_no,
                        (int) $app->leave_type_id
                    )?->balance ?? 0
                );
                if ($isForcedLeaveApplication) {
                    $requiredVacationLeaveDays = round(max($daysToDeduct, 0.0), 3);
                    $requiredPrimaryLeaveDays = 0.0;
                } elseif ($usesVacationLeaveTopUpForScheduleExcess && ! $hasFutureYearDeferred) {
                    $requiredVacationLeaveDays = round(max($daysToDeduct - max($currentBalance, 0.0), 0.0), 3);
                    $requiredPrimaryLeaveDays = round(max($daysToDeduct - $requiredVacationLeaveDays, 0.0), 3);
                }

                if ($isForcedLeaveApplication && $vacationLeaveTypeId === null) {
                    return $this->buildRequiredForcedLeaveVacationBalanceResponse(0.0);
                }

                if (($shouldDeductVacationLeave || $isForcedLeaveApplication) && $vacationLeaveTypeId !== null && ($requiredVacationLeaveDays > 0.0 || $isForcedLeaveApplication)) {
                    $currentVacationBalance = (float) (
                        $this->findPreferredEmployeeLeaveBalanceRecord(
                            (string) $app->employee_control_no,
                            $vacationLeaveTypeId
                        )?->balance ?? 0.0
                    );
                    if ($isForcedLeaveApplication && $currentVacationBalance <= 0.0) {
                        return $this->buildRequiredForcedLeaveVacationBalanceResponse($currentVacationBalance);
                    }

                    if ($currentVacationBalance + 1e-9 < $requiredVacationLeaveDays) {
                        if ($usesVacationLeaveTopUpForScheduleExcess) {
                            return $this->buildInsufficientVacationLeaveTopUpResponse(
                                $leaveType,
                                $currentVacationBalance,
                                $requiredVacationLeaveDays
                            );
                        }

                        return response()->json([
                            'message' => 'Insufficient Vacation Leave balance for Mandatory / Forced Leave approval.'
                                .' Current: '.self::formatDays($currentVacationBalance)
                                .', Required: '.self::formatDays($requiredVacationLeaveDays).'.',
                        ], 422);
                    }
                }

                if ($requiredLinkedSickLeaveDays > 0.0) {
                    $sickLeaveTypeId = $this->resolveSickLeaveTypeId();
                    $currentSickBalance = $sickLeaveTypeId !== null
                        ? (float) (
                            $this->findPreferredEmployeeLeaveBalanceRecord(
                                (string) $app->employee_control_no,
                                $sickLeaveTypeId
                            )?->balance ?? 0.0
                        )
                        : 0.0;
                    if ($currentSickBalance + 1e-9 < $requiredLinkedSickLeaveDays) {
                        return response()->json([
                            'message' => 'Insufficient Sick Leave balance for leave approval.'
                                .' Current: '.self::formatDays($currentSickBalance)
                                .', Required: '.self::formatDays($requiredLinkedSickLeaveDays).'.',
                        ], 422);
                    }
                }

                $label = $app->is_monetization ? 'monetization' : 'leave';

                return response()->json([
                    'message' => "Insufficient leave balance for {$label}. Current: "
                        .self::formatDays($currentBalance)
                        .', Requested: '
                        .self::formatDays($requiredPrimaryLeaveDays)
                        .'.',
                ], 422);
            }

            $currentBalance = (float) (
                $this->findAdminEmployeeLeaveBalance(
                    (int) $app->applicant_admin_id,
                    (int) $app->leave_type_id
                )?->balance ?? 0
            );
            if ($isForcedLeaveApplication) {
                $requiredVacationLeaveDays = round(max($daysToDeduct, 0.0), 3);
                $requiredPrimaryLeaveDays = 0.0;
            } elseif ($usesVacationLeaveTopUpForScheduleExcess) {
                $requiredVacationLeaveDays = round(max($daysToDeduct - max($currentBalance, 0.0), 0.0), 3);
                $requiredPrimaryLeaveDays = round(max($daysToDeduct - $requiredVacationLeaveDays, 0.0), 3);
            }

            if ($isForcedLeaveApplication && $vacationLeaveTypeId === null) {
                return $this->buildRequiredForcedLeaveVacationBalanceResponse(0.0);
            }

            if (($shouldDeductVacationLeave || $isForcedLeaveApplication) && $vacationLeaveTypeId !== null && ($requiredVacationLeaveDays > 0.0 || $isForcedLeaveApplication)) {
                $currentVacationBalance = (float) (
                    $this->findAdminEmployeeLeaveBalance(
                        (int) $app->applicant_admin_id,
                        $vacationLeaveTypeId
                    )?->balance ?? 0.0
                );
                if ($isForcedLeaveApplication && $currentVacationBalance <= 0.0) {
                    return $this->buildRequiredForcedLeaveVacationBalanceResponse($currentVacationBalance);
                }

                if ($currentVacationBalance + 1e-9 < $requiredVacationLeaveDays) {
                    if ($usesVacationLeaveTopUpForScheduleExcess) {
                        return $this->buildInsufficientVacationLeaveTopUpResponse(
                            $leaveType,
                            $currentVacationBalance,
                            $requiredVacationLeaveDays
                        );
                    }

                    return response()->json([
                        'message' => 'Insufficient Vacation Leave balance for Mandatory / Forced Leave approval.'
                            .' Current: '.self::formatDays($currentVacationBalance)
                            .', Required: '.self::formatDays($requiredVacationLeaveDays).'.',
                    ], 422);
                }
            }

            if ($requiredLinkedSickLeaveDays > 0.0) {
                $sickLeaveTypeId = $this->resolveSickLeaveTypeId();
                $currentSickBalance = $sickLeaveTypeId !== null
                    ? (float) (
                        $this->findAdminEmployeeLeaveBalance(
                            (int) $app->applicant_admin_id,
                            $sickLeaveTypeId
                        )?->balance ?? 0.0
                    )
                    : 0.0;
                if ($currentSickBalance + 1e-9 < $requiredLinkedSickLeaveDays) {
                    return response()->json([
                        'message' => 'Insufficient Sick Leave balance for leave approval.'
                            .' Current: '.self::formatDays($currentSickBalance)
                            .', Required: '.self::formatDays($requiredLinkedSickLeaveDays).'.',
                    ], 422);
                }
            }

            return response()->json([
                'message' => 'Insufficient leave balance. Current: '
                    .self::formatDays($currentBalance)
                    .', Requested: '
                    .self::formatDays($requiredPrimaryLeaveDays)
                    .'.',
            ], 422);
        }

        if ($isCtoDeduction && $app->employee_control_no) {
            $this->syncEmployeeCtoBalance((string) $app->employee_control_no, true);
        }

        // Notify the applicant
        $isMonetization = (bool) $app->is_monetization;
        $actionLabel = $isMonetization ? 'monetization request' : 'leave application';
        $titleLabel = $isMonetization ? 'Monetization Approved' : 'Leave Application Approved';
        $msg = "Your {$app->leaveType->name} {$actionLabel} (".self::formatDays($app->total_days).') has been fully approved!';
        if ($app->applicant_admin_id) {
            Notification::send($app->applicantAdmin, Notification::TYPE_LEAVE_APPROVED, $titleLabel, $msg, $app->id);
        }
        $this->smsGatewayService()->sendLeaveApprovedMessage($app);

        return response()->json([
            'message' => 'Application approved by HR.',
            'application' => $this->formatApplication($app->fresh(['leaveType', 'applicantAdmin'])),
        ]);
    }

    /**
     * HR rejects → status becomes REJECTED.
     */
    public function hrReject(Request $request, int $id): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can reject applications.'], 403);
        }

        $request->validate([
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $app = LeaveApplication::find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        if ($app->status !== LeaveApplication::STATUS_PENDING_HR) {
            return response()->json(['message' => "Cannot reject: application status is '{$app->status}', expected 'PENDING_HR'."], 422);
        }

        if ($this->isPendingApprovedUpdateRequest($app)) {
            return $this->hrRejectPendingUpdateRequest($request, $app, $hr);
        }

        DB::transaction(function () use ($app, $hr, $request) {
            $app->update([
                'status' => LeaveApplication::STATUS_REJECTED,
                'hr_id' => $hr->id,
                'remarks' => $request->input('remarks'),
            ]);

            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_HR_REJECTED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                'performed_by_id' => $hr->id,
                'remarks' => $request->input('remarks'),
                'created_at' => now(),
            ]);
        });

        // Notify the applicant that HR rejected
        $app->load('leaveType');
        $isMonetization = (bool) $app->is_monetization;
        $actionLabel = $isMonetization ? 'monetization request' : 'leave application';
        $titleLabel = $isMonetization ? 'Monetization' : 'Leave Application';
        $rejectMsg = "Your {$app->leaveType->name} {$actionLabel} was rejected by HR.".($request->input('remarks') ? " Reason: {$request->input('remarks')}" : '');

        if ($app->applicant_admin_id) {
            Notification::send(
                $app->applicantAdmin,
                Notification::TYPE_LEAVE_REJECTED,
                "{$titleLabel} Rejected by HR",
                $rejectMsg,
                $app->id
            );
        }
        $this->smsGatewayService()->sendLeaveRejectedMessage($app);

        return response()->json([
            'message' => 'Application rejected by HR.',
            'application' => $this->formatApplication($app->fresh('leaveType')),
        ]);
    }

    /**
     * HR recalls an already approved leave application.
     */
    public function hrRecall(Request $request, int $id): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can recall applications.'], 403);
        }

        $validated = $request->validate([
            'recall_reason' => ['required', 'string', 'max:2000'],
            'recall_selected_dates' => ['required', 'array', 'min:1'],
            'recall_selected_dates.*' => ['required', 'date'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $app = LeaveApplication::with('leaveType')->find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        if ($this->hasPendingApprovedUpdateRequest($app)) {
            return response()->json([
                'message' => 'Cannot recall while there is a pending approved update request for this application.',
            ], 422);
        }

        $reason = trim((string) ($validated['recall_reason'] ?? $validated['remarks'] ?? ''));
        $recallSelectedDates = is_array($validated['recall_selected_dates'] ?? null)
            ? $validated['recall_selected_dates']
            : [];

        return $this->executeHrRecall($app, $hr, $reason, $recallSelectedDates);
    }

    private function executeHrRecall(
        LeaveApplication $app,
        HRAccount $hr,
        string $reason,
        array $requestedRecallDates,
        ?LeaveApplicationUpdateRequest $pendingUpdateRequest = null,
        mixed $pendingReviewRemarks = null
    ): JsonResponse {
        if ((bool) $app->is_monetization) {
            return response()->json([
                'message' => 'Monetization requests cannot be recalled.',
            ], 422);
        }

        $allowedStatuses = $pendingUpdateRequest instanceof LeaveApplicationUpdateRequest
            ? [LeaveApplication::STATUS_PENDING_HR, LeaveApplication::STATUS_APPROVED]
            : [LeaveApplication::STATUS_APPROVED];
        if (! in_array($app->status, $allowedStatuses, true)) {
            return response()->json([
                'message' => $pendingUpdateRequest instanceof LeaveApplicationUpdateRequest
                    ? "Cannot approve recall request: application status is '{$app->status}'."
                    : "Cannot recall: application status is '{$app->status}', expected 'APPROVED'.",
            ], 422);
        }

        $leaveType = $app->leaveType ?? LeaveType::find((int) $app->leave_type_id);
        if (! $leaveType) {
            return response()->json([
                'message' => 'Selected leave type is no longer available.',
            ], 422);
        }
        $app->setRelation('leaveType', $leaveType);

        $forcedLeaveTypeId = $this->resolveForcedLeaveTypeId();
        $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
        $normalizedLeaveTypeName = strtolower(trim((string) $leaveType->name));
        $isRecallableLeaveType = ($forcedLeaveTypeId !== null && (int) $app->leave_type_id === $forcedLeaveTypeId)
            || ($vacationLeaveTypeId !== null && (int) $app->leave_type_id === $vacationLeaveTypeId)
            || in_array($normalizedLeaveTypeName, ['mandatory / forced leave', 'vacation leave'], true);

        if (! $isRecallableLeaveType) {
            return response()->json([
                'message' => 'Only Vacation Leave and Mandatory / Forced Leave applications can be recalled.',
            ], 422);
        }

        $selectedRecallDateKeys = $this->resolveValidatedRecallSelectedDateKeys(
            $app,
            $requestedRecallDates
        );
        if ($selectedRecallDateKeys === null || $selectedRecallDateKeys === []) {
            return response()->json([
                'message' => 'Selected recall dates must match the application leave dates.',
            ], 422);
        }
        $existingRecallDateKeys = $this->resolveEffectiveStoredRecallDateKeys($app);
        $mergedRecallDateKeys = $this->normalizeRecallDateKeys(array_merge(
            $existingRecallDateKeys,
            $selectedRecallDateKeys
        ));
        $applicationDateKeys = $this->normalizeRecallDateKeys($app->resolvedSelectedDates() ?? []);
        $isFullyRecalled = $applicationDateKeys !== []
            && count(array_intersect($applicationDateKeys, $mergedRecallDateKeys)) >= count($applicationDateKeys);
        $effectiveRecallDate = \Carbon\CarbonImmutable::parse($selectedRecallDateKeys[0])->startOfDay();

        $normalizedPayMode = $this->normalizePayMode($app->pay_mode ?? null, (bool) $app->is_monetization);
        $deductsBalance = $this->applicationDeductsEmployeeBalance(
            (bool) $app->is_monetization,
            $leaveType,
            $normalizedPayMode
        );
        $recallDetails = $deductsBalance
            ? $this->resolveRecallRestorableDetails($app, $selectedRecallDateKeys)
            : ['days' => 0.0, 'dates' => []];
        $daysToRestore = round((float) ($recallDetails['days'] ?? 0.0), 3);

        $applicationDeductibleDays = $this->resolveApplicationDeductibleDays($app);
        $primaryRestoreDays = min(
            $daysToRestore,
            $this->resolveStoredPrimaryLeaveDeduction(
                $app,
                $leaveType,
                $applicationDeductibleDays
            )
        );
        $linkedForcedRestoreDays = min(
            $daysToRestore,
            $this->resolveStoredLinkedForcedLeaveDeduction(
                $app,
                $leaveType,
                $applicationDeductibleDays
            )
        );
        $linkedVacationRestoreDays = min(
            $daysToRestore,
            $this->resolveStoredLinkedVacationLeaveDeduction(
                $app,
                $leaveType,
                $applicationDeductibleDays
            )
        );
        $recallRemarks = $reason !== ''
            ? "Recalled by HR: {$reason}"
            : 'Recalled by HR';

        $balanceConflictError = 'HR_RECALL_BALANCE_CONFLICT';

        try {
            DB::transaction(function () use (
                $app,
                $hr,
                $selectedRecallDateKeys,
                $deductsBalance,
                $leaveType,
                $applicationDeductibleDays,
                $primaryRestoreDays,
                $linkedForcedRestoreDays,
                $linkedVacationRestoreDays,
                $forcedLeaveTypeId,
                $vacationLeaveTypeId,
                $recallRemarks,
                $effectiveRecallDate,
                $mergedRecallDateKeys,
                $isFullyRecalled,
                $pendingUpdateRequest,
                $pendingReviewRemarks
            ): void {
                $isForcedRecall = $forcedLeaveTypeId !== null && (int) $app->leave_type_id === $forcedLeaveTypeId;
                $deferredReduction = $this->futureYearLeaveService()->reducePendingDeferredDeductionsForRecalledDates(
                    $app,
                    $selectedRecallDateKeys,
                    $isForcedRecall,
                    $vacationLeaveTypeId
                );
                $remainingRecallDates = $deferredReduction['remaining_date_keys'] ?? $selectedRecallDateKeys;
                if ($remainingRecallDates !== $selectedRecallDateKeys) {
                    $recomputedDetails = $deductsBalance && $remainingRecallDates !== []
                        ? $this->resolveRecallRestorableDetails($app, $remainingRecallDates)
                        : ['days' => 0.0, 'dates' => []];
                    $recomputedDays = round((float) ($recomputedDetails['days'] ?? 0.0), 3);
                    $primaryRestoreDays = min(
                        $recomputedDays,
                        $this->resolveStoredPrimaryLeaveDeduction($app, $leaveType, $applicationDeductibleDays)
                    );
                    $linkedForcedRestoreDays = min(
                        $recomputedDays,
                        $this->resolveStoredLinkedForcedLeaveDeduction($app, $leaveType, $applicationDeductibleDays)
                    );
                    $linkedVacationRestoreDays = min(
                        $recomputedDays,
                        $this->resolveStoredLinkedVacationLeaveDeduction($app, $leaveType, $applicationDeductibleDays)
                    );
                }

                if ($primaryRestoreDays > 0.0) {
                    $this->restoreApplicationBalance($app, (int) $app->leave_type_id, $primaryRestoreDays);
                }

                if ($linkedForcedRestoreDays > 0.0 && $forcedLeaveTypeId !== null) {
                    $this->restoreApplicationBalance($app, $forcedLeaveTypeId, $linkedForcedRestoreDays);
                }

                if ($linkedVacationRestoreDays > 0.0 && $vacationLeaveTypeId !== null) {
                    $this->restoreApplicationBalance($app, $vacationLeaveTypeId, $linkedVacationRestoreDays);
                }

                $updatePayload = [
                    'status' => $isFullyRecalled
                        ? LeaveApplication::STATUS_RECALLED
                        : LeaveApplication::STATUS_APPROVED,
                    'hr_id' => $hr->id,
                    'recall_effective_date' => $effectiveRecallDate->toDateString(),
                    'recall_selected_dates' => $mergedRecallDateKeys,
                ];
                if ($isFullyRecalled) {
                    $updatePayload['remarks'] = $recallRemarks;
                }

                $app->update($updatePayload);

                if ($pendingUpdateRequest instanceof LeaveApplicationUpdateRequest) {
                    $pendingUpdateRequest->update([
                        'status' => LeaveApplicationUpdateRequest::STATUS_APPROVED,
                        'reviewed_by_hr_id' => $hr->id,
                        'reviewed_at' => now(),
                        'review_remarks' => $this->trimNullableString($pendingReviewRemarks),
                    ]);
                }

                LeaveApplicationLog::create([
                    'leave_application_id' => $app->id,
                    'action' => LeaveApplicationLog::ACTION_HR_RECALLED,
                    'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                    'performed_by_id' => $hr->id,
                    'remarks' => $recallRemarks,
                    'created_at' => now(),
                ]);
            });
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() !== $balanceConflictError) {
                throw $exception;
            }

            return response()->json([
                'message' => 'Unable to recall the application due to leave balance mismatch. Please refresh and try again.',
            ], 409);
        }

        $app->loadMissing('applicantAdmin', 'leaveType');
        if ($app->applicant_admin_id && $app->applicantAdmin) {
            Notification::send(
                $app->applicantAdmin,
                Notification::TYPE_LEAVE_CANCELLED,
                $pendingUpdateRequest instanceof LeaveApplicationUpdateRequest
                    ? 'Recall Request Approved by HR'
                    : 'Leave Recalled by HR',
                $pendingUpdateRequest instanceof LeaveApplicationUpdateRequest
                    ? "Your {$app->leaveType->name} recall request was approved by HR.".($reason !== '' ? " Reason: {$reason}" : '')
                    : "Your {$app->leaveType->name} application was recalled by HR.".($reason !== '' ? " Reason: {$reason}" : ''),
                $app->id
            );
        }

        return response()->json([
            'message' => $pendingUpdateRequest instanceof LeaveApplicationUpdateRequest
                ? ($isFullyRecalled
                    ? 'Recall request approved by HR. Application recalled.'
                    : 'Recall request approved by HR. Selected leave dates were recalled.')
                : ($isFullyRecalled
                    ? 'Application recalled by HR.'
                    : 'Selected leave dates recalled by HR.'),
            'application' => $this->formatApplication($app->fresh(['leaveType', 'applicantAdmin'])),
        ]);
    }

    // ─── Admin: List department employees for apply-leave form ────────

    /**
     * Return employees in the admin's department with leave types & balances.
     * Powers the admin "Apply Leave" form dropdowns.
     */
    public function adminEmployees(Request $request): JsonResponse
    {
        $admin = $request->user();
        if (! $admin instanceof DepartmentAdmin) {
            return response()->json(['message' => 'Only department admins can access this endpoint.'], 403);
        }

        $admin->loadMissing('department');
        $deptName = $admin->department?->name;
        $hrisEmployees = HrisEmployee::allByOffice($deptName, null);
        $leaveBalanceLookup = $this->buildLeaveBalanceLookupForEmployees($hrisEmployees);

        $allLeaveTypes = LeaveType::orderBy('name')->get();
        $futureYearService = $this->futureYearLeaveService();
        $resettableLeaveTypes = $allLeaveTypes
            ->filter(fn (LeaveType $lt): bool => $futureYearService->isResettableYearly($lt))
            ->values();
        $resettableTypeIds = $resettableLeaveTypes
            ->map(fn (LeaveType $lt): int => (int) $lt->id)
            ->all();
        $defaultActiveYear = (int) now()->year;
        $activeYearsByEmployeeAndType = [];
        $targetYearsToCompute = [];
        $employeeControlNos = [];

        foreach ($hrisEmployees as $employee) {
            $controlNo = trim((string) ($employee->control_no ?? ''));
            if ($controlNo === '') {
                continue;
            }
            $employeeControlNos[] = $controlNo;
            $normalizedControlNo = $this->normalizeControlNo($controlNo);
            $employeeBalances = collect($leaveBalanceLookup[$normalizedControlNo] ?? []);
            $balancesByTypeId = [];
            foreach ($employeeBalances as $lb) {
                if ($lb instanceof LeaveBalance) {
                    $balancesByTypeId[(int) $lb->leave_type_id] = $lb;
                }
            }

            foreach ($resettableLeaveTypes as $lt) {
                $typeId = (int) $lt->id;
                $lb = $balancesByTypeId[$typeId] ?? null;
                $activeYear = ($lb && $lb->year !== null && (int) $lb->year >= 2000)
                    ? (int) $lb->year
                    : $defaultActiveYear;
                $activeYearsByEmployeeAndType[$normalizedControlNo][$typeId] = $activeYear;
                $targetYearsToCompute[$activeYear + 1] = true;
            }
        }

        $committedByTargetYear = [];
        if ($resettableTypeIds !== [] && $employeeControlNos !== []) {
            foreach (array_keys($targetYearsToCompute) as $targetYear) {
                $committedByTargetYear[(int) $targetYear] = $futureYearService->getCommittedDaysForEmployeesFutureYear(
                    $employeeControlNos,
                    $resettableTypeIds,
                    (int) $targetYear,
                    $activeYearsByEmployeeAndType
                );
            }
        }

        $employees = $hrisEmployees->map(function ($employee) use (
            $leaveBalanceLookup,
            $resettableLeaveTypes,
            $activeYearsByEmployeeAndType,
            $committedByTargetYear,
            $defaultActiveYear
        ): array {
            $controlNo = trim((string) ($employee->control_no ?? ''));
            $fullName = trim(implode(' ', array_filter([
                trim((string) ($employee->firstname ?? '')),
                trim((string) ($employee->middlename ?? '')),
                trim((string) ($employee->surname ?? '')),
            ])));
            $normalizedControlNo = $this->normalizeControlNo($controlNo);
            $leaveBalances = $leaveBalanceLookup[$normalizedControlNo] ?? [];
            $futureYearQuotas = [];

            foreach ($resettableLeaveTypes as $lt) {
                $typeId = (int) $lt->id;
                $activeYear = $activeYearsByEmployeeAndType[$normalizedControlNo][$typeId] ?? $defaultActiveYear;
                $nextYear = $activeYear + 1;
                $maxDays = round(max((float) ($lt->max_days ?? 0), 0.0), 3);
                $committed = (float) ($committedByTargetYear[$nextYear][$normalizedControlNo][$typeId] ?? 0.0);
                $available = round(max($maxDays - $committed, 0.0), 3);

                $futureYearQuotas[(string) $typeId] = [
                    'leave_type_id' => $typeId,
                    'leave_type_name' => $lt->name,
                    'category' => $lt->category,
                    'resets_yearly' => true,
                    'max_days' => $maxDays,
                    'active_year' => $activeYear,
                    'quotas_by_year' => [
                        (string) $nextYear => [
                            'year' => $nextYear,
                            'max_days' => $maxDays,
                            'committed_days' => $committed,
                            'available_days' => $available,
                        ],
                    ],
                ];
            }

            return [
                'control_no' => $controlNo,
                'full_name' => $fullName,
                'firstname' => $employee->firstname ?? null,
                'middlename' => $employee->middlename ?? null,
                'surname' => $employee->surname ?? null,
                'status' => $this->formatEmploymentStatusLabel($employee->status ?? null),
                'raw_status' => $this->trimNullableString($employee->status ?? null),
                'employment_status_key' => $this->resolveEmploymentStatusKey($employee->status ?? null),
                'activity_status' => strtoupper(trim((string) ($employee->activity_status ?? 'INACTIVE'))),
                'is_active' => (bool) ($employee->is_active ?? false),
                'designation' => $employee->designation ?? null,
                'office' => $employee->office ?? null,
                'salary' => $employee->rate_mon !== null ? (float) $employee->rate_mon : null,
                'rate_mon' => $employee->rate_mon !== null ? (float) $employee->rate_mon : null,
                'leave_balances' => collect($leaveBalances)->map(fn (LeaveBalance $leaveBalance) => [
                    'leave_type_id' => $leaveBalance->leave_type_id,
                    'leave_type_name' => trim((string) ($leaveBalance->leave_type_name ?? $leaveBalance->leaveType?->name ?? '')),
                    'balance' => (float) $leaveBalance->balance,
                ])->values(),
                'future_year_quotas' => $futureYearQuotas,
            ];
        })->values();

        $leaveTypes = $allLeaveTypes->map(fn ($lt) => [
            'id' => $lt->id,
            'name' => $lt->name,
            'category' => $lt->category,
            'is_credit_based' => $lt->is_credit_based,
            'resets_yearly' => (bool) $lt->resets_yearly,
            'max_days' => $lt->max_days,
            'requires_documents' => (bool) $lt->requires_documents,
            'allowed_status' => $lt->normalizedAllowedStatuses(),
            'allowed_status_labels' => $lt->allowedStatusLabels(),
        ]);

        return response()->json([
            'employees' => $employees,
            'leave_types' => $leaveTypes,
        ]);
    }

    // ─── Admin: File leave on behalf of an employee ──────────────────

    /**
     * Admin submits a leave application on behalf of an employee in their
     * department. Skips admin-approval step → status goes to PENDING_HR.
     */
    public function adminStore(Request $request): JsonResponse
    {
        $this->normalizeSelectedDatesInput($request);
        $this->normalizeSelectedDatePolicyInput($request);

        $admin = $request->user();
        if (! $admin instanceof DepartmentAdmin) {
            return response()->json(['message' => 'Only department admins can file leave on behalf of employees.'], 403);
        }

        // Detect monetization request
        $isMonetization = (bool) $request->input('is_monetization', false);

        if ($isMonetization) {
            return $this->adminStoreMonetization($request, $admin);
        }

        $isTerminalLeave = $this->isTerminalLeaveTypeId(
            $this->resolveCanonicalLeaveTypeId((int) $request->input('leave_type_id'))
                ?? (int) $request->input('leave_type_id')
        );

        $validated = $request->validate([
            'employee_control_no' => ['required', 'string', 'regex:/^\d+$/'],
            'leave_type_id' => ['required', 'integer', 'exists:tblLeaveTypes,id'],
            'start_date' => $isTerminalLeave ? ['nullable', 'date'] : ['required', 'date'],
            'end_date' => $isTerminalLeave ? ['nullable', 'date'] : ['required', 'date', 'after_or_equal:start_date'],
            'total_days' => ['required', 'numeric', 'min:0.5', 'max:'.($isTerminalLeave ? '999' : '365')],
            'reason' => ['nullable', 'string', 'max:2000'],
            'details_of_leave' => ['nullable', 'string', 'max:2000'],
            'selected_dates' => ['nullable', 'array'],
            'selected_dates.*' => ['date'],
            'selected_date_pay_status' => ['nullable', 'array'],
            'selected_date_pay_status.*' => ['nullable', 'string', 'in:WP,WOP'],
            'selected_date_coverage' => ['nullable', 'array'],
            'selected_date_coverage.*' => ['nullable', 'string', 'in:whole,half'],
            'selected_date_half_day_portion' => ['nullable', 'array'],
            'selected_date_half_day_portion.*' => ['nullable', 'string', 'in:AM,PM'],
            'commutation' => ['nullable', 'string', 'in:Not Requested,Requested'],
            'pay_mode' => ['nullable', 'string', 'in:WP,WOP'],
            'allow_sl_vl_cross_deduction' => ['nullable', 'boolean'],
            'attachment' => ['nullable', 'file', 'max:10240'],
            'attachment_submitted' => ['nullable', 'boolean'],
            'attachment_attached' => ['nullable', 'boolean'],
            'has_attachment' => ['nullable', 'boolean'],
            'with_attachment' => ['nullable', 'boolean'],
            'attachment_reference' => ['nullable', 'string', 'max:500'],
        ]);
        $resolvedDetailsOfLeave = $this->resolveDetailsOfLeaveFromRequest($request, $validated);

        $requestedPayMode = $this->resolveRequestedPayMode(
            $request,
            $validated,
            false,
            LeaveApplication::PAY_MODE_WITH_PAY
        );
        $selectedDatePayStatus = $this->normalizeSelectedDatePayStatusMap(
            array_key_exists('selected_date_pay_status', $validated)
                ? $validated['selected_date_pay_status']
                : $request->input('selected_date_pay_status')
        );
        $selectedDateCoverage = $this->normalizeSelectedDateCoverageMap(
            array_key_exists('selected_date_coverage', $validated)
                ? $validated['selected_date_coverage']
                : $request->input('selected_date_coverage')
        );
        $selectedDateHalfDayPortion = $this->normalizeSelectedDateHalfDayPortionMap(
            array_key_exists('selected_date_half_day_portion', $validated)
                ? $validated['selected_date_half_day_portion']
                : $request->input('selected_date_half_day_portion')
        );
        $resolvedSelectedDates = LeaveApplication::resolveSelectedDates(
            $validated['start_date'] ?? null,
            $validated['end_date'] ?? null,
            is_array($validated['selected_dates'] ?? null) ? $validated['selected_dates'] : null,
            (float) $validated['total_days']
        );
        $selectedDatePayStatus = $this->compactSelectedDatePayStatusMap(
            $selectedDatePayStatus,
            $resolvedSelectedDates,
            $requestedPayMode
        );
        $selectedDateCoverageMetadata = $this->synchronizeSelectedDateCoverageMetadata(
            $selectedDateCoverage,
            $selectedDateHalfDayPortion,
            $resolvedSelectedDates
        );
        $selectedDateCoverage = $selectedDateCoverageMetadata['selectedDateCoverage'];
        $selectedDateHalfDayPortion = $selectedDateCoverageMetadata['selectedDateHalfDayPortion'];
        $validated['leave_type_id'] = $this->resolveCanonicalLeaveTypeId((int) $validated['leave_type_id'])
            ?? (int) $validated['leave_type_id'];
        $leaveType = LeaveType::find((int) $validated['leave_type_id']);
        if (! $leaveType) {
            return response()->json([
                'message' => 'Selected leave type is not available.',
                'errors' => [
                    'leave_type_id' => ['Selected leave type is not available.'],
                ],
            ], 422);
        }

        $attachmentState = $this->resolveAttachmentStateFromRequest($request, $validated);
        $allowSlVlCrossDeduction = $this->resolveRequestSlVlCrossDeductionFlag($request, $validated);
        $appliedAllowSlVlCrossDeduction = false;
        $linkedVacationLeaveReservedDays = 0.0;
        $linkedSickLeaveReservedDays = 0.0;
        $policyResolution = $this->applyRegularLeavePolicy(
            $leaveType,
            (float) $validated['total_days'],
            $resolvedSelectedDates,
            $selectedDateCoverage,
            $selectedDatePayStatus,
            $requestedPayMode,
            false,
            (bool) ($attachmentState['attachment_submitted'] ?? false),
            $attachmentState['attachment_reference'] ?? null,
            true,
            $request->input('date_filed') ?? $app->created_at ?? now(),
            (string) ($validated['start_date'] ?? ''),
            (string) ($validated['end_date'] ?? ''),
            (string) ($validated['employee_control_no'] ?? ''),
            false,
            $resolvedDetailsOfLeave
        );
        if ($policyResolution instanceof JsonResponse) {
            return $policyResolution;
        }

        $requestedPayMode = $policyResolution['pay_mode'];
        $selectedDatePayStatus = $policyResolution['selected_date_pay_status'];
        $deductibleDays = (float) ($policyResolution['deductible_days'] ?? 0);
        $ctoDeductedHours = (float) ($policyResolution['cto_deducted_hours'] ?? 0);
        $attachmentRequired = (bool) ($policyResolution['attachment_required'] ?? false);
        $attachmentSubmitted = (bool) ($policyResolution['attachment_submitted'] ?? false);
        $attachmentReference = $policyResolution['attachment_reference'] ?? null;

        // Verify the employee belongs to the admin's department (by office name)
        $admin->loadMissing('department');
        $employee = $this->findEmployeeByControlNo((string) $validated['employee_control_no']);
        if (! $employee) {
            return response()->json([
                'message' => 'Employee not found in HRIS.',
                'errors' => ['employee_control_no' => ['Selected employee was not found in HRIS.']],
            ], 422);
        }

        if (! $this->adminDepartmentCanAccessEmployee(
            $admin->department_id !== null ? (int) $admin->department_id : null,
            $admin->department?->name,
            (string) $employee->control_no,
            $employee
        )) {
            return response()->json(['message' => 'You can only file leave for employees in your department.'], 403);
        }

        $duplicateDateValidation = $this->validateNoDuplicateLeaveDates(
            (string) $employee->control_no,
            (string) ($validated['start_date'] ?? ''),
            (string) ($validated['end_date'] ?? ''),
            $resolvedSelectedDates,
            $validated['total_days'],
            null,
            $selectedDateCoverage,
            $selectedDateHalfDayPortion
        );
        if ($duplicateDateValidation instanceof JsonResponse) {
            return $duplicateDateValidation;
        }

        $pendingLeaveTypeValidation = $this->validateNoPendingApplicationForLeaveType(
            (string) $employee->control_no,
            (int) $validated['leave_type_id']
        );
        if ($pendingLeaveTypeValidation instanceof JsonResponse) {
            return $pendingLeaveTypeValidation;
        }

        $eligibility = $this->validateRegularLeaveEligibility(
            (string) $employee->control_no,
            (int) $validated['leave_type_id'],
            (float) $validated['total_days'],
            $requestedPayMode,
            $deductibleDays,
            $ctoDeductedHours > 0 ? $ctoDeductedHours : null,
            false,
            $resolvedSelectedDates,
            $selectedDateCoverage,
            $selectedDatePayStatus,
            (string) ($validated['start_date'] ?? '')
        );
        if ($eligibility instanceof JsonResponse) {
            return $eligibility;
        }
        if (($eligibility['insufficient_balance'] ?? false) === true) {
            if ($this->isCtoLeaveType($leaveType, (int) $validated['leave_type_id'])) {
                return $this->buildInsufficientCtoBalanceResponse($eligibility);
            }

            if (LeaveType::isForcedLeaveType($leaveType, (int) $validated['leave_type_id'])) {
                return $this->buildInsufficientPrimaryLeaveBalanceResponse(
                    $leaveType,
                    (float) ($eligibility['available_balance'] ?? 0.0),
                    (float) ($eligibility['required_balance_days'] ?? $deductibleDays)
                );
            }

            $crossDeductionAvailableCredits = $this->resolveAvailableSlVlCrossDeductionBalanceForControlNo(
                (string) ($employee->control_no ?? $validated['employee_control_no'] ?? ''),
                $leaveType,
                (int) $validated['leave_type_id'],
                false,
                $allowSlVlCrossDeduction
            );
            $allocation = $this->resolveCreditBasedPayAllocation(
                $resolvedSelectedDates,
                $selectedDateCoverage,
                (float) $validated['total_days'],
                (float) ($eligibility['available_balance'] ?? 0.0),
                $selectedDatePayStatus,
                (string) ($employee->control_no ?? $validated['employee_control_no'] ?? ''),
                $leaveType,
                $resolvedDetailsOfLeave,
                $allowSlVlCrossDeduction,
                $crossDeductionAvailableCredits
            );
            $requestedPayMode = $allocation['pay_mode'];
            $selectedDatePayStatus = $allocation['selected_date_pay_status'];
            $deductibleDays = (float) ($allocation['deductible_days'] ?? 0.0);
            $appliedAllowSlVlCrossDeduction = $allowSlVlCrossDeduction
                && $deductibleDays > round(max((float) ($eligibility['available_balance'] ?? 0.0), 0.0), 3) + 1e-9;
            if ($appliedAllowSlVlCrossDeduction) {
                $crossBreakdown = $this->resolveSlVlCrossDeductionBreakdown(
                    $leaveType,
                    (int) $validated['leave_type_id'],
                    false,
                    $deductibleDays,
                    true,
                    $this->resolveSickLeaveTypeId(),
                    $this->resolveVacationLeaveTypeId(),
                    (float) ($eligibility['available_balance'] ?? 0.0),
                    $crossDeductionAvailableCredits,
                    $resolvedSelectedDates,
                    $selectedDatePayStatus,
                    $selectedDateCoverage,
                    (float) $validated['total_days'],
                    (string) ($employee->control_no ?? $validated['employee_control_no'] ?? '')
                );
                $linkedVacationLeaveReservedDays = (float) ($crossBreakdown['linked_vacation_deduction_days'] ?? 0.0);
                $linkedSickLeaveReservedDays = (float) ($crossBreakdown['linked_sick_deduction_days'] ?? 0.0);
            }
        }

        $forcedLeaveTypeId = $this->resolveForcedLeaveTypeId();
        $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
        $adminReservationDeductibleDays = ($eligibility['has_future_year_resettable'] ?? false) === true
            ? (float) ($eligibility['current_year_days'] ?? 0.0)
            : $deductibleDays;
        if (LeaveType::isForcedLeaveType($leaveType, (int) $validated['leave_type_id'])) {
            $linkedVacationLeaveReservedDays = round(max($adminReservationDeductibleDays, 0.0), 3);
        } elseif (! $appliedAllowSlVlCrossDeduction) {
            $linkedVacationLeaveReservedDays = $this->resolveLeaveTypeVacationLeaveDeductionDays(
                $leaveType,
                (int) $validated['leave_type_id'],
                false,
                (float) $validated['total_days'],
                $adminReservationDeductibleDays,
                $forcedLeaveTypeId,
                $vacationLeaveTypeId,
                (float) ($eligibility['available_balance'] ?? 0.0)
            );
        }

        $linkedForcedLeaveReservedDays = $this->resolveLeaveTypeForcedLeaveDeductionDays(
            $leaveType,
            (int) $validated['leave_type_id'],
            false,
            $adminReservationDeductibleDays,
            $forcedLeaveTypeId
        );

        $app = DB::transaction(function () use (
            $validated,
            $employee,
            $admin,
            $requestedPayMode,
            $selectedDatePayStatus,
            $selectedDateCoverage,
            $selectedDateHalfDayPortion,
            $resolvedSelectedDates,
            $deductibleDays,
            $ctoDeductedHours,
            $resolvedDetailsOfLeave,
            $attachmentRequired,
            $attachmentSubmitted,
            $attachmentReference,
            $appliedAllowSlVlCrossDeduction,
            $linkedVacationLeaveReservedDays,
            $linkedSickLeaveReservedDays,
            $linkedForcedLeaveReservedDays
        ) {
            $application = LeaveApplication::create([
                'employee_control_no' => (string) $employee->control_no,
                'leave_type_id' => $validated['leave_type_id'],
                'start_date' => $validated['start_date'] ?? null,
                'end_date' => $validated['end_date'] ?? null,
                'total_days' => $validated['total_days'],
                'deductible_days' => $deductibleDays,
                'cto_deducted_hours' => $this->hasLeaveApplicationCtoHoursColumn() && $ctoDeductedHours > 0 ? $ctoDeductedHours : null,
                'reason' => $validated['reason'] ?? null,
                'details_of_leave' => $resolvedDetailsOfLeave,
                'selected_dates' => $resolvedSelectedDates,
                'selected_date_pay_status' => $selectedDatePayStatus,
                'selected_date_coverage' => $selectedDateCoverage,
                'selected_date_half_day_portion' => $selectedDateHalfDayPortion,
                'commutation' => $validated['commutation'] ?? 'Not Requested',
                'pay_mode' => $requestedPayMode,
                'allow_sl_vl_cross_deduction' => $appliedAllowSlVlCrossDeduction,
                'linked_vacation_leave_deducted_days' => $linkedVacationLeaveReservedDays > 0.0 ? $linkedVacationLeaveReservedDays : null,
                'linked_sick_leave_deducted_days' => $linkedSickLeaveReservedDays > 0.0 ? $linkedSickLeaveReservedDays : null,
                'linked_forced_leave_deducted_days' => $linkedForcedLeaveReservedDays > 0.0 ? $linkedForcedLeaveReservedDays : null,
                'attachment_required' => $attachmentRequired,
                'attachment_submitted' => $attachmentSubmitted,
                'attachment_reference' => $attachmentReference,
                'status' => LeaveApplication::STATUS_PENDING_HR,
                'admin_id' => $admin->id,
                'admin_approved_at' => now(),
            ]);

            LeaveApplicationLog::create([
                'leave_application_id' => $application->id,
                'action' => LeaveApplicationLog::ACTION_SUBMITTED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_ADMIN,
                'performed_by_id' => $admin->id,
                'created_at' => now(),
            ]);

            LeaveApplicationLog::create([
                'leave_application_id' => $application->id,
                'action' => LeaveApplicationLog::ACTION_ADMIN_APPROVED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_ADMIN,
                'performed_by_id' => $admin->id,
                'remarks' => 'Filed by department admin on behalf of employee.',
                'created_at' => now(),
            ]);

            return $application;
        });

        $app->load('leaveType');
        $employeeName = trim((string) (($employee->firstname ?? '').' '.($employee->surname ?? '')));
        if ($employeeName === '') {
            $employeeName = $this->resolveEmployeeDisplayName($app);
        }

        $hrAccounts = HRAccount::all();
        foreach ($hrAccounts as $hrAccount) {
            Notification::send(
                $hrAccount,
                Notification::TYPE_LEAVE_REQUEST,
                'Leave Application Pending HR Review',
                "{$employeeName} filed a {$app->leaveType->name} leave (".self::formatDays($app->total_days).') through department admin and it awaits your review.',
                $app->id
            );
        }

        return response()->json([
            'message' => 'Leave application filed successfully and forwarded to HR.',
            'application' => $this->formatApplication($app->fresh(['leaveType'])),
        ], 201);
    }

    // ─── Admin: File monetization on behalf of an employee ─────────────

    /**
     * Handle monetization filed by admin on behalf of an employee.
     */
    private function adminStoreMonetization(Request $request, DepartmentAdmin $admin): JsonResponse
    {
        $validated = $request->validate([
            'employee_control_no' => ['required', 'string', 'regex:/^\d+$/'],
            'leave_type_id' => ['required', 'integer', 'exists:tblLeaveTypes,id'],
            'total_days' => ['required', 'numeric', 'min:'.LeaveApplication::MONETIZATION_MINIMUM_REQUEST_DAYS, 'max:999'],
            'monetization_leave_credits' => ['nullable', 'array', 'min:1', 'max:2'],
            'monetization_leave_credits.*.leave_type_id' => ['required_with:monetization_leave_credits', 'integer', 'exists:tblLeaveTypes,id'],
            'monetization_leave_credits.*.days' => ['required_with:monetization_leave_credits', 'numeric', 'min:0', 'max:999'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'details_of_leave' => ['nullable', 'string', 'max:2000'],
            'salary' => ['nullable', 'numeric', 'min:0'],
            'attachment' => ['nullable', 'file', 'max:10240'],
            'attachment_submitted' => ['nullable', 'boolean'],
            'attachment_attached' => ['nullable', 'boolean'],
            'has_attachment' => ['nullable', 'boolean'],
            'with_attachment' => ['nullable', 'boolean'],
            'attachment_reference' => ['nullable', 'string', 'max:500'],
        ]);

        $admin->loadMissing('department');
        $employee = $this->findEmployeeByControlNo((string) $validated['employee_control_no']);
        if (! $employee) {
            return response()->json([
                'message' => 'Employee not found in HRIS.',
                'errors' => ['employee_control_no' => ['Selected employee was not found in HRIS.']],
            ], 422);
        }

        if (! $this->adminDepartmentCanAccessEmployee(
            $admin->department_id !== null ? (int) $admin->department_id : null,
            $admin->department?->name,
            (string) $employee->control_no,
            $employee
        )) {
            return response()->json(['message' => 'You can only file for employees in your department.'], 403);
        }

        $leaveType = LeaveType::find($validated['leave_type_id']);
        $leaveTypeRestriction = $leaveType
            ? $this->assertEmployeeCanApplyForLeaveType($employee, $leaveType)
            : null;
        if ($leaveTypeRestriction instanceof JsonResponse) {
            return $leaveTypeRestriction;
        }

        $monetizationComponents = $this->normalizeMonetizationLeaveCreditComponents($validated, $leaveType);
        if ($monetizationComponents instanceof JsonResponse) {
            return $monetizationComponents;
        }

        $requestedDays = $this->sumMonetizationComponentDays($monetizationComponents);
        $monetizationBalanceRestriction = $this->validateMonetizationComponentBalances(
            (string) $employee->control_no,
            $monetizationComponents
        );
        if ($monetizationBalanceRestriction instanceof JsonResponse) {
            return $monetizationBalanceRestriction;
        }

        $attachmentState = $this->resolveAttachmentStateFromRequest($request, $validated);
        $attachmentRequired = $this->monetizationComponentsRequireAttachment($monetizationComponents);
        if ($attachmentRequired && ! (bool) ($attachmentState['attachment_submitted'] ?? false)) {
            $requiredDocumentMessage = 'Supporting attachment is required when Vacation Leave or Sick Leave monetization exceeds 10 days.';

            return response()->json([
                'message' => $requiredDocumentMessage,
                'errors' => [
                    'attachment' => [$requiredDocumentMessage],
                ],
            ], 422);
        }

        $equivalentAmount = null;
        $salary = $request->input('salary');
        if ($salary && is_numeric($salary) && (float) $salary > 0) {
            $dailyRate = (float) $salary / 22;
            $equivalentAmount = round($requestedDays * $dailyRate, 2);
        }

        $primaryLeaveTypeId = $this->resolvePrimaryMonetizationLeaveTypeId(
            $monetizationComponents,
            (int) $validated['leave_type_id']
        );
        $monetizationPayload = $this->serializeMonetizationLeaveCreditComponents($monetizationComponents);

        $app = DB::transaction(function () use (
            $validated,
            $employee,
            $admin,
            $equivalentAmount,
            $primaryLeaveTypeId,
            $requestedDays,
            $monetizationPayload,
            $attachmentRequired,
            $attachmentState
        ) {
            $application = LeaveApplication::create([
                'employee_control_no' => (string) $employee->control_no,
                'leave_type_id' => $primaryLeaveTypeId,
                'start_date' => null,
                'end_date' => null,
                'total_days' => $requestedDays,
                'deductible_days' => $requestedDays,
                'reason' => $validated['reason'] ?? null,
                'details_of_leave' => $validated['details_of_leave'] ?? null,
                'status' => LeaveApplication::STATUS_PENDING_HR,
                'admin_id' => $admin->id,
                'admin_approved_at' => now(),
                'is_monetization' => true,
                'commutation' => LeaveApplication::MONETIZATION_REQUIRED_COMMUTATION,
                'pay_mode' => LeaveApplication::PAY_MODE_WITH_PAY,
                'equivalent_amount' => $equivalentAmount,
                'monetization_leave_credits' => $monetizationPayload,
                'attachment_required' => $attachmentRequired,
                'attachment_submitted' => (bool) ($attachmentState['attachment_submitted'] ?? false),
                'attachment_reference' => $attachmentState['attachment_reference'] ?? null,
            ]);

            LeaveApplicationLog::create([
                'leave_application_id' => $application->id,
                'action' => LeaveApplicationLog::ACTION_SUBMITTED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_ADMIN,
                'performed_by_id' => $admin->id,
                'created_at' => now(),
            ]);

            LeaveApplicationLog::create([
                'leave_application_id' => $application->id,
                'action' => LeaveApplicationLog::ACTION_ADMIN_APPROVED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_ADMIN,
                'performed_by_id' => $admin->id,
                'remarks' => 'Monetization filed by department admin on behalf of employee.',
                'created_at' => now(),
            ]);

            return $application;
        });

        $app->load('leaveType');
        $employeeName = trim((string) (($employee->firstname ?? '').' '.($employee->surname ?? '')));
        if ($employeeName === '') {
            $employeeName = $this->resolveEmployeeDisplayName($app);
        }

        $hrAccounts = HRAccount::all();
        $monetizationLabel = $this->formatMonetizationComponentsLabel($monetizationComponents);
        foreach ($hrAccounts as $hrAccount) {
            Notification::send(
                $hrAccount,
                Notification::TYPE_LEAVE_REQUEST,
                'Monetization Request Pending HR Review',
                "{$employeeName} filed a {$monetizationLabel} monetization request (".self::formatDays($app->total_days).') through department admin and it awaits your review.',
                $app->id
            );
        }

        return response()->json([
            'message' => 'Monetization request filed successfully and forwarded to HR.',
            'application' => $this->formatApplication($app->fresh(['leaveType'])),
            'equivalent_amount' => $equivalentAmount,
        ], 201);
    }

    // ═══════════════════════════════════════════════════════════════════
    //  HELPERS
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Calculate max consecutive days from an array of date strings.
     *
     * @deprecated Use LeaveValidationService instead.
     */
    private function statusToFrontend(string $status): string
    {
        return match ($status) {
            LeaveApplication::STATUS_PENDING_ADMIN => 'Pending Admin',
            LeaveApplication::STATUS_PENDING_HR => 'Pending HR',
            LeaveApplication::STATUS_APPROVED => 'Approved',
            LeaveApplication::STATUS_REJECTED => 'Rejected',
            LeaveApplication::STATUS_RECALLED => 'Recalled',
            default => $status,
        };
    }

    /**
     * Format total days for display: remove trailing .00, proper singular/plural.
     * e.g. 4.00 → "4 days", 1.00 → "1 day", 0.50 → "0.5 days"
     */
    private static function formatDays($days): string
    {
        $num = (float) $days;
        $display = ($num == (int) $num) ? (int) $num : $num;

        return $display.' '.($num == 1 ? 'day' : 'days');
    }

    private function findEmployeeByControlNo(string $controlNo): ?object
    {
        $controlNo = trim($controlNo);
        if ($controlNo === '') {
            return null;
        }

        return HrisEmployee::findByControlNo($controlNo);
    }

    private function assertErmsEmployeeIsPulled(string $controlNo): ?JsonResponse
    {
        if (
            $this->isPulledEmployeeControlNo($controlNo)
            || $this->isDepartmentAdminEmployeeControlNo($controlNo)
        ) {
            return null;
        }

        return response()->json([
            ...$this->employeeControlNoResponse($controlNo),
            'message' => 'This employee is not yet enabled for LMS leave modules. Please contact your department admin.',
            'is_pulled_employee' => false,
            'is_department_admin_employee' => false,
            'can_access_leave_modules' => false,
        ], 403);
    }

    private function isPulledEmployeeControlNo(string $controlNo): bool
    {
        $controlNoCandidates = $this->controlNoCandidates($controlNo);
        if ($controlNoCandidates === []) {
            return false;
        }

        return EmployeeDepartmentAssignment::query()
            ->whereIn('employee_control_no', $controlNoCandidates)
            ->exists();
    }

    private function isDepartmentAdminEmployeeControlNo(string $controlNo): bool
    {
        $controlNoCandidates = $this->controlNoCandidates($controlNo);
        if ($controlNoCandidates === []) {
            return false;
        }

        return DepartmentAdmin::query()
            ->whereIn('employee_control_no', $controlNoCandidates)
            ->whereHas('department', fn ($query) => $query->where('is_inactive', false))
            ->exists();
    }

    /**
     * @return array<string, int>
     */
    private function resolveLatestAssignmentDepartmentMap(): array
    {
        $latestDepartmentByControlNo = [];

        $rows = EmployeeDepartmentAssignment::query()
            ->select(['employee_control_no', 'department_id', 'assigned_at', 'id'])
            ->orderByDesc('assigned_at')
            ->orderByDesc('id')
            ->get();

        foreach ($rows as $row) {
            $normalizedControlNo = $this->normalizeControlNo((string) ($row->employee_control_no ?? ''));
            if ($normalizedControlNo === '' || array_key_exists($normalizedControlNo, $latestDepartmentByControlNo)) {
                continue;
            }

            $departmentId = (int) ($row->department_id ?? 0);
            if ($departmentId <= 0) {
                continue;
            }

            $latestDepartmentByControlNo[$normalizedControlNo] = $departmentId;
        }

        return $latestDepartmentByControlNo;
    }

    private function resolveLatestAssignedDepartmentIdForControlNo(?string $controlNo): ?int
    {
        $rawControlNo = trim((string) ($controlNo ?? ''));
        if ($rawControlNo === '') {
            return null;
        }

        $controlNoCandidates = array_values(array_unique(array_filter([
            $rawControlNo,
            $this->normalizeControlNo($rawControlNo),
        ])));

        if ($controlNoCandidates === []) {
            return null;
        }

        $departmentId = EmployeeDepartmentAssignment::query()
            ->whereIn('employee_control_no', $controlNoCandidates)
            ->orderByDesc('assigned_at')
            ->orderByDesc('id')
            ->value('department_id');

        $resolvedDepartmentId = (int) ($departmentId ?? 0);

        return $resolvedDepartmentId > 0 ? $resolvedDepartmentId : null;
    }

    private function findDepartmentEmployeeControlNos(
        ?string $departmentName,
        ?bool $activeOnly = null,
        ?int $departmentId = null
    ): array {
        $normalizedDepartmentName = trim((string) ($departmentName ?? ''));
        $resolvedDepartmentId = (int) ($departmentId ?? 0);
        $hrisControlNos = [];
        $latestAssignmentDepartmentMap = $this->resolveLatestAssignmentDepartmentMap();

        if ($normalizedDepartmentName !== '') {
            $hrisControlNos = HrisEmployee::controlNosByOffice($normalizedDepartmentName, $activeOnly);
        }

        $hrisControlNos = collect($hrisControlNos)
            ->map(fn (mixed $value): string => trim((string) $value))
            ->filter(fn (string $controlNo): bool => $controlNo !== '')
            ->filter(function (string $controlNo) use ($resolvedDepartmentId, $latestAssignmentDepartmentMap): bool {
                if ($resolvedDepartmentId <= 0) {
                    return true;
                }

                $normalizedControlNo = $this->normalizeControlNo($controlNo);
                if ($normalizedControlNo === '') {
                    return false;
                }

                $latestAssignedDepartmentId = $latestAssignmentDepartmentMap[$normalizedControlNo] ?? null;
                if ($latestAssignedDepartmentId === null) {
                    return true;
                }

                return (int) $latestAssignedDepartmentId === $resolvedDepartmentId;
            })
            ->values()
            ->all();

        $assignedControlNos = $resolvedDepartmentId > 0
            ? collect($latestAssignmentDepartmentMap)
                ->filter(fn (int $assignedDepartmentId): bool => $assignedDepartmentId === $resolvedDepartmentId)
                ->keys()
                ->map(fn (mixed $value): string => trim((string) $value))
                ->filter(fn (string $controlNo): bool => $controlNo !== '')
                ->values()
                ->all()
            : [];

        $resolvedControlNos = array_values(array_unique([
            ...$hrisControlNos,
            ...$assignedControlNos,
        ]));

        if ($resolvedControlNos === []) {
            if ($resolvedDepartmentId > 0) {
                return [];
            }

            $resolvedControlNos = HrisEmployee::controlNosByOffice($departmentName, $activeOnly);
        }

        return collect($resolvedControlNos)
            ->map(fn (mixed $value): string => trim((string) $value))
            ->filter(fn (string $controlNo): bool => $controlNo !== '')
            ->flatMap(function (string $controlNo): array {
                $normalizedControlNo = $this->normalizeControlNo($controlNo);

                return array_values(array_unique([
                    $controlNo,
                    $normalizedControlNo,
                ]));
            })
            ->filter(fn (string $controlNo): bool => $controlNo !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, object>  $hrisEmployees
     * @return array<string, array<int, LeaveBalance>>
     */
    private function buildLeaveBalanceLookupForEmployees(Collection $hrisEmployees): array
    {
        if ($hrisEmployees->isEmpty()) {
            return [];
        }

        $candidateControlNos = $hrisEmployees
            ->map(static fn (object $employee): string => trim((string) ($employee->control_no ?? '')))
            ->filter(static fn (string $controlNo): bool => $controlNo !== '')
            ->flatMap(fn (string $controlNo): array => array_values(array_unique([
                $controlNo,
                $this->normalizeControlNo($controlNo),
            ])))
            ->filter(static fn (string $controlNo): bool => $controlNo !== '')
            ->unique()
            ->values()
            ->all();

        if ($candidateControlNos === []) {
            return [];
        }

        $balanceQuery = LeaveBalance::query()
            ->with('leaveType');

        $this->whereInEmployeeControlNos($balanceQuery, $candidateControlNos);

        $balances = $balanceQuery->get();

        $lookup = [];
        foreach ($balances as $balance) {
            if (! $balance instanceof LeaveBalance) {
                continue;
            }

            $normalizedControlNo = $this->normalizeControlNo((string) ($balance->employee_control_no ?? ''));
            if ($normalizedControlNo === '') {
                continue;
            }

            if (! isset($lookup[$normalizedControlNo])) {
                $lookup[$normalizedControlNo] = [];
            }

            $lookup[$normalizedControlNo][] = $balance;
        }

        return $lookup;
    }

    private function sameOffice(mixed $left, mixed $right): bool
    {
        $leftOffice = $this->normalizeOffice($left);
        $rightOffice = $this->normalizeOffice($right);

        return $leftOffice !== '' && $leftOffice === $rightOffice;
    }

    private function adminDepartmentCanAccessEmployee(
        ?int $departmentId,
        ?string $departmentName,
        string $employeeControlNo,
        ?object $employee = null
    ): bool {
        $resolvedDepartmentId = (int) ($departmentId ?? 0);
        if ($resolvedDepartmentId > 0) {
            $latestAssignedDepartmentId = $this->resolveLatestAssignedDepartmentIdForControlNo($employeeControlNo);
            if ($latestAssignedDepartmentId !== null) {
                return (int) $latestAssignedDepartmentId === $resolvedDepartmentId;
            }
        }

        if (! $employee) {
            return false;
        }

        return $this->sameOffice($employee->office ?? null, $departmentName);
    }

    private function normalizeOffice(mixed $value): string
    {
        return strtoupper(trim((string) ($value ?? '')));
    }

    private function controlNoCandidates(string $controlNo): array
    {
        $rawControlNo = trim($controlNo);
        if ($rawControlNo === '') {
            return [];
        }

        $candidates = [
            $rawControlNo,
            $this->normalizeControlNo($rawControlNo),
        ];

        $employee = $this->findEmployeeByControlNo($rawControlNo);
        if ($employee && trim((string) ($employee->control_no ?? '')) !== '') {
            $candidates[] = trim((string) $employee->control_no);
        }

        return array_values(array_unique(array_filter(
            $candidates,
            static fn (string $value): bool => trim($value) !== ''
        )));
    }

    private function resolveApplicationEmployee(LeaveApplication $app): ?object
    {
        if ($app->employee_control_no === null) {
            return null;
        }

        return $this->findEmployeeByControlNo((string) $app->employee_control_no);
    }

    private function applyApplicationOwnershipFilter($query, string $controlNo): void
    {
        $controlNoCandidates = $this->controlNoCandidates($controlNo);
        if ($controlNoCandidates === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function ($nestedQuery) use ($controlNoCandidates): void {
            $nestedQuery->whereIn('employee_control_no', $controlNoCandidates)
                ->orWhereHas('applicantAdmin', function ($adminQuery) use ($controlNoCandidates): void {
                    $adminQuery->whereIn('employee_control_no', $controlNoCandidates);
                });
        });
    }

    private function findAdminEmployeeControlNo(int $adminId): ?string
    {
        if ($adminId <= 0) {
            return null;
        }

        $admin = DepartmentAdmin::query()->find($adminId);
        if (! $admin) {
            return null;
        }

        $rawControlNo = trim((string) $admin->employee_control_no);
        if ($rawControlNo === '') {
            return null;
        }

        $employee = $this->findEmployeeByControlNo($rawControlNo);

        return trim((string) ($employee?->control_no ?? $rawControlNo));
    }

    private function resolveCanonicalLeaveTypeId(?int $leaveTypeId): ?int
    {
        return LeaveType::resolveCanonicalLeaveTypeId($leaveTypeId);
    }

    private function resolveBalanceLookupLeaveTypeIds(int $leaveTypeId): array
    {
        $canonicalLeaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;
        if ($canonicalLeaveTypeId <= 0) {
            return [];
        }

        if (LeaveType::isSpecialPrivilegeType(null, $canonicalLeaveTypeId)) {
            $relatedLeaveTypeIds = LeaveType::resolveSpecialPrivilegeRelatedTypeIds();
            if ($relatedLeaveTypeIds !== []) {
                return $relatedLeaveTypeIds;
            }
        }

        return [$canonicalLeaveTypeId];
    }

    private function shouldPreferLeaveBalanceRecord(LeaveBalance $candidate, LeaveBalance $current): bool
    {
        $candidateUpdatedAt = $candidate->updated_at?->timestamp ?? 0;
        $currentUpdatedAt = $current->updated_at?->timestamp ?? 0;

        if ($candidateUpdatedAt !== $currentUpdatedAt) {
            return $candidateUpdatedAt > $currentUpdatedAt;
        }

        return (int) $candidate->id > (int) $current->id;
    }

    private function mapLeaveBalancesByCanonicalTypeId(iterable $balances): array
    {
        $mappedBalances = [];

        foreach ($balances as $balance) {
            if (! $balance instanceof LeaveBalance) {
                continue;
            }

            $typeId = (int) ($balance->leave_type_id ?? 0);
            if ($typeId <= 0) {
                continue;
            }

            $canonicalTypeId = $this->resolveCanonicalLeaveTypeId($typeId) ?? $typeId;
            if (
                ! array_key_exists($canonicalTypeId, $mappedBalances)
                || $this->shouldPreferLeaveBalanceRecord($balance, $mappedBalances[$canonicalTypeId])
            ) {
                $mappedBalances[$canonicalTypeId] = $balance;
            }
        }

        return $mappedBalances;
    }

    private function findPreferredEmployeeLeaveBalanceRecord(
        string $employeeControlNo,
        int $leaveTypeId,
        bool $lockForUpdate = false
    ): ?LeaveBalance {
        $lookupLeaveTypeIds = $this->resolveBalanceLookupLeaveTypeIds($leaveTypeId);
        if ($lookupLeaveTypeIds === []) {
            return null;
        }

        $query = $this->queryLeaveBalancesByEmployeeControlNo($employeeControlNo)
            ->whereIn('leave_type_id', $lookupLeaveTypeIds)
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    private function queryLeaveBalancesByEmployeeControlNo(string $employeeControlNo)
    {
        $candidateEmployeeIds = $this->controlNoCandidates($employeeControlNo);
        if ($candidateEmployeeIds === []) {
            return LeaveBalance::query()->whereRaw('1 = 0');
        }

        return LeaveBalance::query()
            ->whereIn('employee_control_no', $candidateEmployeeIds);
    }

    private function findAdminEmployeeLeaveBalance(int $adminId, int $leaveTypeId, bool $lockForUpdate = false): ?LeaveBalance
    {
        $employeeControlNo = $this->findAdminEmployeeControlNo($adminId);
        if ($employeeControlNo === null) {
            return null;
        }

        return $this->findPreferredEmployeeLeaveBalanceRecord($employeeControlNo, $leaveTypeId, $lockForUpdate);
    }

    private function restoreApplicationBalance(
        LeaveApplication $app,
        int $restoreLeaveTypeId,
        float $daysToRestore
    ): void {
        $restoreLeaveTypeId = $this->resolveCanonicalLeaveTypeId($restoreLeaveTypeId) ?? $restoreLeaveTypeId;
        $restoreAmount = round(max($daysToRestore, 0.0), 3);
        if ($restoreLeaveTypeId <= 0 || $restoreAmount <= 0.0) {
            return;
        }

        if ($app->employee_control_no) {
            $balance = $this->findPreferredEmployeeLeaveBalanceRecord(
                (string) $app->employee_control_no,
                $restoreLeaveTypeId,
                true
            );

            if (! $balance) {
                throw new \RuntimeException('HR_RECALL_BALANCE_CONFLICT');
            }

            $balance->increment('balance', $restoreAmount);

            return;
        }

        if ($app->applicant_admin_id) {
            $balance = $this->findAdminEmployeeLeaveBalance(
                (int) $app->applicant_admin_id,
                $restoreLeaveTypeId,
                true
            );

            if (! $balance) {
                throw new \RuntimeException('HR_RECALL_BALANCE_CONFLICT');
            }

            $balance->increment('balance', $restoreAmount);
        }
    }

    private function formatErmsEmployeeContext(object $employee): array
    {
        $statusKey = $this->resolveEmploymentStatusKey($employee->status ?? null);
        $resolvedSchedule = $this->workScheduleService()->resolveScheduleForEmployee(
            (string) ($employee->control_no ?? '')
        );

        return [
            'control_no' => (string) ($employee->control_no ?? ''),
            'firstname' => $employee->firstname ?? null,
            'surname' => $employee->surname ?? null,
            'middlename' => $employee->middlename ?? null,
            'office' => $employee->office ?? null,
            'designation' => $employee->designation ?? null,
            'status' => $this->formatEmploymentStatusLabel($employee->status ?? null),
            'raw_status' => $this->trimNullableString($employee->status ?? null),
            'employment_status_key' => $statusKey,
            'ui_variant' => $statusKey === LeaveType::EMPLOYMENT_STATUS_CONTRACTUAL ? 'contractual' : 'default',
            'allowed_leave_scope' => $this->employeeHasResolvedEmploymentStatus($employee) ? 'configured' : 'unverified',
            'is_contractual' => $statusKey === LeaveType::EMPLOYMENT_STATUS_CONTRACTUAL,
            'working_hours_per_day' => round((float) ($resolvedSchedule['working_hours_per_day'] ?? WorkScheduleService::STANDARD_WORKDAY_HOURS), 2),
            'whole_day_leave_deduction' => round((float) ($resolvedSchedule['whole_day_leave_deduction'] ?? 1.0), 3),
            'half_day_leave_deduction' => round((float) ($resolvedSchedule['half_day_leave_deduction'] ?? 0.5), 3),
        ];
    }

    private function getAllowedErmsLeaveTypesForEmployee(object $employee)
    {
        return LeaveType::query()
            ->withoutLegacySpecialPrivilegeAliases()
            ->orderBy('name')
            ->get([
                'id',
                'name',
                'category',
                'max_days',
                'is_credit_based',
                'requires_documents',
                'allowed_status',
            ])
            ->filter(fn (LeaveType $leaveType): bool => ! $this->employeeHasResolvedEmploymentStatus($employee)
                || $leaveType->allowsEmploymentStatus($employee->status ?? null))
            ->map(fn (LeaveType $leaveType): array => [
                'id' => (int) $leaveType->id,
                'name' => $leaveType->name,
                'category' => $leaveType->category,
                'max_days' => $leaveType->max_days !== null ? (int) $leaveType->max_days : null,
                'is_credit_based' => (bool) $leaveType->is_credit_based,
                'requires_documents' => (bool) $leaveType->requires_documents,
                'allowed_status' => $leaveType->normalizedAllowedStatuses(),
                'allowed_status_labels' => $leaveType->allowedStatusLabels(),
            ])
            ->values();
    }

    private function assertEmployeeCanApplyForLeaveType(
        object $employee,
        LeaveType $leaveType,
        bool $skipEventBasedReuseRule = false
    ): ?JsonResponse {
        $configuredRuleRestriction = $this->assertEmployeeCanUseConfiguredLeaveTypeRule(
            $employee,
            $leaveType,
            'This leave type is not available for the selected employee status.'
        );
        if ($configuredRuleRestriction instanceof JsonResponse) {
            return $configuredRuleRestriction;
        }

        if ($skipEventBasedReuseRule) {
            return null;
        }

        return $this->assertEmployeeCanReuseEventBasedLeaveType($employee, $leaveType);
    }

    private function assertEmployeeCanAccessLeaveTypeBalance(object $employee, LeaveType $leaveType): ?JsonResponse
    {
        return $this->assertEmployeeCanUseConfiguredLeaveTypeRule(
            $employee,
            $leaveType,
            'This leave type balance is not available for the selected employee status.'
        );
    }

    private function assertEmployeeCanUseConfiguredLeaveTypeRule(
        object $employee,
        LeaveType $leaveType,
        string $fallbackMessage
    ): ?JsonResponse {
        if (! $this->employeeHasResolvedEmploymentStatus($employee)) {
            return null;
        }

        if ($leaveType->allowsEmploymentStatus($employee->status ?? null)) {
            return null;
        }

        $statusLabel = $this->formatEmploymentStatusLabel($employee->status ?? null) ?? 'selected';
        $allowedStatusLabels = $leaveType->allowedStatusLabels();
        $message = $allowedStatusLabels !== []
            ? sprintf(
                '%s is only available for %s.',
                $leaveType->name,
                implode(', ', $allowedStatusLabels)
            )
            : sprintf(
                '%s is not available for %s employees.',
                $leaveType->name,
                $statusLabel
            );

        if (trim($message) === '') {
            $message = $fallbackMessage;
        }

        return response()->json([
            'message' => $message,
            'errors' => [
                'leave_type_id' => [$message],
            ],
        ], 422);
    }

    private function assertEmployeeCanReuseEventBasedLeaveType(object $employee, LeaveType $leaveType): ?JsonResponse
    {
        if (! $this->shouldEnforceEventBasedMaxDaysReuseRule($leaveType)) {
            return null;
        }

        $activeApprovedApplication = $this->findActiveApprovedEventBasedLeaveApplication($employee, (int) $leaveType->id);
        if (! $activeApprovedApplication instanceof LeaveApplication) {
            return null;
        }

        $activeThroughDate = $this->resolveApplicationLastLeaveDate($activeApprovedApplication);
        if ($activeThroughDate === null) {
            return null;
        }

        $message = sprintf(
            '%s cannot be filed again until the current approved leave period ends on %s.',
            $leaveType->name,
            $activeThroughDate
        );

        return response()->json([
            'message' => $message,
            'errors' => [
                'leave_type_id' => [$message],
            ],
            'active_approved_application_id' => (int) $activeApprovedApplication->id,
            'active_through_date' => $activeThroughDate,
        ], 422);
    }

    private function shouldEnforceEventBasedMaxDaysReuseRule(LeaveType $leaveType): bool
    {
        $category = strtoupper(trim((string) ($leaveType->category ?? '')));
        $maxDays = round((float) ($leaveType->max_days ?? 0), 2);

        return $category === LeaveType::CATEGORY_EVENT && $maxDays > 0.0;
    }

    private function findActiveApprovedEventBasedLeaveApplication(object $employee, int $leaveTypeId): ?LeaveApplication
    {
        $employeeControlNo = $this->resolveEmployeeControlNoForLeaveTypeRule($employee);
        if ($employeeControlNo === null || $leaveTypeId <= 0) {
            return null;
        }

        $controlNoCandidates = $this->controlNoCandidates($employeeControlNo);
        if ($controlNoCandidates === []) {
            return null;
        }

        $lookupLeaveTypeIds = $this->resolveBalanceLookupLeaveTypeIds($leaveTypeId);
        if ($lookupLeaveTypeIds === []) {
            $lookupLeaveTypeIds = [$leaveTypeId];
        }

        $today = now()->toDateString();

        return LeaveApplication::query()
            ->whereIn('employee_control_no', $controlNoCandidates)
            ->whereIn('leave_type_id', $lookupLeaveTypeIds)
            ->where('status', LeaveApplication::STATUS_APPROVED)
            ->orderByDesc('end_date')
            ->orderByDesc('id')
            ->get()
            ->first(function (LeaveApplication $application) use ($today): bool {
                $lastLeaveDate = $this->resolveApplicationLastLeaveDate($application);

                return $lastLeaveDate !== null && $lastLeaveDate >= $today;
            });
    }

    private function resolveEmployeeControlNoForLeaveTypeRule(object $employee): ?string
    {
        $rawControlNo = trim((string) (
            $employee->control_no
            ?? $employee->employee_control_no
            ?? $employee->erms_control_no
            ?? ''
        ));

        return $rawControlNo !== '' ? $rawControlNo : null;
    }

    private function resolveApplicationLastLeaveDate(LeaveApplication $application): ?string
    {
        $resolvedSelectedDates = $application->resolvedSelectedDates();
        if (is_array($resolvedSelectedDates) && $resolvedSelectedDates !== []) {
            $lastSelectedDate = max($resolvedSelectedDates);
            $normalizedLastSelectedDate = $this->resolveIsoDate($lastSelectedDate);
            if ($normalizedLastSelectedDate !== null) {
                return $normalizedLastSelectedDate->toDateString();
            }
        }

        $endDate = $application->end_date?->toDateString();
        if (is_string($endDate) && $endDate !== '') {
            return $endDate;
        }

        $startDate = $application->start_date?->toDateString();

        return is_string($startDate) && $startDate !== '' ? $startDate : null;
    }

    private function employeeHasResolvedEmploymentStatus(object $employee): bool
    {
        return $this->resolveEmploymentStatusKey($employee->status ?? null) !== null;
    }

    private function resolveEmploymentStatusKey(?string $status): ?string
    {
        return LeaveType::normalizeEmploymentStatusKey($status);
    }

    private function formatEmploymentStatusLabel(?string $status): ?string
    {
        return LeaveType::formatEmploymentStatusLabel($status) ?? $this->trimNullableString($status);
    }

    private function normalizeDetailsOfLeavePayload(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            $decodedValue = json_decode(trim($value), true);
            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decodedValue)) {
                return null;
            }
            $value = $decodedValue;
        }

        if (! is_array($value)) {
            return null;
        }

        $normalizedPayload = [];
        foreach (self::DETAILS_OF_LEAVE_FIELDS as $fieldName) {
            $fieldValue = $this->trimNullableString($value[$fieldName] ?? null);
            if ($fieldValue !== null) {
                $normalizedPayload[$fieldName] = $fieldValue;
            }
        }

        return $normalizedPayload === [] ? null : $normalizedPayload;
    }

    private function encodeDetailsOfLeavePayload(array $payload): ?string
    {
        $encodedPayload = json_encode($payload, JSON_UNESCAPED_UNICODE);

        return $encodedPayload === false ? null : $encodedPayload;
    }

    private function resolveDetailsOfLeaveFromRequest(Request $request, array $validated): ?string
    {
        $validatedDetailsOfLeave = $this->trimNullableString($validated['details_of_leave'] ?? null);
        if ($validatedDetailsOfLeave !== null) {
            $normalizedValidatedPayload = $this->normalizeDetailsOfLeavePayload($validatedDetailsOfLeave);
            if ($normalizedValidatedPayload !== null) {
                return $this->encodeDetailsOfLeavePayload($normalizedValidatedPayload);
            }

            return $validatedDetailsOfLeave;
        }

        $normalizedRequestPayload = $this->normalizeDetailsOfLeavePayload($request->input('details'));
        if ($normalizedRequestPayload !== null) {
            return $this->encodeDetailsOfLeavePayload($normalizedRequestPayload);
        }

        return null;
    }

    private function resolveRequestedDetailsOfLeaveForUpdate(
        Request $request,
        array $validated,
        LeaveApplication $app
    ): ?string {
        if (array_key_exists('details_of_leave', $validated) || $request->exists('details')) {
            return $this->resolveDetailsOfLeaveFromRequest($request, $validated);
        }

        return $this->trimNullableString($app->details_of_leave);
    }

    private function trimNullableString(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed === '' ? null : $trimmed;
    }

    private function isHrAccessControlOwner(HRAccount $hr): bool
    {
        return app(HrAccessControlService::class)->isAccessControlOwner($hr);
    }

    private function normalizeHrApplicationEditPayload(array $input, LeaveApplication $app): array|JsonResponse
    {
        $leaveType = $app->leaveType ?? LeaveType::find((int) $app->leave_type_id);
        if (! $leaveType instanceof LeaveType) {
            return response()->json([
                'message' => 'Selected leave type is no longer available.',
            ], 422);
        }
        $app->setRelation('leaveType', $leaveType);

        $rows = $this->normalizeHrApplicationEditRows($input, $app);
        if ($rows instanceof JsonResponse) {
            return $rows;
        }

        if ($rows === []) {
            return response()->json([
                'message' => 'Please add at least one leave date.',
                'errors' => ['pay_status_rows' => ['Please add at least one leave date.']],
            ], 422);
        }

        $selectedDates = array_keys($rows);
        sort($selectedDates);

        $payStatusByDate = [];
        $coverageByDate = [];
        $halfDayPortionByDate = [];
        $deductibleDaysByDate = [];
        $withoutPayDaysByDate = [];
        $totalDays = 0.0;
        $deductibleDays = 0.0;
        $withoutPayDays = 0.0;

        foreach ($selectedDates as $dateKey) {
            $row = $rows[$dateKey];
            $payStatusByDate[$dateKey] = $row['pay_status'];
            $coverageByDate[$dateKey] = $row['coverage'];
            if (($row['half_day_portion'] ?? null) !== null) {
                $halfDayPortionByDate[$dateKey] = $row['half_day_portion'];
            }

            $deductibleDaysByDate[$dateKey] = $row['with_pay_days'];
            $withoutPayDaysByDate[$dateKey] = $row['without_pay_days'];
            $totalDays += $row['coverage_days'];
            $deductibleDays += $row['with_pay_days'];
            $withoutPayDays += $row['without_pay_days'];
        }

        $isForcedLeave = LeaveType::isForcedLeaveType($leaveType, (int) $app->leave_type_id);
        $payMode = $isForcedLeave || $deductibleDays > 0.0
            ? LeaveApplication::PAY_MODE_WITH_PAY
            : LeaveApplication::PAY_MODE_WITHOUT_PAY;
        $selectedDatePayStatus = $this->compactSelectedDatePayStatusMap(
            $payStatusByDate,
            $selectedDates,
            $payMode
        );
        $coverageMetadata = $this->synchronizeSelectedDateCoverageMetadata(
            $coverageByDate,
            $halfDayPortionByDate,
            $selectedDates
        );

        return [
            'request_kind' => self::HR_APPLICATION_EDIT_REQUEST_KIND,
            'action_type' => LeaveApplicationUpdateRequest::ACTION_TYPE_UPDATE,
            'previous_start_date' => $app->start_date?->toDateString() ?: ($app->resolvedSelectedDates()[0] ?? null),
            'previous_end_date' => $app->end_date?->toDateString() ?: ($app->resolvedSelectedDates()[count($app->resolvedSelectedDates()) - 1] ?? null),
            'previous_selected_dates' => $app->resolvedSelectedDates(),
            'previous_selected_date_coverage' => is_array($app->selected_date_coverage) ? $app->selected_date_coverage : null,
            'previous_selected_date_half_day_portion' => is_array($app->selected_date_half_day_portion) ? $app->selected_date_half_day_portion : null,
            'previous_total_days' => (float) ($app->total_days ?? 0.0),
            'leave_type_id' => (int) $app->leave_type_id,
            'leave_type_name' => $leaveType->name,
            'start_date' => $selectedDates[0] ?? null,
            'end_date' => $selectedDates[count($selectedDates) - 1] ?? null,
            'selected_dates' => $selectedDates,
            'selected_date_pay_status' => $selectedDatePayStatus,
            'selected_date_coverage' => $coverageMetadata['selectedDateCoverage'],
            'selected_date_half_day_portion' => $coverageMetadata['selectedDateHalfDayPortion'],
            'selected_date_deduction' => $this->compactHrEditNumericDateMap($deductibleDaysByDate, $selectedDates),
            'selected_date_without_pay' => $this->compactHrEditNumericDateMap($withoutPayDaysByDate, $selectedDates),
            'deductible_days_by_date' => $this->compactHrEditNumericDateMap($deductibleDaysByDate, $selectedDates),
            'without_pay_days_by_date' => $this->compactHrEditNumericDateMap($withoutPayDaysByDate, $selectedDates),
            'pay_status_rows' => array_values($rows),
            'total_days' => round(max($totalDays, 0.0), 2),
            'deductible_days' => round(max($deductibleDays, 0.0), 3),
            'without_pay_days' => round(max($withoutPayDays, 0.0), 3),
            'pay_mode' => $payMode,
            'allow_sl_vl_cross_deduction' => $this->resolvePayloadSlVlCrossDeductionFlag(
                $input,
                (bool) ($app->allow_sl_vl_cross_deduction ?? false)
            ),
            'is_monetization' => false,
        ];
    }

    private function normalizeHrApplicationEditRows(array $input, LeaveApplication $app): array|JsonResponse
    {
        $rawRows = $this->normalizeHrEditRowsInput(
            $input['pay_status_rows'] ?? $input['payStatusRows'] ?? null
        );

        if ($rawRows === []) {
            $rawRows = $this->buildHrApplicationEditRowsFromMaps($input, $app);
        }

        if ($rawRows === []) {
            return [];
        }

        $rowsByDate = [];
        $employeeControlNo = trim((string) ($app->employee_control_no ?? '')) ?: null;
        $fallbackPayMode = $this->normalizePayMode($app->pay_mode ?? null, false);

        $shouldForceAbroadWeekendWithoutPay = $this->shouldForceAbroadWeekendWithoutPay(
            $app->leaveType,
            (int) $app->leave_type_id,
            $app->details_of_leave
        );

        foreach ($rawRows as $index => $rawRow) {
            if (! is_array($rawRow)) {
                continue;
            }

            $dateKey = $this->normalizeDateKey(
                $rawRow['date_key']
                ?? $rawRow['dateKey']
                ?? $rawRow['date']
                ?? $rawRow['selected_date']
                ?? $rawRow['selectedDate']
                ?? null
            );
            if ($dateKey === null) {
                return response()->json([
                    'message' => 'Each edit row must include a valid date.',
                    'errors' => ["pay_status_rows.{$index}.date" => ['Each edit row must include a valid date.']],
                ], 422);
            }

            $isAbroadWeekend = $shouldForceAbroadWeekendWithoutPay && $this->isWeekendDateKey($dateKey);

            $coverageInput = $rawRow['coverage_code']
                ?? $rawRow['coverageCode']
                ?? $rawRow['coverage']
                ?? $rawRow['coverageLabel']
                ?? 'whole';
            $coverage = $this->normalizeSelectedDateCoverageValue($coverageInput) ?? 'whole';
            $halfDayPortion = $coverage === 'half'
                ? ($this->normalizeSelectedDateHalfDayPortionValue(
                    $rawRow['half_day_portion']
                    ?? $rawRow['halfDayPortion']
                    ?? $rawRow['portion']
                    ?? $coverageInput
                ) ?? 'AM')
                : null;
            $coverageDays = $isAbroadWeekend ? 0.0 : round(max(
                $this->workScheduleService()->resolveCoverageDeductionDays($coverage, $employeeControlNo),
                0.0
            ), 3);

            $rawPayStatus = $rawRow['pay_status']
                ?? $rawRow['payStatus']
                ?? $rawRow['status']
                ?? $fallbackPayMode;
            $payStatus = $this->resolvePayModeFromStatusValue($rawPayStatus) ?? $fallbackPayMode;

            $rawWithPayDays = $rawRow['wp']
                ?? $rawRow['with_pay_days']
                ?? $rawRow['withPayDays']
                ?? $rawRow['deductible_days']
                ?? $rawRow['deduction_days']
                ?? $rawRow['deductionDays']
                ?? null;
            $rawWithoutPayDays = $rawRow['wop']
                ?? $rawRow['without_pay_days']
                ?? $rawRow['withoutPayDays']
                ?? $rawRow['without_pay']
                ?? $rawRow['wopDays']
                ?? null;

            $withPayDays = $isAbroadWeekend ? 0.0 : ($payStatus === LeaveApplication::PAY_MODE_WITH_PAY
                ? $this->normalizeHrEditDayValue($rawWithPayDays, $coverageDays)
                : 0.0);
            $withoutPayDays = $isAbroadWeekend ? 0.0 : ($payStatus === LeaveApplication::PAY_MODE_WITHOUT_PAY
                ? $this->normalizeHrEditDayValue($rawWithoutPayDays, $coverageDays)
                : 0.0);

            $rowsByDate[$dateKey] = [
                'date_key' => $dateKey,
                'dateKey' => $dateKey,
                'coverage' => $coverage,
                'coverage_code' => $halfDayPortion !== null ? 'half_'.strtolower($halfDayPortion) : 'whole',
                'coverageCode' => $halfDayPortion !== null ? 'half_'.strtolower($halfDayPortion) : 'whole',
                'half_day_portion' => $halfDayPortion,
                'halfDayPortion' => $halfDayPortion,
                'coverage_days' => $coverageDays,
                'coverageDays' => $coverageDays,
                'pay_status' => $payStatus,
                'payStatus' => $payStatus,
                'with_pay_days' => $withPayDays,
                'withPayDays' => $withPayDays,
                'without_pay_days' => $withoutPayDays,
                'withoutPayDays' => $withoutPayDays,
            ];
        }

        ksort($rowsByDate);

        return $rowsByDate;
    }

    private function normalizeHrEditRowsInput(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $value = $decoded;
            }
        }

        if (! is_array($value) || $value === []) {
            return [];
        }

        if (array_is_list($value)) {
            return $value;
        }

        $rows = [];
        foreach ($value as $dateKey => $entry) {
            if (is_array($entry)) {
                $entry['date_key'] ??= $dateKey;
                $rows[] = $entry;

                continue;
            }

            $rows[] = [
                'date_key' => $dateKey,
                'pay_status' => $entry,
            ];
        }

        return $rows;
    }

    private function buildHrApplicationEditRowsFromMaps(array $input, LeaveApplication $app): array
    {
        $selectedDates = $this->normalizeHrEditSelectedDates(
            $input['selected_dates']
            ?? $input['selectedDates']
            ?? $app->resolvedSelectedDates()
        );
        if ($selectedDates === []) {
            return [];
        }

        $payStatusMap = $this->normalizeSelectedDatePayStatusMap(
            $input['selected_date_pay_status']
            ?? $input['selectedDatePayStatus']
            ?? $app->selected_date_pay_status
        );
        $coverageMap = $this->normalizeSelectedDateCoverageMap(
            $input['selected_date_coverage']
            ?? $input['selectedDateCoverage']
            ?? $app->selected_date_coverage
        );
        $halfDayPortionMap = $this->normalizeSelectedDateHalfDayPortionMap(
            $input['selected_date_half_day_portion']
            ?? $input['selectedDateHalfDayPortion']
            ?? $app->selected_date_half_day_portion
        );
        $deductibleDaysByDate = $this->normalizeHrEditNumericDateMap(
            $input['deductible_days_by_date']
            ?? $input['selected_date_deduction']
            ?? $input['selectedDateDeduction']
            ?? $app->selected_date_deduction
            ?? null
        );
        $withoutPayDaysByDate = $this->normalizeHrEditNumericDateMap(
            $input['without_pay_days_by_date']
            ?? $input['selected_date_without_pay']
            ?? $input['selectedDateWithoutPay']
            ?? $app->selected_date_without_pay
            ?? null
        );

        $rows = [];
        $fallbackPayMode = $this->normalizePayMode($app->pay_mode ?? null, false);
        foreach ($selectedDates as $dateKey) {
            $coverage = $coverageMap[$dateKey] ?? 'whole';
            $halfDayPortion = ($coverage === 'half')
                ? ($halfDayPortionMap[$dateKey] ?? 'AM')
                : null;
            $payStatus = $payStatusMap[$dateKey] ?? $fallbackPayMode;

            $rows[] = [
                'date_key' => $dateKey,
                'coverage' => $coverage,
                'half_day_portion' => $halfDayPortion,
                'pay_status' => $payStatus,
                'with_pay_days' => $deductibleDaysByDate[$dateKey] ?? null,
                'without_pay_days' => $withoutPayDaysByDate[$dateKey] ?? null,
            ];
        }

        return $rows;
    }

    private function normalizeHrEditSelectedDates(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $value = $decoded;
            }
        }

        if (! is_array($value)) {
            return [];
        }

        $dates = [];
        foreach ($value as $rawDate) {
            $dateKey = $this->normalizeDateKey($rawDate);
            if ($dateKey !== null) {
                $dates[] = $dateKey;
            }
        }

        $dates = array_values(array_unique($dates));
        sort($dates);

        return $dates;
    }

    private function normalizeHrEditNumericDateMap(mixed $value): ?array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $value = $decoded;
            }
        }

        if (! is_array($value) || $value === []) {
            return null;
        }

        $normalized = [];
        foreach ($value as $rawDate => $rawDays) {
            $dateKey = $this->normalizeDateKey($rawDate);
            if ($dateKey === null) {
                $dateKey = trim((string) $rawDate);
            }
            if ($dateKey === '') {
                continue;
            }

            $normalized[$dateKey] = $this->normalizeHrEditDayValue($rawDays);
        }

        if ($normalized === []) {
            return null;
        }

        ksort($normalized);

        return $normalized;
    }

    private function compactHrEditNumericDateMap(?array $value, array $selectedDates): ?array
    {
        if (! is_array($value) || $value === []) {
            return null;
        }

        $selectedDateSet = array_fill_keys($selectedDates, true);
        $compacted = [];
        foreach ($value as $dateKey => $days) {
            if (! isset($selectedDateSet[$dateKey])) {
                continue;
            }

            $compacted[$dateKey] = $this->normalizeHrEditDayValue($days);
        }

        if ($compacted === []) {
            return null;
        }

        ksort($compacted);

        return $compacted;
    }

    private function normalizeHrEditDayValue(mixed $value, float $fallback = 0.0): float
    {
        $numericValue = is_numeric($value) ? (float) $value : $fallback;
        if (! is_finite($numericValue)) {
            $numericValue = $fallback;
        }

        return round(min(max($numericValue, 0.0), 999.0), 3);
    }

    private function withHrApplicationEditRequestMeta(array $payload): array
    {
        $payload['request_kind'] = self::HR_APPLICATION_EDIT_REQUEST_KIND;
        $payload['action_type'] = LeaveApplicationUpdateRequest::ACTION_TYPE_UPDATE;

        return $payload;
    }

    private function isHrApplicationEditRequestRecord(LeaveApplicationUpdateRequest $editRequest): bool
    {
        return $editRequest->isHrApplicationEditRequest();
    }

    private function isHrApplicationEditWorkflowLog(LeaveApplicationLog $log): bool
    {
        return in_array($log->action, [
            LeaveApplicationLog::ACTION_HR_APPLICATION_EDITED,
            LeaveApplicationLog::ACTION_HR_APPLICATION_EDIT_REQUESTED,
            LeaveApplicationLog::ACTION_HR_APPLICATION_EDIT_REQUEST_APPROVED,
            LeaveApplicationLog::ACTION_HR_APPLICATION_EDIT_REQUEST_REJECTED,
        ], true);
    }

    private function formatHrEditRequestActor(HRAccount $hr): string
    {
        $username = trim((string) ($hr->username ?? ''));

        return $username !== ''
            ? "HR:{$hr->id}:{$username}"
            : "HR:{$hr->id}";
    }

    /**
     * Read the request_kind directly from the raw edit request payload.
     *
     * normalizePendingUpdatePayload strips request_kind from its output,
     * so this reads from the model attribute to preserve HR_APPLICATION_EDIT.
     */
    private function resolveEditRequestPayloadRequestKind(LeaveApplicationUpdateRequest $editRequest): ?string
    {
        $payload = $editRequest->requested_payload;
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $payload = $decoded;
            }
        }

        if (! is_array($payload)) {
            return null;
        }

        $kind = trim((string) ($payload['request_kind'] ?? ''));

        return $kind !== '' ? $kind : null;
    }

    private function formatHrApplicationEditRequest(LeaveApplicationUpdateRequest $editRequest): array
    {
        $application = $editRequest->leaveApplication;
        $payload = is_array($editRequest->requested_payload) ? $editRequest->requested_payload : [];

        return [
            'id' => $editRequest->id,
            'leave_application_id' => $editRequest->leave_application_id,
            'status' => strtoupper(trim((string) $editRequest->status)),
            'previous_status' => strtoupper(trim((string) ($editRequest->previous_status ?? ''))),
            'employee_control_no' => $editRequest->employee_control_no,
            'employee_name' => $editRequest->employee_name,
            'leave_type_name' => $payload['leave_type_name'] ?? $application?->leaveType?->name,
            'requested_by' => $this->trimNullableString($editRequest->requested_by_control_no),
            'requested_at' => $editRequest->requested_at?->toIso8601String(),
            'requested_reason' => $this->trimNullableString($editRequest->requested_reason),
            'reviewed_by_hr_id' => $editRequest->reviewed_by_hr_id,
            'reviewed_by' => $editRequest->reviewedByHr?->full_name,
            'reviewed_at' => $editRequest->reviewed_at?->toIso8601String(),
            'review_remarks' => $this->trimNullableString($editRequest->review_remarks),
            'payload' => $payload,
            'application' => $application instanceof LeaveApplication
                ? $this->formatApplication($application->loadMissing(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests']))
                : null,
        ];
    }

    private function applyHrApplicationEdit(
        LeaveApplication $app,
        HRAccount $hr,
        array $payload,
        ?string $reason,
        ?LeaveApplicationUpdateRequest $editRequest = null,
        ?string $reviewRemarks = null
    ): LeaveApplication|JsonResponse {
        $leaveType = $app->leaveType ?? LeaveType::find((int) $app->leave_type_id);
        if (! $leaveType instanceof LeaveType) {
            return response()->json([
                'message' => 'Selected leave type is no longer available.',
            ], 422);
        }
        $app->setRelation('leaveType', $leaveType);

        $targetTotalDays = round((float) ($payload['total_days'] ?? 0.0), 2);
        if ($targetTotalDays <= 0.0) {
            return response()->json([
                'message' => 'The edited application must include at least one day.',
            ], 422);
        }

        $targetSelectedDates = is_array($payload['selected_dates'] ?? null)
            ? $this->normalizeHrEditSelectedDates($payload['selected_dates'])
            : [];
        if ($targetSelectedDates === []) {
            return response()->json([
                'message' => 'The edited application must include at least one leave date.',
            ], 422);
        }

        $targetStartDate = $targetSelectedDates[0];
        $targetEndDate = $targetSelectedDates[count($targetSelectedDates) - 1];
        $duplicateDateValidation = $this->validateNoDuplicateLeaveDates(
            (string) ($app->employee_control_no ?? ''),
            $targetStartDate,
            $targetEndDate,
            $targetSelectedDates,
            $targetTotalDays,
            (int) $app->id,
            is_array($payload['selected_date_coverage'] ?? null) ? $payload['selected_date_coverage'] : null,
            is_array($payload['selected_date_half_day_portion'] ?? null) ? $payload['selected_date_half_day_portion'] : null
        );
        if ($duplicateDateValidation instanceof JsonResponse) {
            return $duplicateDateValidation;
        }

        if ($leaveType->max_days && $targetTotalDays > (float) $leaveType->max_days) {
            return response()->json([
                'message' => "This leave type is limited to {$leaveType->max_days} days per application.",
                'errors' => [
                    'total_days' => ["Maximum of {$leaveType->max_days} days allowed for {$leaveType->name}."],
                ],
            ], 422);
        }

        $targetPayMode = $this->normalizePayMode($payload['pay_mode'] ?? null, false);
        $targetDeductibleDays = round(max((float) ($payload['deductible_days'] ?? 0.0), 0.0), 3);
        $targetWithoutPayDays = round(max((float) ($payload['without_pay_days'] ?? 0.0), 0.0), 3);
        $isApprovedStatus = $app->status === LeaveApplication::STATUS_APPROVED;
        $sourceLeaveType = LeaveType::find((int) $app->leave_type_id);
        $sourceDeductibleDays = $this->resolveApplicationDeductibleDays($app);
        $sourceDeductsBalance = $isApprovedStatus
            && $this->applicationDeductsEmployeeBalance(false, $sourceLeaveType, $app->pay_mode);
        $targetDeductsBalance = $isApprovedStatus
            && $this->applicationDeductsEmployeeBalance(false, $leaveType, $targetPayMode);

        $forcedLeaveTypeId = $this->resolveForcedLeaveTypeId();
        $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
        $targetShouldDeductForcedLeave = $this->shouldLeaveTypeDeductForcedLeave(
            $leaveType,
            (int) $app->leave_type_id,
            false,
            $forcedLeaveTypeId
        );
        $targetShouldDeductVacationLeave = $this->shouldLeaveTypeDeductVacationLeave(
            $leaveType,
            (int) $app->leave_type_id,
            false,
            $forcedLeaveTypeId,
            $vacationLeaveTypeId
        );
        $targetIsCtoDeduction = $this->isCtoLeaveType($leaveType, (int) $app->leave_type_id);
        $balanceConflictError = 'HR_APPLICATION_EDIT_BALANCE_CONFLICT';

        if ($app->employee_control_no) {
            $this->syncEmployeeCtoBalance((string) $app->employee_control_no);
        }

        $updateAttributes = [
            'start_date' => $targetStartDate,
            'end_date' => $targetEndDate,
            'total_days' => $targetTotalDays,
            'deductible_days' => $targetDeductibleDays,
            'without_pay_days' => $targetWithoutPayDays,
            'cto_deducted_hours' => $this->hasLeaveApplicationCtoHoursColumn() && $targetIsCtoDeduction
                ? $this->resolveCtoDeductedHours($targetDeductibleDays)
                : null,
            'selected_dates' => $targetSelectedDates,
            'selected_date_pay_status' => is_array($payload['selected_date_pay_status'] ?? null)
                ? $payload['selected_date_pay_status']
                : null,
            'selected_date_coverage' => is_array($payload['selected_date_coverage'] ?? null)
                ? $payload['selected_date_coverage']
                : null,
            'selected_date_half_day_portion' => is_array($payload['selected_date_half_day_portion'] ?? null)
                ? $payload['selected_date_half_day_portion']
                : null,
            'pay_mode' => $targetPayMode,
            'allow_sl_vl_cross_deduction' => (bool) ($payload['allow_sl_vl_cross_deduction'] ?? false),
        ];

        if ($this->hasLeaveApplicationSelectedDateLedgerValueColumns()) {
            $updateAttributes['selected_date_deduction'] = is_array($payload['selected_date_deduction'] ?? null)
                ? $payload['selected_date_deduction']
                : null;
            $updateAttributes['selected_date_without_pay'] = is_array($payload['selected_date_without_pay'] ?? null)
                ? $payload['selected_date_without_pay']
                : null;
        }

        try {
            DB::transaction(function () use (
                $app,
                $hr,
                $editRequest,
                $payload,
                $reason,
                $reviewRemarks,
                $updateAttributes,
                $leaveType,
                $targetStartDate,
                $targetEndDate,
                $targetSelectedDates,
                $sourceLeaveType,
                $sourceDeductibleDays,
                $sourceDeductsBalance,
                $targetDeductsBalance,
                $targetDeductibleDays,
                $targetTotalDays,
                $targetWithoutPayDays,
                $targetPayMode,
                $targetIsCtoDeduction,
                $targetShouldDeductForcedLeave,
                $forcedLeaveTypeId,
                $targetShouldDeductVacationLeave,
                $vacationLeaveTypeId,
                $balanceConflictError
            ): void {

                if ($sourceDeductsBalance && $sourceDeductibleDays > 0.0) {
                    $this->refundApplicationTrackedDeductions(
                        $app,
                        $sourceLeaveType,
                        $sourceDeductibleDays,
                        $balanceConflictError
                    );
                }
                $this->futureYearLeaveService()->cancelPendingDeferredDeductions((int) $app->id);

                $app->fill($updateAttributes);

                $linkedForcedLeaveDeductedDays = 0.0;
                $linkedVacationLeaveDeductedDays = 0.0;
                $linkedSickLeaveDeductedDays = 0.0;
                if ($targetDeductsBalance && $targetDeductibleDays > 0.0) {
                    $editFutureService = $this->futureYearLeaveService();
                    $editOwnerControlNo = $this->resolveApplicationBalanceOwnerControlNo($app);
                    $editImmediateDays = $targetDeductibleDays;
                    $editFutureDaysByYear = [];
                    if ($editOwnerControlNo !== null && $editFutureService->isResettableYearly($leaveType)) {
                        $editActiveYear = $editFutureService->resolveActiveBalanceYear(
                            $editOwnerControlNo,
                            $this->resolveCanonicalLeaveTypeId((int) $app->leave_type_id) ?? (int) $app->leave_type_id
                        );
                        $editSplit = $editFutureService->splitDeductibleDaysByYear(
                            $app->resolvedSelectedDates(),
                            is_array($app->selected_date_coverage) ? $app->selected_date_coverage : null,
                            is_array($app->selected_date_pay_status) ? $app->selected_date_pay_status : null,
                            $targetDeductibleDays,
                            $app->start_date?->toDateString(),
                            $editActiveYear
                        );
                        $editImmediateDays = (float) ($editSplit['current_year_days'] ?? $targetDeductibleDays);
                        $editFutureDaysByYear = is_array($editSplit['future_days_by_year'] ?? null)
                            ? $editSplit['future_days_by_year']
                            : [];
                    }

                    if ($editImmediateDays > 0.0) {
                        $linkedDeductions = $this->deductApplicationTrackedBalances(
                            $app,
                            (int) $app->leave_type_id,
                            $editImmediateDays,
                            $targetTotalDays,
                            $targetIsCtoDeduction,
                            $targetShouldDeductForcedLeave,
                            $forcedLeaveTypeId,
                            $targetShouldDeductVacationLeave,
                            $vacationLeaveTypeId,
                            (bool) ($payload['allow_sl_vl_cross_deduction'] ?? false),
                            $this->resolveSickLeaveTypeId(),
                            $balanceConflictError
                        );
                        $linkedForcedLeaveDeductedDays = (float) ($linkedDeductions['linked_forced_leave_deducted_days'] ?? 0.0);
                        $linkedVacationLeaveDeductedDays = (float) ($linkedDeductions['linked_vacation_leave_deducted_days'] ?? 0.0);
                        $linkedSickLeaveDeductedDays = (float) ($linkedDeductions['linked_sick_leave_deducted_days'] ?? 0.0);
                    }

                    if ($editFutureDaysByYear !== [] && $editOwnerControlNo !== null) {
                        $editCanonicalTypeId = $this->resolveCanonicalLeaveTypeId((int) $app->leave_type_id) ?? (int) $app->leave_type_id;
                        $editIsForced = $forcedLeaveTypeId !== null && $editCanonicalTypeId === $forcedLeaveTypeId;
                        $editFutureService->recordPendingDeferredDeductions(
                            $app,
                            $editOwnerControlNo,
                            $editCanonicalTypeId,
                            $editFutureDaysByYear,
                            $editIsForced,
                            $vacationLeaveTypeId
                        );
                    }
                } elseif ($targetDeductibleDays > 0.0) {
                    $sickLeaveTypeId = $this->resolveSickLeaveTypeId();
                    $employeeControlNo = (string) ($app->employee_control_no ?? '');
                    $allowCross = (bool) ($payload['allow_sl_vl_cross_deduction'] ?? false);
                    if (! $allowCross) {
                        $allowCross = $this->shouldLeaveTypeAllowSlVlCrossDeduction(
                            $leaveType,
                            (int) $app->leave_type_id,
                            (bool) $app->is_monetization,
                            true,
                            $sickLeaveTypeId,
                            $vacationLeaveTypeId
                        );
                    }

                    if ($allowCross) {
                        $primaryBalRecord = $this->findPreferredEmployeeLeaveBalanceRecord($employeeControlNo, (int) $app->leave_type_id);
                        $primaryRaw = $primaryBalRecord ? (float) $primaryBalRecord->balance : 0.0;
                        $primaryPending = $this->resolvePendingReservedDaysForTrackedLeaveType(
                            $employeeControlNo,
                            (int) $app->leave_type_id,
                            (int) $app->id
                        );
                        $linkedPrimaryAvailable = max(round($primaryRaw - $primaryPending, 3), 0.0);

                        $linkedLeaveTypeId = $this->resolveSlVlCrossDeductionTargetLeaveTypeId(
                            $leaveType,
                            (int) $app->leave_type_id,
                            (bool) $app->is_monetization,
                            true,
                            $sickLeaveTypeId,
                            $vacationLeaveTypeId
                        );
                        $linkedAvailable = 0.0;
                        if ($linkedLeaveTypeId !== null) {
                            $linkedBalRecord = $this->findPreferredEmployeeLeaveBalanceRecord($employeeControlNo, $linkedLeaveTypeId);
                            $linkedRaw = $linkedBalRecord ? (float) $linkedBalRecord->balance : 0.0;
                            $linkedPending = $this->resolvePendingReservedDaysForTrackedLeaveType(
                                $employeeControlNo,
                                $linkedLeaveTypeId,
                                (int) $app->id
                            );
                            $linkedAvailable = max(round($linkedRaw - $linkedPending, 3), 0.0);
                        }

                        $crossDeductionBreakdown = $this->resolveSlVlCrossDeductionBreakdown(
                            $leaveType,
                            (int) $app->leave_type_id,
                            (bool) $app->is_monetization,
                            $targetDeductibleDays,
                            true,
                            $sickLeaveTypeId,
                            $vacationLeaveTypeId,
                            $linkedPrimaryAvailable,
                            $linkedAvailable,
                            $targetSelectedDates,
                            is_array($payload['selected_date_pay_status'] ?? null) ? $payload['selected_date_pay_status'] : null,
                            is_array($payload['selected_date_coverage'] ?? null) ? $payload['selected_date_coverage'] : null,
                            $targetTotalDays,
                            $employeeControlNo
                        );
                        $linkedVacationLeaveDeductedDays = (float) ($crossDeductionBreakdown['linked_vacation_deduction_days'] ?? 0.0);
                        $linkedSickLeaveDeductedDays = (float) ($crossDeductionBreakdown['linked_sick_deduction_days'] ?? 0.0);
                        if ($linkedVacationLeaveDeductedDays > 0.0 || $linkedSickLeaveDeductedDays > 0.0) {
                            $updateAttributes['allow_sl_vl_cross_deduction'] = true;
                        }
                    }
                }

                $app->linked_forced_leave_deducted_days = $linkedForcedLeaveDeductedDays;
                $app->linked_vacation_leave_deducted_days = $linkedVacationLeaveDeductedDays;
                $app->linked_sick_leave_deducted_days = $linkedSickLeaveDeductedDays;
                $app->save();

                if ($app->employee_control_no) {
                    $this->syncEmployeeCtoBalance((string) $app->employee_control_no, true);
                }

                if (
                    $editRequest instanceof LeaveApplicationUpdateRequest
                    && $editRequest->status === LeaveApplicationUpdateRequest::STATUS_PENDING
                    && $this->isHrApplicationEditRequestRecord($editRequest)
                ) {
                    $existingPayload = $this->normalizePendingUpdatePayload($editRequest->requested_payload) ?? [];
                    $isWithoutPay = $targetWithoutPayDays > 0.0 || $targetPayMode === LeaveApplication::PAY_MODE_WITHOUT_PAY;

                    $prevPayMode = $existingPayload['previous_pay_mode']
                        ?? $existingPayload['pay_mode']
                        ?? $app->pay_mode;
                    $prevWopDays = $existingPayload['previous_without_pay_days']
                        ?? $existingPayload['without_pay_days']
                        ?? $app->without_pay_days;
                    $prevDatePayStatus = $existingPayload['previous_selected_date_pay_status']
                        ?? $existingPayload['selected_date_pay_status']
                        ?? $app->selected_date_pay_status;

                    $updatedPayload = array_merge($existingPayload, [
                        'previous_pay_mode' => $prevPayMode,
                        'previous_without_pay_days' => $prevWopDays,
                        'previous_selected_date_pay_status' => $prevDatePayStatus,
                        'request_kind' => $this->resolveEditRequestPayloadRequestKind($editRequest) ?? LeaveApplicationUpdateRequest::ACTION_TYPE_UPDATE,
                        'start_date' => $targetStartDate,
                        'end_date' => $targetEndDate,
                        'total_days' => $targetTotalDays,
                        'deductible_days' => $targetDeductibleDays,
                        'without_pay_days' => $targetWithoutPayDays,
                        'selected_dates' => $targetSelectedDates,
                        'selected_date_pay_status' => is_array($payload['selected_date_pay_status'] ?? null)
                            ? $payload['selected_date_pay_status']
                            : null,
                        'selected_date_coverage' => is_array($payload['selected_date_coverage'] ?? null)
                            ? $payload['selected_date_coverage']
                            : null,
                        'selected_date_half_day_portion' => is_array($payload['selected_date_half_day_portion'] ?? null)
                            ? $payload['selected_date_half_day_portion']
                            : null,
                        'pay_mode' => $targetPayMode,
                        'pay_status' => $isWithoutPay ? 'Without Pay' : 'With Pay',
                        'without_pay' => $isWithoutPay,
                        'with_pay' => ! $isWithoutPay,
                    ]);

                    $editRequest->update([
                        'requested_payload' => $updatedPayload,
                        'review_remarks' => $reviewRemarks ?? 'HR updated requested dates.',
                        'status' => LeaveApplicationUpdateRequest::STATUS_APPROVED,
                        'reviewed_by_hr_id' => $hr->id,
                        'reviewed_at' => now(),
                    ]);
                }

                LeaveApplicationLog::create([
                    'leave_application_id' => $app->id,
                    'action' => LeaveApplicationLog::ACTION_HR_APPLICATION_EDITED,
                    'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                    'performed_by_id' => $hr->id,
                    'remarks' => $reviewRemarks ?? $reason ?? 'HR application override.',
                    'created_at' => now(),
                ]);
            });
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() !== $balanceConflictError) {
                throw $exception;
            }

            return response()->json([
                'message' => 'Insufficient leave balance to apply this HR edit.',
            ], 422);
        }

        return $app->fresh(['leaveType', 'applicantAdmin.department', 'logs', 'updateRequests']);
    }

    private function hasLeaveApplicationSelectedDateLedgerValueColumns(): bool
    {
        return Schema::hasColumn('tblLeaveApplications', 'selected_date_deduction')
            && Schema::hasColumn('tblLeaveApplications', 'selected_date_without_pay');
    }

    private function applicationHasHrSelectedDateLedgerValues(LeaveApplication $app): bool
    {
        return is_array($app->selected_date_deduction)
            || is_array($app->selected_date_without_pay);
    }

    private function formatErmsLeaveBalancePayload(
        LeaveType $leaveType,
        ?LeaveBalance $balance,
        array $deductionHistory = [],
        ?float $ctoBalanceHours = null,
        ?string $employeeControlNo = null
    ): array {
        $accrualHistory = [];
        if ($balance) {
            $historyEntries = $balance->relationLoaded('accrualHistories')
                ? $balance->accrualHistories
                : $balance->accrualHistories()->get();

            $accrualHistory = $historyEntries
                ->map(function (LeaveBalanceAccrualHistory $entry): array {
                    return [
                        'accrual_date' => $entry->accrual_date?->toDateString(),
                        'transaction_date' => $entry->accrual_date?->toDateString(),
                        'credits_added' => (float) $entry->credits_added,
                        'entry_type' => 'ACCRUAL',
                        'transaction_type' => 'ACCRUAL',
                        'label' => 'Monthly accrual',
                        'description' => 'Monthly accrual',
                        'source' => $entry->source,
                        'created_at' => $entry->created_at?->toIso8601String(),
                    ];
                })
                ->values()
                ->all();
        }

        $creditHistory = array_merge($accrualHistory, $deductionHistory);
        usort($creditHistory, function (array $left, array $right): int {
            $leftDate = (string) ($left['transaction_date'] ?? $left['accrual_date'] ?? $left['created_at'] ?? '');
            $rightDate = (string) ($right['transaction_date'] ?? $right['accrual_date'] ?? $right['created_at'] ?? '');
            if ($leftDate !== $rightDate) {
                return $leftDate < $rightDate ? 1 : -1;
            }

            $leftCreatedAt = (string) ($left['created_at'] ?? '');
            $rightCreatedAt = (string) ($right['created_at'] ?? '');
            if ($leftCreatedAt !== $rightCreatedAt) {
                return $leftCreatedAt < $rightCreatedAt ? 1 : -1;
            }

            return ((int) ($right['leave_application_id'] ?? 0)) <=> ((int) ($left['leave_application_id'] ?? 0));
        });

        $resolvedBalanceHours = $this->isCtoLeaveType($leaveType, (int) $leaveType->id)
            ? (
                $ctoBalanceHours !== null
                    ? round(max((float) $ctoBalanceHours, 0.0), 2)
                    : $this->resolveCtoDeductedHours((float) ($balance?->balance ?? 0.0))
            )
            : null;

        $futureYearService = $this->futureYearLeaveService();
        $isResettableYearly = $futureYearService->isResettableYearly($leaveType);
        $activeYear = $balance?->year !== null ? (int) $balance->year : (int) now()->year;
        $futureYearQuotas = [];
        if ($isResettableYearly && $employeeControlNo !== null && trim($employeeControlNo) !== '') {
            $maxDays = round(max((float) ($leaveType->max_days ?? 0), 0.0), 3);
            $nextYear = $activeYear + 1;
            $committed = $futureYearService->getCommittedDaysForFutureYear(
                $employeeControlNo,
                (int) $leaveType->id,
                $nextYear
            );
            $available = round(max($maxDays - $committed, 0.0), 3);
            $futureYearQuotas[(string) $nextYear] = [
                'year' => $nextYear,
                'max_days' => $maxDays,
                'committed_days' => $committed,
                'available_days' => $available,
            ];
        }

        return [
            'leave_type_id' => (int) $leaveType->id,
            'leave_type_name' => $leaveType->name,
            'category' => $leaveType->category,
            'resets_yearly' => (bool) $leaveType->resets_yearly,
            'max_days' => $leaveType->max_days !== null ? (float) $leaveType->max_days : null,
            'active_year' => $activeYear,
            'future_year_quotas' => $futureYearQuotas,
            'balance' => $balance ? (float) $balance->balance : 0.0,
            'balance_hours' => $resolvedBalanceHours,
            'available_balance_hours' => $resolvedBalanceHours,
            'is_credit_based' => (bool) $leaveType->is_credit_based,
            'is_accrued' => $leaveType->category === LeaveType::CATEGORY_ACCRUED,
            'accrual_rate' => $leaveType->accrual_rate !== null ? (float) $leaveType->accrual_rate : null,
            'accrual_day_of_month' => $leaveType->accrual_day_of_month !== null ? (int) $leaveType->accrual_day_of_month : null,
            'last_accrual_date' => $balance?->last_accrual_date?->toDateString(),
            'accrual_history' => $accrualHistory,
            'accrualHistory' => $accrualHistory,
            'credit_history' => $creditHistory,
            'creditHistory' => $creditHistory,
            'updated_at' => $balance?->updated_at?->toIso8601String(),
            'year' => $balance?->year !== null ? (int) $balance->year : null,
        ];
    }

    private function buildErmsAccruedLeaveCard(
        array $typesByName,
        array $balanceRecordsByType,
        array $deductionHistoryByType,
        string $leaveTypeName,
        ?string $employeeControlNo = null
    ): array {
        $type = $typesByName[strtolower(trim($leaveTypeName))] ?? null;
        if (! $type instanceof LeaveType) {
            return $this->emptyErmsLeaveBalancePayload($leaveTypeName);
        }

        $balance = $balanceRecordsByType[(int) $type->id] ?? null;

        return $this->formatErmsLeaveBalancePayload(
            $type,
            $balance instanceof LeaveBalance ? $balance : null,
            $deductionHistoryByType[(int) $type->id] ?? [],
            null,
            $employeeControlNo
        );
    }

    private function buildErmsLatestAccruedCreditsPayload(
        object $employee,
        array $typesByName,
        array $balanceRecordsByType,
        array $deductionHistoryByType
    ): array {
        $isContractual = $this->resolveEmploymentStatusKey($employee->status ?? null)
            === LeaveType::EMPLOYMENT_STATUS_CONTRACTUAL;
        $employeeControlNo = isset($employee->control_no) ? (string) $employee->control_no : null;

        return [
            'vacation' => $isContractual
                ? $this->emptyErmsLeaveBalancePayload('Vacation Leave')
                : $this->buildErmsAccruedLeaveCard(
                    $typesByName,
                    $balanceRecordsByType,
                    $deductionHistoryByType,
                    'Vacation Leave',
                    $employeeControlNo
                ),
            'sick' => $isContractual
                ? $this->emptyErmsLeaveBalancePayload('Sick Leave')
                : $this->buildErmsAccruedLeaveCard(
                    $typesByName,
                    $balanceRecordsByType,
                    $deductionHistoryByType,
                    'Sick Leave',
                    $employeeControlNo
                ),
            'wellness' => $this->buildErmsAccruedLeaveCard(
                $typesByName,
                $balanceRecordsByType,
                $deductionHistoryByType,
                'Wellness Leave',
                $employeeControlNo
            ),
        ];
    }

    private function emptyErmsLeaveBalancePayload(string $leaveTypeName): array
    {
        return [
            'leave_type_id' => null,
            'leave_type_name' => $leaveTypeName,
            'balance' => 0.0,
            'is_credit_based' => null,
            'is_accrued' => null,
            'accrual_rate' => null,
            'accrual_day_of_month' => null,
            'last_accrual_date' => null,
            'accrual_history' => [],
            'accrualHistory' => [],
            'credit_history' => [],
            'creditHistory' => [],
            'updated_at' => null,
            'year' => null,
        ];
    }

    private function mergeCreditHistoriesByType(array ...$historyGroups): array
    {
        $merged = [];

        foreach ($historyGroups as $group) {
            foreach ($group as $typeId => $entries) {
                $normalizedTypeId = (int) $typeId;
                if ($normalizedTypeId <= 0 || ! is_array($entries) || $entries === []) {
                    continue;
                }

                if (! array_key_exists($normalizedTypeId, $merged)) {
                    $merged[$normalizedTypeId] = [];
                }

                foreach ($entries as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }
                    $merged[$normalizedTypeId][] = $entry;
                }
            }
        }

        return $merged;
    }

    private function loadEmployeeLeaveDeductionHistoryByType(string $controlNo, ?int $leaveTypeId = null): array
    {
        $lookupLeaveTypeIds = $leaveTypeId !== null
            ? $this->resolveBalanceLookupLeaveTypeIds($leaveTypeId)
            : [];

        $applications = LeaveApplication::query()
            ->with(['leaveType:id,name,is_credit_based'])
            ->where('status', LeaveApplication::STATUS_APPROVED)
            ->whereIn('employee_control_no', $this->controlNoCandidates($controlNo))
            ->when($leaveTypeId !== null, function ($query) use ($leaveTypeId, $lookupLeaveTypeIds): void {
                $query->whereIn(
                    'leave_type_id',
                    $lookupLeaveTypeIds !== [] ? $lookupLeaveTypeIds : [$leaveTypeId]
                );
            })
            ->orderByDesc('hr_approved_at')
            ->orderByDesc('id')
            ->get([
                'id',
                'employee_control_no',
                'leave_type_id',
                'total_days',
                'deductible_days',
                'pay_mode',
                'is_monetization',
                'status',
                'hr_approved_at',
                'created_at',
            ]);

        $historyByType = [];

        foreach ($applications as $application) {
            if (! $application instanceof LeaveApplication) {
                continue;
            }

            $typeId = $this->resolveCanonicalLeaveTypeId((int) $application->leave_type_id)
                ?? (int) $application->leave_type_id;
            if ($typeId <= 0) {
                continue;
            }

            if ($this->isCtoLeaveType($application->leaveType, $typeId)) {
                continue;
            }

            $deductsEmployeeBalance = $this->applicationDeductsEmployeeBalance(
                (bool) $application->is_monetization,
                $application->leaveType,
                $application->pay_mode
            );
            if (! $deductsEmployeeBalance) {
                continue;
            }

            $approvedAt = $application->hr_approved_at ?? $application->created_at;
            $creditsDeducted = round((float) ($application->deductible_days ?? $application->total_days ?? 0), 3);
            if ($approvedAt === null || $creditsDeducted <= 0) {
                continue;
            }

            $historyByType[$typeId][] = [
                'accrual_date' => $approvedAt->toDateString(),
                'transaction_date' => $approvedAt->toDateString(),
                'credits_added' => -$creditsDeducted,
                'entry_type' => 'DEDUCTION',
                'transaction_type' => 'DEDUCTION',
                'label' => $application->is_monetization ? 'Monetization approved' : 'Leave approved',
                'description' => $application->is_monetization
                    ? 'Approved monetization'
                    : 'Approved leave application',
                'application_id' => (int) $application->id,
                'leave_application_id' => (int) $application->id,
                'source' => 'LEAVE_APPLICATION',
                'created_at' => $approvedAt->toIso8601String(),
            ];
        }

        return $historyByType;
    }

    private function loadEmployeeCOCCreditHistoryByType(string $controlNo, ?int $leaveTypeId = null): array
    {
        return $this->cocLedgerService()->getHistoryByLeaveType($controlNo, $leaveTypeId);
    }

    private function ermsStatusLabel(string $status): string
    {
        return match ($status) {
            LeaveApplication::STATUS_PENDING_ADMIN, LeaveApplication::STATUS_PENDING_HR => 'Pending',
            LeaveApplication::STATUS_APPROVED => 'Approved',
            LeaveApplication::STATUS_REJECTED => 'Rejected',
            LeaveApplication::STATUS_RECALLED => 'Recalled',
            LeaveApplication::STATUS_CANCELLED => 'Cancelled',
            default => 'Pending',
        };
    }

    private function resolveEmployeeDisplayName(LeaveApplication $app): string
    {
        $employee = $this->resolveApplicationEmployee($app);
        $name = trim((string) (($employee?->firstname ?? '').' '.($employee?->surname ?? '')));
        if ($name !== '') {
            return $name;
        }

        $adminFallback = trim((string) ($app->applicantAdmin?->full_name ?? ''));
        if ($adminFallback !== '') {
            return $adminFallback;
        }

        if ($app->employee_control_no !== null) {
            return 'Employee '.$this->normalizeControlNo((string) $app->employee_control_no);
        }

        return 'Employee';
    }

    private function adminCanManageApplication(DepartmentAdmin $admin, LeaveApplication $app): bool
    {
        $admin->loadMissing('department');
        $app->loadMissing('applicantAdmin.department');

        $employeeControlNo = trim((string) ($app->employee_control_no ?? ''));
        if ($employeeControlNo !== '') {
            $latestAssignedDepartmentId = $this->resolveLatestAssignedDepartmentIdForControlNo($employeeControlNo);
            if ($latestAssignedDepartmentId !== null) {
                return (int) $latestAssignedDepartmentId === (int) ($admin->department_id ?? 0);
            }

            $applicationEmployee = $this->resolveApplicationEmployee($app);
            if (($applicationEmployee?->office ?? null) === $admin->department?->name) {
                return true;
            }

            return false;
        }

        if ((int) ($app->admin_id ?? 0) > 0 && (int) $app->admin_id === (int) $admin->id) {
            return true;
        }

        if ((int) ($app->admin_id ?? 0) > 0) {
            $reviewingAdminDepartmentId = DepartmentAdmin::query()
                ->whereKey((int) $app->admin_id)
                ->value('department_id');
            if ((int) ($reviewingAdminDepartmentId ?? 0) > 0
                && (int) $reviewingAdminDepartmentId === (int) ($admin->department_id ?? 0)
            ) {
                return true;
            }
        }

        return (int) ($app->applicantAdmin?->department_id ?? 0) > 0
            && (int) $app->applicantAdmin->department_id === (int) ($admin->department_id ?? 0);
    }

    private function resolveLeaveApplicationUpdateEmployeeControlNo(LeaveApplication $app): ?string
    {
        $controlNo = $this->resolveApplicationBalanceLookupControlNo($app);
        if ($controlNo !== null) {
            $controlNo = trim($controlNo);

            return $controlNo !== '' ? $controlNo : null;
        }

        $fallbackControlNo = trim((string) ($app->employee_control_no ?? ''));

        return $fallbackControlNo !== '' ? $fallbackControlNo : null;
    }

    private function resolveLeaveApplicationUpdateEmployeeName(LeaveApplication $app): ?string
    {
        $storedEmployeeName = trim((string) ($app->employee_name ?? ''));
        if ($storedEmployeeName !== '') {
            return $storedEmployeeName;
        }

        $employeeName = trim($this->formatEmployeeFullName($this->resolveApplicationEmployee($app)));
        if ($employeeName !== '') {
            return $employeeName;
        }

        $adminFallback = trim((string) ($app->applicantAdmin?->full_name ?? ''));

        return $adminFallback !== '' ? $adminFallback : null;
    }

    private function normalizeControlNo(mixed $value): string
    {
        $normalized = trim((string) ($value ?? ''));
        if ($normalized === '') {
            return '';
        }

        if (preg_match('/^\d+$/', $normalized)) {
            $normalized = ltrim($normalized, '0');

            return $normalized !== '' ? $normalized : '0';
        }

        return $normalized;
    }

    private function isDepartmentHeadRecord(?string $controlNo): bool
    {
        static $cachedHeadControlNos = null;

        $normalizedControlNo = $this->normalizeControlNo($controlNo);
        if ($normalizedControlNo === '') {
            return false;
        }

        if ($cachedHeadControlNos === null) {
            $cachedHeadControlNos = DepartmentHead::query()
                ->pluck('control_no')
                ->map(fn ($no) => $this->normalizeControlNo((string) $no))
                ->filter(fn ($no) => $no !== '')
                ->flip()
                ->all();
        }

        return isset($cachedHeadControlNos[$normalizedControlNo]);
    }

    private function formatEmployeeFullName(?object $employee): string
    {
        if (! is_object($employee)) {
            return '';
        }

        return trim(implode(' ', array_filter([
            trim((string) ($employee->firstname ?? $employee->first_name ?? '')),
            trim((string) ($employee->middlename ?? $employee->middle_name ?? '')),
            trim((string) ($employee->surname ?? $employee->last_name ?? '')),
            trim((string) ($employee->suffix ?? '')),
        ], static fn (string $part): bool => $part !== '')));
    }

    private function buildWorkflowActorDirectory(iterable $applications, ?array $employeeDirectory = null): array
    {
        $adminIds = [];
        $hrIds = [];
        $employeeNamesByControlNo = [];

        foreach ($applications as $application) {
            if (! $application instanceof LeaveApplication) {
                continue;
            }

            if ($application->admin_id) {
                $adminIds[] = (int) $application->admin_id;
            }

            if ($application->hr_id) {
                $hrIds[] = (int) $application->hr_id;
            }

            $rawControlNo = trim((string) ($application->employee_control_no ?? ''));
            $employeeControlNo = $this->normalizeControlNo($rawControlNo);
            if ($employeeControlNo !== '') {
                $employeeName = trim((string) ($application->employee_name ?? ''));
                if ($employeeName === '' && $employeeDirectory !== null) {
                    $emp = $employeeDirectory[$rawControlNo]
                        ?? $employeeDirectory[$employeeControlNo]
                        ?? $employeeDirectory[(int) $employeeControlNo]
                        ?? null;
                    if ($emp) {
                        $employeeName = $this->formatEmployeeFullName($emp);
                    }
                }
                if ($employeeName === '') {
                    $employeeName = trim((string) ($application->applicantAdmin?->full_name ?? ''));
                }
                if ($employeeName === '' && $employeeDirectory === null) {
                    $employeeName = $this->formatEmployeeFullName($this->resolveApplicationEmployee($application));
                }
                if ($employeeName !== '') {
                    $employeeNamesByControlNo[$employeeControlNo] = $employeeName;
                }
            }

            if (! $application->relationLoaded('logs')) {
                continue;
            }

            foreach ($application->logs as $log) {
                if (! $log instanceof LeaveApplicationLog || ! $log->performed_by_id) {
                    continue;
                }

                $performerType = strtoupper((string) $log->performed_by_type);
                if ($performerType === LeaveApplicationLog::PERFORMER_ADMIN) {
                    $adminIds[] = (int) $log->performed_by_id;
                } elseif ($performerType === LeaveApplicationLog::PERFORMER_HR) {
                    $hrIds[] = (int) $log->performed_by_id;
                }
            }
        }

        $adminIds = array_values(array_unique(array_filter($adminIds)));
        $hrIds = array_values(array_unique(array_filter($hrIds)));

        $adminNamesById = DepartmentAdmin::query()
            ->whereIn('id', $adminIds)
            ->pluck('full_name', 'id')
            ->map(fn ($name) => trim((string) $name))
            ->all();

        $hrNamesById = HRAccount::query()
            ->whereIn('id', $hrIds)
            ->pluck('full_name', 'id')
            ->map(fn ($name) => trim((string) $name))
            ->all();

        return [
            'admin' => $adminNamesById,
            'hr' => $hrNamesById,
            'employee' => $employeeNamesByControlNo,
        ];
    }

    private function resolveWorkflowPerformerName(
        ?LeaveApplicationLog $log,
        array $actorDirectory,
        string $fallbackEmployeeName = ''
    ): ?string {
        if (! $log) {
            return null;
        }

        $performerType = strtoupper((string) $log->performed_by_type);
        $performerId = (int) $log->performed_by_id;
        if ($performerId <= 0) {
            return null;
        }

        if ($performerType === LeaveApplicationLog::PERFORMER_ADMIN) {
            return $actorDirectory['admin'][$performerId] ?? null;
        }

        if ($performerType === LeaveApplicationLog::PERFORMER_HR) {
            return $actorDirectory['hr'][$performerId] ?? null;
        }

        if ($performerType === LeaveApplicationLog::PERFORMER_EMPLOYEE) {
            $controlNo = $this->normalizeControlNo($performerId);

            return $actorDirectory['employee'][$controlNo] ?? ($fallbackEmployeeName !== '' ? $fallbackEmployeeName : null);
        }

        return null;
    }

    private function isCancelledRemark(mixed $remarks): bool
    {
        return (bool) preg_match('/^cancelled\b/i', trim((string) ($remarks ?? '')));
    }

    private function adminRejectStatusForRemarks(mixed $remarks): string
    {
        return $this->isCancelledRemark($remarks)
            ? LeaveApplication::STATUS_CANCELLED
            : LeaveApplication::STATUS_REJECTED;
    }

    private function adminRejectLogActionForRemarks(mixed $remarks): string
    {
        return $this->isCancelledRemark($remarks)
            ? LeaveApplicationLog::ACTION_ADMIN_CANCELLED
            : LeaveApplicationLog::ACTION_ADMIN_REJECTED;
    }

    private function isAdminCancellationLog(LeaveApplicationLog $log): bool
    {
        $performerType = strtoupper((string) $log->performed_by_type);

        if ($log->action === LeaveApplicationLog::ACTION_ADMIN_CANCELLED) {
            return true;
        }

        return $log->action === LeaveApplicationLog::ACTION_ADMIN_REJECTED
            && $performerType === LeaveApplicationLog::PERFORMER_ADMIN
            && $this->isCancelledRemark($log->remarks);
    }

    private function isEmployeeCancellationLog(LeaveApplicationLog $log): bool
    {
        $performerType = strtoupper((string) $log->performed_by_type);

        if ($log->action === LeaveApplicationLog::ACTION_EMPLOYEE_CANCELLED) {
            return true;
        }

        return $log->action === LeaveApplicationLog::ACTION_ADMIN_REJECTED
            && $performerType === LeaveApplicationLog::PERFORMER_EMPLOYEE
            && $this->isCancelledRemark($log->remarks);
    }

    private function extractCancellationReason(mixed $remarks): ?string
    {
        $normalizedRemarks = trim((string) ($remarks ?? ''));
        if ($normalizedRemarks === '' || ! $this->isCancelledRemark($normalizedRemarks)) {
            return null;
        }

        if (preg_match('/^cancelled(?:\s+via\s+[a-z0-9 _-]+)?\s*:\s*(.+)$/i', $normalizedRemarks, $matches)) {
            $reason = trim((string) ($matches[1] ?? ''));

            return $reason !== '' ? $reason : null;
        }

        return null;
    }

    private function mapWorkflowLogStage(LeaveApplicationLog $log): string
    {
        $remarks = trim((string) ($log->remarks ?? ''));
        $performerType = strtoupper((string) $log->performed_by_type);

        if ($log->action === LeaveApplicationLog::ACTION_SUBMITTED && preg_match('/^edit requested\b/i', $remarks)) {
            return 'employee requested edit';
        }

        if ($log->action === LeaveApplicationLog::ACTION_SUBMITTED && preg_match('/^cancellation request submitted by employee\b/i', $remarks)) {
            return 'employee requested cancellation';
        }

        if ($this->isAdminCancellationLog($log)) {
            return 'department admin cancelled';
        }

        if ($this->isEmployeeCancellationLog($log)) {
            return 'employee cancelled';
        }

        return match ($log->action) {
            LeaveApplicationLog::ACTION_SUBMITTED => match ($performerType) {
                LeaveApplicationLog::PERFORMER_ADMIN => 'department admin submitted',
                LeaveApplicationLog::PERFORMER_HR => 'hr submitted',
                default => 'employee submitted',
            },
            LeaveApplicationLog::ACTION_ADMIN_APPROVED => 'department admin approved',
            LeaveApplicationLog::ACTION_ADMIN_REJECTED => 'department admin rejected',
            LeaveApplicationLog::ACTION_ADMIN_CANCELLED => 'department admin cancelled',
            LeaveApplicationLog::ACTION_EMPLOYEE_CANCELLED => 'employee cancelled',
            LeaveApplicationLog::ACTION_HR_APPROVED => 'hr approved',
            LeaveApplicationLog::ACTION_HR_REJECTED => 'hr rejected',
            LeaveApplicationLog::ACTION_HR_RECALLED => 'hr recalled',
            LeaveApplicationLog::ACTION_HR_RECEIVED => 'received application',
            LeaveApplicationLog::ACTION_HR_PAY_STATUS_OVERRIDDEN => 'hr updated pay status',
            LeaveApplicationLog::ACTION_HR_APPLICATION_EDITED => 'hr edited application',
            LeaveApplicationLog::ACTION_HR_APPLICATION_EDIT_REQUESTED => 'hr requested application edit',
            LeaveApplicationLog::ACTION_HR_APPLICATION_EDIT_REQUEST_APPROVED => 'hr approved application edit request',
            LeaveApplicationLog::ACTION_HR_APPLICATION_EDIT_REQUEST_REJECTED => 'hr rejected application edit request',
            LeaveApplicationLog::ACTION_CMO_CBMO_REVIEWED => 'cmo/cvmo reviewed',
            LeaveApplicationLog::ACTION_HR_RELEASED => 'released application',
            default => strtolower(str_replace('_', ' ', (string) $log->action)),
        };
    }

    /**
     * Resolve the single canonical position and salary fields from an HRIS employee record.
     *
     * @return array{position: string, salary: ?float}
     */
    private function resolveEmployeePositionAndSalary(?object $employee): array
    {
        $position = trim((string) ($employee?->designation ?? ''));
        $rawRateMon = $employee?->rate_mon ?? null;
        $salary = $rawRateMon !== null ? (float) $rawRateMon : null;

        return [
            'position' => $position,
            'salary' => $salary,
        ];
    }

    private function formatErmsApplication(LeaveApplication $app, array $actorDirectory): array
    {
        $documentVerification = $this->documentVerificationService->issue($app);
        $resolvedEmployee = $this->resolveApplicationEmployee($app);
        $employeeInfo = $this->resolveEmployeePositionAndSalary($resolvedEmployee);
        $employeeName = trim((string) ($app->employee_name ?? ''));
        if ($employeeName === '') {
            $employeeName = $this->formatEmployeeFullName($resolvedEmployee);
        }
        if ($employeeName === '') {
            $employeeName = trim((string) ($app->applicantAdmin?->full_name ?? ''));
        }
        if ($employeeName === '') {
            $employeeName = $this->resolveEmployeeDisplayName($app);
        }
        $office = $resolvedEmployee?->office ?? ($app->applicantAdmin?->department?->name ?? '');

        $logs = $app->relationLoaded('logs')
            ? $app->logs->sortBy(fn (LeaveApplicationLog $log) => $log->created_at?->timestamp ?? 0)->values()
            : collect();

        $submittedLog = $logs->first(
            fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_SUBMITTED
        );
        $adminApprovedLog = $logs->first(
            fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_ADMIN_APPROVED
        );
        $hrApprovedLog = $logs->first(
            fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_HR_APPROVED
        );
        $hrReceivedLog = $logs->last(
            fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_HR_RECEIVED
                && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
        );
        $cmoCbmoReviewedLog = $logs->last(
            fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_CMO_CBMO_REVIEWED
                && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
        );
        $hrReleasedLog = $logs->last(
            fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_HR_RELEASED
                && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
        );
        $hrRecalledLog = $logs->first(
            fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_HR_RECALLED
                && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
        );
        $adminRejectedLog = $logs->first(
            fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_ADMIN_REJECTED
                && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_ADMIN
        );
        $hrRejectedLog = $logs->first(
            fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_HR_REJECTED
                && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
        );
        $cancelledLog = $logs->last(
            fn (LeaveApplicationLog $log) => $this->isCancelledRemark($log->remarks)
                || $this->isAdminCancellationLog($log)
                || $this->isEmployeeCancellationLog($log)
        );

        $filedBy = $this->resolveWorkflowPerformerName($submittedLog, $actorDirectory, $employeeName);
        if (! $filedBy && $app->applicant_admin_id && $app->applicantAdmin) {
            $filedBy = trim((string) ($app->applicantAdmin->full_name ?? '')) ?: null;
        }
        if (! $filedBy) {
            $filedBy = $employeeName;
        }
        $adminActionBy = ($app->admin_id && isset($actorDirectory['admin'][(int) $app->admin_id]))
            ? $actorDirectory['admin'][(int) $app->admin_id]
            : $this->resolveWorkflowPerformerName($adminApprovedLog ?? $adminRejectedLog, $actorDirectory, $employeeName);
        $hrActionBy = $this->resolveWorkflowPerformerName($hrApprovedLog ?? $hrRejectedLog, $actorDirectory, $employeeName);
        if ($hrActionBy === null && $app->status !== LeaveApplication::STATUS_RECALLED && $app->hr_id && isset($actorDirectory['hr'][(int) $app->hr_id])) {
            $hrActionBy = $actorDirectory['hr'][(int) $app->hr_id];
        }
        $recallActionBy = $this->resolveWorkflowPerformerName($hrRecalledLog, $actorDirectory, $employeeName);
        if ($recallActionBy === null && $app->status === LeaveApplication::STATUS_RECALLED && $app->hr_id && isset($actorDirectory['hr'][(int) $app->hr_id])) {
            $recallActionBy = $actorDirectory['hr'][(int) $app->hr_id];
        }
        $receivedActionBy = $this->resolveWorkflowPerformerName($hrReceivedLog, $actorDirectory, $employeeName);
        $cmoCbmoReviewActionBy = $this->resolveWorkflowPerformerName($cmoCbmoReviewedLog, $actorDirectory, $employeeName);
        $releasedActionBy = $this->resolveWorkflowPerformerName($hrReleasedLog, $actorDirectory, $employeeName);

        $isCancelled = $app->status === LeaveApplication::STATUS_CANCELLED || $cancelledLog !== null || $this->isCancelledRemark($app->remarks);
        $hasPendingApprovedUpdateRequest = $this->hasPendingApprovedUpdateRequest($app);
        $displayStatus = $isCancelled
            ? 'Cancelled'
            : (
                $this->shouldPresentApprovedWhilePendingUpdate($app, $hasPendingApprovedUpdateRequest)
                    ? 'Approved'
                    : $this->ermsStatusLabel($app->status)
            );
        $queueMeta = $this->resolveLeaveHrQueueMeta($app);
        $cancellationReason = $this->extractCancellationReason($app->remarks);
        $cancelledBy = $cancelledLog
            ? ($this->resolveWorkflowPerformerName($cancelledLog, $actorDirectory, $employeeName) ?? $employeeName)
            : ($isCancelled ? $employeeName : null);

        $disapprovedBy = null;
        if ($app->status === LeaveApplication::STATUS_REJECTED) {
            if ($cancelledBy) {
                $disapprovedBy = $cancelledBy;
            } elseif ($hrRejectedLog || $app->hr_id) {
                $disapprovedBy = $this->resolveWorkflowPerformerName($hrRejectedLog, $actorDirectory, $employeeName)
                    ?? $hrActionBy;
            } elseif ($adminRejectedLog || $app->admin_id) {
                $disapprovedBy = $this->resolveWorkflowPerformerName($adminRejectedLog, $actorDirectory, $employeeName)
                    ?? $adminActionBy;
            }
        }

        $adminActionAt = $adminApprovedLog?->created_at
            ?? $adminRejectedLog?->created_at
            ?? $app->admin_approved_at;
        $hrActionAt = $hrApprovedLog?->created_at
            ?? $hrRejectedLog?->created_at
            ?? $app->hr_approved_at;
        $recallActionAt = $hrRecalledLog?->created_at
            ?? ($app->status === LeaveApplication::STATUS_RECALLED ? $app->updated_at : null);
        $receivedActionAt = $hrReceivedLog?->created_at;
        $cmoCbmoReviewActionAt = $cmoCbmoReviewedLog?->created_at;
        $releasedActionAt = $hrReleasedLog?->created_at;
        $cancelledAt = $cancelledLog?->created_at ?? ($isCancelled ? $app->updated_at : null);

        $disapprovedAt = null;
        if ($app->status === LeaveApplication::STATUS_REJECTED) {
            if ($cancelledAt) {
                $disapprovedAt = $cancelledAt;
            } elseif ($hrRejectedLog?->created_at) {
                $disapprovedAt = $hrRejectedLog->created_at;
            } elseif ($adminRejectedLog?->created_at) {
                $disapprovedAt = $adminRejectedLog->created_at;
            }
        }

        $processedBy = null;
        $reviewedAt = null;

        if ($isCancelled) {
            $processedBy = $cancelledBy;
            $reviewedAt = $cancelledAt;
        } elseif ($app->status === LeaveApplication::STATUS_PENDING_HR) {
            $processedBy = $adminActionBy;
            $reviewedAt = $adminActionAt;
        } elseif ($app->status === LeaveApplication::STATUS_APPROVED) {
            $processedBy = $hrActionBy ?? $adminActionBy;
            $reviewedAt = $hrActionAt ?? $adminActionAt;
        } elseif ($app->status === LeaveApplication::STATUS_RECALLED) {
            $processedBy = $recallActionBy ?? $hrActionBy ?? $adminActionBy;
            $reviewedAt = $recallActionAt ?? $hrActionAt ?? $adminActionAt;
        } elseif ($app->status === LeaveApplication::STATUS_REJECTED) {
            $processedBy = $disapprovedBy;
            $reviewedAt = $disapprovedAt ?? $hrActionAt ?? $adminActionAt;
        }

        $statusHistory = $logs
            ->filter(fn (LeaveApplicationLog $log): bool => ! $this->isHrApplicationEditWorkflowLog($log))
            ->map(function (LeaveApplicationLog $log) use ($actorDirectory, $employeeName) {
                $actorName = $this->resolveWorkflowPerformerName($log, $actorDirectory, $employeeName);

                return [
                    'id' => (int) $log->id,
                    'leave_application_id' => (int) $log->leave_application_id,
                    'action' => $log->action,
                    'stage' => $this->mapWorkflowLogStage($log),
                    'actor_name' => $actorName,
                    'action_by_name' => $actorName,
                    'action_by' => $actorName,
                    'performed_by_type' => strtoupper((string) $log->performed_by_type),
                    'performed_by_id' => $log->performed_by_id !== null ? (int) $log->performed_by_id : null,
                    'remarks' => $log->remarks,
                    'created_at' => $log->created_at?->toIso8601String(),
                ];
            })->values();

        $approverName = $processedBy ?? $hrActionBy ?? $adminActionBy;

        $selectedDates = $app->resolvedSelectedDates();
        $pendingUpdateMeta = $this->resolvePendingUpdateMeta($app);
        $latestUpdateMeta = $this->resolveLatestUpdateMeta($app);
        $pendingPayload = is_array($pendingUpdateMeta['payload'] ?? null) ? $pendingUpdateMeta['payload'] : [];
        $latestPayload = is_array($latestUpdateMeta['payload'] ?? null) ? $latestUpdateMeta['payload'] : [];
        $effectiveRecallDateKeys = $this->resolveEffectiveStoredRecallDateKeys($app);
        $isForcedLeave = LeaveType::isForcedLeaveType($app->leaveType, (int) $app->leave_type_id);
        $normalizedPayMode = $this->normalizePayMode($app->pay_mode ?? null, (bool) $app->is_monetization);
        if ($isForcedLeave) {
            $normalizedPayMode = LeaveApplication::PAY_MODE_WITH_PAY;
        }
        $withoutPay = $normalizedPayMode === LeaveApplication::PAY_MODE_WITHOUT_PAY;
        $selectedDatePayStatus = $isForcedLeave
            ? null
            : (is_array($app->selected_date_pay_status) ? $app->selected_date_pay_status : null);
        $deductibleDays = $isForcedLeave
            ? round(max((float) ($app->total_days ?? 0.0), 0.0), 3)
            : $this->resolveApplicationDeductibleDays($app);
        $ctoDeductedHours = $this->resolveApplicationCtoDeductedHours($app);
        $resolvedReason = $this->trimNullableString($app->reason)
            ?? $this->trimNullableString($latestPayload['reason'] ?? null)
            ?? $this->trimNullableString($pendingPayload['reason'] ?? null);
        $resolvedDetailsOfLeave = $this->trimNullableString($app->details_of_leave)
            ?? $this->trimNullableString($latestPayload['details_of_leave'] ?? $latestPayload['detailsOfLeave'] ?? null)
            ?? $this->trimNullableString($pendingPayload['details_of_leave'] ?? $pendingPayload['detailsOfLeave'] ?? null);
        $monetizationComponents = (bool) $app->is_monetization
            ? $this->resolveStoredMonetizationLeaveCreditComponents($app)
            : [];
        $displayLeaveTypeName = (bool) $app->is_monetization && $monetizationComponents !== []
            ? $this->formatMonetizationComponentsLabel($monetizationComponents, false)
            : $app->leaveType?->name;

        return [
            'id' => $app->id,
            'document_verification' => $documentVerification,
            'documentVerification' => $documentVerification,
            'employee_control_no' => $app->employee_control_no ? (string) $app->employee_control_no : null,
            'leave_type_id' => $app->leave_type_id,
            'leave_type_name' => $displayLeaveTypeName,
            'start_date' => $app->start_date?->toDateString(),
            'end_date' => $app->end_date?->toDateString(),
            'selected_dates' => $selectedDates,
            'selected_date_pay_status' => $selectedDatePayStatus,
            'selected_date_coverage' => is_array($app->selected_date_coverage) ? $app->selected_date_coverage : null,
            'selected_date_half_day_portion' => is_array($app->selected_date_half_day_portion) ? $app->selected_date_half_day_portion : null,
            'selectedDateHalfDayPortion' => is_array($app->selected_date_half_day_portion) ? $app->selected_date_half_day_portion : null,
            'selected_date_half_day_period' => is_array($app->selected_date_half_day_portion) ? $app->selected_date_half_day_portion : null,
            'selectedDateHalfDayPeriod' => is_array($app->selected_date_half_day_portion) ? $app->selected_date_half_day_portion : null,
            'selected_date_halfday_period' => is_array($app->selected_date_half_day_portion) ? $app->selected_date_half_day_portion : null,
            'total_days' => (float) $app->total_days,
            'deductible_days' => $deductibleDays,
            'cto_deducted_hours' => $ctoDeductedHours,
            'reason' => $resolvedReason,
            'reason_purpose' => $resolvedReason,
            'details_of_leave' => $resolvedDetailsOfLeave,
            'detailsOfLeave' => $resolvedDetailsOfLeave,
            'pay_mode' => $normalizedPayMode,
            'allow_sl_vl_cross_deduction' => (bool) ($app->allow_sl_vl_cross_deduction ?? false),
            'pay_status' => $withoutPay ? 'Without Pay' : 'With Pay',
            'without_pay' => $withoutPay,
            'with_pay' => ! $withoutPay,
            'linked_forced_leave_deducted_days' => round(max((float) ($app->linked_forced_leave_deducted_days ?? 0.0), 0.0), 3),
            'linked_vacation_leave_deducted_days' => round(max((float) ($app->linked_vacation_leave_deducted_days ?? 0.0), 0.0), 3),
            'linked_sick_leave_deducted_days' => round(max((float) ($app->linked_sick_leave_deducted_days ?? 0.0), 0.0), 3),
            'attachment_required' => (bool) ($app->attachment_required ?? false),
            'attachment_submitted' => (bool) ($app->attachment_submitted ?? false),
            'attachment_reference' => $this->trimNullableString($app->attachment_reference ?? null),
            'is_monetization' => (bool) $app->is_monetization,
            'monetization_leave_credits' => $monetizationComponents,
            'monetization_leave_credit_label' => $monetizationComponents !== []
                ? $this->formatMonetizationComponentsLabel($monetizationComponents)
                : null,
            'date_filed' => $app->created_at?->toDateString(),
            'filed_at' => $app->created_at?->toIso8601String(),
            'created_at' => $app->created_at?->toIso8601String(),
            'status' => $displayStatus,
            'raw_status' => $app->status,
            'queue_group_status' => $queueMeta['group_status'],
            'queueGroupStatus' => $queueMeta['group_status'],
            'queue_group_priority' => $queueMeta['group_priority'],
            'queueGroupPriority' => $queueMeta['group_priority'],
            'queue_stage_key' => $queueMeta['stage_key'],
            'queueStageKey' => $queueMeta['stage_key'],
            'queue_stage_priority' => $queueMeta['stage_priority'],
            'queueStagePriority' => $queueMeta['stage_priority'],
            'remarks' => $app->remarks,
            'pending_update' => $pendingUpdateMeta['payload'],
            'pending_update_action_type' => $pendingUpdateMeta['action_type'],
            'pending_update_reason' => $pendingUpdateMeta['reason'],
            'pending_update_previous_status' => $pendingUpdateMeta['previous_status'],
            'pending_update_requested_by' => $pendingUpdateMeta['requested_by'],
            'pending_update_requested_at' => $pendingUpdateMeta['requested_at']?->toIso8601String(),
            'has_pending_update_request' => $hasPendingApprovedUpdateRequest,
            'latest_update_request_status' => $latestUpdateMeta['status'],
            'latest_update_request_payload' => $latestUpdateMeta['payload'],
            'latest_update_request_action_type' => $latestUpdateMeta['action_type'],
            'latest_update_request_reason' => $latestUpdateMeta['reason'],
            'latest_update_request_previous_status' => $latestUpdateMeta['previous_status'],
            'latest_update_requested_by' => $latestUpdateMeta['requested_by'],
            'latest_update_requested_at' => $latestUpdateMeta['requested_at']?->toIso8601String(),
            'latest_update_reviewed_at' => $latestUpdateMeta['reviewed_at']?->toIso8601String(),
            'latest_update_review_remarks' => $latestUpdateMeta['review_remarks'],
            'update_requests' => $this->formatApplicationUpdateRequests($app),
            'updateRequests' => $this->formatApplicationUpdateRequests($app),
            'rejection_reason' => $app->status === LeaveApplication::STATUS_REJECTED && ! $isCancelled ? $app->remarks : null,
            'surname' => $resolvedEmployee?->surname,
            'firstname' => $resolvedEmployee?->firstname,
            'middlename' => $resolvedEmployee?->middlename,
            'employee_name' => $employeeName,
            'office' => $office,
            'position' => $employeeInfo['position'],
            'salary' => $employeeInfo['salary'],
            'officeAcronym' => $resolvedEmployee?->officeAcronym,
            'office_acronym' => $resolvedEmployee?->officeAcronym,
            'hrisOfficeAcronym' => $resolvedEmployee?->hrisOfficeAcronym,
            'hris_office_acronym' => $resolvedEmployee?->hrisOfficeAcronym,
            'employment_status' => $resolvedEmployee?->status,
            'employment_status_key' => LeaveType::normalizeEmploymentStatusKey($resolvedEmployee?->status),
            'filed_by' => $filedBy,
            'approver_name' => $approverName,
            'admin_action_by' => $adminActionBy,
            'hr_action_by' => $hrActionBy,
            'received_by' => $receivedActionBy,
            'receivedBy' => $receivedActionBy,
            'hr_received_by' => $receivedActionBy,
            'cmo_cbmo_reviewed_by' => $cmoCbmoReviewActionBy,
            'cmoCbmoReviewedBy' => $cmoCbmoReviewActionBy,
            'released_by' => $releasedActionBy,
            'releasedBy' => $releasedActionBy,
            'hr_released_by' => $releasedActionBy,
            'recall_action_by' => $recallActionBy,
            'processed_by' => $processedBy,
            'disapproved_by' => $disapprovedBy,
            'cancelled_by' => $cancelledBy,
            'cancelled' => $isCancelled,
            'cancellation_reason' => $cancellationReason,
            'reviewed_at' => $reviewedAt?->toIso8601String(),
            'admin_action_at' => $adminActionAt?->toIso8601String(),
            'hr_action_at' => $hrActionAt?->toIso8601String(),
            'received_at' => $receivedActionAt?->toIso8601String(),
            'receivedAt' => $receivedActionAt?->toIso8601String(),
            'hr_received_at' => $receivedActionAt?->toIso8601String(),
            'cmo_cbmo_reviewed_at' => $cmoCbmoReviewActionAt?->toIso8601String(),
            'cmoCbmoReviewedAt' => $cmoCbmoReviewActionAt?->toIso8601String(),
            'released_at' => $releasedActionAt?->toIso8601String(),
            'releasedAt' => $releasedActionAt?->toIso8601String(),
            'hr_released_at' => $releasedActionAt?->toIso8601String(),
            'recall_action_at' => $recallActionAt?->toIso8601String(),
            'recallEffectiveDate' => $app->recall_effective_date?->toDateString(),
            'recall_effective_date' => $app->recall_effective_date?->toDateString(),
            'recallSelectedDates' => $effectiveRecallDateKeys !== [] ? $effectiveRecallDateKeys : null,
            'recall_selected_dates' => $effectiveRecallDateKeys !== [] ? $effectiveRecallDateKeys : null,
            'disapproved_at' => $disapprovedAt?->toIso8601String(),
            'cancelled_at' => $cancelledAt?->toIso8601String(),
            'has_hr_received' => $hrReceivedLog !== null,
            'hasHrReceived' => $hrReceivedLog !== null,
            'has_cmo_cbmo_reviewed' => $cmoCbmoReviewedLog !== null,
            'hasCmoCbmoReviewed' => $cmoCbmoReviewedLog !== null,
            'has_hr_released' => $hrReleasedLog !== null,
            'hasHrReleased' => $hrReleasedLog !== null,
            'status_history' => $statusHistory,
            'logs' => $statusHistory,
            'employee' => $resolvedEmployee ? [
                'control_no' => $resolvedEmployee->control_no,
                'firstname' => $resolvedEmployee->firstname,
                'middlename' => $resolvedEmployee->middlename,
                'surname' => $resolvedEmployee->surname,
                'full_name' => $this->formatEmployeeFullName($resolvedEmployee),
                'designation' => $resolvedEmployee->designation,
                'office' => $resolvedEmployee->office,
                'officeAcronym' => $resolvedEmployee->officeAcronym,
                'office_acronym' => $resolvedEmployee->officeAcronym,
                'hrisOfficeAcronym' => $resolvedEmployee->hrisOfficeAcronym,
                'hris_office_acronym' => $resolvedEmployee->hrisOfficeAcronym,
                'employment_status' => $resolvedEmployee->status,
                'employment_status_key' => LeaveType::normalizeEmploymentStatusKey($resolvedEmployee->status),
                'status' => $resolvedEmployee->status,
            ] : null,
            'is_department_head' => $this->isDepartmentHeadRecord($resolvedEmployee?->control_no ?? $app->employee_control_no),
        ];
    }

    private function buildRequestedLeaveCancellationPayload(LeaveApplication $app, string $requestReason = ''): array
    {
        $leaveTypeId = $this->resolveCanonicalLeaveTypeId((int) ($app->leave_type_id ?? 0))
            ?? (int) ($app->leave_type_id ?? 0);

        return $this->withRequestedLeaveActionType([
            'leave_type_id' => $leaveTypeId > 0 ? $leaveTypeId : null,
            'leave_type_name' => $this->trimNullableString($app->leaveType?->name ?? null),
            'start_date' => $app->start_date?->toDateString(),
            'end_date' => $app->end_date?->toDateString(),
            'selected_dates' => $app->resolvedSelectedDates(),
            'selected_date_pay_status' => is_array($app->selected_date_pay_status) ? $app->selected_date_pay_status : null,
            'selected_date_coverage' => is_array($app->selected_date_coverage) ? $app->selected_date_coverage : null,
            'selected_date_half_day_portion' => is_array($app->selected_date_half_day_portion) ? $app->selected_date_half_day_portion : null,
            'total_days' => round((float) ($app->total_days ?? 0), 2),
            'deductible_days' => $this->resolveApplicationDeductibleDays($app),
            'allow_sl_vl_cross_deduction' => (bool) ($app->allow_sl_vl_cross_deduction ?? false),
            'reason' => $this->trimNullableString($requestReason) ?? $this->trimNullableString($app->reason ?? null),
            'details_of_leave' => $this->trimNullableString($app->details_of_leave ?? null),
            'cancel_reason' => $this->trimNullableString($requestReason),
            'commutation' => $this->trimNullableString($app->commutation ?? null) ?? 'Not Requested',
            'pay_mode' => $this->normalizePayMode($app->pay_mode ?? null, (bool) $app->is_monetization),
            'is_monetization' => (bool) $app->is_monetization,
            'attachment_required' => (bool) ($app->attachment_required ?? false),
            'attachment_submitted' => (bool) ($app->attachment_submitted ?? false),
            'attachment_reference' => $this->trimNullableString($app->attachment_reference ?? null),
        ], LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL);
    }

    private function buildRequestedLeaveRecallPayload(
        LeaveApplication $app,
        string $requestReason = '',
        array $selectedRecallDateKeys = []
    ): array {
        $leaveTypeId = $this->resolveCanonicalLeaveTypeId((int) ($app->leave_type_id ?? 0))
            ?? (int) ($app->leave_type_id ?? 0);
        $normalizedRecallDateKeys = $this->normalizeRecallDateKeys($selectedRecallDateKeys);

        return $this->withRequestedLeaveActionType([
            'leave_type_id' => $leaveTypeId > 0 ? $leaveTypeId : null,
            'leave_type_name' => $this->trimNullableString($app->leaveType?->name ?? null),
            'start_date' => $app->start_date?->toDateString(),
            'end_date' => $app->end_date?->toDateString(),
            'selected_dates' => $app->resolvedSelectedDates(),
            'selected_date_pay_status' => is_array($app->selected_date_pay_status) ? $app->selected_date_pay_status : null,
            'selected_date_coverage' => is_array($app->selected_date_coverage) ? $app->selected_date_coverage : null,
            'selected_date_half_day_portion' => is_array($app->selected_date_half_day_portion) ? $app->selected_date_half_day_portion : null,
            'total_days' => round((float) ($app->total_days ?? 0), 2),
            'deductible_days' => $this->resolveApplicationDeductibleDays($app),
            'allow_sl_vl_cross_deduction' => (bool) ($app->allow_sl_vl_cross_deduction ?? false),
            'reason' => $this->trimNullableString($requestReason) ?? $this->trimNullableString($app->reason ?? null),
            'recall_reason' => $this->trimNullableString($requestReason),
            'recall_selected_dates' => $normalizedRecallDateKeys,
            'details_of_leave' => $this->trimNullableString($app->details_of_leave ?? null),
            'commutation' => $this->trimNullableString($app->commutation ?? null) ?? 'Not Requested',
            'pay_mode' => $this->normalizePayMode($app->pay_mode ?? null, (bool) $app->is_monetization),
            'is_monetization' => (bool) $app->is_monetization,
            'attachment_required' => (bool) ($app->attachment_required ?? false),
            'attachment_submitted' => (bool) ($app->attachment_submitted ?? false),
            'attachment_reference' => $this->trimNullableString($app->attachment_reference ?? null),
        ], LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL);
    }

    private function buildRequestedLeaveUpdatePayload(Request $request, array $validated, LeaveApplication $app): array|JsonResponse
    {
        $requestedIsMonetization = array_key_exists('is_monetization', $validated)
            ? (bool) $validated['is_monetization']
            : (bool) $app->is_monetization;

        // Keep update flow scoped to editing values, not changing application mode.
        if ($requestedIsMonetization !== (bool) $app->is_monetization) {
            return response()->json([
                'message' => 'Switching between leave and monetization modes is not allowed in update requests.',
            ], 422);
        }

        $requestedReason = array_key_exists('reason', $validated) || array_key_exists('reason_purpose', $validated)
            ? $this->trimNullableString($validated['reason'] ?? $validated['reason_purpose'] ?? null)
            : $this->trimNullableString($app->reason);
        $requestedDetailsOfLeave = $this->resolveRequestedDetailsOfLeaveForUpdate($request, $validated, $app);

        $requestedSelectedDatePayStatus = $requestedIsMonetization
            ? null
            : $this->normalizeSelectedDatePayStatusMap(
                array_key_exists('selected_date_pay_status', $validated)
                    ? $validated['selected_date_pay_status']
                    : (
                        $request->input('selected_date_pay_status')
                        ?? (is_array($app->selected_date_pay_status) ? $app->selected_date_pay_status : null)
                    )
            );
        $requestedSelectedDateCoverage = $requestedIsMonetization
            ? null
            : $this->normalizeSelectedDateCoverageMap(
                array_key_exists('selected_date_coverage', $validated)
                    ? $validated['selected_date_coverage']
                    : (
                        $request->input('selected_date_coverage')
                        ?? (is_array($app->selected_date_coverage) ? $app->selected_date_coverage : null)
                    )
            );
        $requestedSelectedDateHalfDayPortion = $requestedIsMonetization
            ? null
            : $this->normalizeSelectedDateHalfDayPortionMap(
                array_key_exists('selected_date_half_day_portion', $validated)
                    ? $validated['selected_date_half_day_portion']
                    : (
                        $request->input('selected_date_half_day_portion')
                        ?? (is_array($app->selected_date_half_day_portion) ? $app->selected_date_half_day_portion : null)
                    )
            );

        $resolvedStartDate = $requestedIsMonetization
            ? null
            : ($validated['start_date'] ?? $app->start_date?->toDateString());
        $resolvedEndDate = $requestedIsMonetization
            ? null
            : ($validated['end_date'] ?? $app->end_date?->toDateString());
        $resolvedSelectedDates = $requestedIsMonetization
            ? null
            : LeaveApplication::resolveSelectedDates(
                $resolvedStartDate,
                $resolvedEndDate,
                array_key_exists('selected_dates', $validated)
                    ? (is_array($validated['selected_dates']) ? $validated['selected_dates'] : null)
                    : $app->resolvedSelectedDates(),
                (float) ($validated['total_days'] ?? $app->total_days)
            );
        $resolvedTotalDays = array_key_exists('total_days', $validated)
            ? (float) $validated['total_days']
            : (float) $app->total_days;
        $resolvedPayMode = $this->resolveRequestedPayMode(
            $request,
            $validated,
            $requestedIsMonetization,
            $app->pay_mode ?? LeaveApplication::PAY_MODE_WITH_PAY
        );
        $requestedAllowSlVlCrossDeduction = $this->resolveRequestSlVlCrossDeductionFlag(
            $request,
            $validated,
            (bool) ($app->allow_sl_vl_cross_deduction ?? false)
        );
        $requestedSelectedDatePayStatus = $requestedIsMonetization
            ? null
            : $this->compactSelectedDatePayStatusMap(
                $requestedSelectedDatePayStatus,
                $resolvedSelectedDates,
                $resolvedPayMode
            );
        $selectedDateCoverageMetadata = $requestedIsMonetization
            ? [
                'selectedDateCoverage' => null,
                'selectedDateHalfDayPortion' => null,
            ]
            : $this->synchronizeSelectedDateCoverageMetadata(
                $requestedSelectedDateCoverage,
                $requestedSelectedDateHalfDayPortion,
                $resolvedSelectedDates
            );
        $requestedSelectedDateCoverage = $selectedDateCoverageMetadata['selectedDateCoverage'];
        $requestedSelectedDateHalfDayPortion = $selectedDateCoverageMetadata['selectedDateHalfDayPortion'];

        $targetLeaveTypeId = $this->resolveCanonicalLeaveTypeId((int) ($validated['leave_type_id'] ?? $app->leave_type_id))
            ?? (int) ($validated['leave_type_id'] ?? $app->leave_type_id);
        $targetLeaveType = LeaveType::find($targetLeaveTypeId);
        if (! $targetLeaveType) {
            return response()->json([
                'message' => 'Selected leave type is not available.',
                'errors' => [
                    'leave_type_id' => ['Selected leave type is not available.'],
                ],
            ], 422);
        }

        if ($requestedIsMonetization) {
            $monetizationPolicyRestriction = $this->validateMonetizationPolicyRules($targetLeaveType, $resolvedTotalDays);
            if ($monetizationPolicyRestriction instanceof JsonResponse) {
                return $monetizationPolicyRestriction;
            }
        }

        $attachmentState = $this->resolveAttachmentStateFromRequest(
            $request,
            $validated,
            (bool) ($app->attachment_submitted ?? false),
            $this->trimNullableString($app->attachment_reference ?? null)
        );

        $policyResolution = $this->applyRegularLeavePolicy(
            $targetLeaveType,
            $resolvedTotalDays,
            is_array($resolvedSelectedDates) ? $resolvedSelectedDates : null,
            $requestedSelectedDateCoverage,
            $requestedSelectedDatePayStatus,
            $resolvedPayMode,
            $requestedIsMonetization,
            (bool) ($attachmentState['attachment_submitted'] ?? false),
            $attachmentState['attachment_reference'] ?? null,
            true,
            $request->input('date_filed') ?? $request->input('dateOfFiling') ?? $app->created_at ?? now(),
            $resolvedStartDate,
            $resolvedEndDate,
            (string) ($app->employee_control_no ?? ''),
            false,
            $requestedDetailsOfLeave
        );
        if ($policyResolution instanceof JsonResponse) {
            return $policyResolution;
        }

        $resolvedPayMode = $policyResolution['pay_mode'];
        $requestedSelectedDatePayStatus = $policyResolution['selected_date_pay_status'];
        $resolvedDeductibleDays = (float) ($policyResolution['deductible_days'] ?? 0);
        $resolvedCtoDeductedHours = (float) ($policyResolution['cto_deducted_hours'] ?? 0);
        $attachmentRequired = (bool) ($policyResolution['attachment_required'] ?? false);
        $attachmentSubmitted = (bool) ($policyResolution['attachment_submitted'] ?? false);
        $attachmentReference = $policyResolution['attachment_reference'] ?? null;

        $previousLeaveTypeId = (int) $app->leave_type_id;
        $previousLeaveTypeName = (string) (
            $app->leaveType?->name
            ?? ($previousLeaveTypeId > 0 ? LeaveType::whereKey($previousLeaveTypeId)->value('name') : '')
            ?? ''
        );

        $rawPayload = [
            'previous_leave_type_id' => $previousLeaveTypeId > 0 ? $previousLeaveTypeId : null,
            'previous_leave_type_name' => $previousLeaveTypeName !== '' ? $previousLeaveTypeName : null,
            'previous_details_of_leave' => $app->details_of_leave,
            'previous_reason' => $app->reason,
            'previous_start_date' => $app->start_date?->toDateString() ?: ($app->resolvedSelectedDates()[0] ?? null),
            'previous_end_date' => $app->end_date?->toDateString() ?: ($app->resolvedSelectedDates()[count($app->resolvedSelectedDates()) - 1] ?? null),
            'previous_selected_dates' => $app->resolvedSelectedDates(),
            'previous_total_days' => (float) ($app->total_days ?? 0.0),
            'previous_pay_mode' => $app->pay_mode,
            'previous_selected_date_pay_status' => is_array($app->selected_date_pay_status) ? $app->selected_date_pay_status : null,
            'previous_selected_date_coverage' => is_array($app->selected_date_coverage) ? $app->selected_date_coverage : null,
            'previous_selected_date_half_day_portion' => is_array($app->selected_date_half_day_portion) ? $app->selected_date_half_day_portion : null,
            'previous_without_pay_days' => (float) ($app->without_pay_days ?? 0.0),
            'leave_type_id' => $targetLeaveTypeId,
            'start_date' => $resolvedStartDate,
            'end_date' => $resolvedEndDate,
            'selected_dates' => $resolvedSelectedDates,
            'selected_date_pay_status' => $requestedSelectedDatePayStatus,
            'selected_date_coverage' => $requestedSelectedDateCoverage,
            'selected_date_half_day_portion' => $requestedSelectedDateHalfDayPortion,
            'total_days' => $resolvedTotalDays,
            'deductible_days' => $resolvedDeductibleDays,
            'cto_deducted_hours' => $resolvedCtoDeductedHours,
            'reason' => $requestedReason,
            'details_of_leave' => $requestedDetailsOfLeave,
            'commutation' => $requestedIsMonetization
                ? LeaveApplication::MONETIZATION_REQUIRED_COMMUTATION
                : (
                    array_key_exists('commutation', $validated)
                        ? $validated['commutation']
                        : ($app->commutation ?? 'Not Requested')
                ),
            'pay_mode' => $resolvedPayMode,
            'allow_sl_vl_cross_deduction' => $requestedAllowSlVlCrossDeduction,
            'is_monetization' => $requestedIsMonetization,
            'attachment_required' => $attachmentRequired,
            'attachment_submitted' => $attachmentSubmitted,
            'attachment_reference' => $attachmentReference,
        ];

        $payload = $this->normalizePendingUpdatePayload($rawPayload);
        if ($payload === null) {
            return response()->json([
                'message' => 'The update request payload is invalid.',
            ], 422);
        }

        if ($payload['leave_type_id'] <= 0) {
            return response()->json([
                'message' => 'The leave_type_id field is required for update requests.',
            ], 422);
        }

        if (($payload['total_days'] ?? 0) <= 0) {
            return response()->json([
                'message' => 'The total_days field must be greater than zero.',
            ], 422);
        }

        if (! (bool) $payload['is_monetization']) {
            if (($payload['start_date'] ?? null) === null || ($payload['end_date'] ?? null) === null) {
                return response()->json([
                    'message' => 'Both start_date and end_date are required for leave update requests.',
                ], 422);
            }
        }

        return $payload;
    }

    private function hasRequestedLeaveUpdateChanges(LeaveApplication $app, array $requestedPayload): bool
    {
        $currentPayload = $this->normalizePendingUpdatePayload([
            'leave_type_id' => (int) $app->leave_type_id,
            'start_date' => $app->start_date?->toDateString(),
            'end_date' => $app->end_date?->toDateString(),
            'selected_dates' => $app->resolvedSelectedDates(),
            'selected_date_pay_status' => is_array($app->selected_date_pay_status) ? $app->selected_date_pay_status : null,
            'selected_date_coverage' => is_array($app->selected_date_coverage) ? $app->selected_date_coverage : null,
            'selected_date_half_day_portion' => is_array($app->selected_date_half_day_portion) ? $app->selected_date_half_day_portion : null,
            'total_days' => (float) $app->total_days,
            'deductible_days' => $this->resolveApplicationDeductibleDays($app),
            'cto_deducted_hours' => $this->resolveApplicationCtoDeductedHours($app),
            'reason' => $app->reason,
            'details_of_leave' => $app->details_of_leave,
            'commutation' => $app->commutation ?? 'Not Requested',
            'pay_mode' => $this->normalizePayMode($app->pay_mode ?? null, (bool) $app->is_monetization),
            'is_monetization' => (bool) $app->is_monetization,
            'attachment_required' => (bool) ($app->attachment_required ?? false),
            'attachment_submitted' => (bool) ($app->attachment_submitted ?? false),
            'attachment_reference' => $this->trimNullableString($app->attachment_reference ?? null),
        ]);

        $normalizedRequestedPayload = $this->normalizePendingUpdatePayload($requestedPayload);

        if ($currentPayload === null || $normalizedRequestedPayload === null) {
            return true;
        }

        if ((int) $currentPayload['leave_type_id'] !== (int) $normalizedRequestedPayload['leave_type_id']) {
            return true;
        }

        if ((bool) $currentPayload['is_monetization'] !== (bool) $normalizedRequestedPayload['is_monetization']) {
            return true;
        }

        if (($currentPayload['start_date'] ?? null) !== ($normalizedRequestedPayload['start_date'] ?? null)) {
            return true;
        }

        if (($currentPayload['end_date'] ?? null) !== ($normalizedRequestedPayload['end_date'] ?? null)) {
            return true;
        }

        if (round((float) ($currentPayload['total_days'] ?? 0), 2) !== round((float) ($normalizedRequestedPayload['total_days'] ?? 0), 2)) {
            return true;
        }

        if (($currentPayload['selected_dates'] ?? null) !== ($normalizedRequestedPayload['selected_dates'] ?? null)) {
            return true;
        }

        if (($currentPayload['selected_date_pay_status'] ?? null) !== ($normalizedRequestedPayload['selected_date_pay_status'] ?? null)) {
            return true;
        }

        if (($currentPayload['selected_date_coverage'] ?? null) !== ($normalizedRequestedPayload['selected_date_coverage'] ?? null)) {
            return true;
        }

        if (($currentPayload['selected_date_half_day_portion'] ?? null) !== ($normalizedRequestedPayload['selected_date_half_day_portion'] ?? null)) {
            return true;
        }

        if ($this->trimNullableString($currentPayload['reason'] ?? null) !== $this->trimNullableString($normalizedRequestedPayload['reason'] ?? null)) {
            return true;
        }

        if (
            $this->trimNullableString($currentPayload['details_of_leave'] ?? null)
            !== $this->trimNullableString($normalizedRequestedPayload['details_of_leave'] ?? null)
        ) {
            return true;
        }

        if (round((float) ($currentPayload['deductible_days'] ?? 0), 3) !== round((float) ($normalizedRequestedPayload['deductible_days'] ?? 0), 3)) {
            return true;
        }

        if (round((float) ($currentPayload['cto_deducted_hours'] ?? 0), 2) !== round((float) ($normalizedRequestedPayload['cto_deducted_hours'] ?? 0), 2)) {
            return true;
        }

        if (($currentPayload['pay_mode'] ?? LeaveApplication::PAY_MODE_WITH_PAY) !== ($normalizedRequestedPayload['pay_mode'] ?? LeaveApplication::PAY_MODE_WITH_PAY)) {
            return true;
        }

        if ((bool) ($currentPayload['attachment_required'] ?? false) !== (bool) ($normalizedRequestedPayload['attachment_required'] ?? false)) {
            return true;
        }

        if ((bool) ($currentPayload['attachment_submitted'] ?? false) !== (bool) ($normalizedRequestedPayload['attachment_submitted'] ?? false)) {
            return true;
        }

        if (
            $this->trimNullableString($currentPayload['attachment_reference'] ?? null)
            !== $this->trimNullableString($normalizedRequestedPayload['attachment_reference'] ?? null)
        ) {
            return true;
        }

        return ($currentPayload['commutation'] ?? 'Not Requested') !== ($normalizedRequestedPayload['commutation'] ?? 'Not Requested');
    }

    private function hasPendingApprovedUpdateRequest(LeaveApplication $app): bool
    {
        $pendingUpdateMeta = $this->resolvePendingUpdateMeta($app);
        if (($pendingUpdateMeta['payload'] ?? null) === null) {
            return false;
        }

        $previousStatus = strtoupper(trim((string) ($pendingUpdateMeta['previous_status'] ?? '')));

        return $previousStatus === LeaveApplication::STATUS_APPROVED;
    }

    /**
     * Resolve the earliest intended leave date (start date) for an application.
     */
    private function resolveEffectiveLeaveStartDate(LeaveApplication $app): ?\Carbon\CarbonImmutable
    {
        $candidateDate = null;
        if (! empty($app->selected_dates) && is_array($app->selected_dates)) {
            $sortedDates = collect($app->selected_dates)->filter()->sort()->values();
            if ($sortedDates->isNotEmpty()) {
                $candidateDate = (string) $sortedDates->first();
            }
        }

        if (! $candidateDate && $app->start_date) {
            $candidateDate = $app->start_date instanceof \DateTimeInterface
                ? $app->start_date->format('Y-m-d')
                : (string) $app->start_date;
        }

        if (! $candidateDate) {
            return null;
        }

        try {
            return \Carbon\CarbonImmutable::parse($candidateDate)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Validate whether an approved leave application can be cancelled or updated,
     * requiring a minimum of 5 working days (excluding weekends) before the leave start date.
     */
    private function validateApprovedLeaveRequestLeadTime(LeaveApplication $app, string $actionLabel = 'cancel'): ?JsonResponse
    {
        if ($app->status !== LeaveApplication::STATUS_APPROVED) {
            return null;
        }

        if ((bool) $app->is_monetization) {
            return null;
        }

        $startDate = $this->resolveEffectiveLeaveStartDate($app);
        if (! $startDate) {
            return null;
        }

        $today = \Carbon\CarbonImmutable::today();
        $workingDaysBeforeStart = $this->countWorkingDaysFromFiledDateBeforeDate($today, $startDate);

        if ($workingDaysBeforeStart < self::APPROVED_LEAVE_REQUEST_MIN_WORKING_DAYS_BEFORE_START) {
            $actionVerb = strtolower($actionLabel) === 'update' ? 'edit or update' : 'cancel';

            return response()->json([
                'message' => "Requests to {$actionVerb} an approved leave application must be submitted at least ".self::APPROVED_LEAVE_REQUEST_MIN_WORKING_DAYS_BEFORE_START.' working days before the leave date. Please contact the HR.',
            ], 422);
        }

        return null;
    }

    private function shouldPresentApprovedWhilePendingUpdate(
        LeaveApplication $app,
        bool $hasPendingApprovedUpdateRequest
    ): bool {
        if (! $hasPendingApprovedUpdateRequest) {
            return false;
        }

        $pendingUpdateMeta = $this->resolvePendingUpdateMeta($app);
        $previousStatus = strtoupper(trim((string) ($pendingUpdateMeta['previous_status'] ?? '')));
        if ($previousStatus !== LeaveApplication::STATUS_APPROVED) {
            return false;
        }

        return in_array($app->status, [
            LeaveApplication::STATUS_PENDING_ADMIN,
            LeaveApplication::STATUS_PENDING_HR,
        ], true);
    }

    private function normalizeRequestedLeaveActionTypeToken(mixed $value): string
    {
        $normalized = strtoupper(trim((string) ($value ?? '')));
        $normalized = str_replace([' ', '-'], '_', $normalized);

        if (
            in_array($normalized, [
                LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL,
                'RECALL',
                'RECALL_REQUEST',
                'LEAVE_RECALL_REQUEST',
            ], true)
        ) {
            return LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL;
        }

        if (
            in_array($normalized, [
                LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL,
                'CANCEL',
                'REQUEST_CANCELLATION',
                'REQUEST_CANCELATION',
                'CANCEL_REQUEST',
            ], true)
        ) {
            return LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL;
        }

        if (
            in_array($normalized, [
                self::HR_APPLICATION_EDIT_REQUEST_KIND,
                'HR_EDIT',
                'HR_APPLICATION_EDIT_REQUEST',
            ], true)
        ) {
            return self::HR_APPLICATION_EDIT_REQUEST_KIND;
        }

        return LeaveApplicationUpdateRequest::ACTION_TYPE_UPDATE;
    }

    private function resolveUpdateRequestActionTypeFromPayload(mixed $payload): string
    {
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $payload = $decoded;
            }
        }

        if (! is_array($payload)) {
            return LeaveApplicationUpdateRequest::ACTION_TYPE_UPDATE;
        }

        $flagValues = [
            $payload['cancel_leave'] ?? null,
            $payload['request_cancel'] ?? null,
            $payload['is_cancel_request'] ?? null,
        ];
        foreach ($flagValues as $value) {
            if ($value === true || $value === 1 || $value === '1' || $value === 'true') {
                return LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL;
            }
        }
        $recallFlagValues = [
            $payload['recall_leave'] ?? null,
            $payload['request_recall'] ?? null,
            $payload['is_recall_request'] ?? null,
        ];
        foreach ($recallFlagValues as $value) {
            if ($value === true || $value === 1 || $value === '1' || $value === 'true') {
                return LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL;
            }
        }

        $actionType = $this->normalizeRequestedLeaveActionTypeToken(
            $payload['action_type']
            ?? $payload['request_type']
            ?? $payload['request_kind']
            ?? $payload['mode']
            ?? ''
        );

        return $actionType;
    }

    private function withRequestedLeaveActionType(array $payload, string $actionType): array
    {
        $normalizedActionType = $this->normalizeRequestedLeaveActionTypeToken($actionType);
        $requestKind = $normalizedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
            ? 'cancel'
            : ($normalizedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL ? 'recall' : 'update');

        return array_merge($payload, [
            'action_type' => $normalizedActionType,
            'request_kind' => $requestKind,
            'cancel_leave' => $normalizedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL,
            'recall_leave' => $normalizedActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL,
        ]);
    }

    private function resolvePendingApprovedUpdateActionType(LeaveApplication $app): string
    {
        $pendingUpdateMeta = $this->resolvePendingUpdateMeta($app);

        return $this->resolveUpdateRequestActionTypeFromPayload($pendingUpdateMeta['payload'] ?? null);
    }

    private function resolveLatestApprovedUpdateActionType(LeaveApplication $app): string
    {
        $latestUpdateMeta = $this->resolveLatestUpdateMeta($app);
        $latestStatus = strtoupper(trim((string) ($latestUpdateMeta['status'] ?? '')));
        $previousStatus = strtoupper(trim((string) ($latestUpdateMeta['previous_status'] ?? '')));

        if (
            $latestStatus !== LeaveApplicationUpdateRequest::STATUS_APPROVED
            || $previousStatus !== LeaveApplication::STATUS_APPROVED
        ) {
            return LeaveApplicationUpdateRequest::ACTION_TYPE_UPDATE;
        }

        return $this->resolveUpdateRequestActionTypeFromPayload($latestUpdateMeta['payload'] ?? null);
    }

    private function isPendingApprovedUpdateRequest(LeaveApplication $app): bool
    {
        if ($app->status !== LeaveApplication::STATUS_PENDING_HR) {
            return false;
        }

        return $this->hasPendingApprovedUpdateRequest($app);
    }

    private function isPendingReceive(LeaveApplication $app): bool
    {
        if ($app->status !== LeaveApplication::STATUS_PENDING_HR) {
            return false;
        }

        $cycleRequestedAt = $this->resolvePendingApprovedUpdateCycleRequestedAt($app);

        $receivedLog = $this->resolveLatestHrActionLogForCycle(
            $app,
            LeaveApplicationLog::ACTION_HR_RECEIVED,
            $cycleRequestedAt
        );

        return $receivedLog === null;
    }

    private function hrApprovePendingUpdateRequest(Request $request, LeaveApplication $app, HRAccount $hr): JsonResponse
    {
        $pendingUpdateMeta = $this->resolvePendingUpdateMeta($app);
        $payload = $pendingUpdateMeta['payload'] ?? null;
        $pendingUpdateRequest = $pendingUpdateMeta['request_record'] ?? null;

        if ($payload === null) {
            return response()->json([
                'message' => 'No pending update payload was found for this application.',
            ], 422);
        }
        $pendingActionType = $this->resolveUpdateRequestActionTypeFromPayload($payload);
        if ($pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL) {
            return $this->hrApprovePendingCancellationRequest(
                $request,
                $app,
                $hr,
                $pendingUpdateRequest,
                $pendingUpdateMeta
            );
        }
        if ($pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL) {
            return $this->hrApprovePendingRecallRequest(
                $request,
                $app,
                $hr,
                $pendingUpdateRequest,
                $pendingUpdateMeta
            );
        }

        $targetLeaveTypeId = $this->resolveCanonicalLeaveTypeId((int) ($payload['leave_type_id'] ?? 0))
            ?? (int) ($payload['leave_type_id'] ?? 0);
        $targetLeaveType = LeaveType::find($targetLeaveTypeId);
        if (! $targetLeaveType) {
            return response()->json([
                'message' => 'The requested leave type for this update no longer exists.',
            ], 422);
        }

        $targetIsMonetization = (bool) ($payload['is_monetization'] ?? $app->is_monetization);
        if ($targetIsMonetization !== (bool) $app->is_monetization) {
            return response()->json([
                'message' => 'This update request contains an unsupported application mode change.',
            ], 422);
        }
        $targetPayMode = $this->normalizePayMode($payload['pay_mode'] ?? null, $targetIsMonetization);

        $targetTotalDays = round((float) ($payload['total_days'] ?? 0), 2);
        if ($targetTotalDays <= 0) {
            return response()->json([
                'message' => 'Invalid total_days value in the pending update request.',
            ], 422);
        }

        $targetStartDate = $targetIsMonetization ? null : $this->trimNullableString($payload['start_date'] ?? null);
        $targetEndDate = $targetIsMonetization ? null : $this->trimNullableString($payload['end_date'] ?? null);
        $targetSelectedDates = $targetIsMonetization
            ? null
            : LeaveApplication::resolveSelectedDates(
                $targetStartDate,
                $targetEndDate,
                is_array($payload['selected_dates'] ?? null) ? $payload['selected_dates'] : null,
                $targetTotalDays
            );
        $targetSelectedDatePayStatus = $targetIsMonetization
            ? null
            : $this->compactSelectedDatePayStatusMap(
                $this->normalizeSelectedDatePayStatusMap($payload['selected_date_pay_status'] ?? null),
                $targetSelectedDates,
                $targetPayMode
            );
        $targetSelectedDateCoverageMetadata = $targetIsMonetization
            ? [
                'selectedDateCoverage' => null,
                'selectedDateHalfDayPortion' => null,
            ]
            : $this->synchronizeSelectedDateCoverageMetadata(
                $this->normalizeSelectedDateCoverageMap($payload['selected_date_coverage'] ?? null),
                $this->mergeSelectedDateHalfDayPortionMaps(
                    $this->normalizeSelectedDateHalfDayPortionMap($payload['selected_date_half_day_portion'] ?? null),
                    $this->normalizeSelectedDateHalfDayPortionMap($payload['selected_date_coverage'] ?? null)
                ),
                $targetSelectedDates
            );
        $targetSelectedDateCoverage = $targetSelectedDateCoverageMetadata['selectedDateCoverage'];
        $targetSelectedDateHalfDayPortion = $targetSelectedDateCoverageMetadata['selectedDateHalfDayPortion'];
        $existingRecallDateKeys = $this->resolveEffectiveStoredRecallDateKeys($app);
        $targetSelectedDateKeys = $this->normalizeRecallDateKeys(
            is_array($targetSelectedDates) ? $targetSelectedDates : []
        );
        $updatedRecallDateKeys = array_values(array_diff($existingRecallDateKeys, $targetSelectedDateKeys));
        sort($updatedRecallDateKeys);
        $updatedRecallEffectiveDate = $updatedRecallDateKeys !== []
            ? $updatedRecallDateKeys[0]
            : null;

        $targetAttachmentState = $this->resolveAttachmentStateFromPayload(
            is_array($payload) ? $payload : [],
            (bool) ($app->attachment_submitted ?? false),
            $this->trimNullableString($app->attachment_reference ?? null)
        );
        $policyResolution = $this->applyRegularLeavePolicy(
            $targetLeaveType,
            $targetTotalDays,
            is_array($targetSelectedDates) ? $targetSelectedDates : null,
            $targetSelectedDateCoverage,
            $targetSelectedDatePayStatus,
            $targetPayMode,
            $targetIsMonetization,
            (bool) ($targetAttachmentState['attachment_submitted'] ?? false),
            $targetAttachmentState['attachment_reference'] ?? null,
            true,
            $app->created_at ?? $pendingUpdateRequest?->created_at ?? now(),
            $targetStartDate,
            $targetEndDate,
            (string) ($app->employee_control_no ?? ''),
            true,
            $this->trimNullableString($payload['details_of_leave'] ?? $payload['detailsOfLeave'] ?? null)
        );
        if ($policyResolution instanceof JsonResponse) {
            return $policyResolution;
        }

        $targetPayMode = $policyResolution['pay_mode'];
        $targetSelectedDatePayStatus = $policyResolution['selected_date_pay_status'];
        $targetDeductibleDays = (float) ($policyResolution['deductible_days'] ?? 0);
        $targetCtoDeductedHours = (float) ($policyResolution['cto_deducted_hours'] ?? 0);
        $targetAttachmentRequired = (bool) ($policyResolution['attachment_required'] ?? false);
        $targetAttachmentSubmitted = (bool) ($policyResolution['attachment_submitted'] ?? false);
        $targetAttachmentReference = $policyResolution['attachment_reference'] ?? null;

        if (! $targetIsMonetization && ($targetStartDate === null || $targetEndDate === null)) {
            return response()->json([
                'message' => 'Pending update request is missing start_date or end_date.',
            ], 422);
        }

        if (! $targetIsMonetization) {
            $duplicateDateValidation = $this->validateNoDuplicateLeaveDates(
                (string) ($app->employee_control_no ?? ''),
                (string) $targetStartDate,
                (string) $targetEndDate,
                is_array($targetSelectedDates) ? $targetSelectedDates : null,
                $targetTotalDays,
                (int) $app->id,
                is_array($targetSelectedDateCoverage) ? $targetSelectedDateCoverage : null,
                is_array($targetSelectedDateHalfDayPortion) ? $targetSelectedDateHalfDayPortion : null
            );
            if ($duplicateDateValidation instanceof JsonResponse) {
                return $duplicateDateValidation;
            }
        }

        if ($targetLeaveType->max_days && $targetTotalDays > (float) $targetLeaveType->max_days) {
            return response()->json([
                'message' => "This leave type is limited to {$targetLeaveType->max_days} days per application.",
                'errors' => [
                    'total_days' => ["Maximum of {$targetLeaveType->max_days} days allowed for {$targetLeaveType->name}."],
                ],
            ], 422);
        }

        $applicationEmployee = $this->resolveApplicationEmployee($app);
        if ($applicationEmployee) {
            $currentLeaveTypeId = $this->resolveCanonicalLeaveTypeId((int) ($app->leave_type_id ?? 0))
                ?? (int) ($app->leave_type_id ?? 0);
            $skipEventBasedReuseRule = $currentLeaveTypeId > 0 && $currentLeaveTypeId === $targetLeaveTypeId;
            $leaveTypeRestriction = $this->assertEmployeeCanApplyForLeaveType(
                $applicationEmployee,
                $targetLeaveType,
                $skipEventBasedReuseRule
            );
            if ($leaveTypeRestriction instanceof JsonResponse) {
                return $leaveTypeRestriction;
            }
        }

        $sourceLeaveType = LeaveType::find((int) $app->leave_type_id);
        $sourceDeductibleDays = $this->resolveApplicationDeductibleDays($app);
        $sourceDeductsBalance = $this->applicationDeductsEmployeeBalance(
            (bool) $app->is_monetization,
            $sourceLeaveType,
            $app->pay_mode
        );
        $targetDeductsBalance = $this->applicationDeductsEmployeeBalance(
            $targetIsMonetization,
            $targetLeaveType,
            $targetPayMode
        );

        if ($targetIsMonetization) {
            $monetizationPolicyRestriction = $this->validateMonetizationPolicyRules($targetLeaveType, $targetTotalDays);
            if ($monetizationPolicyRestriction instanceof JsonResponse) {
                return $monetizationPolicyRestriction;
            }

            $effectiveMonetizationBalance = $this->resolveMonetizationApprovalAvailableBalance(
                $app,
                $targetLeaveTypeId,
                $sourceLeaveType,
                $sourceDeductibleDays,
                $sourceDeductsBalance
            );
            $monetizationBalanceRestriction = $this->validateMonetizationBalanceRules(
                $effectiveMonetizationBalance,
                $targetTotalDays
            );
            if ($monetizationBalanceRestriction instanceof JsonResponse) {
                return $monetizationBalanceRestriction;
            }
        }

        $forcedLeaveTypeId = $this->resolveForcedLeaveTypeId();
        $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
        $targetShouldDeductForcedLeave = $this->shouldLeaveTypeDeductForcedLeave(
            $targetLeaveType,
            $targetLeaveTypeId,
            $targetIsMonetization,
            $forcedLeaveTypeId
        );
        $targetShouldDeductVacationLeave = $this->shouldLeaveTypeDeductVacationLeave(
            $targetLeaveType,
            $targetLeaveTypeId,
            $targetIsMonetization,
            $forcedLeaveTypeId,
            $vacationLeaveTypeId
        );
        $targetIsCtoDeduction = $this->isCtoLeaveType($targetLeaveType, $targetLeaveTypeId);

        if ($app->employee_control_no) {
            $this->syncEmployeeCtoBalance((string) $app->employee_control_no);
        }

        $balanceConflictError = 'HR_UPDATE_BALANCE_CONFLICT';
        $linkedForcedLeaveDeductedDays = 0.0;
        $linkedVacationLeaveDeductedDays = 0.0;
        $linkedSickLeaveDeductedDays = 0.0;

        try {
            DB::transaction(function () use (
                $app,
                $hr,
                $request,
                $pendingUpdateRequest,
                $payload,
                $targetLeaveTypeId,
                $targetStartDate,
                $targetEndDate,
                $targetSelectedDates,
                $targetSelectedDatePayStatus,
                $targetSelectedDateCoverage,
                $targetSelectedDateHalfDayPortion,
                $targetTotalDays,
                $targetDeductibleDays,
                $targetCtoDeductedHours,
                $targetIsMonetization,
                $targetPayMode,
                $targetAttachmentRequired,
                $targetAttachmentSubmitted,
                $targetAttachmentReference,
                $sourceLeaveType,
                $sourceDeductibleDays,
                $sourceDeductsBalance,
                $targetDeductsBalance,
                $forcedLeaveTypeId,
                $vacationLeaveTypeId,
                $targetShouldDeductForcedLeave,
                $targetShouldDeductVacationLeave,
                $targetIsCtoDeduction,
                $balanceConflictError,
                $updatedRecallDateKeys,
                $updatedRecallEffectiveDate,
                &$linkedForcedLeaveDeductedDays,
                &$linkedVacationLeaveDeductedDays,
                &$linkedSickLeaveDeductedDays
            ): void {
                if ($sourceDeductsBalance && $sourceDeductibleDays > 0.0) {
                    $this->refundApplicationTrackedDeductions(
                        $app,
                        $sourceLeaveType,
                        $sourceDeductibleDays,
                        $balanceConflictError
                    );
                }
                $this->futureYearLeaveService()->cancelPendingDeferredDeductions((int) $app->id);

                if ($targetDeductsBalance && $targetDeductibleDays > 0.0) {
                    $updFutureService = $this->futureYearLeaveService();
                    $updOwnerControlNo = $this->resolveApplicationBalanceOwnerControlNo($app);
                    $updLeaveType = LeaveType::find($targetLeaveTypeId);
                    $updImmediateDays = $targetDeductibleDays;
                    $updFutureDaysByYear = [];
                    if ($updOwnerControlNo !== null && $updFutureService->isResettableYearly($updLeaveType)) {
                        $updActiveYear = $updFutureService->resolveActiveBalanceYear(
                            $updOwnerControlNo,
                            $this->resolveCanonicalLeaveTypeId($targetLeaveTypeId) ?? $targetLeaveTypeId
                        );
                        $updSplit = $updFutureService->splitDeductibleDaysByYear(
                            $targetSelectedDates,
                            is_array($targetSelectedDateCoverage) ? $targetSelectedDateCoverage : null,
                            is_array($targetSelectedDatePayStatus) ? $targetSelectedDatePayStatus : null,
                            $targetDeductibleDays,
                            $targetStartDate,
                            $updActiveYear
                        );
                        $updImmediateDays = (float) ($updSplit['current_year_days'] ?? $targetDeductibleDays);
                        $updFutureDaysByYear = is_array($updSplit['future_days_by_year'] ?? null)
                            ? $updSplit['future_days_by_year']
                            : [];
                    }

                    if ($updImmediateDays > 0.0) {
                        $linkedDeductions = $this->deductApplicationTrackedBalances(
                            $app,
                            $targetLeaveTypeId,
                            $updImmediateDays,
                            $targetTotalDays,
                            $targetIsCtoDeduction,
                            $targetShouldDeductForcedLeave,
                            $forcedLeaveTypeId,
                            $targetShouldDeductVacationLeave,
                            $vacationLeaveTypeId,
                            (bool) ($payload['allow_sl_vl_cross_deduction'] ?? $app->allow_sl_vl_cross_deduction ?? false),
                            $this->resolveSickLeaveTypeId(),
                            $balanceConflictError
                        );
                        $linkedForcedLeaveDeductedDays = (float) ($linkedDeductions['linked_forced_leave_deducted_days'] ?? 0.0);
                        $linkedVacationLeaveDeductedDays = (float) ($linkedDeductions['linked_vacation_leave_deducted_days'] ?? 0.0);
                        $linkedSickLeaveDeductedDays = (float) ($linkedDeductions['linked_sick_leave_deducted_days'] ?? 0.0);
                    }

                    if ($updFutureDaysByYear !== [] && $updOwnerControlNo !== null) {
                        $updCanonicalTypeId = $this->resolveCanonicalLeaveTypeId($targetLeaveTypeId) ?? $targetLeaveTypeId;
                        $updIsForced = $forcedLeaveTypeId !== null && $updCanonicalTypeId === $forcedLeaveTypeId;
                        $updFutureService->recordPendingDeferredDeductions(
                            $app,
                            $updOwnerControlNo,
                            $updCanonicalTypeId,
                            $updFutureDaysByYear,
                            $updIsForced,
                            $vacationLeaveTypeId
                        );
                    }
                }

                $app->update([
                    'leave_type_id' => $targetLeaveTypeId,
                    'start_date' => $targetIsMonetization ? null : $targetStartDate,
                    'end_date' => $targetIsMonetization ? null : $targetEndDate,
                    'total_days' => $targetTotalDays,
                    'deductible_days' => $targetDeductibleDays,
                    'cto_deducted_hours' => $this->hasLeaveApplicationCtoHoursColumn() && $targetIsCtoDeduction && $targetCtoDeductedHours > 0 ? $targetCtoDeductedHours : null,
                    'reason' => $this->trimNullableString($payload['reason'] ?? null),
                    'details_of_leave' => $this->trimNullableString($payload['details_of_leave'] ?? null),
                    'selected_dates' => $targetIsMonetization ? null : $targetSelectedDates,
                    'selected_date_pay_status' => $targetIsMonetization ? null : $targetSelectedDatePayStatus,
                    'selected_date_coverage' => $targetIsMonetization ? null : $targetSelectedDateCoverage,
                    'selected_date_half_day_portion' => $targetIsMonetization ? null : $targetSelectedDateHalfDayPortion,
                    'commutation' => (string) ($payload['commutation'] ?? 'Not Requested'),
                    'pay_mode' => $targetPayMode,
                    'allow_sl_vl_cross_deduction' => (bool) ($payload['allow_sl_vl_cross_deduction'] ?? $app->allow_sl_vl_cross_deduction ?? false),
                    'linked_forced_leave_deducted_days' => $linkedForcedLeaveDeductedDays,
                    'linked_vacation_leave_deducted_days' => $linkedVacationLeaveDeductedDays,
                    'linked_sick_leave_deducted_days' => $linkedSickLeaveDeductedDays,
                    'attachment_required' => $targetAttachmentRequired,
                    'attachment_submitted' => $targetAttachmentSubmitted,
                    'attachment_reference' => $targetAttachmentReference,
                    'is_monetization' => $targetIsMonetization,
                    'status' => LeaveApplication::STATUS_APPROVED,
                    'hr_id' => $hr->id,
                    'hr_approved_at' => $app->hr_approved_at ?? now(),
                    'recall_effective_date' => $updatedRecallEffectiveDate,
                    'recall_selected_dates' => $updatedRecallDateKeys !== [] ? $updatedRecallDateKeys : null,
                    'remarks' => $request->input('remarks'),
                ]);

                if ($app->employee_control_no) {
                    $this->syncEmployeeCtoBalance((string) $app->employee_control_no, true);
                }
                $this->lockCertificationLeaveCreditsSnapshot($app);

                if ($pendingUpdateRequest instanceof LeaveApplicationUpdateRequest) {
                    $pendingUpdateRequest->update([
                        'status' => LeaveApplicationUpdateRequest::STATUS_APPROVED,
                        'reviewed_by_hr_id' => $hr->id,
                        'reviewed_at' => now(),
                        'review_remarks' => $request->input('remarks'),
                    ]);
                }

                LeaveApplicationLog::create([
                    'leave_application_id' => $app->id,
                    'action' => LeaveApplicationLog::ACTION_HR_APPROVED,
                    'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                    'performed_by_id' => $hr->id,
                    'remarks' => $request->input('remarks') ?: 'Approved leave update request and applied changes.',
                    'created_at' => now(),
                ]);
            });
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() !== $balanceConflictError) {
                throw $exception;
            }

            return response()->json([
                'message' => 'Insufficient leave balance to apply this approved update request.',
            ], 422);
        }

        $app = $app->fresh(['leaveType', 'applicantAdmin']);
        $this->smsGatewayService()->sendLeaveApprovedMessage($app);

        return response()->json([
            'message' => 'Leave update request approved by HR and changes were applied.',
            'application' => $this->formatApplication($app),
        ]);
    }

    private function hrApprovePendingRecallRequest(
        Request $request,
        LeaveApplication $app,
        HRAccount $hr,
        mixed $pendingUpdateRequest = null,
        array $pendingUpdateMeta = []
    ): JsonResponse {
        $payload = is_array($pendingUpdateMeta['payload'] ?? null)
            ? $pendingUpdateMeta['payload']
            : [];
        $recallReason = trim((string) (
            $pendingUpdateMeta['reason']
            ?? $payload['recall_reason']
            ?? $payload['reason']
            ?? $request->input('remarks')
            ?? ''
        ));
        $recallSelectedDates = is_array($payload['recall_selected_dates'] ?? null)
            ? $payload['recall_selected_dates']
            : (is_array($payload['selected_dates'] ?? null) ? $payload['selected_dates'] : []);

        return $this->executeHrRecall(
            $app,
            $hr,
            $recallReason,
            $recallSelectedDates,
            $pendingUpdateRequest instanceof LeaveApplicationUpdateRequest ? $pendingUpdateRequest : null,
            $request->input('remarks')
        );
    }

    private function hrApprovePendingCancellationRequest(
        Request $request,
        LeaveApplication $app,
        HRAccount $hr,
        mixed $pendingUpdateRequest = null,
        array $pendingUpdateMeta = []
    ): JsonResponse {
        $sourceLeaveType = LeaveType::find((int) $app->leave_type_id);
        $sourceDeductibleDays = $this->resolveApplicationDeductibleDays($app);
        $sourceDeductsBalance = $this->applicationDeductsEmployeeBalance(
            (bool) $app->is_monetization,
            $sourceLeaveType,
            $app->pay_mode
        );
        $cancelReason = trim((string) (
            $pendingUpdateMeta['reason']
            ?? $request->input('remarks')
            ?? ''
        ));
        $cancelRemarks = $cancelReason !== ''
            ? "Cancelled via approved leave cancellation request: {$cancelReason}"
            : 'Cancelled via approved leave cancellation request.';
        $balanceConflictError = 'HR_CANCEL_REQUEST_BALANCE_CONFLICT';

        if ($app->employee_control_no) {
            $this->syncEmployeeCtoBalance((string) $app->employee_control_no);
        }

        try {
            DB::transaction(function () use (
                $app,
                $hr,
                $request,
                $pendingUpdateRequest,
                $sourceLeaveType,
                $sourceDeductibleDays,
                $sourceDeductsBalance,
                $cancelRemarks,
                $balanceConflictError
            ): void {
                if ($sourceDeductsBalance && $sourceDeductibleDays > 0.0) {
                    $this->refundApplicationTrackedDeductions(
                        $app,
                        $sourceLeaveType,
                        $sourceDeductibleDays,
                        $balanceConflictError
                    );
                }
                $this->futureYearLeaveService()->cancelPendingDeferredDeductions((int) $app->id);

                $app->update([
                    'status' => LeaveApplication::STATUS_CANCELLED,
                    'hr_id' => $hr->id,
                    'hr_approved_at' => now(),
                    'remarks' => $cancelRemarks,
                    'deductible_days' => 0,
                ]);

                if ($app->employee_control_no) {
                    $this->syncEmployeeCtoBalance((string) $app->employee_control_no, true);
                }

                if ($pendingUpdateRequest instanceof LeaveApplicationUpdateRequest) {
                    $pendingUpdateRequest->update([
                        'status' => LeaveApplicationUpdateRequest::STATUS_APPROVED,
                        'reviewed_by_hr_id' => $hr->id,
                        'reviewed_at' => now(),
                        'review_remarks' => $request->input('remarks'),
                    ]);
                }

                $hrLogRemarks = $this->trimNullableString($request->input('remarks'));
                $hrLogRemarks = $hrLogRemarks !== null
                    ? "Cancelled via approved leave cancellation request: {$hrLogRemarks}"
                    : $cancelRemarks;

                LeaveApplicationLog::create([
                    'leave_application_id' => $app->id,
                    'action' => LeaveApplicationLog::ACTION_HR_APPROVED,
                    'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                    'performed_by_id' => $hr->id,
                    'remarks' => $hrLogRemarks,
                    'created_at' => now(),
                ]);
            });
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() !== $balanceConflictError) {
                throw $exception;
            }

            return response()->json([
                'message' => 'Unable to apply this leave cancellation request due to leave balance mismatch. Please refresh and try again.',
            ], 409);
        }

        $app = $app->fresh(['leaveType', 'applicantAdmin']);

        return response()->json([
            'message' => 'Leave cancellation request approved by HR. Application has been cancelled.',
            'application' => $this->formatApplication($app),
        ]);
    }

    private function hrRejectPendingUpdateRequest(Request $request, LeaveApplication $app, HRAccount $hr): JsonResponse
    {
        $pendingUpdateMeta = $this->resolvePendingUpdateMeta($app);
        $pendingUpdateRequest = $pendingUpdateMeta['request_record'] ?? null;
        $pendingActionType = $this->resolveUpdateRequestActionTypeFromPayload($pendingUpdateMeta['payload'] ?? null);

        $previousStatus = strtoupper(trim((string) ($pendingUpdateMeta['previous_status'] ?? '')));
        if ($previousStatus !== LeaveApplication::STATUS_APPROVED) {
            $previousStatus = LeaveApplication::STATUS_APPROVED;
        }

        DB::transaction(function () use (
            $app,
            $request,
            $hr,
            $previousStatus,
            $pendingUpdateRequest,
            $pendingActionType
        ): void {
            $app->update([
                'status' => $previousStatus,
                'remarks' => $request->input('remarks'),
            ]);

            if ($pendingUpdateRequest instanceof LeaveApplicationUpdateRequest) {
                $pendingUpdateRequest->update([
                    'status' => LeaveApplicationUpdateRequest::STATUS_REJECTED,
                    'reviewed_by_hr_id' => $hr->id,
                    'reviewed_at' => now(),
                    'review_remarks' => $request->input('remarks'),
                ]);
            }

            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_HR_REJECTED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_HR,
                'performed_by_id' => $hr->id,
                'remarks' => $request->input('remarks') ?: (
                    $pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                        ? 'Rejected leave cancellation request.'
                        : (
                            $pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                                ? 'Rejected leave recall request.'
                                : 'Rejected leave update request.'
                        )
                ),
                'created_at' => now(),
            ]);
        });

        $app = $app->fresh(['leaveType', 'applicantAdmin']);

        return response()->json([
            'message' => $pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                ? 'Leave cancellation request rejected by HR. Original approved application remains unchanged.'
                : (
                    $pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                        ? 'Leave recall request rejected by HR. Original approved application remains unchanged.'
                        : 'Leave update request rejected by HR. Original approved application remains unchanged.'
                ),
            'application' => $this->formatApplication($app),
        ]);
    }

    private function adminRejectPendingUpdateRequest(
        Request $request,
        LeaveApplication $app,
        DepartmentAdmin $admin
    ): JsonResponse {
        $pendingUpdateMeta = $this->resolvePendingUpdateMeta($app);
        $pendingUpdateRequest = $pendingUpdateMeta['request_record'] ?? null;
        $pendingActionType = $this->resolveUpdateRequestActionTypeFromPayload($pendingUpdateMeta['payload'] ?? null);

        $previousStatus = strtoupper(trim((string) ($pendingUpdateMeta['previous_status'] ?? '')));
        if ($previousStatus !== LeaveApplication::STATUS_APPROVED) {
            $previousStatus = LeaveApplication::STATUS_APPROVED;
        }

        DB::transaction(function () use (
            $app,
            $request,
            $admin,
            $previousStatus,
            $pendingUpdateRequest,
            $pendingActionType
        ): void {
            $remarksInput = $request->input('remarks');
            $cleanedRemarks = $remarksInput ?: $this->cleanRequestLinesFromRemarks($app->remarks);

            $app->update([
                'status' => $previousStatus,
                'admin_id' => $admin->id,
                'remarks' => $cleanedRemarks,
            ]);

            if ($pendingUpdateRequest instanceof LeaveApplicationUpdateRequest) {
                $pendingUpdateRequest->update([
                    'status' => LeaveApplicationUpdateRequest::STATUS_REJECTED,
                    'reviewed_at' => now(),
                    'review_remarks' => $request->input('remarks'),
                ]);
            }

            LeaveApplicationLog::create([
                'leave_application_id' => $app->id,
                'action' => LeaveApplicationLog::ACTION_ADMIN_REJECTED,
                'performed_by_type' => LeaveApplicationLog::PERFORMER_ADMIN,
                'performed_by_id' => $admin->id,
                'remarks' => $request->input('remarks') ?: (
                    $pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                        ? 'Rejected leave cancellation request.'
                        : (
                            $pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                                ? 'Rejected leave recall request.'
                                : 'Rejected leave update request.'
                        )
                ),
                'created_at' => now(),
            ]);
        });

        $app = $app->fresh(['leaveType', 'applicantAdmin']);

        return response()->json([
            'message' => $pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL
                ? 'Leave cancellation request rejected by admin. Original approved application remains unchanged.'
                : (
                    $pendingActionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL
                        ? 'Leave recall request rejected by admin. Original approved application remains unchanged.'
                        : 'Leave update request rejected by admin. Original approved application remains unchanged.'
                ),
            'application' => $this->formatApplication($app),
        ]);
    }

    private function cleanRequestLinesFromRemarks(?string $remarks): ?string
    {
        if ($remarks === null || trim($remarks) === '') {
            return null;
        }

        $lines = explode("\n", $remarks);
        $filtered = array_filter($lines, static function (string $line): bool {
            $trimmed = trim($line);
            if ($trimmed === '') {
                return false;
            }
            if (preg_match('/^(?:Cancellation|Edit|Update|Recall)\s+request\s+submitted\b/i', $trimmed)) {
                return false;
            }

            return true;
        });

        $result = implode("\n", array_map('trim', $filtered));

        return $result !== '' ? $result : null;
    }

    private function getPendingApprovedUpdateRequestRecord(LeaveApplication $app): ?LeaveApplicationUpdateRequest
    {
        if (! $app->id) {
            return null;
        }

        if ($app->relationLoaded('updateRequests')) {
            $record = $app->updateRequests
                ->filter(fn ($item) => $item instanceof LeaveApplicationUpdateRequest)
                ->sortByDesc(fn (LeaveApplicationUpdateRequest $item) => (int) $item->id)
                ->first(function (LeaveApplicationUpdateRequest $item): bool {
                    return strtoupper(trim((string) $item->status)) === LeaveApplicationUpdateRequest::STATUS_PENDING
                        && ! $this->isHrApplicationEditRequestRecord($item);
                });

            return $record instanceof LeaveApplicationUpdateRequest ? $record : null;
        }

        $record = LeaveApplicationUpdateRequest::query()
            ->where('leave_application_id', (int) $app->id)
            ->where('status', LeaveApplicationUpdateRequest::STATUS_PENDING)
            ->latest('id')
            ->get()
            ->first(fn (LeaveApplicationUpdateRequest $item): bool => ! $this->isHrApplicationEditRequestRecord($item));

        return $record instanceof LeaveApplicationUpdateRequest ? $record : null;
    }

    private function resolvePendingApprovedUpdateCycleRequestedAt(LeaveApplication $app): ?\DateTimeInterface
    {
        $pendingUpdateMeta = $this->resolvePendingUpdateMeta($app);
        $requestedAt = $pendingUpdateMeta['requested_at'] ?? null;

        return $requestedAt instanceof \DateTimeInterface ? $requestedAt : null;
    }

    private function resolveLatestApprovedUpdateCycleRequestedAt(LeaveApplication $app): ?\DateTimeInterface
    {
        $latestUpdateMeta = $this->resolveLatestUpdateMeta($app);
        $latestStatus = strtoupper(trim((string) ($latestUpdateMeta['status'] ?? '')));
        $requestedAt = $latestUpdateMeta['requested_at'] ?? null;

        if (
            $latestStatus !== LeaveApplicationUpdateRequest::STATUS_APPROVED
            || ! $requestedAt instanceof \DateTimeInterface
        ) {
            return null;
        }

        return $requestedAt;
    }

    private function resolveCurrentHrDocumentCycleRequestedAt(LeaveApplication $app): ?\DateTimeInterface
    {
        if ($this->isPendingApprovedUpdateRequest($app)) {
            return $this->resolvePendingApprovedUpdateCycleRequestedAt($app);
        }

        return $this->resolveLatestApprovedUpdateCycleRequestedAt($app);
    }

    private function resolveLatestHrActionLogForCycle(
        LeaveApplication $app,
        string $action,
        ?\DateTimeInterface $cycleRequestedAt = null
    ): ?LeaveApplicationLog {
        $logs = $app->relationLoaded('logs')
            ? $app->logs
            : $app->logs()->get();

        if (! $logs instanceof Collection || $logs->isEmpty()) {
            return null;
        }

        $cycleRequestedTimestamp = $cycleRequestedAt?->getTimestamp();
        $log = $logs
            ->filter(function (mixed $entry) use ($action, $cycleRequestedTimestamp): bool {
                if (! $entry instanceof LeaveApplicationLog) {
                    return false;
                }

                if (
                    $entry->action !== $action
                    || strtoupper((string) $entry->performed_by_type) !== LeaveApplicationLog::PERFORMER_HR
                ) {
                    return false;
                }

                if ($cycleRequestedTimestamp === null) {
                    return true;
                }

                $entryTimestamp = $entry->created_at?->getTimestamp();
                if ($entryTimestamp === null) {
                    return false;
                }

                return $entryTimestamp >= $cycleRequestedTimestamp;
            })
            ->sortByDesc(fn (LeaveApplicationLog $entry) => $entry->created_at?->getTimestamp() ?? PHP_INT_MIN)
            ->first();

        return $log instanceof LeaveApplicationLog ? $log : null;
    }

    private function resolvePendingUpdateMeta(LeaveApplication $app): array
    {
        $pendingRequest = $this->getPendingApprovedUpdateRequestRecord($app);
        if ($pendingRequest instanceof LeaveApplicationUpdateRequest) {
            return [
                'payload' => $this->normalizePendingUpdatePayload($pendingRequest->requested_payload),
                'action_type' => $this->resolveUpdateRequestActionTypeFromPayload($pendingRequest->requested_payload),
                'reason' => $this->trimNullableString($pendingRequest->requested_reason),
                'previous_status' => strtoupper(trim((string) ($pendingRequest->previous_status ?? ''))),
                'requested_by' => $this->trimNullableString($pendingRequest->requested_by_control_no),
                'requested_at' => $pendingRequest->requested_at,
                'request_record' => $pendingRequest,
            ];
        }

        return [
            'payload' => null,
            'action_type' => null,
            'reason' => null,
            'previous_status' => null,
            'requested_by' => null,
            'requested_at' => null,
            'request_record' => null,
        ];
    }

    private function getLatestUpdateRequestRecord(LeaveApplication $app): ?LeaveApplicationUpdateRequest
    {
        if (! $app->id) {
            return null;
        }

        if ($app->relationLoaded('updateRequests')) {
            $record = $app->updateRequests
                ->filter(fn ($item) => $item instanceof LeaveApplicationUpdateRequest)
                ->sortByDesc(fn (LeaveApplicationUpdateRequest $item) => (int) $item->id)
                ->first(function (LeaveApplicationUpdateRequest $item): bool {
                    return ! $this->isHrApplicationEditRequestRecord($item);
                });

            return $record instanceof LeaveApplicationUpdateRequest ? $record : null;
        }

        $record = LeaveApplicationUpdateRequest::query()
            ->where('leave_application_id', (int) $app->id)
            ->latest('id')
            ->get()
            ->first(fn (LeaveApplicationUpdateRequest $item): bool => ! $this->isHrApplicationEditRequestRecord($item));

        return $record instanceof LeaveApplicationUpdateRequest ? $record : null;
    }

    private function resolveLatestUpdateMeta(LeaveApplication $app): array
    {
        $latestRequest = $this->getLatestUpdateRequestRecord($app);
        if ($latestRequest instanceof LeaveApplicationUpdateRequest) {
            return [
                'status' => strtoupper(trim((string) ($latestRequest->status ?? ''))),
                'payload' => $this->normalizePendingUpdatePayload($latestRequest->requested_payload),
                'action_type' => $this->resolveUpdateRequestActionTypeFromPayload($latestRequest->requested_payload),
                'reason' => $this->trimNullableString($latestRequest->requested_reason),
                'previous_status' => strtoupper(trim((string) ($latestRequest->previous_status ?? ''))),
                'requested_by' => $this->trimNullableString($latestRequest->requested_by_control_no),
                'requested_at' => $latestRequest->requested_at,
                'reviewed_at' => $latestRequest->reviewed_at,
                'review_remarks' => $this->trimNullableString($latestRequest->review_remarks),
            ];
        }

        return [
            'status' => null,
            'payload' => null,
            'action_type' => null,
            'reason' => null,
            'previous_status' => null,
            'requested_by' => null,
            'requested_at' => null,
            'reviewed_at' => null,
            'review_remarks' => null,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function formatApplicationUpdateRequests(LeaveApplication $app): array
    {
        $updateRequests = null;

        if ($app->relationLoaded('updateRequests')) {
            $updateRequests = $app->updateRequests;
        } elseif ($app->id) {
            $updateRequests = LeaveApplicationUpdateRequest::query()
                ->where('leave_application_id', (int) $app->id)
                ->latest('id')
                ->get();
        }

        if (! $updateRequests) {
            return [];
        }

        return $updateRequests
            ->filter(fn ($req) => $req instanceof LeaveApplicationUpdateRequest)
            ->sortByDesc(fn (LeaveApplicationUpdateRequest $req) => (int) $req->id)
            ->map(fn (LeaveApplicationUpdateRequest $r): array => [
                'id' => (int) $r->id,
                'status' => strtoupper(trim((string) $r->status)),
                'action_type' => $this->resolveUpdateRequestActionTypeFromPayload($r->requested_payload),
                'payload' => $this->normalizePendingUpdatePayload($r->requested_payload),
                'reason' => $this->trimNullableString($r->requested_reason),
                'previous_status' => strtoupper(trim((string) ($r->previous_status ?? ''))),
                'requested_by' => $this->trimNullableString($r->requested_by_control_no),
                'requested_at' => $r->requested_at?->toIso8601String(),
                'reviewed_at' => $r->reviewed_at?->toIso8601String(),
                'review_remarks' => $this->trimNullableString($r->review_remarks),
            ])
            ->values()
            ->all();
    }

    private function normalizePendingUpdatePayload(mixed $payload): ?array
    {
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $payload = $decoded;
            }
        }

        if (! is_array($payload) || $payload === []) {
            return null;
        }
        $actionType = $this->resolveUpdateRequestActionTypeFromPayload($payload);

        if ($actionType === LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL) {
            $leaveTypeId = $this->resolveCanonicalLeaveTypeId((int) ($payload['leave_type_id'] ?? 0))
                ?? (int) ($payload['leave_type_id'] ?? 0);
            $leaveTypeName = $this->trimNullableString($payload['leave_type_name'] ?? null);
            $recallReason = $this->trimNullableString(
                $payload['recall_reason']
                ?? $payload['reason']
                ?? $payload['reason_purpose']
                ?? $payload['remarks']
                ?? null
            );
            $selectedDates = is_array($payload['selected_dates'] ?? null)
                ? LeaveApplication::resolveDateSet(null, null, $payload['selected_dates'], null)
                : null;
            $recallSelectedDates = $this->normalizeRecallDateKeys(
                is_array($payload['recall_selected_dates'] ?? null)
                    ? $payload['recall_selected_dates']
                    : (is_array($selectedDates) ? $selectedDates : [])
            );
            $totalDays = round((float) (
                $payload['total_days']
                ?? ($recallSelectedDates !== [] ? count($recallSelectedDates) : 0)
            ), 2);

            return [
                'action_type' => LeaveApplicationUpdateRequest::ACTION_TYPE_RECALL,
                'request_kind' => 'recall',
                'cancel_leave' => false,
                'recall_leave' => true,
                'leave_type_id' => $leaveTypeId > 0 ? $leaveTypeId : null,
                'leave_type_name' => $leaveTypeName,
                'start_date' => $this->trimNullableString($payload['start_date'] ?? null),
                'end_date' => $this->trimNullableString($payload['end_date'] ?? null),
                'selected_dates' => $selectedDates,
                'recall_selected_dates' => $recallSelectedDates,
                'total_days' => $totalDays,
                'deductible_days' => round((float) ($payload['deductible_days'] ?? $totalDays), 3),
                'reason' => $recallReason,
                'recall_reason' => $recallReason,
                'details_of_leave' => $this->trimNullableString(
                    $payload['details_of_leave'] ?? $payload['detailsOfLeave'] ?? null
                ),
                'commutation' => $this->trimNullableString($payload['commutation'] ?? null) ?? 'Not Requested',
                'pay_mode' => $this->normalizePayMode(
                    $payload['pay_mode'] ?? null,
                    (bool) ($payload['is_monetization'] ?? false)
                ),
                'is_monetization' => (bool) ($payload['is_monetization'] ?? false),
            ];
        }

        if ($actionType === LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL) {
            $isMonetization = (bool) ($payload['is_monetization'] ?? false);
            $payMode = $this->normalizePayMode($payload['pay_mode'] ?? null, $isMonetization);
            $selectedDatesInput = is_array($payload['selected_dates'] ?? null)
                ? LeaveApplication::resolveDateSet(null, null, $payload['selected_dates'], null)
                : null;
            $startDate = $isMonetization ? null : $this->trimNullableString($payload['start_date'] ?? null);
            $endDate = $isMonetization ? null : $this->trimNullableString($payload['end_date'] ?? null);
            $totalDays = round((float) ($payload['total_days'] ?? 0), 2);
            $selectedDates = $isMonetization
                ? null
                : LeaveApplication::resolveSelectedDates(
                    $startDate,
                    $endDate,
                    is_array($selectedDatesInput) ? $selectedDatesInput : null,
                    $totalDays > 0 ? $totalDays : null
                );
            if (! $isMonetization && $totalDays <= 0 && is_array($selectedDates) && $selectedDates !== []) {
                $totalDays = (float) count($selectedDates);
            }
            $leaveTypeId = $this->resolveCanonicalLeaveTypeId((int) ($payload['leave_type_id'] ?? 0))
                ?? (int) ($payload['leave_type_id'] ?? 0);
            $leaveTypeName = $this->trimNullableString($payload['leave_type_name'] ?? null);
            $cancelReason = $this->trimNullableString(
                $payload['cancel_reason']
                ?? $payload['cancellation_reason']
                ?? $payload['reason']
                ?? $payload['reason_purpose']
                ?? $payload['remarks']
                ?? null
            );
            $withoutPay = $payMode === LeaveApplication::PAY_MODE_WITHOUT_PAY;

            return [
                'action_type' => LeaveApplicationUpdateRequest::ACTION_TYPE_CANCEL,
                'request_kind' => 'cancel',
                'cancel_leave' => true,
                'leave_type_id' => $leaveTypeId > 0 ? $leaveTypeId : null,
                'leave_type_name' => $leaveTypeName,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'selected_dates' => $selectedDates,
                'selected_date_half_day_portion' => $this->mergeSelectedDateHalfDayPortionMaps(
                    $this->normalizeSelectedDateHalfDayPortionMap($payload['selected_date_half_day_portion'] ?? null),
                    $this->normalizeSelectedDateHalfDayPortionMap($payload['selected_date_coverage'] ?? null)
                ),
                'total_days' => $totalDays,
                'deductible_days' => round((float) ($payload['deductible_days'] ?? $totalDays), 3),
                'reason' => $cancelReason,
                'details_of_leave' => $this->trimNullableString($payload['details_of_leave'] ?? $payload['detailsOfLeave'] ?? null),
                'cancel_reason' => $cancelReason,
                'pay_mode' => $payMode,
                'pay_status' => $withoutPay ? 'Without Pay' : 'With Pay',
                'without_pay' => $withoutPay,
                'with_pay' => ! $withoutPay,
                'is_monetization' => $isMonetization,
            ];
        }

        $isMonetization = (bool) ($payload['is_monetization'] ?? false);
        $payMode = $this->normalizePayMode($payload['pay_mode'] ?? null, $isMonetization);
        $allowSlVlCrossDeduction = $this->resolvePayloadSlVlCrossDeductionFlag($payload);
        $selectedDatesInput = is_array($payload['selected_dates'] ?? null)
            ? LeaveApplication::resolveDateSet(null, null, $payload['selected_dates'], null)
            : null;
        $selectedDatePayStatus = $isMonetization
            ? null
            : $this->normalizeSelectedDatePayStatusMap($payload['selected_date_pay_status'] ?? null);
        $selectedDateCoverage = $isMonetization
            ? null
            : $this->normalizeSelectedDateCoverageMap($payload['selected_date_coverage'] ?? null);
        $selectedDateHalfDayPortion = $isMonetization
            ? null
            : $this->mergeSelectedDateHalfDayPortionMaps(
                $this->normalizeSelectedDateHalfDayPortionMap($payload['selected_date_half_day_portion'] ?? null),
                $this->normalizeSelectedDateHalfDayPortionMap($payload['selected_date_coverage'] ?? null)
            );

        $startDate = $isMonetization ? null : $this->trimNullableString($payload['start_date'] ?? null);
        $endDate = $isMonetization ? null : $this->trimNullableString($payload['end_date'] ?? null);

        $commutation = $isMonetization
            ? LeaveApplication::MONETIZATION_REQUIRED_COMMUTATION
            : ($this->trimNullableString($payload['commutation'] ?? null) ?? 'Not Requested');
        $leaveTypeId = $this->resolveCanonicalLeaveTypeId((int) ($payload['leave_type_id'] ?? 0))
            ?? (int) ($payload['leave_type_id'] ?? 0);
        $totalDays = round((float) ($payload['total_days'] ?? 0), 2);
        $selectedDates = $isMonetization
            ? null
            : LeaveApplication::resolveSelectedDates(
                $startDate,
                $endDate,
                is_array($selectedDatesInput) ? $selectedDatesInput : null,
                $totalDays
            );

        if (! $isMonetization && is_array($selectedDates) && $selectedDates !== []) {
            $startDate ??= $selectedDates[0];
            $endDate ??= $selectedDates[count($selectedDates) - 1];
        }

        $selectedDatePayStatus = $isMonetization
            ? null
            : $this->compactSelectedDatePayStatusMap(
                $selectedDatePayStatus,
                $selectedDates,
                $payMode
            );
        $selectedDateCoverageMetadata = $isMonetization
            ? [
                'selectedDateCoverage' => null,
                'selectedDateHalfDayPortion' => null,
            ]
            : $this->synchronizeSelectedDateCoverageMetadata(
                $selectedDateCoverage,
                $selectedDateHalfDayPortion,
                $selectedDates
            );
        $selectedDateCoverage = $selectedDateCoverageMetadata['selectedDateCoverage'];
        $selectedDateHalfDayPortion = $selectedDateCoverageMetadata['selectedDateHalfDayPortion'];
        $attachmentState = $this->resolveAttachmentStateFromPayload(
            is_array($payload) ? $payload : [],
            (bool) ($payload['attachment_submitted'] ?? false),
            $this->trimNullableString($payload['attachment_reference'] ?? null)
        );
        $attachmentRequired = (bool) ($payload['attachment_required'] ?? false);
        $attachmentSubmitted = (bool) ($attachmentState['attachment_submitted'] ?? false);
        $attachmentReference = $attachmentState['attachment_reference'] ?? null;

        static $leaveTypeNameCache = [];
        $leaveTypeName = null;
        $leaveType = null;
        if ($leaveTypeId > 0) {
            if (! array_key_exists($leaveTypeId, $leaveTypeNameCache)) {
                $leaveTypeNameCache[$leaveTypeId] = LeaveType::query()
                    ->whereKey($leaveTypeId)
                    ->value('name');
            }

            $resolvedLeaveTypeName = $leaveTypeNameCache[$leaveTypeId];
            $leaveTypeName = is_string($resolvedLeaveTypeName) ? trim($resolvedLeaveTypeName) : null;
            $leaveType = LeaveType::find($leaveTypeId);
        }

        if ($leaveType instanceof LeaveType) {
            $policyResolution = $this->applyRegularLeavePolicy(
                $leaveType,
                $totalDays,
                is_array($selectedDates) ? $selectedDates : null,
                $selectedDateCoverage,
                $selectedDatePayStatus,
                $payMode,
                $isMonetization,
                $attachmentSubmitted,
                $attachmentReference,
                false,
                $payload['date_filed'] ?? null,
                $startDate,
                $endDate,
                isset($payload['employee_control_no']) ? (string) $payload['employee_control_no'] : null,
                $payMode === LeaveApplication::PAY_MODE_WITH_PAY || (bool) ($payload['with_pay'] ?? false) || ((float) ($payload['without_pay_days'] ?? 1.0) === 0.0),
                $this->trimNullableString($payload['details_of_leave'] ?? $payload['detailsOfLeave'] ?? null)
            );

            if (! ($policyResolution instanceof JsonResponse)) {
                $payMode = $policyResolution['pay_mode'];
                $selectedDatePayStatus = $policyResolution['selected_date_pay_status'];
                $deductibleDays = (float) ($policyResolution['deductible_days'] ?? 0);
                $ctoDeductedHours = (float) ($policyResolution['cto_deducted_hours'] ?? 0);
                $attachmentRequired = (bool) ($policyResolution['attachment_required'] ?? false);
                $attachmentSubmitted = (bool) ($policyResolution['attachment_submitted'] ?? false);
                $attachmentReference = $policyResolution['attachment_reference'] ?? null;
            } else {
                $deductibleDays = $this->computeDeductibleDays(
                    $totalDays,
                    is_array($selectedDates) ? $selectedDates : null,
                    $selectedDatePayStatus,
                    $selectedDateCoverage,
                    $isMonetization,
                    $payMode,
                    isset($payload['employee_control_no']) ? (string) $payload['employee_control_no'] : null
                );
                $ctoDeductedHours = $leaveType && $this->isCtoLeaveType($leaveType, $leaveTypeId)
                    ? $this->resolveCtoDeductedHours($deductibleDays)
                    : 0.0;
            }
        } else {
            $deductibleDays = $this->computeDeductibleDays(
                $totalDays,
                is_array($selectedDates) ? $selectedDates : null,
                $selectedDatePayStatus,
                $selectedDateCoverage,
                $isMonetization,
                $payMode,
                isset($payload['employee_control_no']) ? (string) $payload['employee_control_no'] : null
            );
            $ctoDeductedHours = 0.0;
        }

        $withoutPay = $payMode === LeaveApplication::PAY_MODE_WITHOUT_PAY;

        $previousLeaveTypeId = isset($payload['previous_leave_type_id'])
            ? (int) $payload['previous_leave_type_id']
            : (isset($payload['previousLeaveTypeId']) ? (int) $payload['previousLeaveTypeId'] : null);
        $previousLeaveTypeName = $this->trimNullableString($payload['previous_leave_type_name'] ?? $payload['previousLeaveTypeName'] ?? null);
        if ($previousLeaveTypeName === null && $previousLeaveTypeId > 0) {
            if (! array_key_exists($previousLeaveTypeId, $leaveTypeNameCache)) {
                $leaveTypeNameCache[$previousLeaveTypeId] = LeaveType::query()
                    ->whereKey($previousLeaveTypeId)
                    ->value('name');
            }
            $previousLeaveTypeName = $this->trimNullableString($leaveTypeNameCache[$previousLeaveTypeId] ?? null);
        }

        return [
            'leave_type_id' => $leaveTypeId,
            'leave_type_name' => $leaveTypeName,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'selected_dates' => $selectedDates,
            'selected_date_pay_status' => $selectedDatePayStatus,
            'selected_date_coverage' => $selectedDateCoverage,
            'selected_date_half_day_portion' => $selectedDateHalfDayPortion,
            'total_days' => $totalDays,
            'deductible_days' => $deductibleDays,
            'cto_deducted_hours' => round(max((float) ($ctoDeductedHours ?? 0.0), 0.0), 2),
            'reason' => $this->trimNullableString($payload['reason'] ?? null),
            'details_of_leave' => $this->trimNullableString($payload['details_of_leave'] ?? $payload['detailsOfLeave'] ?? null),
            'commutation' => $commutation,
            'pay_mode' => $payMode,
            'allow_sl_vl_cross_deduction' => $allowSlVlCrossDeduction,
            'pay_status' => $withoutPay ? 'Without Pay' : 'With Pay',
            'without_pay' => $withoutPay,
            'with_pay' => ! $withoutPay,
            'action_type' => $actionType,
            'request_kind' => $this->trimNullableString($payload['request_kind'] ?? null),
            'is_monetization' => $isMonetization,
            'attachment_required' => $attachmentRequired,
            'attachment_submitted' => $attachmentSubmitted,
            'attachment_reference' => $this->trimNullableString($attachmentReference),
            'previous_leave_type_id' => $previousLeaveTypeId > 0 ? $previousLeaveTypeId : null,
            'previous_leave_type_name' => $previousLeaveTypeName,
            'previous_details_of_leave' => $this->trimNullableString($payload['previous_details_of_leave'] ?? $payload['previousDetailsOfLeave'] ?? null),
            'previous_reason' => $this->trimNullableString($payload['previous_reason'] ?? $payload['previousReason'] ?? null),
            'previous_start_date' => $this->trimNullableString($payload['previous_start_date'] ?? $payload['previousStartDate'] ?? null),
            'previous_end_date' => $this->trimNullableString($payload['previous_end_date'] ?? $payload['previousEndDate'] ?? null),
            'previous_selected_dates' => is_array($payload['previous_selected_dates'] ?? null)
                ? $payload['previous_selected_dates']
                : (is_array($payload['previousSelectedDates'] ?? null) ? $payload['previousSelectedDates'] : null),
            'previous_selected_date_pay_status' => is_array($payload['previous_selected_date_pay_status'] ?? null)
                ? $payload['previous_selected_date_pay_status']
                : (is_array($payload['previousSelectedDatePayStatus'] ?? null) ? $payload['previousSelectedDatePayStatus'] : null),
            'previous_selected_date_coverage' => is_array($payload['previous_selected_date_coverage'] ?? null)
                ? $payload['previous_selected_date_coverage']
                : (is_array($payload['previousSelectedDateCoverage'] ?? null) ? $payload['previousSelectedDateCoverage'] : null),
            'previous_selected_date_half_day_portion' => is_array($payload['previous_selected_date_half_day_portion'] ?? null)
                ? $payload['previous_selected_date_half_day_portion']
                : (is_array($payload['previousSelectedDateHalfDayPortion'] ?? null) ? $payload['previousSelectedDateHalfDayPortion'] : null),
            'previous_pay_mode' => $this->trimNullableString($payload['previous_pay_mode'] ?? $payload['previousPayMode'] ?? null),
            'previous_without_pay_days' => isset($payload['previous_without_pay_days'])
                ? (float) $payload['previous_without_pay_days']
                : (isset($payload['previousWithoutPayDays']) ? (float) $payload['previousWithoutPayDays'] : null),
            'previous_total_days' => isset($payload['previous_total_days'])
                ? (float) $payload['previous_total_days']
                : (isset($payload['previousTotalDays']) ? (float) $payload['previousTotalDays'] : null),
        ];
    }

    private function refundApplicationTrackedDeductions(
        LeaveApplication $app,
        ?LeaveType $sourceLeaveType,
        float $sourceDeductibleDays,
        string $balanceConflictError
    ): void {
        $employeeControlNo = $this->resolveApplicationBalanceOwnerControlNo($app);
        if ($employeeControlNo === null) {
            throw new \RuntimeException($balanceConflictError);
        }

        if ((bool) $app->is_monetization) {
            foreach ($this->resolveStoredMonetizationLeaveCreditComponents($app, $sourceLeaveType) as $component) {
                $this->incrementEmployeeLeaveBalance(
                    $employeeControlNo,
                    (int) $component['leave_type_id'],
                    (float) $component['days']
                );
            }

            return;
        }

        $pendingDeferredRows = $this->futureYearLeaveService()->getPendingDeferredByApplicationIds([(int) $app->id])[(int) $app->id] ?? [];
        if ($pendingDeferredRows !== []) {
            $primaryPendingDeferredDays = 0.0;
            foreach ($pendingDeferredRows as $deferredRow) {
                if (! $deferredRow->is_linked_vacation) {
                    $primaryPendingDeferredDays = round($primaryPendingDeferredDays + (float) $deferredRow->days, 3);
                }
            }
            $sourceDeductibleDays = round(max($sourceDeductibleDays - $primaryPendingDeferredDays, 0.0), 3);
        }

        $primaryRefundDays = $this->resolveStoredPrimaryLeaveDeduction(
            $app,
            $sourceLeaveType,
            $sourceDeductibleDays
        );
        if ((int) $app->leave_type_id > 0 && $primaryRefundDays > 0.0) {
            $this->incrementEmployeeLeaveBalance($employeeControlNo, (int) $app->leave_type_id, $primaryRefundDays);
        }

        $forcedLeaveTypeId = $this->resolveForcedLeaveTypeId();
        $linkedForcedRefundDays = $this->resolveStoredLinkedForcedLeaveDeduction($app, $sourceLeaveType, $sourceDeductibleDays);
        if ($forcedLeaveTypeId !== null && $linkedForcedRefundDays > 0.0) {
            $this->incrementEmployeeLeaveBalance($employeeControlNo, $forcedLeaveTypeId, $linkedForcedRefundDays);
        }

        $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
        $linkedVacationRefundDays = $this->resolveStoredLinkedVacationLeaveDeduction($app, $sourceLeaveType, $sourceDeductibleDays);
        if ($vacationLeaveTypeId !== null && $linkedVacationRefundDays > 0.0) {
            $this->incrementEmployeeLeaveBalance($employeeControlNo, $vacationLeaveTypeId, $linkedVacationRefundDays);
        }

        $sickLeaveTypeId = $this->resolveSickLeaveTypeId();
        $linkedSickRefundDays = $this->resolveStoredLinkedSickLeaveDeduction($app);
        if ($sickLeaveTypeId !== null && $linkedSickRefundDays > 0.0) {
            $this->incrementEmployeeLeaveBalance($employeeControlNo, $sickLeaveTypeId, $linkedSickRefundDays);
        }
    }

    private function deductApplicationTrackedBalances(
        LeaveApplication $app,
        int $primaryLeaveTypeId,
        float $daysToDeduct,
        ?float $requestedTotalDays,
        bool $isCtoDeduction,
        bool $shouldDeductForcedLeave,
        ?int $forcedLeaveTypeId,
        bool $shouldDeductVacationLeave,
        ?int $vacationLeaveTypeId,
        bool $allowSlVlCrossDeduction,
        ?int $sickLeaveTypeId,
        string $balanceConflictError,
        bool $preferStoredSlVlCrossDeductionBreakdown = false
    ): array {
        $employeeControlNo = $this->resolveApplicationBalanceOwnerControlNo($app);
        if ($employeeControlNo === null) {
            throw new \RuntimeException($balanceConflictError);
        }

        $primaryLeaveTypeId = $this->resolveCanonicalLeaveTypeId($primaryLeaveTypeId) ?? $primaryLeaveTypeId;
        $normalizedDaysToDeduct = round(max($daysToDeduct, 0.0), 3);
        if ($primaryLeaveTypeId <= 0 || $normalizedDaysToDeduct <= 0.0) {
            return [
                'linked_forced_leave_deducted_days' => 0.0,
                'linked_vacation_leave_deducted_days' => 0.0,
                'linked_sick_leave_deducted_days' => 0.0,
            ];
        }
        $isForcedLeaveApplication = ! (bool) $app->is_monetization
            && $forcedLeaveTypeId !== null
            && $primaryLeaveTypeId === $forcedLeaveTypeId;

        if ((bool) $app->is_monetization) {
            foreach ($this->resolveStoredMonetizationLeaveCreditComponents($app) as $component) {
                $balance = $this->lockEmployeeLeaveBalance($employeeControlNo, (int) $component['leave_type_id']);
                $componentDays = round(max((float) $component['days'], 0.0), 3);
                if (! $balance || (float) $balance->balance + 1e-9 < $componentDays) {
                    throw new \RuntimeException($balanceConflictError);
                }

                if ($componentDays > 0.0) {
                    $balance->decrement('balance', $componentDays);
                }
            }

            return [
                'linked_forced_leave_deducted_days' => 0.0,
                'linked_vacation_leave_deducted_days' => 0.0,
                'linked_sick_leave_deducted_days' => 0.0,
            ];
        }

        $resolvedRequestedTotalDays = round(
            max((float) ($requestedTotalDays ?? $app->total_days ?? $normalizedDaysToDeduct), 0.0),
            2
        );
        $primaryLeaveType = $app->leaveType;
        if (
            ! $primaryLeaveType instanceof LeaveType
            || (int) ($this->resolveCanonicalLeaveTypeId((int) $primaryLeaveType->id) ?? (int) $primaryLeaveType->id) !== $primaryLeaveTypeId
        ) {
            $primaryLeaveType = LeaveType::query()->find($primaryLeaveTypeId);
        }

        $primaryDaysToDeduct = $this->resolvePrimaryLeaveTrackedDeductionDays(
            $primaryLeaveType,
            $primaryLeaveTypeId,
            (bool) $app->is_monetization,
            $resolvedRequestedTotalDays,
            $normalizedDaysToDeduct,
            $forcedLeaveTypeId,
            $vacationLeaveTypeId
        );
        $linkedVacationLeaveRequiredDays = $shouldDeductVacationLeave && $primaryLeaveType instanceof LeaveType
            ? $this->resolveLeaveTypeVacationLeaveDeductionDays(
                $primaryLeaveType,
                $primaryLeaveTypeId,
                (bool) $app->is_monetization,
                $resolvedRequestedTotalDays,
                $normalizedDaysToDeduct,
                $forcedLeaveTypeId,
                $vacationLeaveTypeId
            )
            : 0.0;
        $usesVacationLeaveTopUpForScheduleExcess = $shouldDeductVacationLeave
            && $vacationLeaveTypeId !== null
            && $primaryLeaveType instanceof LeaveType
            && $this->shouldLeaveTypeUseVacationLeaveTopUpForScheduleExcess(
                $primaryLeaveType,
                $primaryLeaveTypeId,
                (bool) $app->is_monetization,
                $vacationLeaveTypeId
            );

        if ($isCtoDeduction) {
            $excludeApplicationId = (int) ($app->id ?? 0) > 0 ? (int) $app->id : null;
            $this->syncEmployeeCtoBalance($employeeControlNo, true, null, $excludeApplicationId);
        }

        $primaryBalance = $this->lockEmployeeLeaveBalance($employeeControlNo, $primaryLeaveTypeId);
        $vacationBalance = null;
        $sickBalance = null;
        $linkedSickLeaveRequiredDays = 0.0;
        $storedSlVlCrossDeductionBreakdown = $preferStoredSlVlCrossDeductionBreakdown
            ? $this->resolveStoredSlVlCrossDeductionBreakdown($app, $primaryLeaveType, $normalizedDaysToDeduct)
            : null;
        if ($usesVacationLeaveTopUpForScheduleExcess) {
            $primaryAvailable = $primaryBalance ? max((float) $primaryBalance->balance, 0.0) : 0.0;
            $primaryDaysToDeduct = round(min($normalizedDaysToDeduct, $primaryAvailable), 3);
            $linkedVacationLeaveRequiredDays = round(max($normalizedDaysToDeduct - $primaryDaysToDeduct, 0.0), 3);
        } elseif (is_array($storedSlVlCrossDeductionBreakdown)) {
            $primaryDaysToDeduct = (float) ($storedSlVlCrossDeductionBreakdown['primary_deduction_days'] ?? $primaryDaysToDeduct);
            $linkedVacationLeaveRequiredDays = (float) ($storedSlVlCrossDeductionBreakdown['linked_vacation_deduction_days'] ?? 0.0);
            $linkedSickLeaveRequiredDays = (float) ($storedSlVlCrossDeductionBreakdown['linked_sick_deduction_days'] ?? 0.0);
        } elseif ($primaryLeaveType instanceof LeaveType && $allowSlVlCrossDeduction) {
            $linkedPrimaryAvailable = $primaryBalance ? max((float) $primaryBalance->balance, 0.0) : 0.0;
            $linkedLeaveTypeId = $this->resolveSlVlCrossDeductionTargetLeaveTypeId(
                $primaryLeaveType,
                $primaryLeaveTypeId,
                (bool) $app->is_monetization,
                $allowSlVlCrossDeduction,
                $sickLeaveTypeId,
                $vacationLeaveTypeId
            );
            $linkedAvailable = 0.0;
            if ($linkedLeaveTypeId !== null) {
                if ($vacationLeaveTypeId !== null && $linkedLeaveTypeId === $vacationLeaveTypeId) {
                    $vacationBalance = $this->lockEmployeeLeaveBalance($employeeControlNo, $vacationLeaveTypeId);
                    $linkedAvailable = $vacationBalance ? max((float) $vacationBalance->balance, 0.0) : 0.0;
                } elseif ($sickLeaveTypeId !== null && $linkedLeaveTypeId === $sickLeaveTypeId) {
                    $sickBalance = $this->lockEmployeeLeaveBalance($employeeControlNo, $sickLeaveTypeId);
                    $linkedAvailable = $sickBalance ? max((float) $sickBalance->balance, 0.0) : 0.0;
                }
            }

            $crossDeductionBreakdown = $this->resolveSlVlCrossDeductionBreakdown(
                $primaryLeaveType,
                $primaryLeaveTypeId,
                (bool) $app->is_monetization,
                $normalizedDaysToDeduct,
                $allowSlVlCrossDeduction,
                $sickLeaveTypeId,
                $vacationLeaveTypeId,
                $linkedPrimaryAvailable,
                $linkedAvailable,
                $app->resolvedSelectedDates(),
                is_array($app->selected_date_pay_status) ? $app->selected_date_pay_status : null,
                is_array($app->selected_date_coverage) ? $app->selected_date_coverage : null,
                $resolvedRequestedTotalDays,
                $employeeControlNo
            );
            $primaryDaysToDeduct = (float) ($crossDeductionBreakdown['primary_deduction_days'] ?? $primaryDaysToDeduct);
            $linkedVacationLeaveRequiredDays = (float) ($crossDeductionBreakdown['linked_vacation_deduction_days'] ?? 0.0);
            $linkedSickLeaveRequiredDays = (float) ($crossDeductionBreakdown['linked_sick_deduction_days'] ?? 0.0);
        }
        if ($isForcedLeaveApplication) {
            $forcedAvailable = $primaryBalance ? max((float) $primaryBalance->balance, 0.0) : 0.0;
            if ($forcedAvailable <= 0.0) {
                throw new \RuntimeException($balanceConflictError);
            }

            $linkedVacationLeaveRequiredDays = $normalizedDaysToDeduct;
            $primaryDaysToDeduct = 0.0;

            if ($vacationLeaveTypeId === null) {
                throw new \RuntimeException($balanceConflictError);
            }

            $vacationBalance ??= $this->lockEmployeeLeaveBalance($employeeControlNo, $vacationLeaveTypeId);
            $availableVacationBalance = $vacationBalance ? max((float) $vacationBalance->balance, 0.0) : 0.0;
            if ($availableVacationBalance <= 0.0) {
                throw new \RuntimeException($balanceConflictError);
            }
        }

        if (
            ! $usesVacationLeaveTopUpForScheduleExcess
            && $primaryDaysToDeduct > 0.0
            && (
                ! $primaryBalance
                || (float) $primaryBalance->balance + 1e-9 < $primaryDaysToDeduct
            )
        ) {
            throw new \RuntimeException($balanceConflictError);
        }

        if ($isCtoDeduction) {
            return [
                'linked_forced_leave_deducted_days' => 0.0,
                'linked_vacation_leave_deducted_days' => 0.0,
                'linked_sick_leave_deducted_days' => 0.0,
            ];
        }

        if ($primaryBalance && $primaryDaysToDeduct > 0.0) {
            $primaryBalance->decrement('balance', $primaryDaysToDeduct);
        }

        $linkedForcedLeaveDeductedDays = 0.0;
        if (($shouldDeductForcedLeave || $isForcedLeaveApplication) && $forcedLeaveTypeId !== null) {
            $forcedBalance = $isForcedLeaveApplication && $primaryLeaveTypeId === $forcedLeaveTypeId
                ? $primaryBalance
                : $this->lockEmployeeLeaveBalance($employeeControlNo, $forcedLeaveTypeId);
            $forcedAvailable = $forcedBalance ? max((float) $forcedBalance->balance, 0.0) : 0.0;
            $forcedLeaveDeductionBaseDays = $isForcedLeaveApplication
                ? $normalizedDaysToDeduct
                : $primaryDaysToDeduct;
            $linkedForcedLeaveDeductedDays = round(min(max($forcedLeaveDeductionBaseDays, 0.0), $forcedAvailable), 3);

            if ($forcedBalance && $linkedForcedLeaveDeductedDays > 0.0) {
                $forcedBalance->decrement('balance', $linkedForcedLeaveDeductedDays);
            }
        }

        $linkedVacationLeaveDeductedDays = 0.0;
        if (
            $this->shouldApplyLinkedVacationLeaveDeduction(
                $shouldDeductVacationLeave,
                $allowSlVlCrossDeduction,
                $linkedVacationLeaveRequiredDays
            )
            && $vacationLeaveTypeId !== null
        ) {
            $vacationBalance ??= $this->lockEmployeeLeaveBalance($employeeControlNo, $vacationLeaveTypeId);
            if (! $vacationBalance || (float) $vacationBalance->balance < $linkedVacationLeaveRequiredDays) {
                throw new \RuntimeException($balanceConflictError);
            }

            $vacationBalance->decrement('balance', $linkedVacationLeaveRequiredDays);
            $linkedVacationLeaveDeductedDays = $linkedVacationLeaveRequiredDays;
        }

        $linkedSickLeaveDeductedDays = 0.0;
        if ($sickLeaveTypeId !== null && $linkedSickLeaveRequiredDays > 0.0) {
            $sickBalance ??= $this->lockEmployeeLeaveBalance($employeeControlNo, $sickLeaveTypeId);
            if (! $sickBalance || (float) $sickBalance->balance < $linkedSickLeaveRequiredDays) {
                throw new \RuntimeException($balanceConflictError);
            }

            $sickBalance->decrement('balance', $linkedSickLeaveRequiredDays);
            $linkedSickLeaveDeductedDays = $linkedSickLeaveRequiredDays;
        }

        return [
            'linked_forced_leave_deducted_days' => $linkedForcedLeaveDeductedDays,
            'linked_vacation_leave_deducted_days' => $linkedVacationLeaveDeductedDays,
            'linked_sick_leave_deducted_days' => $linkedSickLeaveDeductedDays,
        ];
    }

    private function shouldApplyLinkedVacationLeaveDeduction(
        bool $shouldDeductVacationLeave,
        bool $allowSlVlCrossDeduction,
        float $linkedVacationLeaveRequiredDays
    ): bool {
        if (round(max($linkedVacationLeaveRequiredDays, 0.0), 3) <= 0.0) {
            return false;
        }

        return $shouldDeductVacationLeave || $allowSlVlCrossDeduction;
    }

    private function resolveApplicationBalanceOwnerControlNo(LeaveApplication $app): ?string
    {
        $directControlNo = trim((string) ($app->employee_control_no ?? ''));
        if ($directControlNo !== '') {
            return $directControlNo;
        }

        if ($app->applicant_admin_id) {
            return $this->findAdminEmployeeControlNo((int) $app->applicant_admin_id);
        }

        return null;
    }

    private function lockEmployeeLeaveBalance(string $employeeControlNo, int $leaveTypeId): ?LeaveBalance
    {
        return $this->findPreferredEmployeeLeaveBalanceRecord($employeeControlNo, $leaveTypeId, true);
    }

    private function incrementEmployeeLeaveBalance(string $employeeControlNo, int $leaveTypeId, float $daysToAdd): void
    {
        $leaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;
        $normalizedDaysToAdd = round(max($daysToAdd, 0.0), 3);
        if ($leaveTypeId <= 0 || $normalizedDaysToAdd <= 0.0) {
            return;
        }

        $balance = $this->lockEmployeeLeaveBalance($employeeControlNo, $leaveTypeId);
        if (! $balance) {
            $employee = $this->findEmployeeByControlNo($employeeControlNo);
            $leaveType = LeaveType::query()->find($leaveTypeId);

            $balance = LeaveBalance::query()->create([
                'employee_control_no' => trim((string) ($employee?->control_no ?? $employeeControlNo)),
                'employee_name' => $employee ? $this->formatEmployeeNameForBalance($employee) : null,
                'leave_type_id' => $leaveTypeId,
                'leave_type_name' => $leaveType?->name,
                'balance' => 0,
                'year' => (int) now()->year,
            ]);
        }

        $balance->increment('balance', $normalizedDaysToAdd);
    }

    private function formatEmployeeNameForBalance(?object $employee): ?string
    {
        if (! $employee) {
            return null;
        }

        $surname = trim((string) ($employee->surname ?? ''));
        $firstname = trim((string) ($employee->firstname ?? ''));
        $middlename = trim((string) ($employee->middlename ?? ''));
        $fullName = trim(implode(', ', array_filter([$surname, trim($firstname.' '.$middlename)])));

        return $fullName !== '' ? $fullName : null;
    }

    private function resolveStoredPrimaryLeaveDeduction(
        LeaveApplication $app,
        ?LeaveType $sourceLeaveType,
        float $fallbackDeductibleDays
    ): float {
        $normalizedFallbackDeductibleDays = round(max($fallbackDeductibleDays, 0.0), 3);
        $leaveTypeId = $this->resolveCanonicalLeaveTypeId((int) $app->leave_type_id)
            ?? (int) $app->leave_type_id;
        $forcedLeaveTypeId = $this->resolveForcedLeaveTypeId();
        if (
            ! (bool) $app->is_monetization
            && $forcedLeaveTypeId !== null
            && $leaveTypeId === $forcedLeaveTypeId
        ) {
            return 0.0;
        }

        if (! $sourceLeaveType instanceof LeaveType) {
            return $normalizedFallbackDeductibleDays;
        }

        if ((bool) ($app->allow_sl_vl_cross_deduction ?? false)) {
            $linkedVacationRefundDays = $this->resolveStoredLinkedVacationLeaveDeduction(
                $app,
                $sourceLeaveType,
                $fallbackDeductibleDays
            );
            $linkedSickRefundDays = $this->resolveStoredLinkedSickLeaveDeduction($app);

            return round(max($normalizedFallbackDeductibleDays - $linkedVacationRefundDays - $linkedSickRefundDays, 0.0), 3);
        }

        $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
        if (! $this->shouldLeaveTypeUseVacationLeaveTopUpForScheduleExcess(
            $sourceLeaveType,
            $leaveTypeId,
            (bool) $app->is_monetization,
            $vacationLeaveTypeId
        )) {
            return $normalizedFallbackDeductibleDays;
        }

        $linkedVacationRefundDays = $this->resolveStoredLinkedVacationLeaveDeduction(
            $app,
            $sourceLeaveType,
            $fallbackDeductibleDays
        );

        return round(max($normalizedFallbackDeductibleDays - $linkedVacationRefundDays, 0.0), 3);
    }

    /**
     * @return array{
     *     primary_deduction_days: float,
     *     linked_vacation_deduction_days: float,
     *     linked_sick_deduction_days: float
     * }|null
     */
    private function resolveStoredSlVlCrossDeductionBreakdown(
        LeaveApplication $app,
        ?LeaveType $sourceLeaveType,
        float $fallbackDeductibleDays
    ): ?array {
        if (
            (bool) $app->is_monetization
            || ! (bool) ($app->allow_sl_vl_cross_deduction ?? false)
            || (
                $app->linked_vacation_leave_deducted_days === null
                && $app->linked_sick_leave_deducted_days === null
            )
        ) {
            return null;
        }

        return [
            'primary_deduction_days' => $this->resolveStoredPrimaryLeaveDeduction(
                $app,
                $sourceLeaveType,
                $fallbackDeductibleDays
            ),
            'linked_vacation_deduction_days' => $this->resolveStoredLinkedVacationLeaveDeduction(
                $app,
                $sourceLeaveType,
                $fallbackDeductibleDays
            ),
            'linked_sick_deduction_days' => $this->resolveStoredLinkedSickLeaveDeduction($app),
        ];
    }

    private function resolveStoredLinkedForcedLeaveDeduction(
        LeaveApplication $app,
        ?LeaveType $sourceLeaveType,
        float $fallbackDeductibleDays
    ): float {
        if ($app->linked_forced_leave_deducted_days !== null) {
            return round(max((float) $app->linked_forced_leave_deducted_days, 0.0), 3);
        }

        $forcedLeaveTypeId = $this->resolveForcedLeaveTypeId();
        if (! $sourceLeaveType || ! $this->shouldLeaveTypeDeductForcedLeave(
            $sourceLeaveType,
            (int) $app->leave_type_id,
            (bool) $app->is_monetization,
            $forcedLeaveTypeId
        )) {
            return 0.0;
        }

        return round(max($fallbackDeductibleDays, 0.0), 3);
    }

    private function resolveStoredLinkedVacationLeaveDeduction(
        LeaveApplication $app,
        ?LeaveType $sourceLeaveType,
        float $fallbackDeductibleDays
    ): float {
        if ($app->linked_vacation_leave_deducted_days !== null) {
            return round(max((float) $app->linked_vacation_leave_deducted_days, 0.0), 3);
        }

        $forcedLeaveTypeId = $this->resolveForcedLeaveTypeId();
        $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
        if (! $sourceLeaveType || ! $this->shouldLeaveTypeDeductVacationLeave(
            $sourceLeaveType,
            (int) $app->leave_type_id,
            (bool) $app->is_monetization,
            $forcedLeaveTypeId,
            $vacationLeaveTypeId
        )) {
            return 0.0;
        }

        return $this->resolveLeaveTypeVacationLeaveDeductionDays(
            $sourceLeaveType,
            (int) $app->leave_type_id,
            (bool) $app->is_monetization,
            round((float) ($app->total_days ?? $fallbackDeductibleDays), 3),
            $fallbackDeductibleDays,
            $forcedLeaveTypeId,
            $vacationLeaveTypeId
        );
    }

    private function resolveStoredLinkedSickLeaveDeduction(LeaveApplication $app): float
    {
        if ($app->linked_sick_leave_deducted_days === null) {
            return 0.0;
        }

        return round(max((float) $app->linked_sick_leave_deducted_days, 0.0), 3);
    }

    private function resolveCtoLeaveTypeId(): ?int
    {
        static $resolved = false;
        static $cachedValue = null;

        if ($resolved) {
            return $cachedValue;
        }

        $value = LeaveType::query()
            ->whereRaw('LOWER(LTRIM(RTRIM(name))) = ?', ['cto leave'])
            ->value('id');

        $cachedValue = $value !== null ? (int) $value : null;
        $resolved = true;

        return $cachedValue;
    }

    private function isCtoLeaveType(?LeaveType $leaveType = null, ?int $leaveTypeId = null): bool
    {
        $ctoLeaveTypeId = $this->resolveCtoLeaveTypeId();
        if ($ctoLeaveTypeId === null) {
            return false;
        }

        if ($leaveType instanceof LeaveType && (int) $leaveType->id === $ctoLeaveTypeId) {
            return true;
        }

        if ($leaveTypeId !== null && (int) $leaveTypeId === $ctoLeaveTypeId) {
            return true;
        }

        return false;
    }

    private function syncEmployeeCtoBalance(
        string $employeeControlNo,
        bool $lockForUpdate = false,
        ?\Carbon\CarbonImmutable $asOfDate = null,
        ?int $excludeApplicationId = null
    ): ?float {
        $ctoLeaveTypeId = $this->resolveCtoLeaveTypeId();
        if ($ctoLeaveTypeId === null) {
            return null;
        }

        $controlNoCandidates = $this->controlNoCandidates($employeeControlNo);
        if ($controlNoCandidates === []) {
            return null;
        }

        $effectiveBalance = round(max(
            $this->cocLedgerService()->getAvailableDays($employeeControlNo, $ctoLeaveTypeId, $asOfDate, $excludeApplicationId),
            0.0
        ), 3);

        $query = LeaveBalance::query()
            ->whereIn('employee_control_no', $controlNoCandidates)
            ->where('leave_type_id', $ctoLeaveTypeId);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $balance = $query->first();

        if (! $balance && $effectiveBalance <= 0) {
            return 0.0;
        }

        if (! $balance) {
            $canonicalControlNo = trim((string) ($this->findEmployeeByControlNo($employeeControlNo)?->control_no ?? $employeeControlNo));
            if ($canonicalControlNo === '') {
                return $effectiveBalance;
            }

            $balance = LeaveBalance::query()->create([
                'employee_control_no' => $canonicalControlNo,
                'leave_type_id' => $ctoLeaveTypeId,
                'balance' => $effectiveBalance,
                'year' => (int) now()->year,
            ]);

            return (float) $balance->balance;
        }

        if (round((float) $balance->balance, 3) !== $effectiveBalance) {
            $balance->balance = $effectiveBalance;
            if (! $balance->year) {
                $balance->year = (int) now()->year;
            }
            $balance->save();
        }

        return $effectiveBalance;
    }

    private function computeEmployeeCtoAvailableBalance(
        string $employeeControlNo,
        int $ctoLeaveTypeId,
        ?\Carbon\CarbonImmutable $asOfDate = null,
        ?int $excludeApplicationId = null
    ): float {
        if ($ctoLeaveTypeId <= 0) {
            return 0.0;
        }

        return round(max(
            $this->cocLedgerService()->getAvailableDays($employeeControlNo, $ctoLeaveTypeId, $asOfDate, $excludeApplicationId),
            0.0
        ), 3);
    }

    private function resolveCocExpiryDate(\Carbon\CarbonImmutable $creditedOn): \Carbon\CarbonImmutable
    {
        return \Carbon\CarbonImmutable::create($creditedOn->year + 1, 12, 31)->endOfDay();
    }

    private function resolveForcedLeaveTypeId(): ?int
    {
        return LeaveType::resolveForcedLeaveTypeId();
    }

    private function resolveVacationLeaveTypeId(): ?int
    {
        $value = LeaveType::query()
            ->whereRaw('LOWER(name) = ?', ['vacation leave'])
            ->value('id');

        return $value !== null ? (int) $value : null;
    }

    private function resolveSickLeaveTypeId(): ?int
    {
        $value = LeaveType::query()
            ->whereRaw('LOWER(name) = ?', ['sick leave'])
            ->value('id');

        return $value !== null ? (int) $value : null;
    }

    private function resolveTerminalLeaveTypeId(): ?int
    {
        $value = LeaveType::query()
            ->whereRaw('LOWER(name) = ?', ['terminal leave'])
            ->value('id');

        return $value !== null ? (int) $value : null;
    }

    private function isTerminalLeaveTypeId(?int $leaveTypeId): bool
    {
        if ($leaveTypeId === null || $leaveTypeId <= 0) {
            return false;
        }

        $terminalLeaveTypeId = $this->resolveTerminalLeaveTypeId();
        if ($terminalLeaveTypeId === null) {
            return false;
        }

        $resolvedLeaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;

        return $resolvedLeaveTypeId === $terminalLeaveTypeId;
    }

    private function shouldDeductForcedLeaveWithVacation(LeaveApplication $app, ?int $forcedLeaveTypeId): bool
    {
        $leaveType = $app->leaveType;
        if (! $leaveType instanceof LeaveType) {
            $leaveType = LeaveType::query()->find((int) $app->leave_type_id);
        }

        return $leaveType instanceof LeaveType
            && $this->shouldLeaveTypeDeductForcedLeave(
                $leaveType,
                (int) $app->leave_type_id,
                (bool) $app->is_monetization,
                $forcedLeaveTypeId
            );
    }

    private function shouldDeductVacationLeaveWithForced(
        LeaveApplication $app,
        ?int $forcedLeaveTypeId,
        ?int $vacationLeaveTypeId
    ): bool {
        $leaveType = $app->leaveType;
        if (! $leaveType instanceof LeaveType) {
            $leaveType = LeaveType::query()->find((int) $app->leave_type_id);
        }

        return $leaveType instanceof LeaveType
            && $this->shouldLeaveTypeDeductVacationLeave(
                $leaveType,
                (int) $app->leave_type_id,
                (bool) $app->is_monetization,
                $forcedLeaveTypeId,
                $vacationLeaveTypeId
            );
    }

    private function shouldLeaveTypeDeductForcedLeave(
        LeaveType $leaveType,
        int $leaveTypeId,
        bool $isMonetization,
        ?int $forcedLeaveTypeId
    ): bool {
        if ($forcedLeaveTypeId === null || $isMonetization) {
            return false;
        }

        if ($leaveTypeId === $forcedLeaveTypeId) {
            return false;
        }

        return strcasecmp(trim((string) ($leaveType->name ?? '')), 'Vacation Leave') === 0;
    }

    private function resolveLeaveTypeForcedLeaveDeductionDays(
        LeaveType $leaveType,
        int $leaveTypeId,
        bool $isMonetization,
        float $deductibleDays,
        ?int $forcedLeaveTypeId
    ): float {
        if (! $this->shouldLeaveTypeDeductForcedLeave(
            $leaveType,
            $leaveTypeId,
            $isMonetization,
            $forcedLeaveTypeId
        )) {
            return 0.0;
        }

        return round(max($deductibleDays, 0.0), 3);
    }

    private function isWellnessLeaveType(?LeaveType $leaveType = null, ?int $leaveTypeId = null): bool
    {
        return strcasecmp((string) ($this->resolveLeaveTypePolicyName($leaveType, $leaveTypeId) ?? ''), 'Wellness Leave') === 0;
    }

    private function isSoloParentLeaveType(?LeaveType $leaveType = null, ?int $leaveTypeId = null): bool
    {
        return strcasecmp((string) ($this->resolveLeaveTypePolicyName($leaveType, $leaveTypeId) ?? ''), 'Solo Parent Leave') === 0;
    }

    private function isCalamityLeaveType(?LeaveType $leaveType = null, ?int $leaveTypeId = null): bool
    {
        $normalizedName = LeaveType::normalizeLeaveTypeName(
            $this->resolveLeaveTypePolicyName($leaveType, $leaveTypeId)
        );

        return str_contains($normalizedName, 'CALAMITY')
            || str_contains($normalizedName, 'SPECIAL EMERGENCY');
    }

    private function resolveLeaveTypePolicyName(?LeaveType $leaveType = null, ?int $leaveTypeId = null): ?string
    {
        static $leaveTypeNameCache = [];

        if ($leaveType instanceof LeaveType) {
            return trim((string) ($leaveType->name ?? '')) ?: null;
        }

        if ($leaveTypeId === null || $leaveTypeId <= 0) {
            return null;
        }

        if (! array_key_exists($leaveTypeId, $leaveTypeNameCache)) {
            $leaveTypeNameCache[$leaveTypeId] = LeaveType::query()
                ->whereKey((int) $leaveTypeId)
                ->value('name');
        }

        $resolvedName = $leaveTypeNameCache[$leaveTypeId];

        return is_string($resolvedName) ? trim($resolvedName) : null;
    }

    private function shouldLeaveTypeUseVacationLeaveTopUpForScheduleExcess(
        LeaveType $leaveType,
        int $leaveTypeId,
        bool $isMonetization,
        ?int $vacationLeaveTypeId
    ): bool {
        if ($vacationLeaveTypeId === null || $isMonetization) {
            return false;
        }

        $canonicalLeaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;

        return $this->isWellnessLeaveType($leaveType, $canonicalLeaveTypeId)
            || LeaveType::isSpecialPrivilegeType($leaveType, $canonicalLeaveTypeId)
            || $this->isSoloParentLeaveType($leaveType, $canonicalLeaveTypeId)
            || $this->isCalamityLeaveType($leaveType, $canonicalLeaveTypeId);
    }

    private function resolveLeaveTypeVacationLeaveDeductionDays(
        LeaveType $leaveType,
        int $leaveTypeId,
        bool $isMonetization,
        float $requestedTotalDays,
        float $deductibleDays,
        ?int $forcedLeaveTypeId,
        ?int $vacationLeaveTypeId,
        ?float $primaryAvailableDays = null
    ): float {
        $normalizedDeductibleDays = round(max($deductibleDays, 0.0), 3);
        if ($normalizedDeductibleDays <= 0.0) {
            return 0.0;
        }

        $canonicalLeaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;
        if (! $this->shouldLeaveTypeDeductVacationLeave(
            $leaveType,
            $canonicalLeaveTypeId,
            $isMonetization,
            $forcedLeaveTypeId,
            $vacationLeaveTypeId
        )) {
            return 0.0;
        }

        if ($forcedLeaveTypeId !== null && $canonicalLeaveTypeId === $forcedLeaveTypeId) {
            return $normalizedDeductibleDays;
        }

        if (! $this->shouldLeaveTypeUseVacationLeaveTopUpForScheduleExcess(
            $leaveType,
            $canonicalLeaveTypeId,
            $isMonetization,
            $vacationLeaveTypeId
        )) {
            return 0.0;
        }

        $normalizedRequestedTotalDays = round(max($requestedTotalDays, 0.0), 3);
        $scheduleExcessDays = round(max($normalizedDeductibleDays - $normalizedRequestedTotalDays, 0.0), 3);
        if ($primaryAvailableDays !== null) {
            $shortageDays = round(max($normalizedDeductibleDays - max($primaryAvailableDays, 0.0), 0.0), 3);

            return max($scheduleExcessDays, $shortageDays);
        }

        return $scheduleExcessDays;
    }

    private function resolvePrimaryLeaveTrackedDeductionDays(
        ?LeaveType $leaveType,
        int $leaveTypeId,
        bool $isMonetization,
        float $requestedTotalDays,
        float $deductibleDays,
        ?int $forcedLeaveTypeId,
        ?int $vacationLeaveTypeId
    ): float {
        $normalizedDeductibleDays = round(max($deductibleDays, 0.0), 3);
        $canonicalLeaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;
        if (! $isMonetization && $forcedLeaveTypeId !== null && $canonicalLeaveTypeId === $forcedLeaveTypeId) {
            return 0.0;
        }

        if (! $leaveType instanceof LeaveType) {
            return $normalizedDeductibleDays;
        }

        if (! $this->shouldLeaveTypeUseVacationLeaveTopUpForScheduleExcess(
            $leaveType,
            $canonicalLeaveTypeId,
            $isMonetization,
            $vacationLeaveTypeId
        )) {
            return $normalizedDeductibleDays;
        }

        $linkedVacationLeaveDays = $this->resolveLeaveTypeVacationLeaveDeductionDays(
            $leaveType,
            $canonicalLeaveTypeId,
            $isMonetization,
            $requestedTotalDays,
            $normalizedDeductibleDays,
            $forcedLeaveTypeId,
            $vacationLeaveTypeId
        );

        return round(max($normalizedDeductibleDays - $linkedVacationLeaveDays, 0.0), 3);
    }

    private function shouldLeaveTypeAllowSlVlCrossDeduction(
        LeaveType $leaveType,
        int $leaveTypeId,
        bool $isMonetization,
        bool $allowSlVlCrossDeduction,
        ?int $sickLeaveTypeId,
        ?int $vacationLeaveTypeId
    ): bool {
        if (! $allowSlVlCrossDeduction || $isMonetization || $sickLeaveTypeId === null || $vacationLeaveTypeId === null) {
            return false;
        }

        $canonicalLeaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;

        return $this->isSickLeaveType($leaveType, $canonicalLeaveTypeId)
            || $this->isVacationLeaveType($leaveType, $canonicalLeaveTypeId)
            || $this->shouldLeaveTypeUseVacationLeaveTopUpForScheduleExcess(
                $leaveType,
                $canonicalLeaveTypeId,
                $isMonetization,
                $vacationLeaveTypeId
            );
    }

    private function resolveSlVlCrossDeductionTargetLeaveTypeId(
        LeaveType $leaveType,
        int $leaveTypeId,
        bool $isMonetization,
        bool $allowSlVlCrossDeduction,
        ?int $sickLeaveTypeId,
        ?int $vacationLeaveTypeId
    ): ?int {
        if (! $this->shouldLeaveTypeAllowSlVlCrossDeduction(
            $leaveType,
            $leaveTypeId,
            $isMonetization,
            $allowSlVlCrossDeduction,
            $sickLeaveTypeId,
            $vacationLeaveTypeId
        )) {
            return null;
        }

        $canonicalLeaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;

        if ($this->isSickLeaveType($leaveType, $canonicalLeaveTypeId)) {
            return $vacationLeaveTypeId;
        }

        if ($this->isVacationLeaveType($leaveType, $canonicalLeaveTypeId)) {
            return $sickLeaveTypeId;
        }

        if ($this->shouldLeaveTypeUseVacationLeaveTopUpForScheduleExcess(
            $leaveType,
            $canonicalLeaveTypeId,
            $isMonetization,
            $vacationLeaveTypeId
        )) {
            return $vacationLeaveTypeId;
        }

        return null;
    }

    /**
     * @return array{primary_deduction_days:float,linked_vacation_deduction_days:float,linked_sick_deduction_days:float}
     */
    private function resolveSlVlCrossDeductionDateWeightBreakdown(
        ?array $selectedDates,
        ?array $selectedDatePayStatus,
        ?array $selectedDateCoverage,
        float $requestedTotalDays,
        float $deductibleDays,
        float $primaryAvailableDays,
        ?string $employeeControlNo = null
    ): ?array {
        if (! is_array($selectedDates) || $selectedDates === []) {
            return null;
        }

        $normalizedDeductibleDays = round(max($deductibleDays, 0.0), 3);
        if ($normalizedDeductibleDays <= 0.0) {
            return [
                'primary_deduction_days' => 0.0,
                'linked_deduction_days' => 0.0,
            ];
        }

        $normalizedRequestedTotalDays = round(max($requestedTotalDays, 0.0), 3);
        $compactedPayStatus = $this->compactSelectedDatePayStatusMap(
            is_array($selectedDatePayStatus) ? $selectedDatePayStatus : null,
            $selectedDates,
            LeaveApplication::PAY_MODE_WITH_PAY
        );
        $normalizedEmployeeControlNo = trim((string) ($employeeControlNo ?? ''));
        if ($normalizedEmployeeControlNo !== '') {
            $coverageWeights = $this->resolveDateCoverageWeights(
                $selectedDates,
                is_array($selectedDateCoverage) ? $selectedDateCoverage : null,
                $normalizedRequestedTotalDays,
                $normalizedEmployeeControlNo
            );
        } else {
            $coverageMap = is_array($selectedDateCoverage) ? $selectedDateCoverage : [];
            $hasCoverageOverrides = $coverageMap !== [];
            $defaultWholeDayWeight = 1.0;
            $defaultHalfDayWeight = 0.5;
            $defaultCoverageWeight = $defaultWholeDayWeight;
            $dateCount = count($selectedDates);
            if ($dateCount > 0) {
                $halfMatch = abs(($dateCount * $defaultHalfDayWeight) - $normalizedRequestedTotalDays) < 0.00001;
                $wholeMatch = abs(((float) $dateCount) - $normalizedRequestedTotalDays) < 0.00001;
                if ($halfMatch) {
                    $defaultCoverageWeight = $defaultHalfDayWeight;
                } elseif (! $wholeMatch) {
                    $defaultCoverageWeight = round(max(min(
                        $normalizedRequestedTotalDays / $dateCount,
                        $defaultWholeDayWeight
                    ), $defaultHalfDayWeight), 3);
                }
            }

            $coverageWeights = [];
            foreach ($selectedDates as $rawDate) {
                $dateKey = $this->normalizeDateKey($rawDate) ?? trim((string) $rawDate);
                if ($dateKey === '') {
                    continue;
                }

                $hasCoverageValue = array_key_exists($dateKey, $coverageMap);
                $coverage = strtolower(trim((string) ($coverageMap[$dateKey] ?? '')));
                if ($coverage === 'half') {
                    $coverageWeights[$dateKey] = $defaultHalfDayWeight;

                    continue;
                }

                if ($coverage === 'whole') {
                    $coverageWeights[$dateKey] = $defaultWholeDayWeight;

                    continue;
                }

                if ($hasCoverageOverrides && ! $hasCoverageValue) {
                    $coverageWeights[$dateKey] = $defaultWholeDayWeight;

                    continue;
                }

                $coverageWeights[$dateKey] = $defaultCoverageWeight;
            }
        }

        $remainingPrimaryDays = round(max($primaryAvailableDays, 0.0), 3);
        $remainingDeductibleDays = $normalizedDeductibleDays;
        $primaryDeductionDays = 0.0;
        $linkedDeductionDays = 0.0;

        foreach ($selectedDates as $rawDate) {
            if ($remainingDeductibleDays <= 1e-9) {
                break;
            }

            $dateKey = $this->normalizeDateKey($rawDate) ?? trim((string) $rawDate);
            if ($dateKey === '') {
                continue;
            }

            $effectiveStatus = $compactedPayStatus[$dateKey] ?? LeaveApplication::PAY_MODE_WITH_PAY;
            $resolvedPayMode = $this->resolvePayModeFromStatusValue($effectiveStatus) ?? LeaveApplication::PAY_MODE_WITH_PAY;
            if ($resolvedPayMode !== LeaveApplication::PAY_MODE_WITH_PAY) {
                continue;
            }

            $dateWeight = round(min(
                max((float) ($coverageWeights[$dateKey] ?? 1.0), 0.0),
                $remainingDeductibleDays
            ), 3);
            if ($dateWeight <= 0.0) {
                continue;
            }

            $usedFromPrimary = round(min($dateWeight, $remainingPrimaryDays), 3);
            $usedFromLinked = round(max($dateWeight - $usedFromPrimary, 0.0), 3);

            $primaryDeductionDays = round($primaryDeductionDays + $usedFromPrimary, 3);
            $remainingPrimaryDays = round(max($remainingPrimaryDays - $usedFromPrimary, 0.0), 3);
            $linkedDeductionDays = round($linkedDeductionDays + $usedFromLinked, 3);

            $remainingDeductibleDays = round(max($remainingDeductibleDays - $dateWeight, 0.0), 3);
        }

        if ($remainingDeductibleDays > 0.001) {
            $fallbackPrimaryDeductionDays = round(min($remainingPrimaryDays, $remainingDeductibleDays), 3);
            $primaryDeductionDays = round($primaryDeductionDays + $fallbackPrimaryDeductionDays, 3);
            $linkedDeductionDays = round(
                $linkedDeductionDays + max($remainingDeductibleDays - $fallbackPrimaryDeductionDays, 0.0),
                3
            );
        }

        return [
            'primary_deduction_days' => round(max($primaryDeductionDays, 0.0), 3),
            'linked_deduction_days' => round(max($linkedDeductionDays, 0.0), 3),
        ];
    }

    /**
     * @return array{primary_deduction_days:float,linked_vacation_deduction_days:float,linked_sick_deduction_days:float}
     */
    private function resolveSlVlCrossDeductionBreakdown(
        ?LeaveType $leaveType,
        int $leaveTypeId,
        bool $isMonetization,
        float $deductibleDays,
        bool $allowSlVlCrossDeduction,
        ?int $sickLeaveTypeId,
        ?int $vacationLeaveTypeId,
        float $primaryAvailableDays,
        float $linkedAvailableDays,
        ?array $selectedDates = null,
        ?array $selectedDatePayStatus = null,
        ?array $selectedDateCoverage = null,
        ?float $requestedTotalDays = null,
        ?string $employeeControlNo = null
    ): array {
        $normalizedDeductibleDays = round(max($deductibleDays, 0.0), 3);
        $baseBreakdown = [
            'primary_deduction_days' => $normalizedDeductibleDays,
            'linked_vacation_deduction_days' => 0.0,
            'linked_sick_deduction_days' => 0.0,
        ];

        if (! $leaveType instanceof LeaveType || $normalizedDeductibleDays <= 0.0) {
            return $baseBreakdown;
        }

        $linkedLeaveTypeId = $this->resolveSlVlCrossDeductionTargetLeaveTypeId(
            $leaveType,
            $leaveTypeId,
            $isMonetization,
            $allowSlVlCrossDeduction,
            $sickLeaveTypeId,
            $vacationLeaveTypeId
        );
        if ($linkedLeaveTypeId === null) {
            return $baseBreakdown;
        }

        $normalizedPrimaryAvailableDays = round(max($primaryAvailableDays, 0.0), 3);
        $normalizedLinkedAvailableDays = round(max($linkedAvailableDays, 0.0), 3);
        $dateWeightBreakdown = $this->resolveSlVlCrossDeductionDateWeightBreakdown(
            $selectedDates,
            $selectedDatePayStatus,
            $selectedDateCoverage,
            (float) ($requestedTotalDays ?? $normalizedDeductibleDays),
            $normalizedDeductibleDays,
            $normalizedPrimaryAvailableDays,
            $employeeControlNo
        );
        if ($dateWeightBreakdown !== null) {
            $primaryDeductionDays = round(max((float) ($dateWeightBreakdown['primary_deduction_days'] ?? 0.0), 0.0), 3);
            $linkedDeductionDays = round(max((float) ($dateWeightBreakdown['linked_deduction_days'] ?? 0.0), 0.0), 3);
        } else {
            $primaryDeductionDays = round(min($normalizedDeductibleDays, $normalizedPrimaryAvailableDays), 3);
            $linkedDeductionDays = round(max($normalizedDeductibleDays - $primaryDeductionDays, 0.0), 3);
        }

        $breakdown = [
            'primary_deduction_days' => $primaryDeductionDays,
            'linked_vacation_deduction_days' => 0.0,
            'linked_sick_deduction_days' => 0.0,
        ];

        if ($linkedDeductionDays <= 0.0 || $linkedDeductionDays > $normalizedLinkedAvailableDays + 1e-9) {
            return $breakdown;
        }

        if ($linkedLeaveTypeId === $vacationLeaveTypeId) {
            $breakdown['linked_vacation_deduction_days'] = $linkedDeductionDays;
        } elseif ($linkedLeaveTypeId === $sickLeaveTypeId) {
            $breakdown['linked_sick_deduction_days'] = $linkedDeductionDays;
        }

        return $breakdown;
    }

    private function resolveAvailableSlVlCrossDeductionBalanceForControlNo(
        string $employeeControlNo,
        ?LeaveType $leaveType,
        int $leaveTypeId,
        bool $isMonetization,
        bool $allowSlVlCrossDeduction
    ): float {
        if (! $leaveType instanceof LeaveType) {
            return 0.0;
        }

        $sickLeaveTypeId = $this->resolveSickLeaveTypeId();
        $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
        $linkedLeaveTypeId = $this->resolveSlVlCrossDeductionTargetLeaveTypeId(
            $leaveType,
            $leaveTypeId,
            $isMonetization,
            $allowSlVlCrossDeduction,
            $sickLeaveTypeId,
            $vacationLeaveTypeId
        );
        if ($linkedLeaveTypeId === null) {
            return 0.0;
        }

        $balance = $this->findPreferredEmployeeLeaveBalanceRecord($employeeControlNo, $linkedLeaveTypeId);

        return round(max((float) ($balance?->balance ?? 0.0), 0.0), 3);
    }

    private function shouldLeaveTypeDeductVacationLeave(
        LeaveType $leaveType,
        int $leaveTypeId,
        bool $isMonetization,
        ?int $forcedLeaveTypeId,
        ?int $vacationLeaveTypeId
    ): bool {
        if ($vacationLeaveTypeId === null || $isMonetization) {
            return false;
        }

        $canonicalLeaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;
        if ($forcedLeaveTypeId !== null && $canonicalLeaveTypeId === $forcedLeaveTypeId) {
            return true;
        }

        return $this->shouldLeaveTypeUseVacationLeaveTopUpForScheduleExcess(
            $leaveType,
            $canonicalLeaveTypeId,
            $isMonetization,
            $vacationLeaveTypeId
        );
    }

    private function isSickLeaveType(?LeaveType $leaveType = null, ?int $leaveTypeId = null): bool
    {
        static $leaveTypeNameCache = [];

        $leaveTypeName = null;
        if ($leaveType instanceof LeaveType) {
            $leaveTypeName = trim((string) ($leaveType->name ?? ''));
        } elseif ($leaveTypeId !== null && $leaveTypeId > 0) {
            if (! array_key_exists($leaveTypeId, $leaveTypeNameCache)) {
                $leaveTypeNameCache[$leaveTypeId] = LeaveType::query()
                    ->whereKey((int) $leaveTypeId)
                    ->value('name');
            }

            $resolvedName = $leaveTypeNameCache[$leaveTypeId];
            $leaveTypeName = is_string($resolvedName) ? trim($resolvedName) : null;
        }

        return strcasecmp((string) ($leaveTypeName ?? ''), 'Sick Leave') === 0;
    }

    private function isVacationLeaveType(?LeaveType $leaveType = null, ?int $leaveTypeId = null): bool
    {
        static $leaveTypeNameCache = [];

        $leaveTypeName = null;
        if ($leaveType instanceof LeaveType) {
            $leaveTypeName = trim((string) ($leaveType->name ?? ''));
        } elseif ($leaveTypeId !== null && $leaveTypeId > 0) {
            if (! array_key_exists($leaveTypeId, $leaveTypeNameCache)) {
                $leaveTypeNameCache[$leaveTypeId] = LeaveType::query()
                    ->whereKey((int) $leaveTypeId)
                    ->value('name');
            }

            $resolvedName = $leaveTypeNameCache[$leaveTypeId];
            $leaveTypeName = is_string($resolvedName) ? trim($resolvedName) : null;
        }

        return strcasecmp((string) ($leaveTypeName ?? ''), 'Vacation Leave') === 0;
    }

    /**
     * @return array<int, array{leave_type_id:int, leave_type_name:string, days:float}>|JsonResponse
     */
    private function normalizeMonetizationLeaveCreditComponents(array $validated, ?LeaveType $fallbackLeaveType = null): array|JsonResponse
    {
        $rawComponents = $validated['monetization_leave_credits'] ?? null;
        if (! is_array($rawComponents) || $rawComponents === []) {
            $rawComponents = [[
                'leave_type_id' => $validated['leave_type_id'] ?? $fallbackLeaveType?->id,
                'days' => $validated['total_days'] ?? 0,
            ]];
        }

        $componentsByType = [];
        foreach ($rawComponents as $index => $rawComponent) {
            if (! is_array($rawComponent)) {
                return response()->json([
                    'message' => 'Invalid monetization leave credit entry.',
                    'errors' => [
                        "monetization_leave_credits.{$index}" => ['Each monetization leave credit entry must be an object.'],
                    ],
                ], 422);
            }

            $leaveTypeId = (int) ($rawComponent['leave_type_id'] ?? $rawComponent['leaveTypeId'] ?? 0);
            $days = round((float) ($rawComponent['days'] ?? $rawComponent['total_days'] ?? 0), 3);
            if ($days <= 0.0) {
                continue;
            }

            $leaveType = LeaveType::find($leaveTypeId);
            $eligibilityRestriction = $this->validateMonetizationLeaveTypeEligibility(
                $leaveType,
                "monetization_leave_credits.{$index}.leave_type_id"
            );
            if ($eligibilityRestriction instanceof JsonResponse) {
                return $eligibilityRestriction;
            }

            $canonicalLeaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;
            if (! array_key_exists($canonicalLeaveTypeId, $componentsByType)) {
                $componentsByType[$canonicalLeaveTypeId] = [
                    'leave_type_id' => $canonicalLeaveTypeId,
                    'leave_type_name' => (string) $leaveType->name,
                    'days' => 0.0,
                ];
            }

            $componentsByType[$canonicalLeaveTypeId]['days'] = round(
                (float) $componentsByType[$canonicalLeaveTypeId]['days'] + $days,
                3
            );
        }

        if ($componentsByType === []) {
            return response()->json([
                'message' => 'Select at least one leave type to monetize.',
                'errors' => [
                    'monetization_leave_credits' => ['Select at least one leave type to monetize.'],
                ],
            ], 422);
        }

        if (count($componentsByType) > 2) {
            return response()->json([
                'message' => 'Monetization may only include Vacation Leave and Sick Leave.',
                'errors' => [
                    'monetization_leave_credits' => ['Monetization may only include Vacation Leave and Sick Leave.'],
                ],
            ], 422);
        }

        $components = collect($componentsByType)
            ->sortBy(fn (array $component): int => $this->isVacationLeaveType(null, (int) $component['leave_type_id']) ? 0 : 1)
            ->values()
            ->all();

        $requestedDays = $this->sumMonetizationComponentDays($components);
        $declaredTotalDays = round((float) ($validated['total_days'] ?? 0), 3);
        if (abs($requestedDays - $declaredTotalDays) > 0.001) {
            return response()->json([
                'message' => 'Total monetization days must match the selected Vacation Leave and Sick Leave days.',
                'errors' => [
                    'total_days' => ['Total monetization days must match the selected Vacation Leave and Sick Leave days.'],
                ],
            ], 422);
        }

        $minimumRestriction = $this->validateMonetizationRequestMinimum($requestedDays);
        if ($minimumRestriction instanceof JsonResponse) {
            return $minimumRestriction;
        }

        return $components;
    }

    /**
     * @param  array<int, array{leave_type_id:int, leave_type_name:string, days:float}>  $components
     * @return array<int, array{leave_type_id:int, leave_type_name:string, days:float}>
     */
    private function serializeMonetizationLeaveCreditComponents(array $components): array
    {
        return array_values(array_map(static fn (array $component): array => [
            'leave_type_id' => (int) $component['leave_type_id'],
            'leave_type_name' => (string) $component['leave_type_name'],
            'days' => round((float) $component['days'], 3),
        ], $components));
    }

    /**
     * @return array<int, array{leave_type_id:int, leave_type_name:string, days:float}>
     */
    private function resolveStoredMonetizationLeaveCreditComponents(
        LeaveApplication $app,
        ?LeaveType $fallbackLeaveType = null
    ): array {
        $rawComponents = $app->monetization_leave_credits ?? null;
        if (is_string($rawComponents)) {
            $decodedComponents = json_decode($rawComponents, true);
            $rawComponents = json_last_error() === JSON_ERROR_NONE ? $decodedComponents : null;
        }

        $components = [];
        if (is_array($rawComponents)) {
            foreach ($rawComponents as $rawComponent) {
                if (! is_array($rawComponent)) {
                    continue;
                }

                $leaveTypeId = (int) ($rawComponent['leave_type_id'] ?? $rawComponent['leaveTypeId'] ?? 0);
                $days = round((float) ($rawComponent['days'] ?? $rawComponent['total_days'] ?? 0), 3);
                if ($leaveTypeId <= 0 || $days <= 0.0) {
                    continue;
                }

                $canonicalLeaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;
                $leaveTypeName = $this->trimNullableString($rawComponent['leave_type_name'] ?? null);
                if ($leaveTypeName === null) {
                    $leaveTypeName = LeaveType::query()->whereKey($canonicalLeaveTypeId)->value('name');
                }

                $components[] = [
                    'leave_type_id' => $canonicalLeaveTypeId,
                    'leave_type_name' => (string) ($leaveTypeName ?: 'Leave'),
                    'days' => $days,
                ];
            }
        }

        if ($components !== []) {
            return $this->serializeMonetizationLeaveCreditComponents($components);
        }

        $fallbackLeaveType ??= $app->leaveType instanceof LeaveType
            ? $app->leaveType
            : LeaveType::query()->find((int) $app->leave_type_id);
        $fallbackLeaveTypeId = (int) ($this->resolveCanonicalLeaveTypeId((int) ($fallbackLeaveType?->id ?? $app->leave_type_id)) ?? (int) $app->leave_type_id);

        if ($fallbackLeaveTypeId <= 0) {
            return [];
        }

        return [[
            'leave_type_id' => $fallbackLeaveTypeId,
            'leave_type_name' => (string) ($fallbackLeaveType?->name ?? 'Leave'),
            'days' => round((float) ($app->deductible_days ?? $app->total_days ?? 0), 3),
        ]];
    }

    /**
     * @param  array<int, array{leave_type_id:int, leave_type_name:string, days:float}>  $components
     */
    private function sumMonetizationComponentDays(array $components): float
    {
        return round(array_reduce(
            $components,
            static fn (float $carry, array $component): float => $carry + max((float) ($component['days'] ?? 0), 0.0),
            0.0
        ), 3);
    }

    /**
     * @param  array<int, array{leave_type_id:int, leave_type_name:string, days:float}>  $components
     */
    private function resolvePrimaryMonetizationLeaveTypeId(array $components, int $requestedLeaveTypeId): int
    {
        $requestedLeaveTypeId = $this->resolveCanonicalLeaveTypeId($requestedLeaveTypeId) ?? $requestedLeaveTypeId;
        foreach ($components as $component) {
            if ((int) $component['leave_type_id'] === $requestedLeaveTypeId) {
                return $requestedLeaveTypeId;
            }
        }

        return (int) ($components[0]['leave_type_id'] ?? $requestedLeaveTypeId);
    }

    /**
     * @param  array<int, array{leave_type_id:int, leave_type_name:string, days:float}>  $components
     */
    private function formatMonetizationComponentsLabel(array $components, bool $includeDays = true): string
    {
        if ($components === []) {
            return 'leave credits';
        }

        return collect($components)
            ->map(function (array $component) use ($includeDays): string {
                $label = (string) ($component['leave_type_name'] ?? 'Leave');
                if (! $includeDays) {
                    return $label;
                }

                return $label.' ('.self::formatDays((float) ($component['days'] ?? 0)).')';
            })
            ->implode(', ');
    }

    /**
     * @param  array<int, array{leave_type_id:int, leave_type_name:string, days:float}>  $components
     */
    private function monetizationComponentsRequireAttachment(array $components): bool
    {
        foreach ($components as $component) {
            if ((float) $component['days'] > LeaveApplication::MONETIZATION_ATTACHMENT_THRESHOLD_DAYS) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array{leave_type_id:int, leave_type_name:string, days:float}>  $components
     */
    private function validateMonetizationComponentBalances(string $employeeControlNo, array $components): ?JsonResponse
    {
        foreach ($components as $component) {
            $balance = $this->findPreferredEmployeeLeaveBalanceRecord(
                $employeeControlNo,
                (int) $component['leave_type_id']
            );
            $currentBalance = $balance ? (float) $balance->balance : 0.0;

            $restriction = $this->validateMonetizationBalanceRules(
                $currentBalance,
                (float) $component['days'],
                'monetization_leave_credits'
            );
            if ($restriction instanceof JsonResponse) {
                return $restriction;
            }
        }

        return null;
    }

    private function validateStoredMonetizationComponentBalances(LeaveApplication $app, ?LeaveType $fallbackLeaveType = null): ?JsonResponse
    {
        $employeeControlNo = $this->resolveApplicationBalanceOwnerControlNo($app);
        if ($employeeControlNo === null) {
            return response()->json([
                'message' => 'Unable to identify the employee leave balances for this monetization request.',
            ], 422);
        }

        return $this->validateMonetizationComponentBalances(
            $employeeControlNo,
            $this->resolveStoredMonetizationLeaveCreditComponents($app, $fallbackLeaveType)
        );
    }

    private function validateMonetizationLeaveTypeEligibility(?LeaveType $leaveType, string $errorKey = 'leave_type_id'): ?JsonResponse
    {
        $isEligibleMonetizationType = $leaveType instanceof LeaveType
            && (
                $this->isVacationLeaveType($leaveType, (int) $leaveType->id)
                || $this->isSickLeaveType($leaveType, (int) $leaveType->id)
            );

        if (! $isEligibleMonetizationType) {
            return response()->json([
                'message' => 'Monetization is only allowed for Vacation Leave or Sick Leave.',
                'errors' => [
                    $errorKey => ['Monetization is only allowed for Vacation Leave or Sick Leave.'],
                ],
            ], 422);
        }

        return null;
    }

    private function validateMonetizationRequestMinimum(float $requestedDays, string $errorKey = 'total_days'): ?JsonResponse
    {
        $normalizedRequestedDays = round(max($requestedDays, 0.0), 3);
        if ($normalizedRequestedDays + 1e-9 < LeaveApplication::MONETIZATION_MINIMUM_REQUEST_DAYS) {
            $minimumDays = self::formatDays(LeaveApplication::MONETIZATION_MINIMUM_REQUEST_DAYS);

            return response()->json([
                'message' => "A minimum of {$minimumDays} is required for monetization.",
                'errors' => [
                    $errorKey => ["A minimum of {$minimumDays} is required for monetization."],
                ],
            ], 422);
        }

        return null;
    }

    private function validateMonetizationPolicyRules(?LeaveType $leaveType, float $requestedDays): ?JsonResponse
    {
        $eligibilityRestriction = $this->validateMonetizationLeaveTypeEligibility($leaveType);
        if ($eligibilityRestriction instanceof JsonResponse) {
            return $eligibilityRestriction;
        }

        return $this->validateMonetizationRequestMinimum($requestedDays);
    }

    private function validateMonetizationBalanceRules(
        float $currentBalance,
        float $requestedDays,
        string $errorKey = 'total_days'
    ): ?JsonResponse {
        $normalizedCurrentBalance = round(max($currentBalance, 0.0), 3);
        $normalizedRequestedDays = round(max($requestedDays, 0.0), 3);
        $requiredMinimumBalance = LeaveApplication::MONETIZATION_MINIMUM_VACATION_LEAVE_BALANCE_DAYS;

        if ($normalizedCurrentBalance + 1e-9 < $requiredMinimumBalance) {
            return response()->json([
                'message' => 'At least '
                    .self::formatDays($requiredMinimumBalance)
                    .' of leave credits are required to apply monetization.',
                'errors' => [
                    $errorKey => [
                        'At least '
                        .self::formatDays($requiredMinimumBalance)
                        .' of leave credits are required. Current balance: '
                        .self::formatDays($normalizedCurrentBalance)
                        .'.',
                    ],
                ],
            ], 422);
        }

        if ($normalizedRequestedDays > $normalizedCurrentBalance + 1e-9) {
            return response()->json([
                'message' => 'Requested monetization days exceed available leave credits.',
                'errors' => [
                    $errorKey => [
                        'Requested monetization days ('
                        .self::formatDays($normalizedRequestedDays)
                        .') exceed available leave credits ('
                        .self::formatDays($normalizedCurrentBalance)
                        .').',
                    ],
                ],
            ], 422);
        }

        return null;
    }

    private function resolveMonetizationApprovalAvailableBalance(
        LeaveApplication $app,
        int $targetLeaveTypeId,
        ?LeaveType $sourceLeaveType = null,
        float $sourceDeductibleDays = 0.0,
        bool $sourceDeductsBalance = false
    ): float {
        $currentBalance = 0.0;
        if ($app->employee_control_no) {
            $currentBalance = (float) (
                $this->findPreferredEmployeeLeaveBalanceRecord(
                    (string) $app->employee_control_no,
                    $targetLeaveTypeId
                )?->balance ?? 0.0
            );
        } elseif ($app->applicant_admin_id) {
            $currentBalance = (float) (
                $this->findAdminEmployeeLeaveBalance(
                    (int) $app->applicant_admin_id,
                    $targetLeaveTypeId
                )?->balance ?? 0.0
            );
        }

        $sourceLeaveTypeId = $this->resolveCanonicalLeaveTypeId((int) ($app->leave_type_id ?? 0))
            ?? (int) ($app->leave_type_id ?? 0);
        $canonicalTargetLeaveTypeId = $this->resolveCanonicalLeaveTypeId($targetLeaveTypeId) ?? $targetLeaveTypeId;

        if (
            $sourceDeductsBalance
            && $sourceLeaveTypeId > 0
            && $sourceLeaveTypeId === $canonicalTargetLeaveTypeId
        ) {
            $currentBalance += $this->resolveStoredPrimaryLeaveDeduction(
                $app,
                $sourceLeaveType,
                $sourceDeductibleDays
            );
        }

        return round(max($currentBalance, 0.0), 3);
    }

    private function resolveTrackedLeaveBalanceBeforeApplicationDeduction(
        LeaveApplication $app,
        ?int $leaveTypeId,
        float $storedDeduction
    ): float {
        $resolvedLeaveTypeId = $leaveTypeId !== null
            ? ($this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId)
            : null;
        if ($resolvedLeaveTypeId === null || $resolvedLeaveTypeId <= 0) {
            return 0.0;
        }

        $employeeControlNo = $this->resolveApplicationBalanceOwnerControlNo($app);
        if ($employeeControlNo === null) {
            return round(max($storedDeduction, 0.0), 3);
        }

        $currentBalance = (float) (
            $this->findPreferredEmployeeLeaveBalanceRecord($employeeControlNo, $resolvedLeaveTypeId)?->balance ?? 0.0
        );

        return round(max($currentBalance + max($storedDeduction, 0.0), 0.0), 3);
    }

    private function resolvePendingTrackedLeaveBalanceAvailableToApplication(
        LeaveApplication $app,
        ?int $leaveTypeId,
        float $storedDeduction
    ): float {
        $resolvedLeaveTypeId = $leaveTypeId !== null
            ? ($this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId)
            : null;
        if ($resolvedLeaveTypeId === null || $resolvedLeaveTypeId <= 0) {
            return 0.0;
        }

        $employeeControlNo = $this->resolveApplicationBalanceOwnerControlNo($app);
        if ($employeeControlNo === null) {
            return round(max($storedDeduction, 0.0), 3);
        }

        $balanceSnapshot = $this->resolveEmployeeLeaveBalanceSnapshot($employeeControlNo, $resolvedLeaveTypeId);
        $availableBalance = (float) ($balanceSnapshot['available_balance'] ?? 0.0);

        return round(max($availableBalance + max($storedDeduction, 0.0), 0.0), 3);
    }

    private function resolveAttachmentStateFromRequest(
        Request $request,
        array $validated,
        ?bool $fallbackSubmitted = null,
        ?string $fallbackReference = null
    ): array {
        $submitted = $fallbackSubmitted === true;
        $reference = $this->trimNullableString($fallbackReference);

        $booleanKeys = [
            'attachment_submitted',
            'attachment_attached',
            'has_attachment',
            'with_attachment',
        ];
        foreach ($booleanKeys as $key) {
            if (! array_key_exists($key, $validated) && $request->input($key) === null) {
                continue;
            }

            $flag = $this->normalizeBooleanFlag(
                array_key_exists($key, $validated)
                    ? $validated[$key]
                    : $request->input($key)
            );

            if ($flag !== null) {
                $submitted = $flag;
            }
        }

        $referenceKeys = [
            'attachment_reference',
        ];
        foreach ($referenceKeys as $key) {
            $candidate = $this->trimNullableString(
                array_key_exists($key, $validated)
                    ? $validated[$key]
                    : $request->input($key)
            );

            if ($candidate !== null) {
                $reference = $candidate;
                $submitted = true;
                break;
            }
        }

        if ($request->hasFile('attachment')) {
            $uploadedFile = $request->file('attachment');
            if ($uploadedFile && $uploadedFile->isValid()) {
                $reference = $uploadedFile->store('leave-attachments');
                $submitted = true;
            }
        }

        if (! $submitted) {
            $reference = null;
        }

        return [
            'attachment_submitted' => $submitted,
            'attachment_reference' => $reference,
        ];
    }

    private function resolveAttachmentStateFromPayload(
        array $payload,
        ?bool $fallbackSubmitted = null,
        ?string $fallbackReference = null
    ): array {
        $submitted = $fallbackSubmitted === true;
        $reference = $this->trimNullableString($fallbackReference);

        $booleanKeys = [
            'attachment_submitted',
            'attachment_attached',
            'has_attachment',
            'with_attachment',
        ];
        foreach ($booleanKeys as $key) {
            if (! array_key_exists($key, $payload)) {
                continue;
            }

            $flag = $this->normalizeBooleanFlag($payload[$key]);
            if ($flag !== null) {
                $submitted = $flag;
            }
        }

        $referenceKeys = [
            'attachment_reference',
        ];
        foreach ($referenceKeys as $key) {
            if (! array_key_exists($key, $payload)) {
                continue;
            }

            $candidate = $this->trimNullableString($payload[$key]);
            if ($candidate !== null) {
                $reference = $candidate;
                $submitted = true;
                break;
            }
        }

        if ($reference !== null) {
            $submitted = true;
        } elseif (! $submitted) {
            $reference = null;
        }

        return [
            'attachment_submitted' => $submitted,
            'attachment_reference' => $reference,
        ];
    }

    private function applyRegularLeavePolicy(
        LeaveType $leaveType,
        float $totalDays,
        ?array $selectedDates,
        ?array $selectedDateCoverage,
        ?array $selectedDatePayStatus,
        string $payMode,
        bool $isMonetization,
        bool $attachmentSubmitted = false,
        ?string $attachmentReference = null,
        bool $enforceAttachment = true,
        mixed $filedAt = null,
        ?string $absenceStartDate = null,
        ?string $absenceEndDate = null,
        ?string $employeeControlNo = null,
        bool $allowPayStatusOverride = false,
        ?string $detailsOfLeave = null
    ): array|JsonResponse {
        $normalizedTotalDays = round(max((float) $totalDays, 0.0), 3);

        if ($isMonetization) {
            return [
                'pay_mode' => LeaveApplication::PAY_MODE_WITH_PAY,
                'selected_date_pay_status' => null,
                'deductible_days' => $normalizedTotalDays,
                'cto_deducted_hours' => null,
                'attachment_required' => false,
                'attachment_submitted' => false,
                'attachment_reference' => null,
            ];
        }

        $normalizedPayMode = $this->normalizePayMode($payMode, false);
        $normalizedSelectedDatePayStatus = is_array($selectedDatePayStatus)
            ? $selectedDatePayStatus
            : null;
        $normalizedSelectedDateCoverage = is_array($selectedDateCoverage)
            ? $selectedDateCoverage
            : null;

        $isSickLeave = $this->isSickLeaveType($leaveType, (int) $leaveType->id);
        $isVacationLeave = (int) $leaveType->id === $this->resolveVacationLeaveTypeId();
        $isCtoLeave = $this->isCtoLeaveType($leaveType, (int) $leaveType->id);
        $isForcedLeave = LeaveType::isForcedLeaveType($leaveType, (int) $leaveType->id);
        $isEventLeave = strtoupper(trim((string) ($leaveType->category ?? ''))) === LeaveType::CATEGORY_EVENT;
        $attachmentRequired = $isSickLeave
            ? $normalizedTotalDays >= 5.0
            : (bool) ($leaveType->requires_documents ?? false);

        if ($enforceAttachment && $attachmentRequired && ! $attachmentSubmitted) {
            $requiredDocumentMessage = $isSickLeave
                ? 'Medical certificate is required for Sick Leave applications of 5 days or more.'
                : 'Supporting document is required for the selected leave type.';

            return response()->json([
                'message' => $requiredDocumentMessage,
                'errors' => [
                    'attachment' => [$requiredDocumentMessage],
                ],
            ], 422);
        }

        $deductibleSelectedDates = $this->filterOutAbroadWeekendDates(
            $selectedDates,
            $leaveType,
            (int) $leaveType->id,
            $detailsOfLeave
        );

        if ($isForcedLeave) {
            $flValidation = $this->validateVacationLeaveAdvanceFilingPolicy(
                $selectedDates,
                $normalizedSelectedDatePayStatus,
                $normalizedPayMode,
                $filedAt,
                $allowPayStatusOverride,
                $leaveType,
                true
            );
            if ($flValidation instanceof JsonResponse) {
                return $flValidation;
            }

            $normalizedPayMode = LeaveApplication::PAY_MODE_WITH_PAY;

            $deductibleDays = $this->computeDeductibleDays(
                $normalizedTotalDays,
                $deductibleSelectedDates,
                $normalizedSelectedDatePayStatus,
                $normalizedSelectedDateCoverage,
                false,
                $normalizedPayMode,
                $employeeControlNo
            );

            if (! $attachmentRequired) {
                $attachmentSubmitted = false;
                $attachmentReference = null;
            }

            $ctoDeductedHours = null;
        } elseif ($isCtoLeave) {
            if ($normalizedPayMode === LeaveApplication::PAY_MODE_WITHOUT_PAY || $this->hasWithoutPaySelectedDates($normalizedSelectedDatePayStatus)) {
                return response()->json([
                    'message' => 'CTO applications must be availed with pay only.',
                    'errors' => [
                        'selected_date_pay_status' => ['CTO applications must be availed with pay only.'],
                    ],
                ], 422);
            }

            $ctoValidation = $this->validateCtoAvailmentPolicy(
                $normalizedTotalDays,
                $selectedDates,
                $normalizedSelectedDateCoverage,
                $filedAt
            );
            if ($ctoValidation instanceof JsonResponse) {
                return $ctoValidation;
            }

            $normalizedPayMode = LeaveApplication::PAY_MODE_WITH_PAY;
            $normalizedSelectedDatePayStatus = null;
            $deductibleDays = $this->computeDeductibleDays(
                $normalizedTotalDays,
                $deductibleSelectedDates,
                null,
                $normalizedSelectedDateCoverage,
                false,
                $normalizedPayMode,
                $employeeControlNo
            );

            if (! $attachmentRequired) {
                $attachmentSubmitted = false;
                $attachmentReference = null;
            }

            $ctoDeductedHours = $this->resolveCtoDeductedHours($deductibleDays);
        } elseif ($isEventLeave) {
            $normalizedPayMode = LeaveApplication::PAY_MODE_WITH_PAY;
            $normalizedSelectedDatePayStatus = null;

            $deductibleDays = $this->computeDeductibleDays(
                $normalizedTotalDays,
                $deductibleSelectedDates,
                null,
                $normalizedSelectedDateCoverage,
                false,
                $normalizedPayMode,
                $employeeControlNo
            );

            if (! $attachmentRequired) {
                $attachmentSubmitted = false;
                $attachmentReference = null;
            }

            $ctoDeductedHours = null;
        } elseif ($isSickLeave) {
            $graceWindowPayMode = $this->resolveSickLeavePayModeFromFilingWindow(
                $selectedDates,
                $filedAt,
                $absenceStartDate,
                $absenceEndDate
            );

            if ($graceWindowPayMode === LeaveApplication::PAY_MODE_WITHOUT_PAY && ! $allowPayStatusOverride) {
                $normalizedPayMode = LeaveApplication::PAY_MODE_WITHOUT_PAY;
                $normalizedSelectedDatePayStatus = null;
            } else {
                $normalizedSelectedDatePayStatus = $this->enforceAbroadWeekendWithoutPayStatus(
                    $selectedDates,
                    $normalizedSelectedDatePayStatus,
                    $normalizedPayMode,
                    $leaveType,
                    (int) $leaveType->id,
                    $detailsOfLeave
                );
            }

            $deductibleDays = $this->computeDeductibleDays(
                $normalizedTotalDays,
                $deductibleSelectedDates,
                $normalizedSelectedDatePayStatus,
                $normalizedSelectedDateCoverage,
                false,
                $normalizedPayMode,
                $employeeControlNo
            );
            $ctoDeductedHours = null;
        } elseif ($isVacationLeave) {
            $vlValidation = $this->validateVacationLeaveAdvanceFilingPolicy(
                $selectedDates,
                $normalizedSelectedDatePayStatus,
                $normalizedPayMode,
                $filedAt,
                $allowPayStatusOverride,
                $leaveType,
                true
            );
            if ($vlValidation instanceof JsonResponse) {
                return $vlValidation;
            }

            $normalizedSelectedDatePayStatus = $this->enforceAbroadWeekendWithoutPayStatus(
                $selectedDates,
                $normalizedSelectedDatePayStatus,
                $normalizedPayMode,
                $leaveType,
                (int) $leaveType->id,
                $detailsOfLeave
            );

            $deductibleDays = $this->computeDeductibleDays(
                $normalizedTotalDays,
                $deductibleSelectedDates,
                $normalizedSelectedDatePayStatus,
                $normalizedSelectedDateCoverage,
                false,
                $normalizedPayMode,
                $employeeControlNo
            );

            if (! $attachmentRequired) {
                $attachmentSubmitted = false;
                $attachmentReference = null;
            }

            $ctoDeductedHours = null;
        } else {
            $otherValidation = $this->validateVacationLeaveAdvanceFilingPolicy(
                $selectedDates,
                $normalizedSelectedDatePayStatus,
                $normalizedPayMode,
                $filedAt,
                $allowPayStatusOverride,
                $leaveType,
                true
            );
            if ($otherValidation instanceof JsonResponse) {
                return $otherValidation;
            }

            $normalizedSelectedDatePayStatus = $this->enforceAbroadWeekendWithoutPayStatus(
                $selectedDates,
                $normalizedSelectedDatePayStatus,
                $normalizedPayMode,
                $leaveType,
                (int) $leaveType->id,
                $detailsOfLeave
            );

            $deductibleDays = $this->computeDeductibleDays(
                $normalizedTotalDays,
                $deductibleSelectedDates,
                $normalizedSelectedDatePayStatus,
                $normalizedSelectedDateCoverage,
                false,
                $normalizedPayMode,
                $employeeControlNo
            );

            if (! $attachmentRequired) {
                $attachmentSubmitted = false;
                $attachmentReference = null;
            }

            $ctoDeductedHours = null;
        }

        $normalizedPayMode = $this->resolvePayModeFromSelectedDates(
            $selectedDates,
            $normalizedSelectedDatePayStatus,
            $normalizedPayMode
        );
        $normalizedSelectedDatePayStatus = $this->compactSelectedDatePayStatusMap(
            $normalizedSelectedDatePayStatus,
            $selectedDates,
            $normalizedPayMode
        );

        if (! $attachmentSubmitted) {
            $attachmentReference = null;
        }

        return [
            'pay_mode' => $normalizedPayMode,
            'selected_date_pay_status' => $normalizedSelectedDatePayStatus,
            'deductible_days' => round(max((float) $deductibleDays, 0.0), 3),
            'cto_deducted_hours' => $ctoDeductedHours !== null ? round(max((float) $ctoDeductedHours, 0.0), 2) : null,
            'attachment_required' => $attachmentRequired,
            'attachment_submitted' => $attachmentSubmitted,
            'attachment_reference' => $this->trimNullableString($attachmentReference),
        ];
    }

    private function resolveSickLeavePayModeFromFilingWindow(
        ?array $selectedDates,
        mixed $filedAt = null,
        ?string $absenceStartDate = null,
        ?string $absenceEndDate = null
    ): string {
        [$startDate, $lastAbsentDate] = $this->resolveSickLeaveAbsenceDateRange($selectedDates);
        if ($absenceStartDate !== null) {
            $startDate = $this->resolveIsoDate($absenceStartDate) ?? $startDate;
        }
        if ($absenceEndDate !== null) {
            $lastAbsentDate = $this->resolveIsoDate($absenceEndDate) ?? $lastAbsentDate;
        }
        if (! $startDate || ! $lastAbsentDate) {
            return LeaveApplication::PAY_MODE_WITH_PAY;
        }

        $filedDate = $this->resolvePolicyFilingDate($filedAt);
        if ($filedDate->lt($startDate)) {
            return LeaveApplication::PAY_MODE_WITH_PAY;
        }

        $workingDaysElapsed = $this->countWorkingDaysFromNextDay($lastAbsentDate, $filedDate);

        return $workingDaysElapsed <= 5
            ? LeaveApplication::PAY_MODE_WITH_PAY
            : LeaveApplication::PAY_MODE_WITHOUT_PAY;
    }

    private function hasWithoutPaySelectedDates(?array $selectedDatePayStatus): bool
    {
        if (! is_array($selectedDatePayStatus) || $selectedDatePayStatus === []) {
            return false;
        }

        foreach ($selectedDatePayStatus as $status) {
            if ($this->resolvePayModeFromStatusValue($status) === LeaveApplication::PAY_MODE_WITHOUT_PAY) {
                return true;
            }
        }

        return false;
    }

    private function validateCtoAvailmentPolicy(
        float $totalDays,
        ?array $selectedDates,
        ?array $selectedDateCoverage,
        mixed $filedAt = null
    ): ?JsonResponse {
        $normalizedDateKeys = $this->normalizeSelectedDateKeys($selectedDates);
        if ($normalizedDateKeys === []) {
            return response()->json([
                'message' => 'CTO applications require at least one selected availment date.',
                'errors' => [
                    'selected_dates' => ['CTO applications require at least one selected availment date.'],
                ],
            ], 422);
        }

        $coverageTotalDays = $this->computeCoverageDayTotal($normalizedDateKeys, $selectedDateCoverage);
        if (abs($coverageTotalDays - round(max($totalDays, 0.0), 2)) > 0.01) {
            return response()->json([
                'message' => 'CTO applications must use whole-day or half-day blocks only.',
                'errors' => [
                    'total_days' => ['CTO applications must use whole-day or half-day blocks only.'],
                ],
            ], 422);
        }

        $firstAvailmentDate = $this->resolveIsoDate($normalizedDateKeys[0]);
        if ($firstAvailmentDate === null) {
            return response()->json([
                'message' => 'The first CTO availment date is invalid.',
                'errors' => [
                    'selected_dates' => ['The first CTO availment date is invalid.'],
                ],
            ], 422);
        }

        $filedDate = $this->resolvePolicyFilingDate($filedAt);
        $workingDaysBeforeAvailment = $this->countWorkingDaysFromFiledDateBeforeDate($filedDate, $firstAvailmentDate);
        if ($workingDaysBeforeAvailment < self::CTO_MIN_WORKING_DAYS_BEFORE_AVAILMENT) {
            $message = 'CTO applications must be submitted at least '
                .self::CTO_MIN_WORKING_DAYS_BEFORE_AVAILMENT
                .' working days before the first availment date.';

            return response()->json([
                'message' => $message,
                'errors' => [
                    'start_date' => [$message],
                ],
            ], 422);
        }

        $maxConsecutiveDays = $this->calculateMaxConsecutiveDateSpan($normalizedDateKeys);
        if ($maxConsecutiveDays > 5) {
            return response()->json([
                'message' => 'CTO may only be availed for up to 5 consecutive days per application.',
                'errors' => [
                    'selected_dates' => ['CTO may only be availed for up to 5 consecutive days per application.'],
                ],
            ], 422);
        }

        return null;
    }

    private function validateVacationLeaveAdvanceFilingPolicy(
        ?array $selectedDates,
        ?array $selectedDatePayStatus,
        string $payMode,
        mixed $filedAt = null,
        bool $allowPayStatusOverride = false,
        ?LeaveType $leaveType = null,
        bool $enforceAdvanceFiling = true
    ): ?JsonResponse {
        if ($allowPayStatusOverride) {
            return null;
        }

        $normalizedDateKeys = $this->normalizeSelectedDateKeys($selectedDates);
        if ($normalizedDateKeys === []) {
            return null;
        }

        $filedDate = $this->resolvePolicyFilingDate($filedAt);
        $normalizedFiledDate = $filedDate->startOfDay();

        $shortNoticeDates = [];
        $latePastDates = [];

        foreach ($normalizedDateKeys as $dateKey) {
            $availmentDate = $this->resolveIsoDate($dateKey);
            if ($availmentDate === null) {
                continue;
            }

            $normalizedAvailmentDate = $availmentDate->startOfDay();

            $isWithPay = false;
            if (is_array($selectedDatePayStatus) && array_key_exists($dateKey, $selectedDatePayStatus)) {
                $statusVal = $selectedDatePayStatus[$dateKey];
                $resolvedMode = $this->resolvePayModeFromStatusValue($statusVal);
                if ($resolvedMode !== null) {
                    $isWithPay = $resolvedMode === LeaveApplication::PAY_MODE_WITH_PAY;
                } else {
                    $isWithPay = $statusVal === true || $statusVal === LeaveApplication::PAY_MODE_WITH_PAY;
                }
            } else {
                $isWithPay = $this->normalizePayMode($payMode, false) === LeaveApplication::PAY_MODE_WITH_PAY;
            }

            if ($normalizedAvailmentDate->lt($normalizedFiledDate)) {
                if ($isWithPay) {
                    $latePastDates[] = $availmentDate->format('M j, Y');
                }
            } elseif ($enforceAdvanceFiling) {
                $workingDaysBeforeAvailment = $this->countWorkingDaysFromFiledDateBeforeDate($filedDate, $availmentDate);

                if ($workingDaysBeforeAvailment < self::VL_MIN_WORKING_DAYS_BEFORE_AVAILMENT) {
                    if ($isWithPay) {
                        $shortNoticeDates[] = $availmentDate->format('M j, Y');
                    }
                }
            }
        }

        if (count($shortNoticeDates) > 0 && count($latePastDates) > 0) {
            $allFormattedDates = implode(', ', array_merge($latePastDates, $shortNoticeDates));
            $typeName = $leaveType?->name ?? 'Leave';
            $message = "{$typeName} for past dates or applied less than "
                .self::VL_MIN_WORKING_DAYS_BEFORE_AVAILMENT
                ." working days prior to the intended leave date must be filed as Without Pay (WOP). Please change the pay status for: {$allFormattedDates}.";

            return response()->json([
                'message' => $message,
                'errors' => [
                    'selected_date_pay_status' => [$message],
                ],
            ], 422);
        }

        if (count($shortNoticeDates) > 0) {
            $formattedDates = implode(', ', $shortNoticeDates);
            $typeName = $leaveType?->name ?? 'Leave';
            $message = "{$typeName} applied less than "
                .self::VL_MIN_WORKING_DAYS_BEFORE_AVAILMENT
                ." working days prior to the intended leave date must be filed as Without Pay (WOP). Please change the pay status for: {$formattedDates}.";

            return response()->json([
                'message' => $message,
                'errors' => [
                    'selected_date_pay_status' => [$message],
                ],
            ], 422);
        }

        if (count($latePastDates) > 0) {
            $formattedDates = implode(', ', $latePastDates);
            $typeName = $leaveType?->name ?? 'Leave';
            $message = "{$typeName} for past dates must be filed as Without Pay (WOP). Please change the pay status for: {$formattedDates}.";

            return response()->json([
                'message' => $message,
                'errors' => [
                    'selected_date_pay_status' => [$message],
                ],
            ], 422);
        }

        return null;
    }

    private function resolveCtoDeductedHours(float $deductibleDays): float
    {
        return round(max($deductibleDays, 0.0) * self::CTO_STANDARD_DAY_HOURS, 2);
    }

    private function resolveSickLeaveAbsenceDateRange(?array $selectedDates): array
    {
        if (! is_array($selectedDates) || $selectedDates === []) {
            return [null, null];
        }

        $earliest = null;
        $latest = null;

        foreach ($selectedDates as $rawDate) {
            $dateKey = trim((string) $rawDate);
            if ($dateKey === '') {
                continue;
            }

            try {
                $parsed = \Carbon\CarbonImmutable::parse($dateKey)->startOfDay();
            } catch (\Throwable) {
                continue;
            }

            if ($earliest === null || $parsed->lt($earliest)) {
                $earliest = $parsed;
            }

            if ($latest === null || $parsed->gt($latest)) {
                $latest = $parsed;
            }
        }

        return [$earliest, $latest];
    }

    private function resolveIsoDate(?string $rawDate): ?\Carbon\CarbonImmutable
    {
        $raw = trim((string) ($rawDate ?? ''));
        if ($raw === '') {
            return null;
        }

        try {
            return \Carbon\CarbonImmutable::parse($raw)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolvePolicyFilingDate(mixed $filedAt = null): \Carbon\CarbonImmutable
    {
        if ($filedAt instanceof \DateTimeInterface) {
            return \Carbon\CarbonImmutable::instance($filedAt)->startOfDay();
        }

        $raw = trim((string) ($filedAt ?? ''));
        if ($raw !== '') {
            try {
                return \Carbon\CarbonImmutable::parse($raw)->startOfDay();
            } catch (\Throwable) {
                // Fall back to now() when parsing fails.
            }
        }

        return \Carbon\CarbonImmutable::now()->startOfDay();
    }

    private function countWorkingDaysFromNextDay(
        \Carbon\CarbonImmutable $lastAbsentDate,
        \Carbon\CarbonImmutable $filedDate
    ): int {
        if ($filedDate->lte($lastAbsentDate)) {
            return 0;
        }

        $count = 0;
        $cursor = $lastAbsentDate->addDay()->startOfDay();
        $end = $filedDate->startOfDay();

        while ($cursor->lte($end)) {
            if ($cursor->isWeekday()) {
                $count++;
            }

            $cursor = $cursor->addDay();
        }

        return $count;
    }

    private function normalizeSelectedDateKeys(?array $selectedDates): array
    {
        if (! is_array($selectedDates) || $selectedDates === []) {
            return [];
        }

        $normalized = [];
        foreach ($selectedDates as $rawDate) {
            $dateKey = $this->normalizeDateKey($rawDate);
            if ($dateKey === null) {
                $dateKey = trim((string) $rawDate);
            }
            if ($dateKey === '') {
                continue;
            }

            $normalized[$dateKey] = true;
        }

        $normalizedKeys = array_keys($normalized);
        sort($normalizedKeys);

        return $normalizedKeys;
    }

    private function computeCoverageDayTotal(array $selectedDateKeys, ?array $selectedDateCoverage): float
    {
        if ($selectedDateKeys === []) {
            return 0.0;
        }

        $normalizedCoverage = $this->compactSelectedDateCoverageMap($selectedDateCoverage, $selectedDateKeys);
        $total = 0.0;
        foreach ($selectedDateKeys as $dateKey) {
            $coverage = strtolower(trim((string) ($normalizedCoverage[$dateKey] ?? 'whole')));
            $total += $coverage === 'half' ? 0.5 : 1.0;
        }

        return round($total, 2);
    }

    private function countWorkingDaysFromFiledDateBeforeDate(
        \Carbon\CarbonImmutable $filedDate,
        \Carbon\CarbonImmutable $targetDate
    ): int {
        $normalizedFiledDate = $filedDate->startOfDay();
        $normalizedTargetDate = $targetDate->startOfDay();
        if ($normalizedTargetDate->lte($normalizedFiledDate)) {
            return 0;
        }

        $workingDays = 0;
        $cursor = $normalizedFiledDate;

        while ($cursor->lt($normalizedTargetDate)) {
            if ($cursor->isWeekday()) {
                $workingDays++;
            }

            $cursor = $cursor->addDay();
        }

        return $workingDays;
    }

    private function nextDate(\Carbon\CarbonImmutable $date): \Carbon\CarbonImmutable
    {
        return $date->addDay()->startOfDay();
    }

    private function calculateMaxConsecutiveDateSpan(array $selectedDateKeys): int
    {
        if ($selectedDateKeys === []) {
            return 0;
        }

        $parsedDates = [];
        foreach ($selectedDateKeys as $dateKey) {
            $parsed = $this->resolveIsoDate($dateKey);
            if ($parsed === null) {
                continue;
            }

            $parsedDates[] = $parsed->startOfDay();
        }

        if ($parsedDates === []) {
            return 0;
        }

        usort(
            $parsedDates,
            static fn (\Carbon\CarbonImmutable $left, \Carbon\CarbonImmutable $right): int => $left->getTimestamp() <=> $right->getTimestamp()
        );

        $maxStreak = 1;
        $currentStreak = 1;

        for ($index = 1, $count = count($parsedDates); $index < $count; $index++) {
            $expectedNextDate = $this->nextDate($parsedDates[$index - 1]);
            if ($parsedDates[$index]->equalTo($expectedNextDate)) {
                $currentStreak++;
            } else {
                $currentStreak = 1;
            }

            if ($currentStreak > $maxStreak) {
                $maxStreak = $currentStreak;
            }
        }

        return $maxStreak;
    }

    private function buildSickLeavePayStatusOverrides(
        ?array $selectedDates,
        ?array $selectedDateCoverage,
        float $totalDays,
        float $withPayCap = 5.0,
        ?string $employeeControlNo = null
    ): ?array {
        if (! is_array($selectedDates) || $selectedDates === []) {
            return null;
        }

        $resolvedDates = [];
        foreach ($selectedDates as $rawDate) {
            $dateKey = $this->normalizeDateKey($rawDate);
            if ($dateKey === null) {
                $dateKey = trim((string) $rawDate);
            }
            if ($dateKey === '') {
                continue;
            }

            $resolvedDates[$dateKey] = true;
        }

        $resolvedDates = array_keys($resolvedDates);
        sort($resolvedDates);

        if ($resolvedDates === []) {
            return null;
        }

        $coverageWeights = $this->resolveDateCoverageWeights(
            $resolvedDates,
            $selectedDateCoverage,
            $totalDays,
            $employeeControlNo
        );

        $remainingWithPay = round(max($withPayCap, 0.0), 3);
        $statusOverrides = [];

        foreach ($resolvedDates as $dateKey) {
            $weight = round(max((float) ($coverageWeights[$dateKey] ?? 1.0), 0.0), 3);
            if ($weight <= 0) {
                $statusOverrides[$dateKey] = LeaveApplication::PAY_MODE_WITHOUT_PAY;

                continue;
            }

            if ($remainingWithPay <= 0.0) {
                $statusOverrides[$dateKey] = LeaveApplication::PAY_MODE_WITHOUT_PAY;

                continue;
            }

            if ($remainingWithPay + 1e-9 < $weight) {
                $statusOverrides[$dateKey] = LeaveApplication::PAY_MODE_WITHOUT_PAY;

                continue;
            }

            $statusOverrides[$dateKey] = LeaveApplication::PAY_MODE_WITH_PAY;
            $remainingWithPay = round(max($remainingWithPay - $weight, 0.0), 3);
        }

        return $statusOverrides;
    }

    private function resolveCreditBasedPayAllocation(
        ?array $selectedDates,
        ?array $selectedDateCoverage,
        float $totalDays,
        float $availableCredits,
        ?array $preferredSelectedDatePayStatus = null,
        ?string $employeeControlNo = null,
        ?LeaveType $leaveType = null,
        ?string $detailsOfLeave = null,
        bool $allowSlVlCrossDeduction = false,
        ?float $crossDeductionAvailableCredits = null
    ): array {
        $normalizedTotalDays = round(max($totalDays, 0.0), 3);
        $normalizedAvailableCredits = round(max($availableCredits, 0.0), 3);
        $normalizedCrossDeductionAvailableCredits = round(max((float) ($crossDeductionAvailableCredits ?? 0.0), 0.0), 3);
        $canUseSlVlCrossDeductionCredits = $allowSlVlCrossDeduction
            && $normalizedCrossDeductionAvailableCredits > 0.0
            && $leaveType instanceof LeaveType
            && $this->resolveSlVlCrossDeductionTargetLeaveTypeId(
                $leaveType,
                (int) ($leaveType->id ?? 0),
                false,
                true,
                $this->resolveSickLeaveTypeId(),
                $this->resolveVacationLeaveTypeId()
            ) !== null;

        if (
            $normalizedTotalDays <= 0.0
            || ($normalizedAvailableCredits <= 0.0 && ! $canUseSlVlCrossDeductionCredits)
        ) {
            return [
                'pay_mode' => LeaveApplication::PAY_MODE_WITHOUT_PAY,
                'selected_date_pay_status' => null,
                'deductible_days' => 0.0,
            ];
        }

        $preferredCompactedPayStatus = $this->enforceAbroadWeekendWithoutPayStatus(
            $selectedDates,
            $preferredSelectedDatePayStatus,
            LeaveApplication::PAY_MODE_WITH_PAY,
            $leaveType,
            $leaveType?->id !== null ? (int) $leaveType->id : null,
            $detailsOfLeave
        );
        $preferredPayMode = $this->resolvePayModeFromSelectedDates(
            $selectedDates,
            $preferredCompactedPayStatus,
            LeaveApplication::PAY_MODE_WITH_PAY
        );
        $preferredCompactedPayStatus = $this->compactSelectedDatePayStatusMap(
            $preferredCompactedPayStatus,
            $selectedDates,
            $preferredPayMode
        );

        $deductibleSelectedDates = $this->filterOutAbroadWeekendDates(
            $selectedDates,
            $leaveType,
            $leaveType?->id !== null ? (int) $leaveType->id : null,
            $detailsOfLeave
        );

        $preferredDeductibleDays = $this->computeDeductibleDays(
            $normalizedTotalDays,
            $deductibleSelectedDates,
            $preferredCompactedPayStatus,
            $selectedDateCoverage,
            false,
            $preferredPayMode,
            $employeeControlNo
        );
        $combinedAvailableCredits = round($normalizedAvailableCredits + $normalizedCrossDeductionAvailableCredits, 3);

        if (
            $normalizedAvailableCredits + 1e-9 >= $normalizedTotalDays
            || $preferredDeductibleDays <= $normalizedAvailableCredits + 1e-9
            || (
                $preferredDeductibleDays > 0.0
                && $canUseSlVlCrossDeductionCredits
                && $combinedAvailableCredits > $normalizedAvailableCredits + 1e-9
                && $preferredDeductibleDays <= $combinedAvailableCredits + 1e-9
            )
        ) {
            if ($preferredDeductibleDays <= 0.0) {
                return [
                    'pay_mode' => LeaveApplication::PAY_MODE_WITHOUT_PAY,
                    'selected_date_pay_status' => null,
                    'deductible_days' => 0.0,
                ];
            }

            return [
                'pay_mode' => $preferredPayMode,
                'selected_date_pay_status' => $preferredCompactedPayStatus,
                'deductible_days' => round(max($preferredDeductibleDays, 0.0), 3),
            ];
        }

        if (! is_array($selectedDates) || $selectedDates === []) {
            $availableCreditCap = $canUseSlVlCrossDeductionCredits
                ? round(min($normalizedTotalDays, $combinedAvailableCredits), 3)
                : $normalizedAvailableCredits;

            if ($availableCreditCap <= 0.0) {
                return [
                    'pay_mode' => LeaveApplication::PAY_MODE_WITHOUT_PAY,
                    'selected_date_pay_status' => null,
                    'deductible_days' => 0.0,
                ];
            }

            return [
                'pay_mode' => LeaveApplication::PAY_MODE_WITH_PAY,
                'selected_date_pay_status' => null,
                'deductible_days' => $availableCreditCap,
            ];
        }

        $payStatusOverrides = $this->buildSickLeavePayStatusOverrides(
            $selectedDates,
            $selectedDateCoverage,
            $normalizedTotalDays,
            $normalizedAvailableCredits,
            $employeeControlNo
        );
        $compactedPayStatusOverrides = $this->enforceAbroadWeekendWithoutPayStatus(
            $selectedDates,
            $payStatusOverrides,
            LeaveApplication::PAY_MODE_WITH_PAY,
            $leaveType,
            $leaveType?->id !== null ? (int) $leaveType->id : null,
            $detailsOfLeave
        );
        $resolvedPayMode = $this->resolvePayModeFromSelectedDates(
            $selectedDates,
            $compactedPayStatusOverrides,
            LeaveApplication::PAY_MODE_WITH_PAY
        );
        $compactedPayStatusOverrides = $this->compactSelectedDatePayStatusMap(
            $compactedPayStatusOverrides,
            $selectedDates,
            $resolvedPayMode
        );

        $deductibleDays = $this->computeDeductibleDays(
            $normalizedTotalDays,
            $deductibleSelectedDates,
            $compactedPayStatusOverrides,
            $selectedDateCoverage,
            false,
            $resolvedPayMode,
            $employeeControlNo
        );

        if ($deductibleDays > $normalizedAvailableCredits) {
            $deductibleDays = $normalizedAvailableCredits;
        }

        if ($deductibleDays <= 0.0) {
            return [
                'pay_mode' => LeaveApplication::PAY_MODE_WITHOUT_PAY,
                'selected_date_pay_status' => null,
                'deductible_days' => 0.0,
            ];
        }

        return [
            'pay_mode' => $resolvedPayMode,
            'selected_date_pay_status' => $compactedPayStatusOverrides,
            'deductible_days' => round(max($deductibleDays, 0.0), 3),
        ];
    }

    private function resolveDateCoverageWeights(
        array $selectedDates,
        ?array $selectedDateCoverage,
        float $totalDays,
        ?string $employeeControlNo = null
    ): array {
        $resolvedDates = [];
        foreach ($selectedDates as $rawDate) {
            $dateKey = $this->normalizeDateKey($rawDate);
            if ($dateKey === null) {
                $dateKey = trim((string) $rawDate);
            }
            if ($dateKey === '') {
                continue;
            }

            $resolvedDates[$dateKey] = true;
        }

        $resolvedDates = array_keys($resolvedDates);
        sort($resolvedDates);

        if ($resolvedDates === []) {
            return [];
        }

        $coverageMap = is_array($selectedDateCoverage) ? $selectedDateCoverage : [];
        $hasCoverageOverrides = $coverageMap !== [];

        $defaultWholeDayWeight = $this->workScheduleService()->resolveCoverageDeductionDays('whole', $employeeControlNo);
        $defaultHalfDayWeight = $this->workScheduleService()->resolveCoverageDeductionDays('half', $employeeControlNo);
        $defaultCoverageWeight = $defaultWholeDayWeight;
        $dateCount = count($resolvedDates);
        if ($dateCount > 0) {
            $halfMatch = abs(($dateCount * $defaultHalfDayWeight) - $totalDays) < 0.00001;
            $wholeMatch = abs(((float) $dateCount) - $totalDays) < 0.00001;
            if ($halfMatch) {
                $defaultCoverageWeight = $defaultHalfDayWeight;
            } elseif (! $wholeMatch) {
                $defaultCoverageWeight = round(max(min($totalDays / $dateCount, $defaultWholeDayWeight), $defaultHalfDayWeight), 3);
            }
        }

        $weights = [];
        foreach ($resolvedDates as $dateKey) {
            $hasCoverageValue = array_key_exists($dateKey, $coverageMap);
            $coverage = strtolower(trim((string) ($coverageMap[$dateKey] ?? '')));
            if ($coverage === 'half') {
                $weights[$dateKey] = $defaultHalfDayWeight;

                continue;
            }

            if ($coverage === 'whole') {
                $weights[$dateKey] = $defaultWholeDayWeight;

                continue;
            }

            if ($hasCoverageOverrides && ! $hasCoverageValue) {
                $weights[$dateKey] = $defaultWholeDayWeight;

                continue;
            }

            $weights[$dateKey] = $defaultCoverageWeight;
        }

        return $weights;
    }

    private function normalizeDateKey(mixed $rawDate): ?string
    {
        if ($rawDate === null || $rawDate === '') {
            return null;
        }

        if ($rawDate instanceof \DateTimeInterface) {
            return \Carbon\CarbonImmutable::instance($rawDate)->toDateString();
        }

        $raw = trim((string) $rawDate);
        if ($raw === '') {
            return null;
        }

        // Keep short numeric indexes (e.g. "0", "1") available for selected-date lookup mapping.
        if (preg_match('/^\d+$/', $raw) === 1 && strlen($raw) <= 3) {
            return null;
        }

        try {
            return \Carbon\CarbonImmutable::parse($raw)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function normalizePayMode(mixed $payMode, bool $isMonetization = false): string
    {
        if ($isMonetization) {
            return LeaveApplication::PAY_MODE_WITH_PAY;
        }

        $normalized = strtoupper(trim((string) ($payMode ?? LeaveApplication::PAY_MODE_WITH_PAY)));
        if (in_array($normalized, [LeaveApplication::PAY_MODE_WITH_PAY, LeaveApplication::PAY_MODE_WITHOUT_PAY], true)) {
            return $normalized;
        }

        return LeaveApplication::PAY_MODE_WITH_PAY;
    }

    private function resolveRequestedPayMode(
        Request $request,
        array $validated,
        bool $isMonetization = false,
        mixed $fallback = null
    ): string {
        if ($isMonetization) {
            return LeaveApplication::PAY_MODE_WITH_PAY;
        }

        $explicitPayMode = array_key_exists('pay_mode', $validated)
            ? $validated['pay_mode']
            : $request->input('pay_mode');
        if ($explicitPayMode !== null && trim((string) $explicitPayMode) !== '') {
            return $this->normalizePayMode($explicitPayMode);
        }

        $withoutPayFlag = $this->normalizeBooleanFlag(
            array_key_exists('without_pay', $validated)
                ? $validated['without_pay']
                : $request->input('without_pay')
        );
        if ($withoutPayFlag !== null) {
            return $withoutPayFlag
                ? LeaveApplication::PAY_MODE_WITHOUT_PAY
                : LeaveApplication::PAY_MODE_WITH_PAY;
        }

        $withPayFlag = $this->normalizeBooleanFlag(
            array_key_exists('with_pay', $validated)
                ? $validated['with_pay']
                : $request->input('with_pay')
        );
        if ($withPayFlag !== null) {
            return $withPayFlag
                ? LeaveApplication::PAY_MODE_WITH_PAY
                : LeaveApplication::PAY_MODE_WITHOUT_PAY;
        }

        $payStatusMode = $this->resolvePayModeFromStatusValue(
            array_key_exists('pay_status', $validated)
                ? $validated['pay_status']
                : ($request->input('pay_status') ?? $request->input('payStatus'))
        );
        if ($payStatusMode !== null) {
            return $payStatusMode;
        }

        $selectedDatePayStatus = array_key_exists('selected_date_pay_status', $validated)
            ? $validated['selected_date_pay_status']
            : ($request->input('selected_date_pay_status') ?? $request->input('selectedDatePayStatus'));

        if (is_array($selectedDatePayStatus) && $selectedDatePayStatus !== []) {
            $hasWithPay = false;
            $hasWithoutPay = false;

            foreach ($selectedDatePayStatus as $value) {
                $mode = $this->resolvePayModeFromStatusValue($value);
                if ($mode === LeaveApplication::PAY_MODE_WITH_PAY) {
                    $hasWithPay = true;
                } elseif ($mode === LeaveApplication::PAY_MODE_WITHOUT_PAY) {
                    $hasWithoutPay = true;
                }
            }

            if ($hasWithoutPay && ! $hasWithPay) {
                return LeaveApplication::PAY_MODE_WITHOUT_PAY;
            }

            if ($hasWithPay) {
                return LeaveApplication::PAY_MODE_WITH_PAY;
            }
        }

        return $this->normalizePayMode($fallback);
    }

    private function resolvePayModeFromStatusValue(mixed $value): ?string
    {
        $normalized = strtolower(trim((string) $value));
        if ($normalized === '') {
            return null;
        }

        $normalized = str_replace(['_', '-'], ' ', $normalized);
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;

        if (in_array($normalized, ['wop', 'without pay', 'withoutpay', 'unpaid', 'no pay'], true)) {
            return LeaveApplication::PAY_MODE_WITHOUT_PAY;
        }

        if (in_array($normalized, ['wp', 'with pay', 'withpay', 'paid'], true)) {
            return LeaveApplication::PAY_MODE_WITH_PAY;
        }

        return null;
    }

    private function normalizeVacationDetailValue(mixed $value): ?string
    {
        $normalized = strtolower(trim((string) ($value ?? '')));
        if ($normalized === '') {
            return null;
        }

        $normalized = preg_replace('/[^a-z0-9]+/', ' ', $normalized) ?? $normalized;
        $normalized = trim($normalized);
        if ($normalized === '') {
            return null;
        }

        if (str_contains($normalized, 'abroad')) {
            return 'Abroad';
        }

        if (str_contains($normalized, 'within') && str_contains($normalized, 'philippines')) {
            return 'Within the Philippines';
        }

        return null;
    }

    private function resolveVacationDetailFromDetailsOfLeave(mixed $detailsOfLeave): ?string
    {
        $normalizedPayload = $this->normalizeDetailsOfLeavePayload($detailsOfLeave);
        if (! is_array($normalizedPayload)) {
            return null;
        }

        return $this->normalizeVacationDetailValue($normalizedPayload['vacation_detail'] ?? null);
    }

    private function shouldForceAbroadWeekendWithoutPay(
        ?LeaveType $leaveType = null,
        ?int $leaveTypeId = null,
        mixed $detailsOfLeave = null
    ): bool {
        $resolvedLeaveTypeId = $leaveTypeId !== null && $leaveTypeId > 0
            ? $leaveTypeId
            : (($leaveType?->id !== null && (int) $leaveType->id > 0) ? (int) $leaveType->id : null);

        $isEligibleLeaveType = $this->isVacationLeaveType($leaveType, $resolvedLeaveTypeId)
            || LeaveType::isSpecialPrivilegeType($leaveType, $resolvedLeaveTypeId);

        if (! $isEligibleLeaveType) {
            return false;
        }

        return $this->resolveVacationDetailFromDetailsOfLeave($detailsOfLeave) === 'Abroad';
    }

    private function isWeekendDateKey(string $dateKey): bool
    {
        try {
            $dayOfWeek = \Carbon\CarbonImmutable::parse($dateKey)->dayOfWeek;
        } catch (\Throwable) {
            return false;
        }

        return $dayOfWeek === 0 || $dayOfWeek === 6;
    }

    private function enforceAbroadWeekendWithoutPayStatus(
        ?array $selectedDates,
        ?array $selectedDatePayStatus,
        string $payMode,
        ?LeaveType $leaveType = null,
        ?int $leaveTypeId = null,
        mixed $detailsOfLeave = null
    ): ?array {
        return $this->compactSelectedDatePayStatusMap(
            $selectedDatePayStatus,
            $selectedDates,
            $payMode
        );
    }

    private function filterOutAbroadWeekendDates(
        ?array $selectedDates,
        ?LeaveType $leaveType = null,
        ?int $leaveTypeId = null,
        mixed $detailsOfLeave = null
    ): ?array {
        if (! $this->shouldForceAbroadWeekendWithoutPay($leaveType, $leaveTypeId, $detailsOfLeave)) {
            return $selectedDates;
        }

        if (! is_array($selectedDates) || $selectedDates === []) {
            return $selectedDates;
        }

        $filteredDates = [];
        foreach ($selectedDates as $rawDate) {
            $dateKey = $this->normalizeDateKey($rawDate) ?? trim((string) $rawDate);
            if ($dateKey !== '' && $this->isWeekendDateKey($dateKey)) {
                continue;
            }
            $filteredDates[] = $rawDate;
        }

        return $filteredDates;
    }

    private function resolvePayModeFromSelectedDates(
        ?array $selectedDates,
        ?array $selectedDatePayStatus,
        string $fallbackPayMode
    ): string {
        $normalizedFallbackPayMode = $this->normalizePayMode($fallbackPayMode, false);
        $selectedDateStatusMap = is_array($selectedDatePayStatus) ? $selectedDatePayStatus : [];
        if (! is_array($selectedDates) || $selectedDates === []) {
            return $normalizedFallbackPayMode;
        }

        $selectedDateLookup = [];
        foreach ($selectedDates as $rawDate) {
            $dateKey = $this->normalizeDateKey($rawDate) ?? trim((string) $rawDate);
            if ($dateKey === '') {
                continue;
            }

            $selectedDateLookup[$dateKey] = true;
            $resolvedMode = $this->resolvePayModeFromStatusValue($selectedDateStatusMap[$dateKey] ?? null)
                ?? $normalizedFallbackPayMode;
            if ($resolvedMode === LeaveApplication::PAY_MODE_WITH_PAY) {
                return LeaveApplication::PAY_MODE_WITH_PAY;
            }
        }

        return $selectedDateLookup === []
            ? $normalizedFallbackPayMode
            : LeaveApplication::PAY_MODE_WITHOUT_PAY;
    }

    private function normalizeBooleanFlag(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (float) $value !== 0.0;
        }

        $normalized = strtolower(trim((string) $value));
        if ($normalized === '') {
            return null;
        }

        if (in_array($normalized, ['1', 'true', 'yes', 'y', 'on'], true)) {
            return true;
        }

        if (in_array($normalized, ['0', 'false', 'no', 'n', 'off'], true)) {
            return false;
        }

        return null;
    }

    private function resolveRequestSlVlCrossDeductionFlag(
        Request $request,
        array $validated,
        ?bool $fallback = null
    ): bool {
        $candidateKeys = [
            'allow_sl_vl_cross_deduction',
            'allowSlVlCrossDeduction',
            'use_other_sl_vl_balance',
            'useOtherSlVlBalance',
        ];

        foreach ($candidateKeys as $key) {
            $value = array_key_exists($key, $validated)
                ? $validated[$key]
                : $request->input($key);
            if ($value === null) {
                continue;
            }

            $normalizedFlag = $this->normalizeBooleanFlag($value);
            if ($normalizedFlag !== null) {
                return $normalizedFlag;
            }
        }

        return $fallback === true;
    }

    private function resolvePayloadSlVlCrossDeductionFlag(array $payload, ?bool $fallback = null): bool
    {
        $candidateKeys = [
            'allow_sl_vl_cross_deduction',
            'allowSlVlCrossDeduction',
            'use_other_sl_vl_balance',
            'useOtherSlVlBalance',
        ];

        foreach ($candidateKeys as $key) {
            if (! array_key_exists($key, $payload)) {
                continue;
            }

            $normalizedFlag = $this->normalizeBooleanFlag($payload[$key]);
            if ($normalizedFlag !== null) {
                return $normalizedFlag;
            }
        }

        return $fallback === true;
    }

    private function normalizeSelectedDatePayStatusMap(mixed $value): ?array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $value = $decoded;
            }
        }

        if (! is_array($value) || $value === []) {
            return null;
        }

        $normalized = [];
        foreach ($value as $rawDate => $rawStatus) {
            $dateKey = $this->normalizeDateKey($rawDate);
            if ($dateKey === null) {
                $dateKey = trim((string) $rawDate);
            }
            if ($dateKey === '') {
                continue;
            }

            $resolvedMode = $this->resolvePayModeFromStatusValue($rawStatus);
            if ($resolvedMode === null) {
                continue;
            }

            $normalized[$dateKey] = $resolvedMode;
        }

        if ($normalized === []) {
            return null;
        }

        ksort($normalized);

        return $normalized;
    }

    private function normalizeSelectedDateCoverageValue(mixed $value): ?string
    {
        $normalized = strtolower(trim((string) $value));
        if ($normalized === '') {
            return null;
        }

        $normalized = str_replace([' ', '-'], '_', $normalized);
        if (in_array($normalized, ['whole', 'whole_day', 'wholeday'], true)) {
            return 'whole';
        }

        if (in_array($normalized, ['half', 'half_day', 'halfday'], true)) {
            return 'half';
        }

        return $this->normalizeSelectedDateHalfDayPortionValue($value) !== null ? 'half' : null;
    }

    private function normalizeSelectedDateHalfDayPortionValue(mixed $value): ?string
    {
        $normalized = strtoupper(str_replace([' ', '-', '_', '(', ')'], '', trim((string) $value)));
        if ($normalized === '') {
            return null;
        }

        return match ($normalized) {
            'AM', 'MORNING', 'HALFDAYAM', 'HALFAM' => 'AM',
            'PM', 'AFTERNOON', 'HALFDAYPM', 'HALFPM' => 'PM',
            default => null,
        };
    }

    private function normalizeSelectedDateCoverageMap(mixed $value): ?array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $value = $decoded;
            }
        }

        if (! is_array($value) || $value === []) {
            return null;
        }

        $normalized = [];
        foreach ($value as $rawDate => $rawCoverage) {
            $dateKey = $this->normalizeDateKey($rawDate);
            if ($dateKey === null) {
                $dateKey = trim((string) $rawDate);
            }
            if ($dateKey === '') {
                continue;
            }

            $coverage = $this->normalizeSelectedDateCoverageValue($rawCoverage);
            if ($coverage === null) {
                continue;
            }

            $normalized[$dateKey] = $coverage;
        }

        if ($normalized === []) {
            return null;
        }

        ksort($normalized);

        return $normalized;
    }

    private function normalizeSelectedDateHalfDayPortionMap(mixed $value): ?array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $value = $decoded;
            }
        }

        if (! is_array($value) || $value === []) {
            return null;
        }

        $normalized = [];
        foreach ($value as $rawDate => $rawPortion) {
            $dateKey = $this->normalizeDateKey($rawDate);
            if ($dateKey === null) {
                $dateKey = trim((string) $rawDate);
            }
            if ($dateKey === '') {
                continue;
            }

            $portion = $this->normalizeSelectedDateHalfDayPortionValue($rawPortion);
            if ($portion === null) {
                continue;
            }

            $normalized[$dateKey] = $portion;
        }

        if ($normalized === []) {
            return null;
        }

        ksort($normalized);

        return $normalized;
    }

    private function compactSelectedDateHalfDayPortionMap(
        ?array $selectedDateHalfDayPortion,
        ?array $selectedDates
    ): ?array {
        if (! is_array($selectedDateHalfDayPortion) || $selectedDateHalfDayPortion === []) {
            return null;
        }

        $dateSet = [];
        $selectedDateLookup = [];
        if (is_array($selectedDates)) {
            foreach ($selectedDates as $index => $rawDate) {
                $rawKey = trim((string) $rawDate);
                if ($rawKey === '') {
                    continue;
                }

                $dateKey = $this->normalizeDateKey($rawDate);
                if ($dateKey === null) {
                    $dateKey = $rawKey;
                }

                $dateSet[$dateKey] = true;
                $selectedDateLookup[(string) $index] = $dateKey;
                $selectedDateLookup[$rawKey] = $dateKey;
            }
        }
        $restrictToSelectedDates = $dateSet !== [];

        $compacted = [];
        foreach ($selectedDateHalfDayPortion as $rawDate => $rawPortion) {
            $rawKey = trim((string) $rawDate);
            $dateKey = $this->normalizeDateKey($rawDate);
            if ($dateKey === null && $rawKey !== '' && array_key_exists($rawKey, $selectedDateLookup)) {
                $dateKey = $selectedDateLookup[$rawKey];
            }
            if ($dateKey === null) {
                $dateKey = $rawKey;
            }
            if ($dateKey === '') {
                continue;
            }

            if ($restrictToSelectedDates && ! array_key_exists($dateKey, $dateSet)) {
                continue;
            }

            $portion = $this->normalizeSelectedDateHalfDayPortionValue($rawPortion);
            if ($portion === null) {
                continue;
            }

            $compacted[$dateKey] = $portion;
        }

        if ($compacted === []) {
            return null;
        }

        ksort($compacted);

        return $compacted;
    }

    private function mergeSelectedDateHalfDayPortionMaps(?array $primaryMap, ?array $fallbackMap): ?array
    {
        $resolvedMap = [];
        if (is_array($fallbackMap) && $fallbackMap !== []) {
            $resolvedMap = $fallbackMap;
        }

        if (is_array($primaryMap) && $primaryMap !== []) {
            foreach ($primaryMap as $dateKey => $portion) {
                $resolvedMap[$dateKey] = $portion;
            }
        }

        if ($resolvedMap === []) {
            return null;
        }

        ksort($resolvedMap);

        return $resolvedMap;
    }

    private function synchronizeSelectedDateCoverageMetadata(
        ?array $selectedDateCoverage,
        ?array $selectedDateHalfDayPortion,
        ?array $selectedDates
    ): array {
        $resolvedCoverage = $this->compactSelectedDateCoverageMap($selectedDateCoverage, $selectedDates);
        $resolvedHalfDayPortion = $this->compactSelectedDateHalfDayPortionMap($selectedDateHalfDayPortion, $selectedDates);

        if (is_array($resolvedHalfDayPortion) && $resolvedHalfDayPortion !== []) {
            $coverageMap = is_array($resolvedCoverage) ? $resolvedCoverage : [];
            foreach (array_keys($resolvedHalfDayPortion) as $dateKey) {
                $coverageMap[$dateKey] = 'half';
            }
            ksort($coverageMap);
            $resolvedCoverage = $coverageMap === [] ? null : $coverageMap;
        }

        if (is_array($resolvedHalfDayPortion) && $resolvedHalfDayPortion !== []) {
            foreach ($resolvedHalfDayPortion as $dateKey => $portion) {
                if (($resolvedCoverage[$dateKey] ?? null) !== 'half') {
                    unset($resolvedHalfDayPortion[$dateKey]);
                }
            }

            if ($resolvedHalfDayPortion === []) {
                $resolvedHalfDayPortion = null;
            }
        }

        return [
            'selectedDateCoverage' => $resolvedCoverage,
            'selectedDateHalfDayPortion' => $resolvedHalfDayPortion,
        ];
    }

    private function compactSelectedDatePayStatusMap(
        ?array $selectedDatePayStatus,
        ?array $selectedDates,
        string $payMode
    ): ?array {
        if (! is_array($selectedDatePayStatus) || $selectedDatePayStatus === []) {
            return null;
        }

        $defaultMode = $this->normalizePayMode($payMode, false);
        $dateSet = [];
        $selectedDateLookup = [];
        if (is_array($selectedDates)) {
            foreach ($selectedDates as $index => $rawDate) {
                $rawKey = trim((string) $rawDate);
                if ($rawKey === '') {
                    continue;
                }

                $dateKey = $this->normalizeDateKey($rawDate);
                if ($dateKey === null) {
                    $dateKey = $rawKey;
                }

                $dateSet[$dateKey] = true;
                $selectedDateLookup[(string) $index] = $dateKey;
                $selectedDateLookup[$rawKey] = $dateKey;
            }
        }
        $restrictToSelectedDates = $dateSet !== [];

        $compacted = [];
        foreach ($selectedDatePayStatus as $rawDate => $rawStatus) {
            $rawKey = trim((string) $rawDate);
            $dateKey = $this->normalizeDateKey($rawDate);
            if ($dateKey === null && $rawKey !== '' && array_key_exists($rawKey, $selectedDateLookup)) {
                $dateKey = $selectedDateLookup[$rawKey];
            }
            if ($dateKey === null) {
                $dateKey = $rawKey;
            }
            if ($dateKey === '') {
                continue;
            }

            if ($restrictToSelectedDates && ! array_key_exists($dateKey, $dateSet)) {
                continue;
            }

            $resolvedMode = $this->resolvePayModeFromStatusValue($rawStatus);
            if ($resolvedMode === null) {
                continue;
            }

            if ($restrictToSelectedDates && $resolvedMode === $defaultMode) {
                continue;
            }

            $compacted[$dateKey] = $resolvedMode;
        }

        if ($compacted === []) {
            return null;
        }

        ksort($compacted);

        return $compacted;
    }

    private function compactSelectedDateCoverageMap(
        ?array $selectedDateCoverage,
        ?array $selectedDates
    ): ?array {
        if (! is_array($selectedDateCoverage) || $selectedDateCoverage === []) {
            return null;
        }

        $dateSet = [];
        $selectedDateLookup = [];
        if (is_array($selectedDates)) {
            foreach ($selectedDates as $index => $rawDate) {
                $rawKey = trim((string) $rawDate);
                if ($rawKey === '') {
                    continue;
                }

                $dateKey = $this->normalizeDateKey($rawDate);
                if ($dateKey === null) {
                    $dateKey = $rawKey;
                }

                $dateSet[$dateKey] = true;
                $selectedDateLookup[(string) $index] = $dateKey;
                $selectedDateLookup[$rawKey] = $dateKey;
            }
        }
        $restrictToSelectedDates = $dateSet !== [];

        $compacted = [];
        foreach ($selectedDateCoverage as $rawDate => $rawCoverage) {
            $rawKey = trim((string) $rawDate);
            $dateKey = $this->normalizeDateKey($rawDate);
            if ($dateKey === null && $rawKey !== '' && array_key_exists($rawKey, $selectedDateLookup)) {
                $dateKey = $selectedDateLookup[$rawKey];
            }
            if ($dateKey === null) {
                $dateKey = $rawKey;
            }
            if ($dateKey === '') {
                continue;
            }

            if ($restrictToSelectedDates && ! array_key_exists($dateKey, $dateSet)) {
                continue;
            }

            $coverage = strtolower(trim((string) $rawCoverage));
            if ($coverage === 'half') {
                $compacted[$dateKey] = 'half';

                continue;
            }

            if (! $restrictToSelectedDates && $coverage === 'whole') {
                $compacted[$dateKey] = 'whole';

                continue;
            }

            if ($restrictToSelectedDates) {
                continue;
            }
        }

        if ($compacted === []) {
            return null;
        }

        ksort($compacted);

        return $compacted;
    }

    private function computeDeductibleDays(
        float $totalDays,
        ?array $selectedDates,
        ?array $selectedDatePayStatus,
        ?array $selectedDateCoverage,
        bool $isMonetization,
        string $payMode,
        ?string $employeeControlNo = null
    ): float {
        $normalizedTotalDays = round(max($totalDays, 0.0), 3);
        if ($normalizedTotalDays <= 0) {
            return 0.0;
        }

        if ($isMonetization) {
            return $normalizedTotalDays;
        }

        $normalizedPayMode = $this->normalizePayMode($payMode, false);

        $resolvedDates = [];
        $selectedDateLookup = [];
        if (is_array($selectedDates)) {
            foreach ($selectedDates as $index => $rawDate) {
                $rawKey = trim((string) $rawDate);
                if ($rawKey === '') {
                    continue;
                }

                $dateKey = $this->normalizeDateKey($rawDate);
                if ($dateKey === null) {
                    $dateKey = $rawKey;
                }

                $resolvedDates[] = $dateKey;
                $selectedDateLookup[(string) $index] = $dateKey;
                $selectedDateLookup[$rawKey] = $dateKey;
            }
        }
        $resolvedDates = array_values(array_unique($resolvedDates));
        sort($resolvedDates);

        $payStatusMap = [];
        if (is_array($selectedDatePayStatus)) {
            foreach ($selectedDatePayStatus as $rawDate => $status) {
                $rawKey = trim((string) $rawDate);
                $dateKey = $this->normalizeDateKey($rawDate);
                if ($dateKey === null && $rawKey !== '' && array_key_exists($rawKey, $selectedDateLookup)) {
                    $dateKey = $selectedDateLookup[$rawKey];
                }
                if ($dateKey === null) {
                    $dateKey = $rawKey;
                }
                if ($dateKey === '') {
                    continue;
                }
                $payStatusMap[$dateKey] = $status;
            }
        }

        $coverageMap = [];
        if (is_array($selectedDateCoverage)) {
            foreach ($selectedDateCoverage as $rawDate => $coverage) {
                $rawKey = trim((string) $rawDate);
                $dateKey = $this->normalizeDateKey($rawDate);
                if ($dateKey === null && $rawKey !== '' && array_key_exists($rawKey, $selectedDateLookup)) {
                    $dateKey = $selectedDateLookup[$rawKey];
                }
                if ($dateKey === null) {
                    $dateKey = $rawKey;
                }
                if ($dateKey === '') {
                    continue;
                }
                $coverageMap[$dateKey] = $coverage;
            }
        }
        $hasCoverageOverrides = $coverageMap !== [];

        if ($resolvedDates === []) {
            $resolvedDates = array_values(array_unique(array_merge(
                array_keys($payStatusMap),
                array_keys($coverageMap)
            )));
            sort($resolvedDates);
        }

        if ($resolvedDates === []) {
            return $normalizedPayMode === LeaveApplication::PAY_MODE_WITHOUT_PAY ? 0.0 : $normalizedTotalDays;
        }

        $defaultWholeDayWeight = $this->workScheduleService()->resolveCoverageDeductionDays('whole', $employeeControlNo);
        $defaultHalfDayWeight = $this->workScheduleService()->resolveCoverageDeductionDays('half', $employeeControlNo);
        $defaultCoverageWeight = $defaultWholeDayWeight;
        $dateCount = count($resolvedDates);
        if ($dateCount > 0) {
            $halfMatch = abs(($dateCount * $defaultHalfDayWeight) - $normalizedTotalDays) < 0.00001;
            $wholeMatch = abs(((float) $dateCount) - $normalizedTotalDays) < 0.00001;
            if ($halfMatch) {
                $defaultCoverageWeight = $defaultHalfDayWeight;
            } elseif (! $wholeMatch) {
                $defaultCoverageWeight = round(max(min($normalizedTotalDays / $dateCount, $defaultWholeDayWeight), $defaultHalfDayWeight), 3);
            }
        }

        $weightedTotal = 0.0;
        $weightedPaid = 0.0;
        foreach ($resolvedDates as $dateKey) {
            $hasCoverageValue = array_key_exists($dateKey, $coverageMap);
            $coverage = $hasCoverageValue ? strtolower(trim((string) ($coverageMap[$dateKey] ?? ''))) : '';
            if ($coverage === 'half') {
                $weight = $defaultHalfDayWeight;
            } elseif ($coverage === 'whole') {
                $weight = $defaultWholeDayWeight;
            } elseif ($hasCoverageOverrides) {
                // Stored coverage maps are sparse (half-day overrides only), so missing keys mean whole-day.
                $weight = $defaultWholeDayWeight;
            } else {
                $weight = $defaultCoverageWeight;
            }

            $weightedTotal += $weight;

            $status = $payStatusMap[$dateKey] ?? $normalizedPayMode;
            $resolvedMode = $this->resolvePayModeFromStatusValue($status);
            $effectiveMode = $resolvedMode ?? $normalizedPayMode;
            if ($effectiveMode === LeaveApplication::PAY_MODE_WITH_PAY) {
                $weightedPaid += $weight;
            }
        }

        if ($weightedTotal <= 0.0) {
            return $normalizedPayMode === LeaveApplication::PAY_MODE_WITHOUT_PAY ? 0.0 : $normalizedTotalDays;
        }

        return round(max($weightedPaid, 0.0), 3);
    }

    private function resolveApplicationDeductibleDays(LeaveApplication $app): float
    {
        $totalDays = round((float) ($app->total_days ?? 0), 3);
        if ($totalDays <= 0) {
            return 0.0;
        }

        if (LeaveType::isForcedLeaveType($app->leaveType, (int) $app->leave_type_id) && $app->deductible_days === null) {
            return $totalDays;
        }

        if ($app->deductible_days !== null) {
            $stored = round((float) $app->deductible_days, 3);
            if ($stored < 0) {
                return 0.0;
            }

            return $stored;
        }

        if ((bool) $app->is_monetization) {
            return $totalDays;
        }

        $storedCtoHours = round((float) ($app->cto_deducted_hours ?? 0), 2);
        if ($storedCtoHours > 0 && $this->isCtoLeaveType($app->leaveType, (int) $app->leave_type_id)) {
            return round($storedCtoHours / self::CTO_STANDARD_DAY_HOURS, 3);
        }

        return $this->normalizePayMode($app->pay_mode ?? null, false) === LeaveApplication::PAY_MODE_WITHOUT_PAY
            ? 0.0
            : $totalDays;
    }

    private function resolveApplicationCtoDeductedHours(LeaveApplication $app): float
    {
        $storedHours = round((float) ($app->cto_deducted_hours ?? 0), 2);
        if ($storedHours > 0) {
            return $storedHours;
        }

        if (! $this->isCtoLeaveType($app->leaveType, (int) $app->leave_type_id)) {
            return 0.0;
        }

        return $this->resolveCtoDeductedHours($this->resolveApplicationDeductibleDays($app));
    }

    private function resolveRecallRestorableDetails(
        LeaveApplication $app,
        array $selectedRecallDateKeys = []
    ): array {
        $deductibleDays = $this->resolveApplicationDeductibleDays($app);
        if ($deductibleDays <= 0.0) {
            return ['days' => 0.0, 'dates' => []];
        }

        if ((bool) $app->is_monetization) {
            return ['days' => $deductibleDays, 'dates' => []];
        }

        $selectedDates = $app->resolvedSelectedDates();
        if (! is_array($selectedDates) || $selectedDates === []) {
            return ['days' => $deductibleDays, 'dates' => []];
        }

        $normalizedPayMode = $this->normalizePayMode($app->pay_mode ?? null, false);
        $normalizedPayStatus = $this->compactSelectedDatePayStatusMap(
            is_array($app->selected_date_pay_status) ? $app->selected_date_pay_status : null,
            $selectedDates,
            $normalizedPayMode
        );
        $normalizedCoverage = $this->compactSelectedDateCoverageMap(
            is_array($app->selected_date_coverage) ? $app->selected_date_coverage : null,
            $selectedDates
        );
        $coverageWeights = $this->resolveDateCoverageWeights(
            $selectedDates,
            $normalizedCoverage,
            round((float) ($app->total_days ?? 0), 3),
            (string) ($app->employee_control_no ?? '')
        );

        $selectedRecallDateSet = array_fill_keys(
            $this->normalizeRecallDateKeys($selectedRecallDateKeys),
            true
        );
        if ($selectedRecallDateSet === []) {
            return ['days' => 0.0, 'dates' => []];
        }

        $restorableDays = 0.0;
        $restorableDateKeys = [];

        foreach ($selectedDates as $rawDate) {
            $dateKey = $this->normalizeDateKey($rawDate);
            if ($dateKey === null) {
                $dateKey = trim((string) $rawDate);
            }
            if ($dateKey === '' || ! isset($selectedRecallDateSet[$dateKey])) {
                continue;
            }

            $weight = round(max((float) ($coverageWeights[$dateKey] ?? 1.0), 0.0), 3);
            if ($weight <= 0.0) {
                continue;
            }

            $effectiveMode = $normalizedPayStatus[$dateKey] ?? $normalizedPayMode;
            $resolvedMode = $this->resolvePayModeFromStatusValue($effectiveMode) ?? $normalizedPayMode;
            if ($resolvedMode !== LeaveApplication::PAY_MODE_WITH_PAY) {
                continue;
            }

            $restorableDays += $weight;
            $restorableDateKeys[] = $dateKey;
        }

        $restorableDays = round(max($restorableDays, 0.0), 3);
        if ($restorableDays > $deductibleDays) {
            $restorableDays = $deductibleDays;
        }

        $restorableDateKeys = array_values(array_unique(array_filter($restorableDateKeys)));
        sort($restorableDateKeys);

        return [
            'days' => $restorableDays,
            'dates' => $restorableDateKeys,
        ];
    }

    private function resolveValidatedRecallSelectedDateKeys(
        LeaveApplication $app,
        array $requestedDates = []
    ): ?array {
        $allowedDateKeys = $this->resolveRecallSelectedDateKeys($app);
        $requestedDateKeys = $this->normalizeRecallDateKeys($requestedDates);

        if ($requestedDateKeys === []) {
            return null;
        }

        if ($allowedDateKeys === []) {
            return null;
        }

        $allowedDateSet = array_fill_keys($allowedDateKeys, true);
        foreach ($requestedDateKeys as $dateKey) {
            if (! isset($allowedDateSet[$dateKey])) {
                return null;
            }
        }

        return $requestedDateKeys;
    }

    private function resolveRecallSelectedDateKeys(LeaveApplication $app): array
    {
        $selectedDates = $app->resolvedSelectedDates();
        if (! is_array($selectedDates) || $selectedDates === []) {
            return [];
        }

        $storedRecallDateSet = array_fill_keys(
            $this->resolveEffectiveStoredRecallDateKeys($app),
            true
        );

        $normalizedDateKeys = [];
        foreach ($selectedDates as $rawDate) {
            $dateKey = $this->normalizeDateKey($rawDate);
            if ($dateKey === null) {
                $dateKey = trim((string) $rawDate);
            }
            if ($dateKey === '') {
                continue;
            }
            if (isset($storedRecallDateSet[$dateKey])) {
                continue;
            }

            $normalizedDateKeys[] = $dateKey;
        }

        $normalizedDateKeys = array_values(array_unique($normalizedDateKeys));
        sort($normalizedDateKeys);

        return $normalizedDateKeys;
    }

    private function resolveEffectiveStoredRecallDateKeys(LeaveApplication $app): array
    {
        $storedRecallDateKeys = $this->normalizeRecallDateKeys(
            is_array($app->recall_selected_dates) ? $app->recall_selected_dates : []
        );
        if ($storedRecallDateKeys === []) {
            return [];
        }

        $selectedDateKeys = $this->normalizeRecallDateKeys(
            is_array($app->resolvedSelectedDates()) ? $app->resolvedSelectedDates() : []
        );
        if ($selectedDateKeys === []) {
            return $storedRecallDateKeys;
        }

        $latestUpdateMeta = $this->resolveLatestUpdateMeta($app);
        $latestUpdateStatus = strtoupper(trim((string) ($latestUpdateMeta['status'] ?? '')));
        $latestUpdateReviewedAt = $latestUpdateMeta['reviewed_at'] ?? null;
        $latestRecallLoggedAt = $this->resolveLatestRecallLoggedAt($app);

        if (
            $latestUpdateStatus === LeaveApplicationUpdateRequest::STATUS_APPROVED
            && $latestUpdateReviewedAt instanceof \DateTimeInterface
            && $latestRecallLoggedAt instanceof \DateTimeInterface
            && $latestUpdateReviewedAt->getTimestamp() > $latestRecallLoggedAt->getTimestamp()
        ) {
            $selectedDateSet = array_fill_keys($selectedDateKeys, true);
            $storedRecallDateKeys = array_values(array_filter(
                $storedRecallDateKeys,
                static fn (string $dateKey): bool => ! isset($selectedDateSet[$dateKey])
            ));
        }

        $storedRecallDateKeys = array_values(array_unique($storedRecallDateKeys));
        sort($storedRecallDateKeys);

        return $storedRecallDateKeys;
    }

    private function resolveLatestRecallLoggedAt(LeaveApplication $app): ?\DateTimeInterface
    {
        $logs = $app->relationLoaded('logs')
            ? $app->logs
            : $app->logs()->get();

        if (! $logs instanceof Collection || $logs->isEmpty()) {
            return null;
        }

        $latestRecallLog = $logs
            ->filter(fn (mixed $entry): bool => $entry instanceof LeaveApplicationLog
                && $entry->action === LeaveApplicationLog::ACTION_HR_RECALLED)
            ->sortByDesc(fn (LeaveApplicationLog $entry) => $entry->created_at?->getTimestamp() ?? PHP_INT_MIN)
            ->first();

        return $latestRecallLog instanceof LeaveApplicationLog
            ? $latestRecallLog->created_at
            : null;
    }

    private function normalizeRecallDateKeys(array $rawDates): array
    {
        $normalizedDateKeys = [];

        foreach ($rawDates as $rawDate) {
            $dateKey = $this->normalizeDateKey($rawDate);
            if ($dateKey === null) {
                $dateKey = trim((string) $rawDate);
            }
            if ($dateKey === '') {
                continue;
            }

            $normalizedDateKeys[] = $dateKey;
        }

        $normalizedDateKeys = array_values(array_unique($normalizedDateKeys));
        sort($normalizedDateKeys);

        return $normalizedDateKeys;
    }

    private function applicationDeductsEmployeeBalance(
        bool $isMonetization,
        ?LeaveType $leaveType,
        mixed $payMode
    ): bool {
        if ($isMonetization) {
            return true;
        }

        if ($this->normalizePayMode($payMode, false) === LeaveApplication::PAY_MODE_WITHOUT_PAY) {
            return false;
        }

        return (bool) ($leaveType?->is_credit_based);
    }

    private function validateNoDuplicateLeaveDates(
        string $employeeControlNo,
        string $startDate,
        string $endDate,
        ?array $selectedDates = null,
        mixed $totalDays = null,
        ?int $excludeApplicationId = null,
        ?array $selectedDateCoverage = null,
        ?array $selectedDateHalfDayPortion = null
    ): ?JsonResponse {
        $requestedDateOccupancy = LeaveApplication::resolveDateOccupancyMap(
            $startDate,
            $endDate,
            $selectedDates,
            $totalDays,
            $selectedDateCoverage,
            $selectedDateHalfDayPortion
        );
        if ($requestedDateOccupancy === []) {
            return null;
        }

        $existingApplications = LeaveApplication::query()
            ->select([
                'id',
                'start_date',
                'end_date',
                'selected_dates',
                'selected_date_coverage',
                'selected_date_half_day_portion',
                'total_days',
                'recall_selected_dates',
            ])
            ->whereIn('status', [
                LeaveApplication::STATUS_PENDING_ADMIN,
                LeaveApplication::STATUS_PENDING_HR,
                LeaveApplication::STATUS_APPROVED,
            ])
            ->whereIn('employee_control_no', $this->controlNoCandidates($employeeControlNo))
            ->when($excludeApplicationId !== null, function ($query) use ($excludeApplicationId): void {
                $query->where('id', '<>', $excludeApplicationId);
            })
            ->get();

        $duplicateDateMap = [];
        foreach ($existingApplications as $existingApplication) {
            $effectiveRecallDates = $this->resolveEffectiveStoredRecallDateKeys($existingApplication);
            $recalledDates = $effectiveRecallDates !== []
                ? $effectiveRecallDates
                : (is_array($existingApplication->recall_selected_dates) ? $existingApplication->recall_selected_dates : null);

            $existingDateOccupancy = LeaveApplication::resolveDateOccupancyMap(
                $existingApplication->start_date?->toDateString(),
                $existingApplication->end_date?->toDateString(),
                is_array($existingApplication->selected_dates) ? $existingApplication->selected_dates : null,
                $existingApplication->total_days,
                is_array($existingApplication->selected_date_coverage) ? $existingApplication->selected_date_coverage : null,
                is_array($existingApplication->selected_date_half_day_portion) ? $existingApplication->selected_date_half_day_portion : null,
                $recalledDates
            );

            foreach (LeaveApplication::resolveOverlappingOccupancyDates($requestedDateOccupancy, $existingDateOccupancy) as $duplicateDate) {
                $duplicateDateMap[$duplicateDate] = true;
            }
        }

        if ($duplicateDateMap === []) {
            return null;
        }

        $duplicateDates = array_keys($duplicateDateMap);
        sort($duplicateDates);

        $previewDates = array_slice($duplicateDates, 0, 3);
        $formattedPreview = implode(', ', array_map(
            static fn (string $date): string => \Carbon\CarbonImmutable::parse($date)->format('M j, Y'),
            $previewDates
        ));
        if (count($duplicateDates) > count($previewDates)) {
            $remainingCount = count($duplicateDates) - count($previewDates);
            $formattedPreview .= " and {$remainingCount} more";
        }

        return response()->json([
            'message' => "Duplicate leave date detected. You already have a leave application for {$formattedPreview}.",
            'errors' => [
                'selected_dates' => ['Duplicate leave dates are not allowed for the same employee.'],
            ],
            'duplicate_dates' => $duplicateDates,
        ], 422);
    }

    private function validateNoPendingApplicationForLeaveType(
        string $employeeControlNo,
        int $leaveTypeId,
        ?int $excludeApplicationId = null
    ): ?JsonResponse {
        $controlNoCandidates = $this->controlNoCandidates($employeeControlNo);
        $canonicalLeaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;

        $existingPending = LeaveApplication::query()
            ->with('leaveType')
            ->whereIn('employee_control_no', $controlNoCandidates)
            ->whereIn('status', [
                LeaveApplication::STATUS_PENDING_ADMIN,
                LeaveApplication::STATUS_PENDING_HR,
            ])
            ->when($excludeApplicationId !== null, function ($query) use ($excludeApplicationId): void {
                $query->where('id', '<>', $excludeApplicationId);
            })
            ->get()
            ->first(function (LeaveApplication $app) use ($canonicalLeaveTypeId): bool {
                $appLeaveTypeId = $this->resolveCanonicalLeaveTypeId((int) $app->leave_type_id) ?? (int) $app->leave_type_id;

                return $appLeaveTypeId === $canonicalLeaveTypeId;
            });

        if (! $existingPending instanceof LeaveApplication) {
            return null;
        }

        $leaveTypeName = $existingPending->leaveType?->name
            ?? LeaveType::query()->whereKey($canonicalLeaveTypeId)->value('name')
            ?? 'selected leave type';

        return response()->json([
            'message' => "You already have a pending {$leaveTypeName} application. Please wait for it to be approved first.",
            'errors' => [
                'leave_type_id' => ["You already have a pending {$leaveTypeName} application. Please wait for it to be approved first."],
            ],
            'pending_application_id' => $existingPending->id,
        ], 422);
    }

    private function resolveLeaveDateSet(
        ?string $startDate,
        ?string $endDate,
        ?array $selectedDates = null,
        mixed $totalDays = null
    ): array {
        return LeaveApplication::resolveDateSet($startDate, $endDate, $selectedDates, $totalDays);
    }

    private function futureYearLeaveService(): FutureYearResettableLeaveService
    {
        return app(FutureYearResettableLeaveService::class);
    }

    private function validateRegularLeaveEligibility(
        string $employeeControlNo,
        int $leaveTypeId,
        float $requestedDays,
        string $payMode = LeaveApplication::PAY_MODE_WITH_PAY,
        ?float $requestedDeductibleDays = null,
        ?float $requestedCtoHours = null,
        bool $allowVacationLeaveTopUp = false,
        ?array $selectedDates = null,
        ?array $selectedDateCoverage = null,
        ?array $selectedDatePayStatus = null,
        ?string $startDate = null,
        ?int $exceptAppId = null
    ): array|JsonResponse {
        $leaveType = LeaveType::find($leaveTypeId);
        if (! $leaveType) {
            return response()->json([
                'message' => 'Selected leave type is not available.',
                'errors' => [
                    'leave_type_id' => ['Selected leave type is not available.'],
                ],
            ], 422);
        }

        $employee = $this->findEmployeeByControlNo($employeeControlNo);
        if ($employee) {
            $leaveTypeRestriction = $this->assertEmployeeCanApplyForLeaveType($employee, $leaveType);
            if ($leaveTypeRestriction instanceof JsonResponse) {
                return $leaveTypeRestriction;
            }
        }

        if ($leaveType->max_days && $requestedDays > (float) $leaveType->max_days) {
            return response()->json([
                'message' => "This leave type is limited to {$leaveType->max_days} days per application.",
                'errors' => [
                    'total_days' => ["Maximum of {$leaveType->max_days} days allowed for {$leaveType->name}."],
                ],
            ], 422);
        }

        $forcedLeaveTypeId = $this->resolveForcedLeaveTypeId();
        $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
        $isForcedLeaveType = LeaveType::isForcedLeaveType($leaveType, $leaveTypeId);
        $normalizedPayMode = $this->normalizePayMode($payMode);
        $requiredBalanceDays = round(max((float) ($requestedDeductibleDays ?? $requestedDays), 0.0), 3);
        $requiresVacationLeaveTopUp = $allowVacationLeaveTopUp && $this->shouldLeaveTypeUseVacationLeaveTopUpForScheduleExcess(
            $leaveType,
            $leaveTypeId,
            false,
            $vacationLeaveTypeId
        );
        $requiredForcedLeaveDays = $this->resolveLeaveTypeForcedLeaveDeductionDays(
            $leaveType,
            $leaveTypeId,
            false,
            $requiredBalanceDays,
            $forcedLeaveTypeId
        );
        $requiredVacationLeaveDays = $requiresVacationLeaveTopUp
            ? $this->resolveLeaveTypeVacationLeaveDeductionDays(
                $leaveType,
                $leaveTypeId,
                false,
                $requestedDays,
                $requiredBalanceDays,
                $forcedLeaveTypeId,
                $vacationLeaveTypeId
            )
            : 0.0;
        if (! $requiresVacationLeaveTopUp) {
            $requiredVacationLeaveDays = $this->resolveLeaveTypeVacationLeaveDeductionDays(
                $leaveType,
                $leaveTypeId,
                false,
                $requestedDays,
                $requiredBalanceDays,
                $forcedLeaveTypeId,
                $vacationLeaveTypeId
            );
        }
        $requiredBalanceDays = $this->resolvePrimaryLeaveTrackedDeductionDays(
            $leaveType,
            $leaveTypeId,
            false,
            $requestedDays,
            $requiredBalanceDays,
            $forcedLeaveTypeId,
            $vacationLeaveTypeId
        );
        $isZeroBalanceRestricted = LeaveType::isZeroBalanceRestrictedName($leaveType->name);

        if (
            ! $isForcedLeaveType
            && ! $isZeroBalanceRestricted
            && (
                ! $leaveType->is_credit_based
                || ($requiredBalanceDays <= 0 && $requiredVacationLeaveDays <= 0)
                || $normalizedPayMode === LeaveApplication::PAY_MODE_WITHOUT_PAY
            )
        ) {
            return [
                'leave_type' => $leaveType,
                'balance' => null,
                'available_balance' => null,
                'balance_hours' => null,
                'available_balance_hours' => null,
                'pending_reserved_days' => 0.0,
                'pending_reserved_hours' => 0.0,
                'required_balance_days' => $requiredBalanceDays,
                'required_balance_hours' => $requestedCtoHours !== null ? round(max($requestedCtoHours, 0.0), 2) : null,
                'required_forced_leave_days' => $requiredForcedLeaveDays,
                'required_vacation_leave_days' => $requiredVacationLeaveDays,
                'insufficient_balance' => false,
            ];
        }

        if ($this->isCtoLeaveType($leaveType, (int) $leaveTypeId)) {
            $this->syncEmployeeCtoBalance($employeeControlNo);
        }

        $futureYearService = $this->futureYearLeaveService();
        $hasFutureYearResettable = false;
        $currentYearDays = round(max((float) ($requestedDeductibleDays ?? $requestedDays), 0.0), 3);
        $futureDaysByYear = [];
        if (
            $futureYearService->isResettableYearly($leaveType)
            && $normalizedPayMode !== LeaveApplication::PAY_MODE_WITHOUT_PAY
            && $currentYearDays > 0.0
            && ((is_array($selectedDates) && $selectedDates !== []) || ($startDate !== null && trim($startDate) !== ''))
        ) {
            $activeYear = $futureYearService->resolveActiveBalanceYear($employeeControlNo, $leaveTypeId);
            $split = $futureYearService->splitDeductibleDaysByYear(
                $selectedDates,
                $selectedDateCoverage,
                $selectedDatePayStatus,
                $currentYearDays,
                $startDate,
                $activeYear
            );
            $hasFutureYearResettable = (bool) ($split['has_future_year'] ?? false);
            $currentYearDays = (float) ($split['current_year_days'] ?? $currentYearDays);
            $futureDaysByYear = is_array($split['future_days_by_year'] ?? null) ? $split['future_days_by_year'] : [];
        }

        if ($hasFutureYearResettable) {
            foreach ($futureDaysByYear as $futureYear => $futureDays) {
                $availableFutureQuota = $futureYearService->getAvailableQuotaForFutureYear(
                    $employeeControlNo,
                    $leaveType,
                    (int) $futureYear,
                    $exceptAppId
                );
                if ($availableFutureQuota + 1e-9 < (float) $futureDays) {
                    return response()->json([
                        'message' => "Insufficient {$leaveType->name} credits for {$futureYear}. Available for {$futureYear}: "
                            .self::formatDays($availableFutureQuota)
                            .', Requested: '
                            .self::formatDays((float) $futureDays)
                            .'.',
                        'errors' => [
                            'total_days' => [
                                'Only '
                                .self::formatDays($availableFutureQuota)
                                ." day(s) of {$leaveType->name} remain available for {$futureYear}.",
                            ],
                        ],
                    ], 422);
                }
            }

            if ($currentYearDays <= 0.0) {
                if ($isForcedLeaveType) {
                    if ($vacationLeaveTypeId === null) {
                        return $this->buildRequiredForcedLeaveVacationBalanceResponse(0.0);
                    }

                    $vacationBalanceSnapshot = $this->resolveEmployeeLeaveBalanceSnapshot(
                        $employeeControlNo,
                        $vacationLeaveTypeId
                    );
                    $availableVacationBalance = (float) ($vacationBalanceSnapshot['available_balance'] ?? 0.0);
                    $totalFutureForcedDays = round(array_sum($futureDaysByYear), 3);
                    if ($availableVacationBalance <= 0.0) {
                        return $this->buildRequiredForcedLeaveVacationBalanceResponse($availableVacationBalance);
                    }
                    if ($availableVacationBalance + 1e-9 < $totalFutureForcedDays) {
                        return $this->buildInsufficientLinkedVacationLeaveBalanceResponse(
                            $leaveType,
                            $availableVacationBalance,
                            $totalFutureForcedDays
                        );
                    }
                }

                return [
                    'leave_type' => $leaveType,
                    'balance' => null,
                    'available_balance' => null,
                    'balance_hours' => null,
                    'available_balance_hours' => null,
                    'pending_reserved_days' => 0.0,
                    'pending_reserved_hours' => 0.0,
                    'required_balance_days' => 0.0,
                    'required_balance_hours' => null,
                    'required_forced_leave_days' => 0.0,
                    'required_vacation_leave_days' => $isForcedLeaveType ? round(array_sum($futureDaysByYear), 3) : 0.0,
                    'insufficient_balance' => false,
                    'has_future_year_resettable' => true,
                    'current_year_days' => 0.0,
                    'future_days_by_year' => $futureDaysByYear,
                ];
            }

            if (! $isForcedLeaveType) {
                $requiredBalanceDays = $currentYearDays;
            }
        }

        $balanceSnapshot = $this->resolveEmployeeLeaveBalanceSnapshot($employeeControlNo, $leaveTypeId);
        $currentBalance = (float) ($balanceSnapshot['current_balance'] ?? 0.0);
        $pendingReservedDays = (float) ($balanceSnapshot['pending_reserved_days'] ?? 0.0);
        $availableBalance = (float) ($balanceSnapshot['available_balance'] ?? 0.0);
        $currentBalanceHours = (float) ($balanceSnapshot['current_balance_hours'] ?? 0.0);
        $pendingReservedHours = (float) ($balanceSnapshot['pending_reserved_hours'] ?? 0.0);
        $availableBalanceHours = (float) ($balanceSnapshot['available_balance_hours'] ?? 0.0);

        if ($isZeroBalanceRestricted && $availableBalance <= 0.0) {
            return response()->json([
                'message' => "You cannot apply for {$leaveType->name} because your balance is 0.",
                'errors' => [
                    'leave_type_id' => ["Insufficient balance. {$leaveType->name} requires an available balance greater than 0."],
                ],
            ], 422);
        }

        if ($isForcedLeaveType && $availableBalance <= 0.0) {
            return [
                'leave_type' => $leaveType,
                'balance' => $currentBalance,
                'available_balance' => $availableBalance,
                'balance_hours' => $currentBalanceHours,
                'available_balance_hours' => $availableBalanceHours,
                'pending_reserved_days' => $pendingReservedDays,
                'pending_reserved_hours' => $pendingReservedHours,
                'required_balance_days' => round(max((float) ($requestedDeductibleDays ?? $requestedDays), 0.0), 3),
                'required_balance_hours' => null,
                'required_forced_leave_days' => $requiredForcedLeaveDays,
                'required_vacation_leave_days' => $requiredVacationLeaveDays,
                'insufficient_balance' => true,
            ];
        }

        if ($isForcedLeaveType) {
            if ($vacationLeaveTypeId === null) {
                return $this->buildRequiredForcedLeaveVacationBalanceResponse(0.0);
            }

            $vacationBalanceSnapshot = $this->resolveEmployeeLeaveBalanceSnapshot(
                $employeeControlNo,
                $vacationLeaveTypeId
            );
            $availableVacationBalance = (float) ($vacationBalanceSnapshot['available_balance'] ?? 0.0);
            if ($availableVacationBalance <= 0.0) {
                return $this->buildRequiredForcedLeaveVacationBalanceResponse($availableVacationBalance);
            }

            $requestedForcedLeaveDays = round(max((float) ($requestedDeductibleDays ?? $requestedDays), 0.0), 3);
            $requiredBalanceDays = 0.0;
            $requiredVacationLeaveDays = $requestedForcedLeaveDays;
            $requiredForcedLeaveDays = 0.0;
        }

        $requiredBalanceHours = $this->isCtoLeaveType($leaveType, $leaveTypeId)
            ? round(max((float) ($requestedCtoHours ?? $this->resolveCtoDeductedHours($requiredBalanceDays)), 0.0), 2)
            : null;
        $insufficientBalance = $requiredBalanceHours !== null
            ? ($availableBalanceHours + 1e-9 < $requiredBalanceHours)
            : ($availableBalance + 1e-9 < $requiredBalanceDays);
        if ($requiresVacationLeaveTopUp) {
            $requiredVacationLeaveDays = round(max($requiredBalanceDays - max($availableBalance, 0.0), 0.0), 3);
            $requiredBalanceDays = round(max($requiredBalanceDays - $requiredVacationLeaveDays, 0.0), 3);
            $insufficientBalance = false;

            if ($vacationLeaveTypeId !== null && $requiredVacationLeaveDays > 0.0) {
                $vacationBalanceSnapshot = $this->resolveEmployeeLeaveBalanceSnapshot(
                    $employeeControlNo,
                    $vacationLeaveTypeId
                );
                $availableVacationBalance = (float) ($vacationBalanceSnapshot['available_balance'] ?? 0.0);
                if ($availableVacationBalance + 1e-9 < $requiredVacationLeaveDays) {
                    return $this->buildInsufficientVacationLeaveTopUpResponse(
                        $leaveType,
                        $availableVacationBalance,
                        $requiredVacationLeaveDays
                    );
                }
            }
        }

        if (! $requiresVacationLeaveTopUp && $requiredVacationLeaveDays > 0.0) {
            $vacationBalanceSnapshot = $this->resolveEmployeeLeaveBalanceSnapshot(
                $employeeControlNo,
                $vacationLeaveTypeId ?? 0
            );
            $availableVacationBalance = (float) ($vacationBalanceSnapshot['available_balance'] ?? 0.0);
            if ($availableVacationBalance + 1e-9 < $requiredVacationLeaveDays) {
                return $this->buildInsufficientLinkedVacationLeaveBalanceResponse(
                    $leaveType,
                    $availableVacationBalance,
                    $requiredVacationLeaveDays
                );
            }
        }

        return [
            'leave_type' => $leaveType,
            'balance' => $currentBalance,
            'available_balance' => $availableBalance,
            'balance_hours' => $currentBalanceHours,
            'available_balance_hours' => $availableBalanceHours,
            'pending_reserved_days' => $pendingReservedDays,
            'pending_reserved_hours' => $pendingReservedHours,
            'required_balance_days' => $requiredBalanceDays,
            'required_balance_hours' => $requiredBalanceHours,
            'required_forced_leave_days' => $requiredForcedLeaveDays,
            'required_vacation_leave_days' => $requiredVacationLeaveDays,
            'insufficient_balance' => $insufficientBalance,
            'has_future_year_resettable' => $hasFutureYearResettable,
            'current_year_days' => $currentYearDays,
            'future_days_by_year' => $futureDaysByYear,
        ];
    }

    private function buildInsufficientCtoBalanceResponse(array $eligibility): JsonResponse
    {
        $availableBalance = round(max((float) ($eligibility['available_balance'] ?? 0.0), 0.0), 3);
        $requiredBalance = round(max((float) ($eligibility['required_balance_days'] ?? 0.0), 0.0), 3);
        $availableBalanceHours = round(max((float) ($eligibility['available_balance_hours'] ?? 0.0), 0.0), 2);
        $requiredBalanceHours = round(max((float) ($eligibility['required_balance_hours'] ?? 0.0), 0.0), 2);
        $message = 'Insufficient CTO balance. Available CTO is '
            .number_format($availableBalanceHours, 2)
            .' hour(s)'
            .($availableBalance > 0 ? ' ('.self::formatDays($availableBalance).' display balance)' : '')
            .', but this request needs '
            .number_format($requiredBalanceHours, 2)
            .' hour(s). CTO applications must stay with pay and can only use available, unexpired CTO credits.';

        return response()->json([
            'message' => $message,
            'errors' => [
                'leave_type_id' => [
                    $message,
                ],
                'available_cto_balance' => [
                    'Available CTO balance is '
                    .self::formatDays($availableBalance)
                    .($availableBalanceHours > 0 ? ' ('.number_format($availableBalanceHours, 2).' hour(s))' : '')
                    .', but '
                    .self::formatDays($requiredBalance)
                    .($requiredBalanceHours > 0 ? ' ('.number_format($requiredBalanceHours, 2).' hour(s))' : '')
                    .' is required.',
                ],
            ],
            'available_cto_balance' => $availableBalance,
            'required_cto_balance' => $requiredBalance,
            'available_cto_balance_hours' => $availableBalanceHours,
            'required_cto_balance_hours' => $requiredBalanceHours,
        ], 422);
    }

    private function buildInsufficientPrimaryLeaveBalanceResponse(
        LeaveType $leaveType,
        float $availableBalance,
        float $requiredBalanceDays,
        bool $requiresVacationLeaveTopUp = false
    ): JsonResponse {
        $message = $requiresVacationLeaveTopUp
            ? "Insufficient {$leaveType->name} balance. Available {$leaveType->name} is "
                .self::formatDays($availableBalance)
                .', but '
                .self::formatDays($requiredBalanceDays)
                .' is required before Vacation Leave can cover the schedule-based excess deduction.'
            : "Insufficient {$leaveType->name} balance. Available {$leaveType->name} is "
                .self::formatDays($availableBalance)
                .', but '
                .self::formatDays($requiredBalanceDays)
                .' is required.';

        return response()->json([
            'message' => $message,
            'errors' => [
                'leave_type_id' => [$message],
                'available_leave_balance' => [
                    'Available '
                    .$leaveType->name
                    .' is '
                    .self::formatDays($availableBalance)
                    .', but '
                    .self::formatDays($requiredBalanceDays)
                    .' is required.',
                ],
            ],
            'available_balance' => $availableBalance,
            'required_balance_days' => $requiredBalanceDays,
        ], 422);
    }

    private function buildInsufficientVacationLeaveTopUpResponse(
        LeaveType $leaveType,
        float $availableVacationBalance,
        float $requiredVacationLeaveDays
    ): JsonResponse {
        $message = 'Insufficient Vacation Leave balance to cover the schedule-based excess deduction for '
            .$leaveType->name
            .'.';

        return response()->json([
            'message' => $message,
            'errors' => [
                'leave_type_id' => [
                    $leaveType->name
                    .' needs Vacation Leave to cover the schedule-based excess deduction.',
                ],
                'vacation_leave_balance' => [
                    'Available Vacation Leave is '
                    .self::formatDays($availableVacationBalance)
                    .', but '
                    .self::formatDays($requiredVacationLeaveDays)
                    .' is required.',
                ],
            ],
            'available_vacation_leave_days' => $availableVacationBalance,
            'required_vacation_leave_days' => $requiredVacationLeaveDays,
        ], 422);
    }

    private function buildInsufficientLinkedVacationLeaveBalanceResponse(
        LeaveType $leaveType,
        float $availableVacationBalance,
        float $requiredVacationLeaveDays
    ): JsonResponse {
        $isForcedLeave = strcasecmp(trim((string) $leaveType->name), 'Mandatory / Forced Leave') === 0;
        $message = $isForcedLeave
            ? 'Insufficient Vacation Leave balance to apply Mandatory / Forced Leave.'
            : 'Insufficient Vacation Leave balance for '.$leaveType->name.'.';
        $leaveTypeError = $isForcedLeave
            ? 'Mandatory / Forced Leave requires enough Vacation Leave balance.'
            : $leaveType->name.' requires matching Vacation Leave balance.';

        return response()->json([
            'message' => $message,
            'errors' => [
                'leave_type_id' => [$leaveTypeError],
                'vacation_leave_balance' => [
                    'Available Vacation Leave is '
                    .self::formatDays($availableVacationBalance)
                    .', but '
                    .self::formatDays($requiredVacationLeaveDays)
                    .' is required.',
                ],
            ],
            'available_vacation_leave_days' => $availableVacationBalance,
            'required_vacation_leave_days' => $requiredVacationLeaveDays,
        ], 422);
    }

    private function buildRequiredForcedLeaveVacationBalanceResponse(float $availableVacationBalance): JsonResponse
    {
        return response()->json([
            'message' => 'Mandatory / Forced Leave requires available Vacation Leave balance.',
            'errors' => [
                'leave_type_id' => ['Mandatory / Forced Leave requires available Vacation Leave balance.'],
                'vacation_leave_balance' => ['Available Vacation Leave must be greater than 0.'],
            ],
            'available_vacation_leave_days' => round(max($availableVacationBalance, 0.0), 3),
        ], 422);
    }

    private function resolveEmployeeLeaveBalanceSnapshot(string $employeeControlNo, int $leaveTypeId): array
    {
        $controlNoCandidates = $this->controlNoCandidates($employeeControlNo);
        $lookupLeaveTypeIds = $this->resolveBalanceLookupLeaveTypeIds($leaveTypeId);
        $canonicalLeaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;

        $isCtoSnapshot = $this->isCtoLeaveType(null, $canonicalLeaveTypeId);

        if ($isCtoSnapshot) {
            $pendingReservedHoursExpression = $this->hasLeaveApplicationCtoHoursColumn()
                ? 'COALESCE(cto_deducted_hours, COALESCE(deductible_days, total_days) * 8.0)'
                : 'COALESCE(deductible_days, total_days) * 8.0';
            $currentBalanceHours = round($this->cocLedgerService()->getAvailableHours($employeeControlNo, $canonicalLeaveTypeId), 2);
            $pendingReservedHours = round((float) LeaveApplication::query()
                ->whereIn('leave_type_id', $lookupLeaveTypeIds === [] ? [$canonicalLeaveTypeId] : $lookupLeaveTypeIds)
                ->whereIn('status', [
                    LeaveApplication::STATUS_PENDING_ADMIN,
                    LeaveApplication::STATUS_PENDING_HR,
                ])
                ->where(function ($query): void {
                    $query->where('is_monetization', true)
                        ->orWhereRaw(
                            'UPPER(LTRIM(RTRIM(COALESCE(pay_mode, ?)))) <> ?',
                            [LeaveApplication::PAY_MODE_WITH_PAY, LeaveApplication::PAY_MODE_WITHOUT_PAY]
                        );
                })
                ->whereIn('employee_control_no', $controlNoCandidates)
                ->sum(DB::raw($pendingReservedHoursExpression)), 2);

            $availableBalanceHours = max(round($currentBalanceHours - $pendingReservedHours, 2), 0.0);
            $currentBalance = round($currentBalanceHours / self::CTO_STANDARD_DAY_HOURS, 3);
            $pendingReservedDays = round($pendingReservedHours / self::CTO_STANDARD_DAY_HOURS, 3);
            $availableBalance = round($availableBalanceHours / self::CTO_STANDARD_DAY_HOURS, 3);

            return [
                'current_balance' => $currentBalance,
                'current_balance_hours' => $currentBalanceHours,
                'pending_reserved_days' => $pendingReservedDays,
                'pending_reserved_hours' => $pendingReservedHours,
                'available_balance' => $availableBalance,
                'available_balance_hours' => $availableBalanceHours,
            ];
        }

        $balance = $this->findPreferredEmployeeLeaveBalanceRecord($employeeControlNo, $canonicalLeaveTypeId);
        $currentBalance = $balance ? (float) $balance->balance : 0.0;

        $pendingReservedDays = $this->resolvePendingReservedDaysForTrackedLeaveType(
            $employeeControlNo,
            $canonicalLeaveTypeId
        );

        $availableBalance = max(round($currentBalance - $pendingReservedDays, 3), 0.0);

        return [
            'current_balance' => $currentBalance,
            'current_balance_hours' => 0.0,
            'pending_reserved_days' => $pendingReservedDays,
            'pending_reserved_hours' => 0.0,
            'available_balance' => $availableBalance,
            'available_balance_hours' => 0.0,
        ];
    }

    private function resolvePendingReservedDaysForTrackedLeaveType(
        string $employeeControlNo,
        int $leaveTypeId,
        ?int $exceptAppId = null
    ): float {
        $canonicalLeaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;
        if ($canonicalLeaveTypeId <= 0) {
            return 0.0;
        }

        $controlNoCandidates = $this->controlNoCandidates($employeeControlNo);
        if ($controlNoCandidates === []) {
            return 0.0;
        }

        $query = LeaveApplication::query()
            ->with('leaveType')
            ->whereIn('status', [
                LeaveApplication::STATUS_PENDING_ADMIN,
                LeaveApplication::STATUS_PENDING_HR,
            ]);

        if ($exceptAppId !== null && $exceptAppId > 0) {
            $query->where('id', '<>', $exceptAppId);
        }

        $pendingApplications = $query
            ->where(function ($query): void {
                $query->where('is_monetization', true)
                    ->orWhereRaw(
                        'UPPER(LTRIM(RTRIM(COALESCE(pay_mode, ?)))) <> ?',
                        [LeaveApplication::PAY_MODE_WITH_PAY, LeaveApplication::PAY_MODE_WITHOUT_PAY]
                    );
            })
            ->whereIn('employee_control_no', $controlNoCandidates)
            ->get();

        if ($pendingApplications->isEmpty()) {
            return 0.0;
        }

        $forcedLeaveTypeId = $this->resolveForcedLeaveTypeId();
        $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
        $sickLeaveTypeId = $this->resolveSickLeaveTypeId();
        $futureYearService = $this->futureYearLeaveService();
        $pendingReservedDays = 0.0;

        if ($vacationLeaveTypeId !== null && $canonicalLeaveTypeId === $vacationLeaveTypeId) {
            $pendingReservedDays += $futureYearService->getReservedDeferredVacationDays(
                $employeeControlNo,
                $canonicalLeaveTypeId,
                $exceptAppId
            );
        }

        foreach ($pendingApplications as $pendingApplication) {
            $applicationLeaveType = $pendingApplication->leaveType
                ?? LeaveType::query()->find((int) $pendingApplication->leave_type_id);
            if (! $applicationLeaveType instanceof LeaveType) {
                continue;
            }

            $applicationLeaveTypeId = $this->resolveCanonicalLeaveTypeId((int) $pendingApplication->leave_type_id)
                ?? (int) $pendingApplication->leave_type_id;
            $applicationDeductibleDays = $this->resolveApplicationDeductibleDays($pendingApplication);
            $applicationTotalDays = round((float) ($pendingApplication->total_days ?? $applicationDeductibleDays), 3);

            if ($futureYearService->isResettableYearly($applicationLeaveType) && $applicationDeductibleDays > 0.0) {
                $activeYear = $futureYearService->resolveActiveBalanceYear($employeeControlNo, $applicationLeaveTypeId);
                $pendingSplit = $futureYearService->splitDeductibleDaysByYear(
                    $pendingApplication->resolvedSelectedDates(),
                    is_array($pendingApplication->selected_date_coverage) ? $pendingApplication->selected_date_coverage : null,
                    is_array($pendingApplication->selected_date_pay_status) ? $pendingApplication->selected_date_pay_status : null,
                    $applicationDeductibleDays,
                    $pendingApplication->start_date?->toDateString(),
                    $activeYear
                );

                if ($pendingSplit['has_future_year']) {
                    if ($vacationLeaveTypeId !== null && $canonicalLeaveTypeId === $vacationLeaveTypeId && LeaveType::isForcedLeaveType($applicationLeaveType, $applicationLeaveTypeId)) {
                        $pendingReservedDays += $applicationDeductibleDays;

                        continue;
                    }

                    $applicationDeductibleDays = (float) ($pendingSplit['current_year_days'] ?? 0.0);
                    if ($applicationDeductibleDays <= 0.0) {
                        continue;
                    }
                }
            }

            $pendingReservedDays += $this->resolvePendingReservedDaysContributionForTrackedLeaveType(
                $pendingApplication,
                $applicationLeaveType,
                $applicationLeaveTypeId,
                $canonicalLeaveTypeId,
                $applicationTotalDays,
                $applicationDeductibleDays,
                $forcedLeaveTypeId,
                $vacationLeaveTypeId,
                $sickLeaveTypeId
            );
        }

        return round(max($pendingReservedDays, 0.0), 3);
    }

    private function resolvePendingReservedDaysContributionForTrackedLeaveType(
        LeaveApplication $app,
        LeaveType $applicationLeaveType,
        int $applicationLeaveTypeId,
        int $targetLeaveTypeId,
        float $applicationTotalDays,
        float $applicationDeductibleDays,
        ?int $forcedLeaveTypeId,
        ?int $vacationLeaveTypeId,
        ?int $sickLeaveTypeId
    ): float {
        if ($targetLeaveTypeId <= 0) {
            return 0.0;
        }

        $primaryReservedDays = $this->resolveStoredPrimaryLeaveDeduction(
            $app,
            $applicationLeaveType,
            $applicationDeductibleDays
        );
        if ($applicationLeaveTypeId === $targetLeaveTypeId) {
            return $primaryReservedDays;
        }

        if ($forcedLeaveTypeId !== null && $targetLeaveTypeId === $forcedLeaveTypeId) {
            return $this->resolveStoredLinkedForcedLeaveDeduction(
                $app,
                $applicationLeaveType,
                $applicationDeductibleDays
            );
        }

        if ($vacationLeaveTypeId !== null && $targetLeaveTypeId === $vacationLeaveTypeId) {
            return $this->resolveStoredLinkedVacationLeaveDeduction(
                $app,
                $applicationLeaveType,
                $applicationDeductibleDays
            );
        }

        if ($sickLeaveTypeId !== null && $targetLeaveTypeId === $sickLeaveTypeId) {
            return $this->resolveStoredLinkedSickLeaveDeduction($app);
        }

        return 0.0;
    }

    private function formatApplication(
        LeaveApplication $app,
        ?array $actorDirectory = null,
        bool $forIndex = false,
        ?array $employeeDirectory = null
    ): array {
        $documentVerification = $forIndex ? null : $this->documentVerificationService->issue($app);

        $resolvedEmployee = null;
        $rawControlNo = trim((string) ($app->employee_control_no ?? ''));
        if ($employeeDirectory !== null && $rawControlNo !== '') {
            $normalizedControlNo = $this->normalizeControlNo($rawControlNo);
            $resolvedEmployee = $employeeDirectory[$rawControlNo]
                ?? $employeeDirectory[$normalizedControlNo]
                ?? $employeeDirectory[(int) $normalizedControlNo]
                ?? null;
        }
        if ($resolvedEmployee === null && ! $forIndex) {
            $resolvedEmployee = $this->resolveApplicationEmployee($app);
        }

        $employeeName = trim((string) ($app->employee_name ?? ''));
        if ($employeeName === '' && $resolvedEmployee !== null) {
            $employeeName = $this->formatEmployeeFullName($resolvedEmployee);
        }
        if ($employeeName === '' && $forIndex) {
            $normalizedControlNo = $this->normalizeControlNo($rawControlNo);
            $employeeName = $actorDirectory['employee'][$normalizedControlNo] ?? '';
        }
        if ($employeeName === '' && ! $forIndex) {
            $resolvedEmployee = $this->resolveApplicationEmployee($app);
            $employeeName = $this->formatEmployeeFullName($resolvedEmployee);
        }
        $applicantName = $employeeName !== ''
            ? $employeeName
            : trim((string) ($app->applicantAdmin?->full_name ?? ''));
        if ($applicantName === '') {
            $applicantName = $this->resolveEmployeeDisplayName($app);
        }
        $office = $resolvedEmployee?->office ?? ($app->applicantAdmin?->department?->name ?? '');
        $employeeInfo = $this->resolveEmployeePositionAndSalary($resolvedEmployee);
        $monthlyRate = $employeeInfo['salary'];
        $durationDays = (float) $app->total_days;
        $pendingUpdateMeta = $this->resolvePendingUpdateMeta($app);
        $latestUpdateMeta = $this->resolveLatestUpdateMeta($app);

        if ($forIndex) {
            $leaveBalanceSnapshot = [];
            $vacationLeaveBalance = null;
            $sickLeaveBalance = null;
            $terminalLeaveEstimatedAmount = null;
            $currentLeaveBalance = null;
        } else {
            $leaveBalanceSnapshot = $this->getApplicationLeaveBalanceSnapshot($app);
            $vacationLeaveBalance = $this->findLeaveTypeBalanceByNameInSnapshot($leaveBalanceSnapshot, 'Vacation Leave');
            $sickLeaveBalance = $this->findLeaveTypeBalanceByNameInSnapshot($leaveBalanceSnapshot, 'Sick Leave');
            $terminalLeaveEstimatedAmount = $this->resolveTerminalLeaveEstimatedAmount(
                $monthlyRate,
                $vacationLeaveBalance,
                $sickLeaveBalance
            );
            $currentLeaveBalance = $this->findLeaveTypeBalanceInSnapshot($leaveBalanceSnapshot, (int) $app->leave_type_id);
        }

        $monetizationComponents = (bool) $app->is_monetization
            ? $this->resolveStoredMonetizationLeaveCreditComponents($app)
            : [];
        $displayLeaveTypeName = (bool) $app->is_monetization && $monetizationComponents !== []
            ? $this->formatMonetizationComponentsLabel($monetizationComponents, false)
            : ($app->leaveType?->name ?? 'Unknown');
        $isForcedLeave = LeaveType::isForcedLeaveType($app->leaveType, (int) $app->leave_type_id);

        $normalizedPayMode = $this->normalizePayMode($app->pay_mode ?? null, (bool) $app->is_monetization);
        $hasForcedLeaveHrLedgerOverride = $isForcedLeave
            && (
                is_array($app->selected_date_pay_status)
                || is_array($app->selected_date_deduction)
                || is_array($app->selected_date_without_pay)
                || round(max((float) ($app->without_pay_days ?? 0.0), 0.0), 3) > 0.0
            );
        if ($isForcedLeave && ! $hasForcedLeaveHrLedgerOverride) {
            $normalizedPayMode = LeaveApplication::PAY_MODE_WITH_PAY;
        }
        $withoutPay = $normalizedPayMode === LeaveApplication::PAY_MODE_WITHOUT_PAY;
        $selectedDatePayStatus = is_array($app->selected_date_pay_status) ? $app->selected_date_pay_status : null;
        $deductibleDays = $isForcedLeave && ! $hasForcedLeaveHrLedgerOverride
            ? round(max((float) ($app->total_days ?? 0.0), 0.0), 3)
            : $this->resolveApplicationDeductibleDays($app);
        $withoutPayDays = round(max((float) ($app->without_pay_days ?? 0.0), 0.0), 3);
        $ctoDeductedHours = $this->resolveApplicationCtoDeductedHours($app);
        $hasPendingApprovedUpdateRequest = $this->hasPendingApprovedUpdateRequest($app);
        $displayStatus = $this->shouldPresentApprovedWhilePendingUpdate($app, $hasPendingApprovedUpdateRequest)
            ? $this->statusToFrontend(LeaveApplication::STATUS_APPROVED)
            : $this->statusToFrontend($app->status);
        $queueMeta = $this->resolveLeaveHrQueueMeta($app);
        $logs = $app->relationLoaded('logs')
            ? $app->logs
                ->filter(fn ($log) => $log instanceof LeaveApplicationLog)
                ->sort(function (LeaveApplicationLog $a, LeaveApplicationLog $b) {
                    $timeA = $a->created_at?->timestamp ?? 0;
                    $timeB = $b->created_at?->timestamp ?? 0;
                    if ($timeA === $timeB) {
                        return ($a->id ?? 0) <=> ($b->id ?? 0);
                    }

                    return $timeA <=> $timeB;
                })
                ->values()
            : collect();

        if ($actorDirectory === null && $logs->isNotEmpty()) {
            $actorDirectory = $this->buildWorkflowActorDirectory([$app]);
        }

        $hrReceivedLog = $logs->last(
            fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_HR_RECEIVED
                && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
        );
        $cmoCbmoReviewedLog = $logs->last(
            fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_CMO_CBMO_REVIEWED
                && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
        );
        $hrReleasedLog = $logs->last(
            fn (LeaveApplicationLog $log) => $log->action === LeaveApplicationLog::ACTION_HR_RELEASED
                && strtoupper((string) $log->performed_by_type) === LeaveApplicationLog::PERFORMER_HR
        );
        $statusHistory = $logs
            ->map(function (LeaveApplicationLog $log) use ($actorDirectory, $applicantName): array {
                $actorName = $actorDirectory ? $this->resolveWorkflowPerformerName($log, $actorDirectory, $applicantName) : null;
                if (! $actorName) {
                    $performerType = strtoupper((string) $log->performed_by_type);
                    if ($performerType === LeaveApplicationLog::PERFORMER_EMPLOYEE) {
                        $actorName = $applicantName ?: 'Employee';
                    } elseif ($performerType === LeaveApplicationLog::PERFORMER_ADMIN) {
                        $actorName = 'Department Admin';
                    } elseif ($performerType === LeaveApplicationLog::PERFORMER_HR) {
                        $actorName = 'HR Admin';
                    }
                }

                return [
                    'id' => (int) $log->id,
                    'leave_application_id' => (int) $log->leave_application_id,
                    'action' => $log->action,
                    'stage' => $this->mapWorkflowLogStage($log),
                    'performed_by_type' => strtoupper((string) $log->performed_by_type),
                    'performed_by_id' => $log->performed_by_id !== null ? (int) $log->performed_by_id : null,
                    'actor_name' => $actorName,
                    'action_by_name' => $actorName,
                    'action_by' => $actorName,
                    'remarks' => $log->remarks,
                    'created_at' => $log->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        $effectiveRecallDateKeys = $this->resolveEffectiveStoredRecallDateKeys($app);

        $data = [
            'id' => $app->id,
            'document_verification' => $documentVerification,
            'documentVerification' => $documentVerification,
            'employee_control_no' => $app->employee_control_no,
            'applicant_admin_id' => $app->applicant_admin_id,
            'is_department_head' => $this->isDepartmentHeadRecord($resolvedEmployee?->control_no ?? $app->employee_control_no),
            'leave_type_id' => $app->leave_type_id,
            'leaveType' => $displayLeaveTypeName,
            'leave_type_name' => $displayLeaveTypeName,
            'startDate' => $app->start_date ? \Carbon\Carbon::parse($app->start_date)->toDateString() : null,
            'endDate' => $app->end_date ? \Carbon\Carbon::parse($app->end_date)->toDateString() : null,
            'days' => $durationDays,
            'duration_value' => $durationDays,
            'duration_unit' => 'day',
            'duration_label' => self::formatDays($durationDays),
            'reason' => $app->reason,
            'details_of_leave' => $app->details_of_leave,
            'detailsOfLeave' => $app->details_of_leave,
            'status' => $displayStatus,
            'rawStatus' => $app->status,
            'queue_group_status' => $queueMeta['group_status'],
            'queueGroupStatus' => $queueMeta['group_status'],
            'queue_group_priority' => $queueMeta['group_priority'],
            'queueGroupPriority' => $queueMeta['group_priority'],
            'queue_stage_key' => $queueMeta['stage_key'],
            'queueStageKey' => $queueMeta['stage_key'],
            'queue_stage_priority' => $queueMeta['stage_priority'],
            'queueStagePriority' => $queueMeta['stage_priority'],
            'dateFiled' => $app->created_at ? $app->created_at->toDateString() : '',
            'filedAt' => $app->created_at?->toIso8601String(),
            'filed_at' => $app->created_at?->toIso8601String(),
            'createdAt' => $app->created_at?->toIso8601String(),
            'created_at' => $app->created_at?->toIso8601String(),
            'remarks' => $app->remarks,
            'pending_update' => $pendingUpdateMeta['payload'],
            'pending_update_action_type' => $pendingUpdateMeta['action_type'],
            'pending_update_reason' => $pendingUpdateMeta['reason'],
            'pending_update_previous_status' => $pendingUpdateMeta['previous_status'],
            'pending_update_requested_by' => $pendingUpdateMeta['requested_by'],
            'pending_update_requested_at' => $pendingUpdateMeta['requested_at']?->toIso8601String(),
            'pendingUpdateRequestedAt' => $pendingUpdateMeta['requested_at']?->toIso8601String(),
            'pendingUpdateRequestedBy' => $pendingUpdateMeta['requested_by'],
            'pendingUpdateReason' => $pendingUpdateMeta['reason'],
            'pendingUpdateActionType' => $pendingUpdateMeta['action_type'],
            'pendingUpdatePreviousStatus' => $pendingUpdateMeta['previous_status'],
            'has_pending_update_request' => $hasPendingApprovedUpdateRequest,
            'latest_update_request_status' => $latestUpdateMeta['status'],
            'latest_update_request_payload' => $latestUpdateMeta['payload'],
            'latest_update_request_action_type' => $latestUpdateMeta['action_type'],
            'latest_update_request_reason' => $latestUpdateMeta['reason'],
            'latest_update_request_previous_status' => $latestUpdateMeta['previous_status'],
            'latest_update_requested_by' => $latestUpdateMeta['requested_by'],
            'latest_update_requested_at' => $latestUpdateMeta['requested_at']?->toIso8601String(),
            'latest_update_reviewed_at' => $latestUpdateMeta['reviewed_at']?->toIso8601String(),
            'latest_update_review_remarks' => $latestUpdateMeta['review_remarks'],
            'update_requests' => $this->formatApplicationUpdateRequests($app),
            'updateRequests' => $this->formatApplicationUpdateRequests($app),
            'selected_dates' => $app->resolvedSelectedDates(),
            'selected_date_pay_status' => $selectedDatePayStatus,
            'selected_date_coverage' => is_array($app->selected_date_coverage) ? $app->selected_date_coverage : null,
            'selected_date_half_day_portion' => is_array($app->selected_date_half_day_portion) ? $app->selected_date_half_day_portion : null,
            'selectedDateHalfDayPortion' => is_array($app->selected_date_half_day_portion) ? $app->selected_date_half_day_portion : null,
            'selected_date_half_day_period' => is_array($app->selected_date_half_day_portion) ? $app->selected_date_half_day_portion : null,
            'selectedDateHalfDayPeriod' => is_array($app->selected_date_half_day_portion) ? $app->selected_date_half_day_portion : null,
            'selected_date_halfday_period' => is_array($app->selected_date_half_day_portion) ? $app->selected_date_half_day_portion : null,
            'selected_date_deduction' => is_array($app->selected_date_deduction) ? $app->selected_date_deduction : null,
            'selectedDateDeduction' => is_array($app->selected_date_deduction) ? $app->selected_date_deduction : null,
            'deductible_days_by_date' => is_array($app->selected_date_deduction) ? $app->selected_date_deduction : null,
            'selected_date_without_pay' => is_array($app->selected_date_without_pay) ? $app->selected_date_without_pay : null,
            'selectedDateWithoutPay' => is_array($app->selected_date_without_pay) ? $app->selected_date_without_pay : null,
            'without_pay_days_by_date' => is_array($app->selected_date_without_pay) ? $app->selected_date_without_pay : null,
            'wop_days_by_date' => is_array($app->selected_date_without_pay) ? $app->selected_date_without_pay : null,
            'commutation' => $app->commutation ?? 'Not Requested',
            'pay_mode' => $normalizedPayMode,
            'allow_sl_vl_cross_deduction' => (bool) ($app->allow_sl_vl_cross_deduction ?? false),
            'pay_status' => $withoutPay ? 'Without Pay' : 'With Pay',
            'without_pay' => $withoutPay,
            'with_pay' => ! $withoutPay,
            'linked_forced_leave_deducted_days' => round(max((float) ($app->linked_forced_leave_deducted_days ?? 0.0), 0.0), 3),
            'linked_vacation_leave_deducted_days' => round(max((float) ($app->linked_vacation_leave_deducted_days ?? 0.0), 0.0), 3),
            'linked_sick_leave_deducted_days' => round(max((float) ($app->linked_sick_leave_deducted_days ?? 0.0), 0.0), 3),
            'attachment_required' => (bool) ($app->attachment_required ?? false),
            'attachment_submitted' => (bool) ($app->attachment_submitted ?? false),
            'attachment_reference' => $this->trimNullableString($app->attachment_reference ?? null),
            'attachment_available' => $this->trimNullableString($app->attachment_reference ?? null) !== null,
            'has_attachment' => $this->trimNullableString($app->attachment_reference ?? null) !== null,
            'is_monetization' => (bool) $app->is_monetization,
            'monetization_leave_credits' => $monetizationComponents,
            'monetizationLeaveCredits' => $monetizationComponents,
            'monetization_leave_credit_label' => $monetizationComponents !== []
                ? $this->formatMonetizationComponentsLabel($monetizationComponents)
                : null,
            'equivalent_amount' => $app->equivalent_amount ? (float) $app->equivalent_amount : null,
            'rate_mon' => $monthlyRate,
            'vl_balance' => $vacationLeaveBalance,
            'sl_balance' => $sickLeaveBalance,
            'terminal_leave_estimated_amount' => $terminalLeaveEstimatedAmount,
            'deductible_days' => $deductibleDays,
            'with_pay_days' => $deductibleDays,
            'withPayDays' => $deductibleDays,
            'without_pay_days' => $withoutPayDays,
            'withoutPayDays' => $withoutPayDays,
            'cto_deducted_hours' => $ctoDeductedHours,
            'leaveBalance' => $currentLeaveBalance,
            'leaveBalances' => $leaveBalanceSnapshot,
            'leave_balances' => $leaveBalanceSnapshot,
            'employee_leave_balances' => $leaveBalanceSnapshot,
            'certificationLeaveCredits' => $forIndex ? [] : $this->resolveCertificationLeaveCredits($app, $leaveBalanceSnapshot),
            'admin_id' => $app->admin_id,
            'hr_id' => $app->hr_id,
            'admin_approved_at' => $app->admin_approved_at?->toIso8601String(),
            'hr_approved_at' => $app->hr_approved_at?->toIso8601String(),
            'received_at' => $hrReceivedLog?->created_at?->toIso8601String(),
            'receivedAt' => $hrReceivedLog?->created_at?->toIso8601String(),
            'hr_received_at' => $hrReceivedLog?->created_at?->toIso8601String(),
            'cmo_cbmo_reviewed_at' => $cmoCbmoReviewedLog?->created_at?->toIso8601String(),
            'cmoCbmoReviewedAt' => $cmoCbmoReviewedLog?->created_at?->toIso8601String(),
            'released_at' => $hrReleasedLog?->created_at?->toIso8601String(),
            'releasedAt' => $hrReleasedLog?->created_at?->toIso8601String(),
            'hr_released_at' => $hrReleasedLog?->created_at?->toIso8601String(),
            'has_hr_received' => $hrReceivedLog !== null,
            'hasHrReceived' => $hrReceivedLog !== null,
            'has_cmo_cbmo_reviewed' => $cmoCbmoReviewedLog !== null,
            'hasCmoCbmoReviewed' => $cmoCbmoReviewedLog !== null,
            'has_hr_released' => $hrReleasedLog !== null,
            'hasHrReleased' => $hrReleasedLog !== null,
            'status_history' => $statusHistory,
            'logs' => $statusHistory,
            'recallEffectiveDate' => $app->recall_effective_date?->toDateString(),
            'recall_effective_date' => $app->recall_effective_date?->toDateString(),
            'recallSelectedDates' => $effectiveRecallDateKeys !== [] ? $effectiveRecallDateKeys : null,
            'recall_selected_dates' => $effectiveRecallDateKeys !== [] ? $effectiveRecallDateKeys : null,
            'surname' => $resolvedEmployee?->surname,
            'firstname' => $resolvedEmployee?->firstname,
            'middlename' => $resolvedEmployee?->middlename,
            'employeeName' => $applicantName,
            'employee_name' => $applicantName,
            'applicantName' => $applicantName,
            'applicant_name' => $applicantName,
            'office' => $office,
            'position' => $employeeInfo['position'],
            'salary' => $employeeInfo['salary'],
            'officeAcronym' => $resolvedEmployee?->officeAcronym,
            'office_acronym' => $resolvedEmployee?->officeAcronym,
            'hrisOfficeAcronym' => $resolvedEmployee?->hrisOfficeAcronym,
            'hris_office_acronym' => $resolvedEmployee?->hrisOfficeAcronym,
            'employment_status' => $resolvedEmployee?->status,
            'employment_status_key' => LeaveType::normalizeEmploymentStatusKey($resolvedEmployee?->status),
        ];

        if ($resolvedEmployee) {
            $data['employee'] = [
                'control_no' => $resolvedEmployee->control_no,
                'firstname' => $resolvedEmployee->firstname,
                'middlename' => $resolvedEmployee->middlename,
                'surname' => $resolvedEmployee->surname,
                'full_name' => $this->formatEmployeeFullName($resolvedEmployee),
                'designation' => $resolvedEmployee->designation,
                'office' => $resolvedEmployee->office,
                'officeAcronym' => $resolvedEmployee->officeAcronym,
                'office_acronym' => $resolvedEmployee->officeAcronym,
                'hrisOfficeAcronym' => $resolvedEmployee->hrisOfficeAcronym,
                'hris_office_acronym' => $resolvedEmployee->hrisOfficeAcronym,
                'employment_status' => $resolvedEmployee->status,
                'employment_status_key' => LeaveType::normalizeEmploymentStatusKey($resolvedEmployee->status),
                'status' => $resolvedEmployee->status,
            ];
        }

        return $data;
    }

    private function streamApplicationAttachment(LeaveApplication $application)
    {
        $reference = $this->trimNullableString($application->attachment_reference ?? null);
        if ($reference === null) {
            return response()->json(['message' => 'No uploaded attachment found for this leave application.'], 404);
        }

        if (filter_var($reference, FILTER_VALIDATE_URL)) {
            return redirect()->away($reference);
        }

        $normalizedReference = ltrim(str_replace('\\', '/', $reference), '/');
        if ($normalizedReference === '' || str_contains($normalizedReference, '..')) {
            return response()->json(['message' => 'Attachment file not found.'], 404);
        }

        if (str_starts_with($normalizedReference, 'storage/')) {
            $normalizedReference = ltrim(substr($normalizedReference, strlen('storage/')), '/');
        }

        $candidatePaths = [$normalizedReference];
        if (! str_starts_with($normalizedReference, 'public/')) {
            $candidatePaths[] = 'public/'.$normalizedReference;
        }

        $candidateDisks = array_values(array_unique(array_filter([
            (string) config('filesystems.default', 'local'),
            'public',
            'local',
        ])));

        foreach ($candidateDisks as $disk) {
            /** @var FilesystemAdapter $storage */
            $storage = Storage::disk($disk);
            foreach ($candidatePaths as $path) {
                if (! $storage->exists($path)) {
                    continue;
                }

                $filename = basename($path);
                $mimeType = $storage->mimeType($path) ?: 'application/octet-stream';

                return $storage->response(
                    $path,
                    $filename,
                    [
                        'Content-Type' => $mimeType,
                        'Content-Disposition' => 'inline; filename="'.$filename.'"',
                        'X-Content-Type-Options' => 'nosniff',
                    ]
                );
            }
        }

        return response()->json(['message' => 'Attachment file not found.'], 404);
    }

    /**
     * Reprice future pending leave applications using the current
     * work-schedule deductions.
     *
     * Approved applications are intentionally excluded so historical
     * approved records remain unchanged when schedules are updated.
     *
     * @return array{
     *   checked:int,
     *   repriced:int,
     *   skipped:int,
     *   failed:int,
     *   updated_application_ids:array<int,int>,
     *   errors:array<int,array{application_id:int,reason:string}>
     * }
     */
    public function repriceFutureApprovedApplicationsForScheduleChange(?string $employeeControlNo = null): array
    {
        $stats = [
            'checked' => 0,
            'repriced' => 0,
            'skipped' => 0,
            'failed' => 0,
            'updated_application_ids' => [],
            'errors' => [],
        ];

        $query = LeaveApplication::query()
            ->with('leaveType')
            ->whereIn('status', [
                LeaveApplication::STATUS_PENDING_ADMIN,
                LeaveApplication::STATUS_PENDING_HR,
            ])
            ->where(function ($nestedQuery): void {
                $nestedQuery->whereNull('is_monetization')
                    ->orWhere('is_monetization', false);
            });

        $targetControlNo = trim((string) ($employeeControlNo ?? ''));
        if ($targetControlNo !== '') {
            $controlNoCandidates = $this->controlNoCandidates($targetControlNo);
            if ($controlNoCandidates === []) {
                return $stats;
            }

            $query->whereIn('employee_control_no', $controlNoCandidates);
        }

        $applications = $query
            ->orderBy('id')
            ->get();

        if ($applications->isEmpty()) {
            return $stats;
        }

        $today = now()->toDateString();
        $forcedLeaveTypeId = $this->resolveForcedLeaveTypeId();
        $vacationLeaveTypeId = $this->resolveVacationLeaveTypeId();
        $sickLeaveTypeId = $this->resolveSickLeaveTypeId();

        foreach ($applications as $application) {
            $stats['checked']++;

            $lastLeaveDate = $this->resolveApplicationLastLeaveDate($application);
            if ($lastLeaveDate === null || $lastLeaveDate < $today) {
                $stats['skipped']++;

                continue;
            }

            $leaveType = $application->leaveType
                ?? LeaveType::query()->find((int) $application->leave_type_id);
            if (! $leaveType instanceof LeaveType) {
                $stats['failed']++;
                $stats['errors'][] = [
                    'application_id' => (int) $application->id,
                    'reason' => 'Leave type could not be resolved.',
                ];

                continue;
            }
            $application->setRelation('leaveType', $leaveType);

            $policyResolution = $this->applyRegularLeavePolicy(
                $leaveType,
                (float) ($application->total_days ?? 0),
                $application->resolvedSelectedDates(),
                is_array($application->selected_date_coverage) ? $application->selected_date_coverage : null,
                is_array($application->selected_date_pay_status) ? $application->selected_date_pay_status : null,
                $application->pay_mode ?? LeaveApplication::PAY_MODE_WITH_PAY,
                false,
                (bool) ($application->attachment_submitted ?? false),
                $this->trimNullableString($application->attachment_reference ?? null),
                false,
                $application->created_at ?? null,
                $application->start_date?->toDateString(),
                $application->end_date?->toDateString(),
                (string) ($application->employee_control_no ?? ''),
                false,
                $this->trimNullableString($application->details_of_leave ?? null)
            );

            if ($policyResolution instanceof JsonResponse) {
                $stats['failed']++;
                $stats['errors'][] = [
                    'application_id' => (int) $application->id,
                    'reason' => 'Policy resolution failed during repricing.',
                ];

                continue;
            }

            $targetPayMode = $policyResolution['pay_mode'];
            $targetSelectedDatePayStatus = $policyResolution['selected_date_pay_status'];
            $targetDeductibleDays = round(max((float) ($policyResolution['deductible_days'] ?? 0.0), 0.0), 3);
            $targetCtoDeductedHours = round(max((float) ($policyResolution['cto_deducted_hours'] ?? 0.0), 0.0), 2);

            $sourcePayMode = $this->normalizePayMode($application->pay_mode ?? null, false);
            $sourceDeductibleDays = $this->resolveApplicationDeductibleDays($application);
            $sourceCtoDeductedHours = $this->resolveApplicationCtoDeductedHours($application);
            $applicationStatus = strtoupper(trim((string) ($application->status ?? '')));
            $isPendingStatus = in_array($applicationStatus, [
                LeaveApplication::STATUS_PENDING_ADMIN,
                LeaveApplication::STATUS_PENDING_HR,
            ], true);
            $shouldReconcileBalances = $applicationStatus === LeaveApplication::STATUS_APPROVED
                || ($isPendingStatus && $this->hasPendingApprovedUpdateRequest($application));

            $canonicalLeaveTypeId = $this->resolveCanonicalLeaveTypeId((int) $application->leave_type_id)
                ?? (int) $application->leave_type_id;
            $requestedTotalDays = round((float) ($application->total_days ?? $sourceDeductibleDays), 2);

            $sourceDeductsBalance = $this->applicationDeductsEmployeeBalance(
                false,
                $leaveType,
                $sourcePayMode
            );
            $targetDeductsBalance = $this->applicationDeductsEmployeeBalance(
                false,
                $leaveType,
                $targetPayMode
            );

            $sourcePrimaryDeduction = $sourceDeductsBalance
                ? $this->resolveStoredPrimaryLeaveDeduction($application, $leaveType, $sourceDeductibleDays)
                : 0.0;
            $sourceLinkedForcedDeduction = $sourceDeductsBalance
                ? $this->resolveStoredLinkedForcedLeaveDeduction($application, $leaveType, $sourceDeductibleDays)
                : 0.0;
            $sourceLinkedVacationDeduction = $sourceDeductsBalance
                ? $this->resolveStoredLinkedVacationLeaveDeduction($application, $leaveType, $sourceDeductibleDays)
                : 0.0;
            $sourceLinkedSickDeduction = $sourceDeductsBalance
                ? $this->resolveStoredLinkedSickLeaveDeduction($application)
                : 0.0;

            $targetAllowSlVlCrossDeduction = (bool) ($application->allow_sl_vl_cross_deduction ?? false);
            $targetPrimaryAvailableBeforeApplication = $this->resolveTrackedLeaveBalanceBeforeApplicationDeduction(
                $application,
                $canonicalLeaveTypeId,
                $sourcePrimaryDeduction
            );
            $targetForcedAvailableBeforeApplication = $this->resolveTrackedLeaveBalanceBeforeApplicationDeduction(
                $application,
                $forcedLeaveTypeId,
                $sourceLinkedForcedDeduction
            );
            $targetVacationAvailableBeforeApplication = $this->resolveTrackedLeaveBalanceBeforeApplicationDeduction(
                $application,
                $vacationLeaveTypeId,
                $sourceLinkedVacationDeduction
            );
            $targetSickAvailableBeforeApplication = $this->resolveTrackedLeaveBalanceBeforeApplicationDeduction(
                $application,
                $sickLeaveTypeId,
                $sourceLinkedSickDeduction
            );
            $targetSlVlCrossLeaveTypeId = $leaveType instanceof LeaveType
                ? $this->resolveSlVlCrossDeductionTargetLeaveTypeId(
                    $leaveType,
                    $canonicalLeaveTypeId,
                    false,
                    $targetAllowSlVlCrossDeduction,
                    $sickLeaveTypeId,
                    $vacationLeaveTypeId
                )
                : null;
            $targetSlVlCrossBreakdown = $targetDeductsBalance && $leaveType instanceof LeaveType
                ? $this->resolveSlVlCrossDeductionBreakdown(
                    $leaveType,
                    $canonicalLeaveTypeId,
                    false,
                    $targetDeductibleDays,
                    $targetAllowSlVlCrossDeduction,
                    $sickLeaveTypeId,
                    $vacationLeaveTypeId,
                    $targetPrimaryAvailableBeforeApplication,
                    $targetSlVlCrossLeaveTypeId === $vacationLeaveTypeId
                        ? $targetVacationAvailableBeforeApplication
                        : $targetSickAvailableBeforeApplication,
                    $application->resolvedSelectedDates(),
                    $targetSelectedDatePayStatus,
                    is_array($application->selected_date_coverage) ? $application->selected_date_coverage : null,
                    $requestedTotalDays,
                    (string) ($application->employee_control_no ?? '')
                )
                : [
                    'primary_deduction_days' => 0.0,
                    'linked_vacation_deduction_days' => 0.0,
                    'linked_sick_deduction_days' => 0.0,
                ];

            $targetPrimaryDeduction = $targetDeductsBalance
                ? (
                    $targetAllowSlVlCrossDeduction && $targetSlVlCrossLeaveTypeId !== null
                        ? (float) ($targetSlVlCrossBreakdown['primary_deduction_days'] ?? 0.0)
                        : $this->resolvePrimaryLeaveTrackedDeductionDays(
                            $leaveType,
                            $canonicalLeaveTypeId,
                            false,
                            $requestedTotalDays,
                            $targetDeductibleDays,
                            $forcedLeaveTypeId,
                            $vacationLeaveTypeId
                        )
                )
                : 0.0;

            $isTargetForcedLeaveApplication = $forcedLeaveTypeId !== null
                && $canonicalLeaveTypeId === $forcedLeaveTypeId;
            $targetLinkedForcedDeductionBase = $isTargetForcedLeaveApplication
                ? $targetDeductibleDays
                : $targetPrimaryDeduction;
            $targetLinkedForcedDeduction = (
                $targetDeductsBalance
                && (
                    $isTargetForcedLeaveApplication
                    || $this->shouldLeaveTypeDeductForcedLeave(
                        $leaveType,
                        $canonicalLeaveTypeId,
                        false,
                        $forcedLeaveTypeId
                    )
                )
            )
                ? round(min(max($targetLinkedForcedDeductionBase, 0.0), $targetForcedAvailableBeforeApplication), 3)
                : 0.0;

            $targetLinkedVacationDeduction = $targetDeductsBalance
                ? (
                    $targetAllowSlVlCrossDeduction && $targetSlVlCrossLeaveTypeId === $vacationLeaveTypeId
                        ? (float) ($targetSlVlCrossBreakdown['linked_vacation_deduction_days'] ?? 0.0)
                        : $this->resolveLeaveTypeVacationLeaveDeductionDays(
                            $leaveType,
                            $canonicalLeaveTypeId,
                            false,
                            $requestedTotalDays,
                            $targetDeductibleDays,
                            $forcedLeaveTypeId,
                            $vacationLeaveTypeId
                        )
                )
                : 0.0;
            $targetLinkedSickDeduction = $targetDeductsBalance
                ? (float) ($targetSlVlCrossBreakdown['linked_sick_deduction_days'] ?? 0.0)
                : 0.0;

            $deltaPrimaryDeduction = round($targetPrimaryDeduction - $sourcePrimaryDeduction, 3);
            $deltaLinkedForcedDeduction = round($targetLinkedForcedDeduction - $sourceLinkedForcedDeduction, 3);
            $deltaLinkedVacationDeduction = round($targetLinkedVacationDeduction - $sourceLinkedVacationDeduction, 3);
            $deltaLinkedSickDeduction = round($targetLinkedSickDeduction - $sourceLinkedSickDeduction, 3);

            if (abs($deltaPrimaryDeduction) < 0.001) {
                $deltaPrimaryDeduction = 0.0;
            }
            if (abs($deltaLinkedForcedDeduction) < 0.001) {
                $deltaLinkedForcedDeduction = 0.0;
            }
            if (abs($deltaLinkedVacationDeduction) < 0.001) {
                $deltaLinkedVacationDeduction = 0.0;
            }
            if (abs($deltaLinkedSickDeduction) < 0.001) {
                $deltaLinkedSickDeduction = 0.0;
            }

            if (! $shouldReconcileBalances) {
                $deltaPrimaryDeduction = 0.0;
                $deltaLinkedForcedDeduction = 0.0;
                $deltaLinkedVacationDeduction = 0.0;
                $deltaLinkedSickDeduction = 0.0;
            }

            $targetStoredCtoDeductedHours = $this->hasLeaveApplicationCtoHoursColumn()
                && $this->isCtoLeaveType($leaveType, $canonicalLeaveTypeId)
                && $targetCtoDeductedHours > 0
                    ? $targetCtoDeductedHours
                    : null;

            $hasApplicationFieldChanges = $sourcePayMode !== $targetPayMode
                || round($sourceDeductibleDays, 3) !== $targetDeductibleDays
                || round($sourceCtoDeductedHours, 2) !== round(max((float) ($targetStoredCtoDeductedHours ?? 0.0), 0.0), 2)
                || (is_array($application->selected_date_pay_status) ? $application->selected_date_pay_status : null) !== $targetSelectedDatePayStatus
                || round(max((float) ($application->linked_forced_leave_deducted_days ?? 0.0), 0.0), 3) !== $targetLinkedForcedDeduction
                || round(max((float) ($application->linked_vacation_leave_deducted_days ?? 0.0), 0.0), 3) !== $targetLinkedVacationDeduction
                || round(max((float) ($application->linked_sick_leave_deducted_days ?? 0.0), 0.0), 3) !== $targetLinkedSickDeduction;

            if (
                ! $hasApplicationFieldChanges
                && $deltaPrimaryDeduction === 0.0
                && $deltaLinkedForcedDeduction === 0.0
                && $deltaLinkedVacationDeduction === 0.0
                && $deltaLinkedSickDeduction === 0.0
            ) {
                $stats['skipped']++;

                continue;
            }

            $balanceConflictCode = 'HR_SCHEDULE_REPRICE_BALANCE_CONFLICT_'.(int) $application->id;

            try {
                DB::transaction(function () use (
                    $application,
                    $canonicalLeaveTypeId,
                    $forcedLeaveTypeId,
                    $vacationLeaveTypeId,
                    $sickLeaveTypeId,
                    $deltaPrimaryDeduction,
                    $deltaLinkedForcedDeduction,
                    $deltaLinkedVacationDeduction,
                    $deltaLinkedSickDeduction,
                    $shouldReconcileBalances,
                    $balanceConflictCode,
                    $targetPayMode,
                    $targetSelectedDatePayStatus,
                    $targetDeductibleDays,
                    $targetStoredCtoDeductedHours,
                    $targetLinkedForcedDeduction,
                    $targetLinkedVacationDeduction,
                    $targetLinkedSickDeduction,
                    $leaveType
                ): void {
                    if ($shouldReconcileBalances) {
                        $this->applyScheduleRepricingBalanceDelta(
                            $application,
                            $canonicalLeaveTypeId,
                            $deltaPrimaryDeduction,
                            $balanceConflictCode
                        );

                        if ($forcedLeaveTypeId !== null) {
                            $this->applyScheduleRepricingBalanceDelta(
                                $application,
                                $forcedLeaveTypeId,
                                $deltaLinkedForcedDeduction,
                                $balanceConflictCode
                            );
                        }

                        if ($vacationLeaveTypeId !== null) {
                            $this->applyScheduleRepricingBalanceDelta(
                                $application,
                                $vacationLeaveTypeId,
                                $deltaLinkedVacationDeduction,
                                $balanceConflictCode
                            );
                        }

                        if ($sickLeaveTypeId !== null) {
                            $this->applyScheduleRepricingBalanceDelta(
                                $application,
                                $sickLeaveTypeId,
                                $deltaLinkedSickDeduction,
                                $balanceConflictCode
                            );
                        }
                    }

                    $application->update([
                        'pay_mode' => $targetPayMode,
                        'selected_date_pay_status' => $targetSelectedDatePayStatus,
                        'deductible_days' => $targetDeductibleDays,
                        'cto_deducted_hours' => $targetStoredCtoDeductedHours,
                        'linked_forced_leave_deducted_days' => $targetLinkedForcedDeduction,
                        'linked_vacation_leave_deducted_days' => $targetLinkedVacationDeduction,
                        'linked_sick_leave_deducted_days' => $targetLinkedSickDeduction,
                    ]);

                    if ($application->employee_control_no && $this->isCtoLeaveType($leaveType, $canonicalLeaveTypeId)) {
                        $this->syncEmployeeCtoBalance((string) $application->employee_control_no, true);
                    }
                });
            } catch (\RuntimeException $exception) {
                if ($exception->getMessage() !== $balanceConflictCode) {
                    throw $exception;
                }

                $stats['failed']++;
                $stats['errors'][] = [
                    'application_id' => (int) $application->id,
                    'reason' => 'Insufficient balance while repricing leave.',
                ];

                continue;
            }

            $stats['repriced']++;
            $stats['updated_application_ids'][] = (int) $application->id;
        }

        return $stats;
    }

    private function applyScheduleRepricingBalanceDelta(
        LeaveApplication $application,
        int $leaveTypeId,
        float $deltaDays,
        string $balanceConflictCode
    ): void {
        $normalizedDeltaDays = round($deltaDays, 3);
        if ($leaveTypeId <= 0 || abs($normalizedDeltaDays) < 0.001) {
            return;
        }

        if ($application->employee_control_no) {
            $balance = $this->findPreferredEmployeeLeaveBalanceRecord(
                (string) $application->employee_control_no,
                $leaveTypeId,
                true
            );

            if (! $balance) {
                if ($normalizedDeltaDays > 0) {
                    throw new \RuntimeException($balanceConflictCode);
                }

                $canonicalControlNo = trim((string) (
                    $this->findEmployeeByControlNo((string) $application->employee_control_no)?->control_no
                    ?? $application->employee_control_no
                ));
                if ($canonicalControlNo === '') {
                    throw new \RuntimeException($balanceConflictCode);
                }

                $balance = LeaveBalance::query()->create([
                    'employee_control_no' => $canonicalControlNo,
                    'leave_type_id' => $leaveTypeId,
                    'balance' => 0,
                    'year' => (int) now()->year,
                ]);
            }

            if ($normalizedDeltaDays > 0) {
                if ((float) $balance->balance + 1e-9 < $normalizedDeltaDays) {
                    throw new \RuntimeException($balanceConflictCode);
                }

                $balance->decrement('balance', $normalizedDeltaDays);

                return;
            }

            $balance->increment('balance', abs($normalizedDeltaDays));

            return;
        }

        if ($application->applicant_admin_id) {
            $balance = $this->findAdminEmployeeLeaveBalance(
                (int) $application->applicant_admin_id,
                $leaveTypeId,
                true
            );

            if (! $balance) {
                if ($normalizedDeltaDays > 0) {
                    throw new \RuntimeException($balanceConflictCode);
                }

                return;
            }

            if ($normalizedDeltaDays > 0) {
                if ((float) $balance->balance + 1e-9 < $normalizedDeltaDays) {
                    throw new \RuntimeException($balanceConflictCode);
                }

                $balance->decrement('balance', $normalizedDeltaDays);

                return;
            }

            $balance->increment('balance', abs($normalizedDeltaDays));
        }
    }

    private function getApplicationLeaveBalanceSnapshot(LeaveApplication $app): array
    {
        static $balanceSnapshotCache = [];
        static $ctoSyncedControlNos = [];

        $lookupControlNo = $this->resolveApplicationBalanceLookupControlNo($app);
        if ($lookupControlNo === null) {
            return [];
        }

        if (! array_key_exists($lookupControlNo, $ctoSyncedControlNos)) {
            $this->syncEmployeeCtoBalance($lookupControlNo);
            $ctoSyncedControlNos[$lookupControlNo] = true;
        }

        if (array_key_exists($lookupControlNo, $balanceSnapshotCache)) {
            return $balanceSnapshotCache[$lookupControlNo];
        }

        $controlNoCandidates = $this->controlNoCandidates($lookupControlNo);
        if ($controlNoCandidates === []) {
            $balanceSnapshotCache[$lookupControlNo] = [];

            return [];
        }

        $snapshot = collect($this->mapLeaveBalancesByCanonicalTypeId(LeaveBalance::query()
            ->with('leaveType')
            ->whereIn('employee_control_no', $controlNoCandidates)
            ->get()))
            ->sortBy(fn (LeaveBalance $balance) => strtolower(trim((string) ($balance->leaveType?->name ?? ''))))
            ->values()
            ->map(function (LeaveBalance $balance) use ($lookupControlNo, $app): array {
                $canonicalLeaveTypeId = $this->resolveCanonicalLeaveTypeId((int) $balance->leave_type_id) ?? (int) $balance->leave_type_id;
                $rawBalance = (float) $balance->balance;
                $pendingReservedDays = $this->resolvePendingReservedDaysForTrackedLeaveType(
                    $lookupControlNo,
                    $canonicalLeaveTypeId,
                    (int) $app->id
                );
                $availableBalance = max(round($rawBalance - $pendingReservedDays, 3), 0.0);

                return [
                    'leave_type_id' => $canonicalLeaveTypeId,
                    'leave_type_name' => LeaveType::canonicalizeLeaveTypeName($balance->leaveType?->name ?? 'Unknown') ?? 'Unknown',
                    'balance' => $availableBalance,
                    'current_balance' => $rawBalance,
                    'available_balance' => $availableBalance,
                    'pending_reserved_days' => $pendingReservedDays,
                    'year' => $balance->year !== null ? (int) $balance->year : null,
                    'updated_at' => $balance->updated_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        $balanceSnapshotCache[$lookupControlNo] = $snapshot;

        return $snapshot;
    }

    private function getFreshApplicationLeaveBalanceSnapshot(LeaveApplication $app, bool $syncCtoBalance = true): array
    {
        $lookupControlNo = $this->resolveApplicationBalanceLookupControlNo($app);
        if ($lookupControlNo === null) {
            return [];
        }

        if ($syncCtoBalance) {
            $this->syncEmployeeCtoBalance($lookupControlNo);
        }

        $controlNoCandidates = $this->controlNoCandidates($lookupControlNo);
        if ($controlNoCandidates === []) {
            return [];
        }

        return collect($this->mapLeaveBalancesByCanonicalTypeId(LeaveBalance::query()
            ->with('leaveType')
            ->whereIn('employee_control_no', $controlNoCandidates)
            ->get()))
            ->sortBy(fn (LeaveBalance $balance) => strtolower(trim((string) ($balance->leaveType?->name ?? ''))))
            ->values()
            ->map(fn (LeaveBalance $balance) => [
                'leave_type_id' => $this->resolveCanonicalLeaveTypeId((int) $balance->leave_type_id) ?? (int) $balance->leave_type_id,
                'leave_type_name' => LeaveType::canonicalizeLeaveTypeName($balance->leaveType?->name ?? 'Unknown') ?? 'Unknown',
                'balance' => (float) $balance->balance,
                'year' => $balance->year !== null ? (int) $balance->year : null,
                'updated_at' => $balance->updated_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    private function lockCertificationLeaveCreditsSnapshot(LeaveApplication $app): void
    {
        if (! $this->hasLeaveApplicationCertificationCreditsSnapshotColumn()) {
            return;
        }

        $app->loadMissing('leaveType');
        $leaveBalanceSnapshot = $this->getFreshApplicationLeaveBalanceSnapshot($app, false);
        $snapshot = $this->buildCertificationLeaveCredits($app, $leaveBalanceSnapshot);
        $snapshot['as_of_date'] = $app->hr_approved_at?->format('F j, Y') ?? now()->format('F j, Y');

        $normalizedSnapshot = $this->normalizeCertificationLeaveCreditsPayload($snapshot, $app);
        if ($normalizedSnapshot === null) {
            return;
        }

        $encodedSnapshot = json_encode($normalizedSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encodedSnapshot === false) {
            return;
        }

        LeaveApplication::query()
            ->whereKey((int) $app->id)
            ->update([
                'certification_leave_credits_snapshot' => $encodedSnapshot,
            ]);

        $app->setAttribute('certification_leave_credits_snapshot', $normalizedSnapshot);
    }

    private function resolveApplicationBalanceLookupControlNo(LeaveApplication $app): ?string
    {
        $directControlNo = trim((string) ($app->employee_control_no ?? ''));
        if ($directControlNo !== '') {
            return $directControlNo;
        }

        $resolvedEmployee = $this->resolveApplicationEmployee($app);
        $employeeControlNo = trim((string) ($resolvedEmployee?->control_no ?? ''));

        return $employeeControlNo !== '' ? $employeeControlNo : null;
    }

    private function findLeaveTypeBalanceInSnapshot(array $snapshot, int $leaveTypeId): ?float
    {
        if ($leaveTypeId <= 0 || $snapshot === []) {
            return null;
        }

        $canonicalLeaveTypeId = $this->resolveCanonicalLeaveTypeId($leaveTypeId) ?? $leaveTypeId;
        foreach ($snapshot as $entry) {
            if ((int) ($entry['leave_type_id'] ?? 0) === $canonicalLeaveTypeId) {
                return (float) ($entry['balance'] ?? 0.0);
            }
        }

        return null;
    }

    private function findLeaveTypeBalanceByNameInSnapshot(array $snapshot, string $leaveTypeName): float
    {
        foreach ($snapshot as $entry) {
            if (strcasecmp((string) ($entry['leave_type_name'] ?? ''), $leaveTypeName) === 0) {
                return $this->roundLeaveCreditValue((float) ($entry['balance'] ?? 0.0));
            }
        }

        return 0.0;
    }

    private function resolveTerminalLeaveEstimatedAmount(
        ?float $monthlyRate,
        float $vacationLeaveBalance,
        float $sickLeaveBalance
    ): ?float {
        if ($monthlyRate === null || $monthlyRate <= 0) {
            return null;
        }

        return round(
            ($vacationLeaveBalance + $sickLeaveBalance)
                * $monthlyRate
                * self::TERMINAL_LEAVE_ESTIMATE_FACTOR,
            self::TERMINAL_LEAVE_AMOUNT_PRECISION
        );
    }

    private function roundLeaveCreditValue(float $value): float
    {
        return round(max($value, 0.0), 3);
    }

    private function resolveCertificationLeaveCredits(LeaveApplication $app, array $leaveBalanceSnapshot = []): array
    {
        $storedSnapshot = $this->resolveStoredCertificationLeaveCreditsSnapshot($app);
        $storedSnapshotNeedsRefresh = $storedSnapshot !== null
            && $this->shouldRefreshStoredCertificationLeaveCreditsSnapshot($app, $storedSnapshot);

        if ($storedSnapshot !== null && ! $storedSnapshotNeedsRefresh) {
            return $storedSnapshot;
        }

        $reconstructedSnapshot = $this->reconstructApprovedCertificationLeaveCredits($app, $leaveBalanceSnapshot);
        if ($reconstructedSnapshot !== null) {
            $this->persistCertificationLeaveCreditsSnapshot($app, $reconstructedSnapshot);

            return $reconstructedSnapshot;
        }

        if ($storedSnapshot !== null) {
            return $storedSnapshotNeedsRefresh
                ? $this->buildCertificationLeaveCredits($app, $leaveBalanceSnapshot)
                : $storedSnapshot;
        }

        return $this->buildCertificationLeaveCredits($app, $leaveBalanceSnapshot);
    }

    private function resolveStoredCertificationLeaveCreditsSnapshot(LeaveApplication $app): ?array
    {
        if (! $this->hasLeaveApplicationCertificationCreditsSnapshotColumn()) {
            return null;
        }

        $rawSnapshot = $app->certification_leave_credits_snapshot ?? null;
        if (is_string($rawSnapshot)) {
            $decodedSnapshot = json_decode($rawSnapshot, true);
            $rawSnapshot = json_last_error() === JSON_ERROR_NONE ? $decodedSnapshot : null;
        }

        if (! is_array($rawSnapshot)) {
            return null;
        }

        return $this->normalizeCertificationLeaveCreditsPayload($rawSnapshot, $app);
    }

    private function normalizeCertificationLeaveCreditsPayload(array $payload, LeaveApplication $app): ?array
    {
        $vacation = $this->normalizeCertificationLeaveCreditsBucket($payload['vacation'] ?? null);
        $sick = $this->normalizeCertificationLeaveCreditsBucket($payload['sick'] ?? null);
        if ($vacation === null || $sick === null) {
            return null;
        }

        $asOfDate = $this->trimNullableString($payload['as_of_date'] ?? null)
            ?? $app->hr_approved_at?->format('F j, Y')
            ?? $app->created_at?->format('F j, Y')
            ?? now()->format('F j, Y');

        $normalizedPayload = [
            'vacation' => $vacation,
            'sick' => $sick,
            'as_of_date' => $asOfDate,
        ];

        foreach ($payload as $key => $bucket) {
            if (in_array($key, ['vacation', 'sick', 'as_of_date'], true)) {
                continue;
            }

            $normalizedBucket = $this->normalizeCertificationLeaveCreditsBucket($bucket);
            if ($normalizedBucket === null) {
                continue;
            }

            $normalizedPayload[(string) $key] = $normalizedBucket;
        }

        return $normalizedPayload;
    }

    private function normalizeCertificationLeaveCreditsBucket(mixed $bucket): ?array
    {
        if (! is_array($bucket)) {
            return null;
        }

        $totalEarned = $this->roundLeaveCreditValue((float) ($bucket['total_earned'] ?? 0.0));
        $lessThisApplication = $this->roundLeaveCreditValue((float) ($bucket['less_this_application'] ?? 0.0));
        $balance = $this->roundLeaveCreditValue((float) ($bucket['balance'] ?? 0.0));
        $balanceAfterApplication = $this->roundLeaveCreditValue(
            (float) (
                $bucket['balance_after_application']
                ?? $bucket['balance']
                ?? max($balance - $lessThisApplication, 0.0)
            )
        );

        $normalizedBucket = [
            'total_earned' => $totalEarned,
            'less_this_application' => $lessThisApplication,
            'balance' => $balance,
            'balance_after_application' => $balanceAfterApplication,
        ];

        $leaveTypeName = LeaveType::canonicalizeLeaveTypeName(
            $this->trimNullableString($bucket['leave_type_name'] ?? null)
        );
        if ($leaveTypeName !== null) {
            $normalizedBucket['leave_type_name'] = $leaveTypeName;
        }

        $leaveTypeId = (int) ($bucket['leave_type_id'] ?? 0);
        if ($leaveTypeId > 0) {
            $normalizedBucket['leave_type_id'] = $leaveTypeId;
        }

        return $normalizedBucket;
    }

    private function shouldRefreshStoredCertificationLeaveCreditsSnapshot(
        LeaveApplication $app,
        array $snapshot
    ): bool {
        if (strtoupper(trim((string) ($app->status ?? ''))) !== LeaveApplication::STATUS_APPROVED) {
            return false;
        }

        $vacationBucket = $snapshot['vacation'] ?? null;
        $sickBucket = $snapshot['sick'] ?? null;
        if (! is_array($vacationBucket) || ! is_array($sickBucket)) {
            return true;
        }

        $expectedDeductions = $this->resolveCertificationLeaveDeductionsByType($app);
        $selectedLeaveTypeDeduction = $this->resolveSelectedCertificationLeaveTypeDeduction($app);
        if ($selectedLeaveTypeDeduction !== null) {
            $selectedBucket = $snapshot[self::CERTIFICATION_SELECTED_LEAVE_TYPE_BUCKET] ?? null;
            if (! is_array($selectedBucket)) {
                return true;
            }

            $storedSelectedLeaveTypeName = LeaveType::canonicalizeLeaveTypeName(
                $this->trimNullableString($selectedBucket['leave_type_name'] ?? null)
            );
            if ($storedSelectedLeaveTypeName !== (string) $selectedLeaveTypeDeduction['leave_type_name']) {
                return true;
            }

            if ($this->certificationLeaveCreditsBucketNeedsRefresh(
                $selectedBucket,
                (float) $selectedLeaveTypeDeduction['less_this_application']
            )) {
                return true;
            }
        }

        return $this->certificationLeaveCreditsBucketNeedsRefresh(
            $vacationBucket,
            (float) ($expectedDeductions['vacation'] ?? 0.0)
        ) || $this->certificationLeaveCreditsBucketNeedsRefresh(
            $sickBucket,
            (float) ($expectedDeductions['sick'] ?? 0.0)
        );
    }

    private function certificationLeaveCreditsBucketNeedsRefresh(
        array $bucket,
        float $expectedLessThisApplication
    ): bool {
        $normalizedExpectedLessThisApplication = $this->roundLeaveCreditValue($expectedLessThisApplication);
        $storedLessThisApplication = $this->roundLeaveCreditValue(
            (float) ($bucket['less_this_application'] ?? 0.0)
        );
        if (abs($storedLessThisApplication - $normalizedExpectedLessThisApplication) > 0.0005) {
            return true;
        }

        $storedBalanceAfterApplication = $this->roundLeaveCreditValue(
            (float) (
                $bucket['balance_after_application']
                ?? $bucket['balance']
                ?? 0.0
            )
        );
        $storedTotalEarned = $this->roundLeaveCreditValue((float) ($bucket['total_earned'] ?? 0.0));
        $expectedTotalEarned = $this->roundLeaveCreditValue(
            $storedBalanceAfterApplication + $normalizedExpectedLessThisApplication
        );

        return abs($storedTotalEarned - $expectedTotalEarned) > 0.0005;
    }

    private function reconstructApprovedCertificationLeaveCredits(
        LeaveApplication $app,
        array $leaveBalanceSnapshot = []
    ): ?array {
        if (strtoupper(trim((string) ($app->status ?? ''))) !== LeaveApplication::STATUS_APPROVED) {
            return null;
        }

        $referenceDateTime = $app->hr_approved_at ?? $app->created_at;
        if ($referenceDateTime === null) {
            return null;
        }

        $employeeControlNo = trim((string) ($app->employee_control_no ?? ''));
        if ($employeeControlNo === '') {
            return null;
        }

        $snapshot = $leaveBalanceSnapshot !== []
            ? $leaveBalanceSnapshot
            : $this->getApplicationLeaveBalanceSnapshot($app);

        $currentVacationBalance = $this->findLeaveTypeBalanceByNameInSnapshot($snapshot, 'Vacation Leave');
        $currentSickBalance = $this->findLeaveTypeBalanceByNameInSnapshot($snapshot, 'Sick Leave');
        $selectedLeaveTypeDeduction = $this->resolveSelectedCertificationLeaveTypeDeduction($app);

        $laterApprovedApplications = LeaveApplication::query()
            ->with('leaveType:id,name,is_credit_based')
            ->where('status', LeaveApplication::STATUS_APPROVED)
            ->whereIn('employee_control_no', $this->controlNoCandidates($employeeControlNo))
            ->where(function ($query) use ($referenceDateTime, $app): void {
                $query->where('hr_approved_at', '>', $referenceDateTime)
                    ->orWhere(function ($sameTimeQuery) use ($referenceDateTime, $app): void {
                        $sameTimeQuery->where('hr_approved_at', '=', $referenceDateTime)
                            ->where('id', '>', (int) $app->id);
                    });
            })
            ->get([
                'id',
                'leave_type_id',
                'total_days',
                'deductible_days',
                'linked_vacation_leave_deducted_days',
                'linked_sick_leave_deducted_days',
                'pay_mode',
                'is_monetization',
                'monetization_leave_credits',
                'status',
                'hr_approved_at',
            ]);

        $laterVacationDeductions = 0.0;
        $laterSickDeductions = 0.0;
        $laterSelectedLeaveTypeDeductions = 0.0;
        foreach ($laterApprovedApplications as $laterApplication) {
            if (! $laterApplication instanceof LeaveApplication) {
                continue;
            }

            $laterDeductions = $this->resolveCertificationLeaveDeductionsByType($laterApplication);
            $laterVacationDeductions += (float) ($laterDeductions['vacation'] ?? 0.0);
            $laterSickDeductions += (float) ($laterDeductions['sick'] ?? 0.0);

            if ($selectedLeaveTypeDeduction === null) {
                continue;
            }

            $laterSelectedLeaveTypeDeduction = $this->resolveSelectedCertificationLeaveTypeDeduction($laterApplication);
            if (
                $laterSelectedLeaveTypeDeduction !== null
                && strcasecmp(
                    (string) $laterSelectedLeaveTypeDeduction['leave_type_name'],
                    (string) $selectedLeaveTypeDeduction['leave_type_name']
                ) === 0
            ) {
                $laterSelectedLeaveTypeDeductions += (float) $laterSelectedLeaveTypeDeduction['less_this_application'];
            }
        }

        $appDeductions = $this->resolveCertificationLeaveDeductionsByType($app);
        $vacationLessThisApplication = (float) ($appDeductions['vacation'] ?? 0.0);
        $sickLessThisApplication = (float) ($appDeductions['sick'] ?? 0.0);

        $vacationBalanceAfterApplication = $this->roundLeaveCreditValue(
            $currentVacationBalance + $this->roundLeaveCreditValue($laterVacationDeductions)
        );
        $sickBalanceAfterApplication = $this->roundLeaveCreditValue(
            $currentSickBalance + $this->roundLeaveCreditValue($laterSickDeductions)
        );

        $vacationTotalEarned = $this->roundLeaveCreditValue(
            $vacationBalanceAfterApplication + $vacationLessThisApplication
        );
        $sickTotalEarned = $this->roundLeaveCreditValue(
            $sickBalanceAfterApplication + $sickLessThisApplication
        );

        $snapshotPayload = [
            'vacation' => [
                'total_earned' => $vacationTotalEarned,
                'less_this_application' => $vacationLessThisApplication,
                'balance' => $vacationBalanceAfterApplication,
                'balance_after_application' => $vacationBalanceAfterApplication,
            ],
            'sick' => [
                'total_earned' => $sickTotalEarned,
                'less_this_application' => $sickLessThisApplication,
                'balance' => $sickBalanceAfterApplication,
                'balance_after_application' => $sickBalanceAfterApplication,
            ],
            'as_of_date' => $referenceDateTime->format('F j, Y'),
        ];

        if ($selectedLeaveTypeDeduction !== null) {
            $currentSelectedLeaveTypeBalance = $this->findLeaveTypeBalanceByNameInSnapshot(
                $snapshot,
                (string) $selectedLeaveTypeDeduction['leave_type_name']
            );

            $selectedLeaveTypeBalanceAfterApplication = $this->roundLeaveCreditValue(
                (float) ($currentSelectedLeaveTypeBalance ?? 0.0)
                    + $this->roundLeaveCreditValue($laterSelectedLeaveTypeDeductions)
            );

            $snapshotPayload[self::CERTIFICATION_SELECTED_LEAVE_TYPE_BUCKET] = $this->buildSelectedCertificationLeaveTypeBucket(
                $selectedLeaveTypeBalanceAfterApplication,
                $selectedLeaveTypeDeduction,
                true
            );
        }

        return $snapshotPayload;
    }

    private function resolveCertificationLeaveDeductionsByType(LeaveApplication $app): array
    {
        $normalizedPayMode = $this->normalizePayMode($app->pay_mode ?? null, (bool) $app->is_monetization);
        $isForcedLeave = LeaveType::isForcedLeaveType($app->leaveType, (int) $app->leave_type_id);
        if ($isForcedLeave) {
            $normalizedPayMode = LeaveApplication::PAY_MODE_WITH_PAY;
        }
        $deductibleDays = $normalizedPayMode === LeaveApplication::PAY_MODE_WITHOUT_PAY
            ? 0.0
            : $this->roundLeaveCreditValue($this->resolveApplicationDeductibleDays($app));
        $linkedVacationDeduction = $this->roundLeaveCreditValue((float) ($app->linked_vacation_leave_deducted_days ?? 0.0));
        $linkedSickDeduction = $this->roundLeaveCreditValue((float) ($app->linked_sick_leave_deducted_days ?? 0.0));
        $leaveTypeName = trim((string) ($app->leaveType?->name ?? ''));

        $vacation = 0.0;
        $sick = 0.0;
        if ((bool) $app->is_monetization) {
            foreach ($this->resolveStoredMonetizationLeaveCreditComponents($app) as $component) {
                if ($this->isVacationLeaveType(null, (int) $component['leave_type_id'])) {
                    $vacation += (float) $component['days'];
                } elseif ($this->isSickLeaveType(null, (int) $component['leave_type_id'])) {
                    $sick += (float) $component['days'];
                }
            }
        } elseif (strcasecmp($leaveTypeName, 'Vacation Leave') === 0) {
            $primaryDeductionDays = $normalizedPayMode === LeaveApplication::PAY_MODE_WITHOUT_PAY
                ? 0.0
                : $this->roundLeaveCreditValue(
                    $this->resolveStoredPrimaryLeaveDeduction(
                        $app,
                        $app->leaveType,
                        $deductibleDays
                    )
                );
            $vacation = $primaryDeductionDays;
            $sick = $linkedSickDeduction;
        } elseif (strcasecmp($leaveTypeName, 'Sick Leave') === 0) {
            $primaryDeductionDays = $normalizedPayMode === LeaveApplication::PAY_MODE_WITHOUT_PAY
                ? 0.0
                : $this->roundLeaveCreditValue(
                    $this->resolveStoredPrimaryLeaveDeduction(
                        $app,
                        $app->leaveType,
                        $deductibleDays
                    )
                );
            $sick = $primaryDeductionDays;
            $vacation = $linkedVacationDeduction;
        } elseif ($isForcedLeave) {
            $vacation = $linkedVacationDeduction > 0.0
                ? $linkedVacationDeduction
                : $deductibleDays;
        } elseif ($linkedVacationDeduction > 0.0) {
            $vacation = $linkedVacationDeduction;
        }

        return [
            'vacation' => $this->roundLeaveCreditValue($vacation),
            'sick' => $this->roundLeaveCreditValue($sick),
        ];
    }

    /**
     * @return array{leave_type_id:int, leave_type_name:string, less_this_application:float}|null
     */
    private function resolveSelectedCertificationLeaveTypeDeduction(LeaveApplication $app): ?array
    {
        $leaveType = $app->leaveType;
        if (! $leaveType instanceof LeaveType || (bool) $app->is_monetization || ! (bool) $leaveType->is_credit_based) {
            return null;
        }

        $leaveTypeName = LeaveType::canonicalizeLeaveTypeName($leaveType->name ?? null);
        if ($leaveTypeName === null || strcasecmp($leaveTypeName, 'Mandatory / Forced Leave') === 0) {
            return null;
        }

        if (in_array(strtolower($leaveTypeName), ['vacation leave', 'sick leave'], true)) {
            return null;
        }

        $leaveTypeId = (int) ($leaveType->id ?? $app->leave_type_id);
        if ($leaveTypeId <= 0) {
            $leaveTypeId = (int) $app->leave_type_id;
        }
        if ($leaveTypeId <= 0) {
            return null;
        }

        $normalizedPayMode = $this->normalizePayMode($app->pay_mode ?? null, false);
        $deductibleDays = $normalizedPayMode === LeaveApplication::PAY_MODE_WITHOUT_PAY
            ? 0.0
            : $this->roundLeaveCreditValue($this->resolveApplicationDeductibleDays($app));
        $linkedVacationDeduction = $this->roundLeaveCreditValue((float) ($app->linked_vacation_leave_deducted_days ?? 0.0));
        $linkedSickDeduction = $this->roundLeaveCreditValue((float) ($app->linked_sick_leave_deducted_days ?? 0.0));
        $lessThisApplication = $normalizedPayMode === LeaveApplication::PAY_MODE_WITHOUT_PAY
            ? 0.0
            : $this->roundLeaveCreditValue(max($deductibleDays - $linkedVacationDeduction - $linkedSickDeduction, 0.0));

        return [
            'leave_type_id' => $leaveTypeId,
            'leave_type_name' => $leaveTypeName,
            'less_this_application' => $lessThisApplication,
        ];
    }

    /**
     * @param  array{leave_type_id:int, leave_type_name:string, less_this_application:float}  $selectedLeaveTypeDeduction
     * @return array{leave_type_id:int, leave_type_name:string, total_earned:float, less_this_application:float, balance:float, balance_after_application:float}
     */
    private function buildSelectedCertificationLeaveTypeBucket(
        float $currentBalance,
        array $selectedLeaveTypeDeduction,
        bool $deductionAlreadyApplied
    ): array {
        $selectedLeaveTypeBalance = $this->roundLeaveCreditValue($currentBalance);
        $selectedLeaveTypeLessThisApplication = $this->roundLeaveCreditValue(
            (float) $selectedLeaveTypeDeduction['less_this_application']
        );
        $selectedLeaveTypeTotalEarned = $this->roundLeaveCreditValue($deductionAlreadyApplied
            ? ($selectedLeaveTypeBalance + $selectedLeaveTypeLessThisApplication)
            : $selectedLeaveTypeBalance);
        $selectedLeaveTypeBalanceAfterApplication = $this->roundLeaveCreditValue($deductionAlreadyApplied
            ? $selectedLeaveTypeBalance
            : ($selectedLeaveTypeBalance - $selectedLeaveTypeLessThisApplication));

        return [
            'leave_type_id' => (int) $selectedLeaveTypeDeduction['leave_type_id'],
            'leave_type_name' => (string) $selectedLeaveTypeDeduction['leave_type_name'],
            'total_earned' => $selectedLeaveTypeTotalEarned,
            'less_this_application' => $selectedLeaveTypeLessThisApplication,
            'balance' => $selectedLeaveTypeBalance,
            'balance_after_application' => $selectedLeaveTypeBalanceAfterApplication,
        ];
    }

    private function persistCertificationLeaveCreditsSnapshot(LeaveApplication $app, array $snapshot): void
    {
        if (! $this->hasLeaveApplicationCertificationCreditsSnapshotColumn()) {
            return;
        }

        $normalizedSnapshot = $this->normalizeCertificationLeaveCreditsPayload($snapshot, $app);
        if ($normalizedSnapshot === null) {
            return;
        }

        $encodedSnapshot = json_encode($normalizedSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encodedSnapshot === false) {
            return;
        }

        LeaveApplication::query()
            ->whereKey((int) $app->id)
            ->update([
                'certification_leave_credits_snapshot' => $encodedSnapshot,
            ]);

        $app->setAttribute('certification_leave_credits_snapshot', $normalizedSnapshot);
    }

    private function buildCertificationLeaveCredits(LeaveApplication $app, array $leaveBalanceSnapshot = []): array
    {
        $vacationCurrentBalance = $this->findLeaveTypeBalanceByNameInSnapshot($leaveBalanceSnapshot, 'Vacation Leave');
        $sickCurrentBalance = $this->findLeaveTypeBalanceByNameInSnapshot($leaveBalanceSnapshot, 'Sick Leave');
        $applicationStatus = strtoupper(trim((string) ($app->status ?? '')));
        $isPendingStatus = in_array($applicationStatus, [
            LeaveApplication::STATUS_PENDING_ADMIN,
            LeaveApplication::STATUS_PENDING_HR,
        ], true);
        $deductionAlreadyApplied = $applicationStatus === LeaveApplication::STATUS_APPROVED
            || ($isPendingStatus && $this->hasPendingApprovedUpdateRequest($app));

        $normalizedPayMode = $this->normalizePayMode($app->pay_mode ?? null, (bool) $app->is_monetization);
        $isForcedLeave = LeaveType::isForcedLeaveType($app->leaveType, (int) $app->leave_type_id);
        if ($isForcedLeave) {
            $normalizedPayMode = LeaveApplication::PAY_MODE_WITH_PAY;
        }
        $deductibleDays = $normalizedPayMode === LeaveApplication::PAY_MODE_WITHOUT_PAY
            ? 0.0
            : $this->roundLeaveCreditValue($this->resolveApplicationDeductibleDays($app));

        $leaveTypeName = trim((string) ($app->leaveType?->name ?? ''));
        $linkedVacationDeduction = $this->roundLeaveCreditValue((float) ($app->linked_vacation_leave_deducted_days ?? 0.0));
        $linkedSickDeduction = $this->roundLeaveCreditValue((float) ($app->linked_sick_leave_deducted_days ?? 0.0));

        $vacationLessThisApplication = 0.0;
        $sickLessThisApplication = 0.0;

        if ((bool) $app->is_monetization) {
            foreach ($this->resolveStoredMonetizationLeaveCreditComponents($app) as $component) {
                if ($this->isVacationLeaveType(null, (int) $component['leave_type_id'])) {
                    $vacationLessThisApplication += (float) $component['days'];
                } elseif ($this->isSickLeaveType(null, (int) $component['leave_type_id'])) {
                    $sickLessThisApplication += (float) $component['days'];
                }
            }
        } elseif (strcasecmp($leaveTypeName, 'Vacation Leave') === 0) {
            $primaryDeductionDays = $normalizedPayMode === LeaveApplication::PAY_MODE_WITHOUT_PAY
                ? 0.0
                : $this->roundLeaveCreditValue(
                    $this->resolveStoredPrimaryLeaveDeduction(
                        $app,
                        $app->leaveType,
                        $deductibleDays
                    )
                );
            $vacationLessThisApplication = $primaryDeductionDays;
            $sickLessThisApplication = $linkedSickDeduction;
        } elseif (strcasecmp($leaveTypeName, 'Sick Leave') === 0) {
            $primaryDeductionDays = $normalizedPayMode === LeaveApplication::PAY_MODE_WITHOUT_PAY
                ? 0.0
                : $this->roundLeaveCreditValue(
                    $this->resolveStoredPrimaryLeaveDeduction(
                        $app,
                        $app->leaveType,
                        $deductibleDays
                    )
                );
            $sickLessThisApplication = $primaryDeductionDays;
            $vacationLessThisApplication = $linkedVacationDeduction;
        } elseif ($isForcedLeave) {
            $vacationLessThisApplication = $linkedVacationDeduction > 0.0
                ? $linkedVacationDeduction
                : $deductibleDays;
        } elseif ($linkedVacationDeduction > 0.0) {
            $vacationLessThisApplication = $linkedVacationDeduction;
        }

        $vacationLessThisApplication = $this->roundLeaveCreditValue($vacationLessThisApplication);
        $sickLessThisApplication = $this->roundLeaveCreditValue($sickLessThisApplication);

        $vacationTotalEarned = $this->roundLeaveCreditValue($deductionAlreadyApplied
            ? ($vacationCurrentBalance + $vacationLessThisApplication)
            : $vacationCurrentBalance);
        $sickTotalEarned = $this->roundLeaveCreditValue($deductionAlreadyApplied
            ? ($sickCurrentBalance + $sickLessThisApplication)
            : $sickCurrentBalance);
        $vacationBalanceAfterApplication = $this->roundLeaveCreditValue($deductionAlreadyApplied
            ? $vacationCurrentBalance
            : ($vacationCurrentBalance - $vacationLessThisApplication));
        $sickBalanceAfterApplication = $this->roundLeaveCreditValue($deductionAlreadyApplied
            ? $sickCurrentBalance
            : ($sickCurrentBalance - $sickLessThisApplication));

        $snapshotPayload = [
            'vacation' => [
                'total_earned' => $vacationTotalEarned,
                'less_this_application' => $vacationLessThisApplication,
                'balance' => $vacationCurrentBalance,
                'balance_after_application' => $vacationBalanceAfterApplication,
            ],
            'sick' => [
                'total_earned' => $sickTotalEarned,
                'less_this_application' => $sickLessThisApplication,
                'balance' => $sickCurrentBalance,
                'balance_after_application' => $sickBalanceAfterApplication,
            ],
            'as_of_date' => $app->created_at?->format('F j, Y') ?? now()->format('F j, Y'),
        ];

        $selectedLeaveTypeDeduction = $this->resolveSelectedCertificationLeaveTypeDeduction($app);
        if ($selectedLeaveTypeDeduction !== null) {
            $selectedLeaveTypeCurrentBalance = $this->findLeaveTypeBalanceByNameInSnapshot(
                $leaveBalanceSnapshot,
                (string) $selectedLeaveTypeDeduction['leave_type_name']
            );

            $snapshotPayload[self::CERTIFICATION_SELECTED_LEAVE_TYPE_BUCKET] = $this->buildSelectedCertificationLeaveTypeBucket(
                (float) ($selectedLeaveTypeCurrentBalance ?? 0.0),
                $selectedLeaveTypeDeduction,
                $deductionAlreadyApplied
            );
        }

        return $snapshotPayload;
    }

    private function mergeEmployeeControlNoInput(Request $request): void
    {
        $employeeControlNo = trim((string) $request->input('employee_control_no', ''));
        if ($employeeControlNo === '') {
            return;
        }

        $request->merge([
            'employee_control_no' => $employeeControlNo,
        ]);
    }

    private function resolveValidatedEmployeeControlNo(array $validated): string
    {
        return trim((string) ($validated['employee_control_no'] ?? ''));
    }

    private function employeeControlNoResponse(?string $controlNo): array
    {
        $normalized = trim((string) ($controlNo ?? ''));

        return [
            'employee_control_no' => $normalized !== '' ? $normalized : null,
        ];
    }

    private function normalizeSelectedDatesInput(Request $request): void
    {
        $selectedDates = $request->input('selected_dates');
        if (is_string($selectedDates)) {
            $decoded = json_decode($selectedDates, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $selectedDates = $decoded;
            }
        }

        if ($selectedDates !== null && $selectedDates !== '') {
            $request->merge(['selected_dates' => $selectedDates]);
        }
    }

    private function normalizeSelectedDatePolicyInput(Request $request): void
    {
        $selectedDateCoverage = $request->input('selected_date_coverage');
        if ($selectedDateCoverage === null || $selectedDateCoverage === '') {
            $selectedDateCoverage = $request->input('selected_date_coverages');
        }

        $selectedDateHalfDayPortion = $request->input('selected_date_half_day_portion');
        if ($selectedDateHalfDayPortion === null || $selectedDateHalfDayPortion === '') {
            $selectedDateHalfDayPortion = $request->input('selectedDateHalfDayPortion');
        }
        if ($selectedDateHalfDayPortion === null || $selectedDateHalfDayPortion === '') {
            $selectedDateHalfDayPortion = $request->input('selected_date_half_day_period');
        }
        if ($selectedDateHalfDayPortion === null || $selectedDateHalfDayPortion === '') {
            $selectedDateHalfDayPortion = $request->input('selectedDateHalfDayPeriod');
        }
        if ($selectedDateHalfDayPortion === null || $selectedDateHalfDayPortion === '') {
            $selectedDateHalfDayPortion = $request->input('selected_date_halfday_period');
        }
        if ($selectedDateHalfDayPortion === null || $selectedDateHalfDayPortion === '') {
            $selectedDateHalfDayPortion = $request->input('selected_date_half_day_portions');
        }

        $normalizedCoverage = $this->normalizeSelectedDateCoverageMap($selectedDateCoverage);
        $normalizedHalfDayPortion = $this->mergeSelectedDateHalfDayPortionMaps(
            $this->normalizeSelectedDateHalfDayPortionMap($selectedDateHalfDayPortion),
            $this->normalizeSelectedDateHalfDayPortionMap($selectedDateCoverage)
        );

        if (is_array($normalizedHalfDayPortion) && $normalizedHalfDayPortion !== []) {
            $coverageMap = is_array($normalizedCoverage) ? $normalizedCoverage : [];
            foreach (array_keys($normalizedHalfDayPortion) as $dateKey) {
                $coverageMap[$dateKey] = 'half';
            }
            ksort($coverageMap);
            $normalizedCoverage = $coverageMap;
        }

        if ($normalizedCoverage !== null) {
            $request->merge(['selected_date_coverage' => $normalizedCoverage]);
        }

        if ($normalizedHalfDayPortion !== null) {
            $request->merge(['selected_date_half_day_portion' => $normalizedHalfDayPortion]);
        }
    }

    /**
     * Log a print event for a leave application form (Sanctum auth).
     */
    public function logPrint(Request $request, int $id): JsonResponse
    {
        $app = LeaveApplication::find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        $user = $request->user();
        $performerType = LeaveApplicationPrintLog::PERFORMER_EMPLOYEE;
        $performerId = null;
        $performerName = null;

        if ($user instanceof HRAccount || $user instanceof DepartmentAdmin) {
            $performerType = LeaveApplicationPrintLog::PERFORMER_ADMIN;
            $performerId = (string) $user->id;
            $performerName = $user->name ?? $user->username ?? $user->full_name ?? null;
        } elseif ($user) {
            $performerType = LeaveApplicationPrintLog::PERFORMER_EMPLOYEE;
            $performerId = (string) (data_get($user, 'control_no') ?? data_get($user, 'id') ?? '');
            $performerName = data_get($user, 'full_name') ?? data_get($user, 'name') ?? null;
        }

        if ($request->filled('printed_by_name') && empty($performerName)) {
            $performerName = (string) $request->input('printed_by_name');
        }

        $printLog = LeaveApplicationPrintLog::create([
            'leave_application_id' => $app->id,
            'printed_by_type' => $performerType,
            'printed_by_id' => $performerId,
            'printed_by_name' => $performerName,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'remarks' => $request->input('remarks'),
            'created_at' => now(),
        ]);

        return response()->json([
            'message' => 'Leave application print logged successfully.',
            'data' => $printLog,
        ], 201);
    }

    /**
     * Log a print event for a leave application form via ERMS.
     */
    public function ermsLogPrint(Request $request, int $id): JsonResponse
    {
        $this->mergeEmployeeControlNoInput($request);

        $app = LeaveApplication::find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        $performerId = (string) ($request->input('printed_by_id') ?? $request->input('employee_control_no') ?? $request->input('control_no') ?? $app->employee_control_no);
        $performerName = (string) ($request->input('printed_by_name') ?? $app->employee_name);

        $printLog = LeaveApplicationPrintLog::create([
            'leave_application_id' => $app->id,
            'printed_by_type' => LeaveApplicationPrintLog::PERFORMER_EMPLOYEE,
            'printed_by_id' => $performerId,
            'printed_by_name' => $performerName,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'remarks' => $request->input('remarks', 'Printed via ERMS'),
            'created_at' => now(),
        ]);

        return response()->json([
            'message' => 'ERMS leave application print logged successfully.',
            'data' => $printLog,
        ], 201);
    }

    /**
     * Retrieve print logs for a leave application.
     */
    public function hrPrintLogs(Request $request, int $id): JsonResponse
    {
        $app = LeaveApplication::find($id);
        if (! $app) {
            return response()->json(['message' => 'Leave application not found.'], 404);
        }

        $printLogs = LeaveApplicationPrintLog::where('leave_application_id', $app->id)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $printLogs,
        ]);
    }
}
