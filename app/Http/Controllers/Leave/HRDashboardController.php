<?php

namespace App\Http\Controllers\Leave;

use App\Http\Controllers\Controller;
use App\Http\Resources\HrDashboardResource;
use App\Models\HRAccount;
use App\Models\HrisEmployee;
use App\Models\HrisOffice;
use App\Models\Leave\COCApplication;
use App\Models\Leave\LeaveApplication;
use App\Services\DailyManpowerSnapshotService;
use App\Traits\FiltersEmployeeControlNos;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * HR Dashboard — organisation-wide leave application statistics.
 * LOCAL LMS_DB only.
 */
class HRDashboardController extends Controller
{
    use FiltersEmployeeControlNos;

    /**
     * Dashboard data: leave-focused charts plus summary counts for leave + COC applications.
     */
    public function index(Request $request, DailyManpowerSnapshotService $manpowerService): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can access this endpoint.'], 403);
        }

        [$fromIso, $toIso, $rangeStart, $rangeEndExclusive] = $this->resolveDashboardKpiRange($request);
        $cancelledLogAppIdLookup = $this->fetchCancelledLogApplicationIdLookup();

        $kpiLeaveApps = DB::table('tblLeaveApplications')
            ->whereNotIn('status', [
                LeaveApplication::STATUS_PENDING_ADMIN,
                LeaveApplication::STATUS_CANCELLED,
            ])
            ->when($rangeStart !== null && $rangeEndExclusive !== null, function ($query) use ($rangeStart, $rangeEndExclusive): void {
                $query->where('created_at', '>=', $rangeStart)
                    ->where('created_at', '<', $rangeEndExclusive);
            })
            ->get(['id', 'employee_control_no', 'status', 'remarks'])
            ->reject(fn (object $row): bool => $this->isCancelledApplicationRow($row, $cancelledLogAppIdLookup))
            ->values();

        $cocApplications = COCApplication::query()
            ->select(['id', 'employee_control_no', 'status', 'admin_reviewed_at'])
            ->where(function ($query): void {
                $query
                    ->where('status', '!=', COCApplication::STATUS_PENDING)
                    ->orWhereNotNull('admin_reviewed_at');
            })
            ->when($rangeStart !== null && $rangeEndExclusive !== null, function ($query) use ($rangeStart, $rangeEndExclusive): void {
                $query->where('created_at', '>=', $rangeStart)
                    ->where('created_at', '<', $rangeEndExclusive);
            })
            ->get();

        $pendingHR = $kpiLeaveApps->where('status', LeaveApplication::STATUS_PENDING_HR)->count()
            + $cocApplications->filter(fn (COCApplication $app): bool => $this->deriveCocRawStatus($app) === 'PENDING_HR')->count();
        $totalApproved = $kpiLeaveApps->where('status', LeaveApplication::STATUS_APPROVED)->count()
            + $cocApplications->where('status', COCApplication::STATUS_APPROVED)->count();
        $totalRejected = $kpiLeaveApps->where('status', LeaveApplication::STATUS_REJECTED)->count()
            + $cocApplications->where('status', COCApplication::STATUS_REJECTED)->count();
        $totalRecalled = $kpiLeaveApps->where('status', LeaveApplication::STATUS_RECALLED)->count();
        $totalApplications = $kpiLeaveApps->count() + $cocApplications->count();

        $trendYear = (int) now()->year;
        $trendYearStart = sprintf('%04d-01-01 00:00:00', $trendYear);
        $trendYearEndExclusive = sprintf('%04d-01-01 00:00:00', $trendYear + 1);

        $trendApplications = DB::table('tblLeaveApplications as la')
            ->leftJoin('tblLeaveTypes as lt', 'lt.id', '=', 'la.leave_type_id')
            ->leftJoin('tblDepartmentAdmins as da', 'da.id', '=', 'la.applicant_admin_id')
            ->leftJoin('tblDepartments as d', 'd.id', '=', 'da.department_id')
            ->where('la.status', LeaveApplication::STATUS_APPROVED)
            ->where('la.created_at', '>=', $trendYearStart)
            ->where('la.created_at', '<', $trendYearEndExclusive)
            ->get([
                'la.id',
                'la.employee_control_no',
                'la.status',
                'la.remarks',
                'la.created_at',
                'lt.name as leave_type_name',
                'd.name as admin_dept_name',
            ])
            ->reject(fn (object $row): bool => $this->isCancelledApplicationRow($row, $cancelledLogAppIdLookup))
            ->values();

        $employeeDirectoryByControlNo = $this->buildEmployeeDirectory(
            $kpiLeaveApps
                ->pluck('employee_control_no')
                ->concat($cocApplications->pluck('employee_control_no'))
                ->concat($trendApplications->pluck('employee_control_no'))
                ->all()
        );
        $employeeStatusByControlNo = $this->buildEmployeeStatusDirectory($employeeDirectoryByControlNo);
        $rawOffice = trim((string) $request->query('office', ''));
        $selectedOffice = ($rawOffice !== '' && strtoupper($rawOffice) !== 'ALL') ? $rawOffice : null;

        $activeEmployeeCount = HrisEmployee::countCached(true);
        $manpowerToday = $manpowerService->buildForDate($activeEmployeeCount, $cancelledLogAppIdLookup);
        $trends = $this->buildDashboardTrendAnalytics($trendApplications, $employeeDirectoryByControlNo, $trendYear, $selectedOffice);

        return (new HrDashboardResource([
            'filters' => [
                'from' => $fromIso,
                'to' => $toIso,
                'office' => $selectedOffice,
            ],
            'summary' => [
                'total' => $totalApplications,
                'pending' => $pendingHR,
                'approved' => $totalApproved,
                'rejected' => $totalRejected,
                'recalled' => $totalRecalled,
                'by_employment_status' => $this->buildEmploymentStatusBreakdown(
                    $kpiLeaveApps->concat($cocApplications),
                    $employeeStatusByControlNo
                ),
            ],
            'manpower' => $manpowerToday,
            'trends' => $trends,
        ]))->response();
    }

    /**
     * Resolve optional KPI date-range query params into inclusive ISO dates and SQL bounds.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string}
     */
    private function resolveDashboardKpiRange(Request $request): array
    {
        $fromIso = $this->fastIsoDate($request->query('from'));
        $toIso = $this->fastIsoDate($request->query('to'));

        if ($fromIso === null && $toIso === null) {
            return [null, null, null, null];
        }

        $resolvedFrom = $fromIso ?? $toIso;
        $resolvedTo = $toIso ?? $fromIso;

        if ($resolvedFrom > $resolvedTo) {
            [$resolvedFrom, $resolvedTo] = [$resolvedTo, $resolvedFrom];
        }

        $rangeStart = $resolvedFrom.' 00:00:00';
        $rangeEndExclusive = CarbonImmutable::parse($resolvedTo)->addDay()->format('Y-m-d').' 00:00:00';

        return [$resolvedFrom, $resolvedTo, $rangeStart, $rangeEndExclusive];
    }

    /**
     * @param  array<int, true>  $cancelledLogAppIdLookup
     */
    private function isCancelledApplicationRow(object $row, array $cancelledLogAppIdLookup): bool
    {
        if (isset($cancelledLogAppIdLookup[(int) ($row->id ?? 0)])) {
            return true;
        }

        return (bool) preg_match('/^cancelled\b/i', trim((string) ($row->remarks ?? '')));
    }

    /**
     * Fetch IDs of leave applications that have a cancellation log entry.
     *
     * @return array<int, true>
     */
    private function fetchCancelledLogApplicationIdLookup(): array
    {
        $lookup = [];

        $logs = DB::table('tblLeaveApplicationLogs')
            ->whereRaw("LTRIM(COALESCE(remarks, '')) LIKE 'cancelled%'")
            ->get(['leave_application_id', 'remarks']);

        foreach ($logs as $log) {
            if ((bool) preg_match('/^cancelled\b/i', trim((string) ($log->remarks ?? '')))) {
                $lookup[(int) $log->leave_application_id] = true;
            }
        }

        return $lookup;
    }

    /**
     * Department Leave Statistics table for the HR dashboard.
     * Returns leave-application counts grouped by aggregation bucket,
     * office, and leave type based on approved leave applications only.
     */
    public function departmentStatistics(Request $request): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can access this endpoint.'], 403);
        }

        $groupBy = $this->normalizeDepartmentStatisticsGroupBy(
            (string) $request->query('group_by', 'daily')
        );
        [$rangeStart, $rangeEnd] = $this->resolveDepartmentStatisticsDateRange($request, $groupBy);

        $rowsByGroupAndDepartment = [];

        $applications = LeaveApplication::query()
            ->with([
                'leaveType:id,name',
                'applicantAdmin.department:id,name',
            ])
            ->where('status', LeaveApplication::STATUS_APPROVED)
            ->whereBetween('created_at', [$rangeStart, $rangeEnd])
            ->orderBy('created_at')
            ->get([
                'id',
                'employee_control_no',
                'leave_type_id',
                'applicant_admin_id',
                'status',
                'is_monetization',
                'created_at',
            ]);

        $officeByControlNo = $this->buildDepartmentStatisticsOfficeDirectory(
            $applications->pluck('employee_control_no')->all()
        );

        foreach ($applications as $application) {
            if ((bool) $application->is_monetization) {
                continue;
            }

            $createdAt = $this->resolveDepartmentStatisticsCreatedAt($application);
            if (! $createdAt) {
                continue;
            }

            $departmentName = $this->resolveDepartmentStatisticsDepartment($application, $officeByControlNo);
            if ($departmentName === null) {
                continue;
            }

            $leaveTypeColumn = $this->mapDepartmentStatisticsLeaveType($application->leaveType?->name);
            if ($leaveTypeColumn === null) {
                continue;
            }

            $groupMeta = $this->resolveDepartmentStatisticsGroupMeta($createdAt, $groupBy);
            $rowKey = $groupMeta['groupKey'].'|'.$departmentName;

            if (! array_key_exists($rowKey, $rowsByGroupAndDepartment)) {
                $rowsByGroupAndDepartment[$rowKey] = $this->emptyDepartmentStatisticsRow(
                    groupBy: $groupBy,
                    groupKey: $groupMeta['groupKey'],
                    groupLabel: $groupMeta['groupLabel'],
                    groupSortValue: $groupMeta['groupSortValue'],
                    departmentName: $departmentName,
                );
            }

            $rowsByGroupAndDepartment[$rowKey][$leaveTypeColumn]++;
        }

        $rows = collect($rowsByGroupAndDepartment)
            ->filter(function (array $row): bool {
                $countKeys = [
                    'vacationLeave',
                    'sickLeave',
                    'mandatoryForcedLeave',
                    'wellnessLeave',
                    'maternityLeave',
                    'paternityLeave',
                    'specialPrivilegeLeave',
                    'soloParentLeave',
                ];

                $total = 0;
                foreach ($countKeys as $countKey) {
                    $total += (int) ($row[$countKey] ?? 0);
                }

                return $total > 0;
            })
            ->sort(function (array $left, array $right): int {
                $leftSort = (string) ($left['groupSortValue'] ?? '');
                $rightSort = (string) ($right['groupSortValue'] ?? '');
                if ($leftSort !== $rightSort) {
                    return strcmp($leftSort, $rightSort);
                }

                return strcasecmp((string) ($left['department'] ?? ''), (string) ($right['department'] ?? ''));
            })
            ->map(function (array $row): array {
                unset($row['groupSortValue']);

                return $row;
            })
            ->values()
            ->all();

        return response()->json($rows);
    }

    private function deriveCocRawStatus(COCApplication $app): string
    {
        if ($app->status !== COCApplication::STATUS_PENDING) {
            return (string) $app->status;
        }

        return $app->admin_reviewed_at ? 'PENDING_HR' : 'PENDING_ADMIN';
    }

    private function normalizeDepartmentStatisticsGroupBy(string $groupBy): string
    {
        $normalized = strtolower(trim($groupBy));

        return match ($normalized) {
            'weekly' => 'weekly',
            'monthly' => 'monthly',
            'yearly' => 'yearly',
            default => 'daily',
        };
    }

    private function resolveDepartmentStatisticsDateRange(Request $request, string $groupBy): array
    {
        $now = CarbonImmutable::now();

        if ($groupBy === 'weekly') {
            $selectedDate = $this->resolveDepartmentStatisticsFilterDate($request) ?? $now;

            return [$selectedDate->startOfWeek(), $selectedDate->endOfWeek()];
        }

        if ($groupBy === 'monthly') {
            $selectedMonth = $this->resolveDepartmentStatisticsFilterMonth($request) ?? (int) $now->month;
            $selectedYear = $this->resolveDepartmentStatisticsFilterYear($request) ?? (int) $now->year;
            $selectedMonthStart = CarbonImmutable::create(
                $selectedYear,
                $selectedMonth,
                1,
                0,
                0,
                0,
                $now->timezone
            );

            return [$selectedMonthStart->startOfMonth(), $selectedMonthStart->endOfMonth()];
        }

        if ($groupBy === 'yearly') {
            $selectedYear = $this->resolveDepartmentStatisticsFilterYear($request) ?? (int) $now->year;
            $selectedYearStart = CarbonImmutable::create(
                $selectedYear,
                1,
                1,
                0,
                0,
                0,
                $now->timezone
            );

            return [$selectedYearStart->startOfYear(), $selectedYearStart->endOfYear()];
        }

        $selectedDate = $this->resolveDepartmentStatisticsFilterDate($request) ?? $now;

        return [$selectedDate->startOfDay(), $selectedDate->endOfDay()];
    }

    private function resolveDepartmentStatisticsFilterDate(Request $request): ?CarbonImmutable
    {
        $rawFilterDate = trim((string) $request->query('filter_date', ''));
        if ($rawFilterDate === '') {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $rawFilterDate)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveDepartmentStatisticsFilterMonth(Request $request): ?int
    {
        $rawFilterMonth = $request->query('filter_month');
        if ($rawFilterMonth === null || $rawFilterMonth === '') {
            return null;
        }

        $month = (int) $rawFilterMonth;

        return $month >= 1 && $month <= 12 ? $month : null;
    }

    private function resolveDepartmentStatisticsFilterYear(Request $request): ?int
    {
        $rawFilterYear = $request->query('filter_year');
        if ($rawFilterYear === null || $rawFilterYear === '') {
            return null;
        }

        $year = (int) $rawFilterYear;

        return $year >= 1900 && $year <= 3000 ? $year : null;
    }

    private function resolveDepartmentStatisticsGroupMeta(CarbonImmutable $createdAt, string $groupBy): array
    {
        return match ($groupBy) {
            'weekly' => $this->resolveDepartmentStatisticsWeeklyMeta($createdAt),
            'monthly' => [
                'groupKey' => $createdAt->format('Y-m'),
                'groupLabel' => $createdAt->format('F Y'),
                'groupSortValue' => $createdAt->startOfMonth()->format('Y-m-d'),
            ],
            'yearly' => [
                'groupKey' => $createdAt->format('Y'),
                'groupLabel' => $createdAt->format('Y'),
                'groupSortValue' => $createdAt->startOfYear()->format('Y-m-d'),
            ],
            default => [
                'groupKey' => $createdAt->toDateString(),
                'groupLabel' => $createdAt->toDateString(),
                'groupSortValue' => $createdAt->startOfDay()->format('Y-m-d'),
            ],
        };
    }

    private function resolveDepartmentStatisticsWeeklyMeta(CarbonImmutable $createdAt): array
    {
        $startOfWeek = $createdAt->startOfWeek();
        $endOfWeek = $createdAt->endOfWeek();

        return [
            'groupKey' => $startOfWeek->format('o-\WW'),
            'groupLabel' => sprintf(
                'Week %d (%s - %s)',
                (int) $startOfWeek->isoWeek(),
                $startOfWeek->format('M j'),
                $endOfWeek->format('M j, Y')
            ),
            'groupSortValue' => $startOfWeek->format('Y-m-d'),
        ];
    }

    private function emptyDepartmentStatisticsRow(
        string $groupBy,
        string $groupKey,
        string $groupLabel,
        string $groupSortValue,
        string $departmentName
    ): array {
        return [
            'groupBy' => $groupBy,
            'groupKey' => $groupKey,
            'groupLabel' => $groupLabel,
            'groupSortValue' => $groupSortValue,
            'department' => $departmentName,
            'vacationLeave' => 0,
            'sickLeave' => 0,
            'mandatoryForcedLeave' => 0,
            'wellnessLeave' => 0,
            'maternityLeave' => 0,
            'paternityLeave' => 0,
            'specialPrivilegeLeave' => 0,
            'soloParentLeave' => 0,
        ];
    }

    private function resolveDepartmentStatisticsCreatedAt(LeaveApplication $application): ?CarbonImmutable
    {
        $createdAt = $application->getAttribute('created_at');
        if ($createdAt instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($createdAt);
        }

        if ($createdAt === null || $createdAt === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse((string) $createdAt);
        } catch (\Throwable) {
            return null;
        }
    }

    private function buildDepartmentStatisticsOfficeDirectory(array $controlNos): array
    {
        $directory = [];

        foreach ($this->buildEmployeeDirectory($controlNos) as $controlNo => $employee) {
            $normalizedControlNo = $this->normalizeControlNo($controlNo);
            $office = trim((string) ($employee->office ?? ''));

            if ($normalizedControlNo === '' || $office === '') {
                continue;
            }

            $directory[$normalizedControlNo] = $office;
        }

        return $directory;
    }

    private function resolveDepartmentStatisticsDepartment(LeaveApplication $application, array $officeByControlNo): ?string
    {
        $normalizedControlNo = $this->normalizeControlNo($application->employee_control_no ?? null);
        $office = $officeByControlNo[$normalizedControlNo] ?? null;

        if (is_string($office) && trim($office) !== '') {
            return trim($office);
        }

        $fallbackDepartment = trim((string) ($application->applicantAdmin?->department?->name ?? ''));

        return $fallbackDepartment !== '' ? $fallbackDepartment : null;
    }

    private function mapDepartmentStatisticsLeaveType(?string $leaveTypeName): ?string
    {
        $normalized = strtoupper(trim((string) $leaveTypeName));
        $normalized = preg_replace('/[^A-Z0-9]+/', ' ', $normalized ?? '');
        $normalized = trim((string) $normalized);

        return match ($normalized) {
            'VACATION LEAVE' => 'vacationLeave',
            'SICK LEAVE' => 'sickLeave',
            'MANDATORY FORCED LEAVE', 'MANDATORY LEAVE', 'FORCED LEAVE' => 'mandatoryForcedLeave',
            'MCO6 LEAVE', 'MC06 LEAVE', 'MO6 LEAVE', 'SPECIAL PRIVILEGE LEAVE' => 'specialPrivilegeLeave',
            'WELLNESS LEAVE' => 'wellnessLeave',
            'MATERNITY LEAVE' => 'maternityLeave',
            'PATERNITY LEAVE' => 'paternityLeave',
            'SOLO PARENT LEAVE' => 'soloParentLeave',
            default => null,
        };
    }

    /**
     * Build annual leave trend analytics, optionally scoped to a single office.
     *
     * @param  iterable<int, object>  $applications
     * @param  array<string, object>  $employeeDirectoryByControlNo
     * @return array{
     *     year: int,
     *     office: ?string,
     *     monthly_totals: array<int, int>,
     *     by_leave_type: array<string, array<int, int>>,
     *     offices: array<int, array{label: string, value: string}>
     * }
     */
    private function buildDashboardTrendAnalytics(
        iterable $applications,
        array $employeeDirectoryByControlNo = [],
        ?int $trendYear = null,
        ?string $selectedOffice = null
    ): array {
        $trendYear ??= (int) now()->year;
        $monthlyTrend = array_fill(0, 12, 0);
        $leaveTypeMonthlyTrend = [];
        $officeLabelsByKey = [];
        $missingEmployeeCache = [];
        $officeAcronymCache = [];

        foreach ($applications as $application) {
            if (! is_object($application)) {
                continue;
            }

            if (($application->status ?? null) !== LeaveApplication::STATUS_APPROVED) {
                continue;
            }

            $trendIso = $this->fastIsoDate($application->created_at ?? $application->start_date ?? null);
            if ($trendIso === null) {
                continue;
            }

            $year = (int) substr($trendIso, 0, 4);
            if ($year !== $trendYear) {
                continue;
            }

            $monthIndex = max(0, min(11, (int) substr($trendIso, 5, 2) - 1));
            $monthlyTrend[$monthIndex]++;

            $leaveTypeName = trim((string) ($application->leave_type_name ?? ''));
            if ($leaveTypeName === '') {
                $leaveTypeName = 'Unknown';
            }

            $resolvedEmployee = $this->resolveCachedEmployee(
                $application->employee_control_no ?? null,
                $employeeDirectoryByControlNo,
                $missingEmployeeCache
            );

            $rawOffice = trim((string) ($resolvedEmployee?->office ?? ($application->admin_dept_name ?? '')));
            $office = $rawOffice !== '' ? $rawOffice : 'Unassigned';

            if ($selectedOffice === null || strcasecmp($office, $selectedOffice) === 0) {
                if (! array_key_exists($leaveTypeName, $leaveTypeMonthlyTrend)) {
                    $leaveTypeMonthlyTrend[$leaveTypeName] = array_fill(0, 12, 0);
                }

                $leaveTypeMonthlyTrend[$leaveTypeName][$monthIndex]++;
            }

            $rawEmpAcronym = trim((string) ($resolvedEmployee?->officeAcronym ?? ''));
            $adminDeptName = trim((string) ($application->admin_dept_name ?? ''));
            $acronymKey = $rawEmpAcronym.'|'.$adminDeptName.'|'.$office;

            if (! array_key_exists($acronymKey, $officeAcronymCache)) {
                $officeAcronymCache[$acronymKey] = $this->resolveDashboardOfficeAcronym(
                    $rawEmpAcronym,
                    $adminDeptName,
                    $office
                );
            }

            $acronym = $officeAcronymCache[$acronymKey];
            $displayLabel = $acronym !== '' ? $acronym : $office;
            $existingLabel = $officeLabelsByKey[$office] ?? null;

            if ($existingLabel === null || ($existingLabel === $office && $acronym !== '')) {
                $officeLabelsByKey[$office] = $displayLabel;
            }
        }

        if ($leaveTypeMonthlyTrend !== []) {
            ksort($leaveTypeMonthlyTrend, SORT_NATURAL | SORT_FLAG_CASE);
        }

        $labelCounts = [];
        foreach ($officeLabelsByKey as $displayLabel) {
            $normalizedLabel = mb_strtolower($displayLabel);
            $labelCounts[$normalizedLabel] = ($labelCounts[$normalizedLabel] ?? 0) + 1;
        }

        $officeOptions = [];
        foreach ($officeLabelsByKey as $officeValue => $displayLabel) {
            $isDuplicateLabel = ($labelCounts[mb_strtolower($displayLabel)] ?? 0) > 1;
            $officeOptions[] = [
                'label' => $isDuplicateLabel ? $officeValue : $displayLabel,
                'value' => $officeValue,
            ];
        }

        usort($officeOptions, static fn (array $left, array $right): int => strcasecmp($left['label'], $right['label']));

        return [
            'year' => $trendYear,
            'office' => $selectedOffice,
            'monthly_totals' => $monthlyTrend,
            'by_leave_type' => $leaveTypeMonthlyTrend,
            'offices' => $officeOptions,
        ];
    }

    /**
     * @param  array<string, object>  $employeeDirectoryByControlNo
     * @param  array<string, ?object>  $missingEmployeeCache
     */
    private function resolveCachedEmployee(
        mixed $controlNo,
        array $employeeDirectoryByControlNo,
        array &$missingEmployeeCache
    ): ?object {
        $rawControlNo = trim((string) ($controlNo ?? ''));
        if ($rawControlNo === '') {
            return null;
        }

        $normalizedControlNo = $this->normalizeControlNo($rawControlNo);
        if ($normalizedControlNo !== '' && array_key_exists($normalizedControlNo, $employeeDirectoryByControlNo)) {
            return $employeeDirectoryByControlNo[$normalizedControlNo];
        }

        if (! array_key_exists($rawControlNo, $missingEmployeeCache)) {
            $missingEmployeeCache[$rawControlNo] = HrisEmployee::findByControlNo($rawControlNo);
        }

        return $missingEmployeeCache[$rawControlNo];
    }

    private function fastIsoDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $raw) === 1) {
            return substr($raw, 0, 10);
        }

        try {
            return CarbonImmutable::parse($raw)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function resolveDashboardOfficeAcronym(string $employeeAcronymRaw, string $adminDeptName, string $office): string
    {
        if ($employeeAcronymRaw !== '') {
            $normalized = HrisOffice::normalizeAcronym($employeeAcronymRaw, $office) ?? $employeeAcronymRaw;
            if ($normalized !== '') {
                return $normalized;
            }
        }

        if ($adminDeptName !== '') {
            $byDept = HrisOffice::acronymForName($adminDeptName);
            if ($byDept !== null && $byDept !== '') {
                return $byDept;
            }
        }

        return HrisOffice::acronymForName($office) ?? '';
    }

    private function buildEmployeeDirectory(array $controlNos): array
    {
        return HrisEmployee::directoryByControlNos($controlNos);
    }

    private function buildEmployeeStatusDirectory(array $employeeDirectoryByControlNo): array
    {
        return collect($employeeDirectoryByControlNo)
            ->mapWithKeys(fn (object $employee, string $controlNo): array => [
                $controlNo => trim((string) ($employee->status ?? '')) ?: null,
            ])
            ->all();
    }

    private function buildEmploymentStatusBreakdown(iterable $applications, array $employeeStatusByControlNo): array
    {
        $breakdown = $this->emptyEmploymentBreakdown();

        foreach ($applications as $application) {
            if (! is_object($application)) {
                continue;
            }

            $bucket = $this->employmentStatusToBucket($application->employee_control_no ?? null, $employeeStatusByControlNo);
            if ($bucket !== null) {
                $breakdown[$bucket]++;
            }
        }

        return $breakdown;
    }

    private function employmentStatusToBucket(mixed $controlNo, array $employeeStatusByControlNo): ?string
    {
        $employeeStatus = $employeeStatusByControlNo[$this->normalizeControlNo($controlNo)] ?? null;
        $rawStatus = strtoupper(trim((string) ($employeeStatus ?? '')));
        if ($rawStatus === '') {
            return null;
        }

        return match ($rawStatus) {
            'ELECTIVE' => 'elective',
            'CO-TERMINOUS', 'CO TERMINOUS', 'COTERMINOUS' => 'co_terminous',
            'REGULAR' => 'regular',
            'CASUAL' => 'casual',
            default => null,
        };
    }

    private function emptyEmploymentBreakdown(): array
    {
        return [
            'elective' => 0,
            'co_terminous' => 0,
            'regular' => 0,
            'casual' => 0,
        ];
    }

    private function normalizeControlNo(mixed $controlNo): string
    {
        $normalized = ltrim(trim((string) ($controlNo ?? '')), '0');
        if ($normalized === '') {
            $normalized = '0';
        }

        return preg_match('/^\d+$/', $normalized) ? $normalized : '';
    }

    private function resolveApplicationEmployee(LeaveApplication $application, array $employeeDirectoryByControlNo = []): ?object
    {
        $controlNo = trim((string) ($application->employee_control_no ?? ''));
        if ($controlNo === '') {
            return null;
        }

        $normalizedControlNo = $this->normalizeControlNo($controlNo);
        if ($normalizedControlNo !== '' && array_key_exists($normalizedControlNo, $employeeDirectoryByControlNo)) {
            return $employeeDirectoryByControlNo[$normalizedControlNo];
        }

        return HrisEmployee::findByControlNo($controlNo);
    }

    private function resolveApplicationOfficeAcronym(LeaveApplication $application, ?object $resolvedEmployee, string $office): string
    {
        $employeeAcronym = HrisOffice::normalizeAcronym($resolvedEmployee?->officeAcronym ?? null, $office)
            ?? trim((string) ($resolvedEmployee?->officeAcronym ?? ''));
        if ($employeeAcronym !== '') {
            return $employeeAcronym;
        }

        return HrisOffice::acronymForDepartment($application->applicantAdmin?->department, $office) ?? '';
    }

    private function controlNoCandidates(string $controlNo): array
    {
        $rawControlNo = trim($controlNo);
        if ($rawControlNo === '') {
            return [];
        }

        $normalizedControlNo = ltrim($rawControlNo, '0');
        if ($normalizedControlNo === '') {
            $normalizedControlNo = '0';
        }

        return array_values(array_unique(array_filter(
            [$rawControlNo, $normalizedControlNo],
            fn (string $value): bool => $value !== ''
        )));
    }

    /**
     * Calendar endpoint: return approved leaves overlapping a given month.
     * Query params: year (int), month (1-12), department (optional string)
     */
    public function calendarLeaves(Request $request): JsonResponse
    {
        $hr = $request->user();
        if (! $hr instanceof HRAccount) {
            return response()->json(['message' => 'Only HR accounts can access this endpoint.'], 403);
        }

        $year = (int) $request->query('year', now()->year);
        $month = (int) $request->query('month', now()->month);
        $dept = $request->query('department');

        $monthStart = sprintf('%04d-%02d-01', $year, $month);
        $monthEnd = date('Y-m-t', strtotime($monthStart));

        $query = LeaveApplication::with(['leaveType', 'applicantAdmin.department'])
            ->where('status', LeaveApplication::STATUS_APPROVED)
            ->where('start_date', '<=', $monthEnd)
            ->where('end_date', '>=', $monthStart);

        if ($dept) {
            $departmentControlNos = HrisEmployee::controlNosByOffice((string) $dept);
            $departmentControlNoCandidates = collect($departmentControlNos)
                ->flatMap(fn (string $controlNo): array => $this->controlNoCandidates($controlNo))
                ->filter(fn (string $controlNo): bool => $controlNo !== '')
                ->unique()
                ->values()
                ->all();

            $query->where(function ($q) use ($dept, $departmentControlNoCandidates) {
                $q->when(
                    $departmentControlNoCandidates !== [],
                    fn ($nestedQuery) => $this->whereInEmployeeControlNos($nestedQuery, $departmentControlNoCandidates),
                    fn ($nestedQuery) => $nestedQuery->whereRaw('1 = 0')
                )
                    ->orWhereHas('applicantAdmin.department', fn ($sq) => $sq->where('name', $dept));
            });
        }

        $applications = $query->orderBy('start_date')->get();

        $employeeDirectoryByControlNo = $this->buildEmployeeDirectory(
            $applications->pluck('employee_control_no')->all()
        );

        $formatted = $applications->map(function ($app) use ($employeeDirectoryByControlNo): array {
            $employee = $this->resolveApplicationEmployee($app, $employeeDirectoryByControlNo);
            $resolvedEmployeeName = trim((string) ($app->employee_name ?? ''));
            if ($resolvedEmployeeName === '') {
                $resolvedEmployeeName = $employee
                    ? trim(($employee->firstname ?? '').' '.($employee->surname ?? ''))
                    : '';
            }

            $office = $employee?->office ?? ($app->applicantAdmin?->department?->name ?? '');
            $officeAcronym = $this->resolveApplicationOfficeAcronym($app, $employee, $office);

            return [
                'id' => $app->id,
                'employeeName' => $resolvedEmployeeName !== ''
                    ? $resolvedEmployeeName
                    : ($app->applicantAdmin ? $app->applicantAdmin->full_name : 'Unknown'),
                'employee_control_no' => $app->employee_control_no,
                'office' => $office,
                'office_acronym' => $officeAcronym,
                'officeAcronym' => $officeAcronym,
                'leaveType' => $app->leaveType?->name ?? 'Unknown',
                'startDate' => $app->start_date ? \Carbon\Carbon::parse($app->start_date)->toDateString() : '',
                'endDate' => $app->end_date ? \Carbon\Carbon::parse($app->end_date)->toDateString() : '',
                'selected_dates' => $app->resolvedSelectedDates(),
                'days' => (float) $app->total_days,
                'duration_value' => (float) $app->total_days,
                'duration_unit' => 'day',
                'duration_label' => ((float) $app->total_days == (int) $app->total_days)
                    ? ((int) $app->total_days).' '.((int) $app->total_days === 1 ? 'day' : 'days')
                    : ((float) $app->total_days).' days',
                'dateFiled' => $app->created_at ? $app->created_at->toDateString() : '',
                'status' => 'Approved',
            ];
        });

        return response()->json(['leaves' => $formatted]);
    }
}
