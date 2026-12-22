<?php

namespace App\Services;

use App\Models\LeaveApplication;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceAccrualHistory;
use App\Models\LeaveDeferredDeduction;
use App\Models\LeaveType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FutureYearResettableLeaveService
{
    public function isResettableYearly(?LeaveType $leaveType): bool
    {
        if (! $leaveType instanceof LeaveType) {
            return false;
        }

        return strtoupper(trim((string) ($leaveType->category ?? ''))) === LeaveType::CATEGORY_RESETTABLE
            && (bool) $leaveType->resets_yearly;
    }

    public function resolveActiveBalanceYear(string $employeeControlNo, int $leaveTypeId): int
    {
        $candidates = $this->controlNoCandidates($employeeControlNo);
        if ($candidates !== [] && $leaveTypeId > 0) {
            $year = LeaveBalance::query()
                ->whereIn('employee_control_no', $candidates)
                ->where('leave_type_id', $leaveTypeId)
                ->orderByDesc('year')
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->value('year');

            if ($year !== null && (int) $year >= 2000) {
                return (int) $year;
            }
        }

        return (int) Carbon::now()->year;
    }

    /**
     * Split deductible days between the active balance year (and earlier) and future calendar years.
     *
     * @param  array<int, string>|null  $selectedDates
     * @param  array<string, mixed>|null  $selectedDateCoverage
     * @param  array<string, mixed>|null  $selectedDatePayStatus
     * @return array{current_year_days: float, future_days_by_year: array<int, float>, has_future_year: bool}
     */
    public function splitDeductibleDaysByYear(
        ?array $selectedDates,
        ?array $selectedDateCoverage,
        ?array $selectedDatePayStatus,
        float $deductibleDays,
        ?string $fallbackStartDate,
        int $activeYear
    ): array {
        $targetTotal = round(max($deductibleDays, 0.0), 3);
        if ($targetTotal <= 0.0) {
            return [
                'current_year_days' => 0.0,
                'future_days_by_year' => [],
                'has_future_year' => false,
            ];
        }

        $normalizedDates = $this->normalizeDateKeys($selectedDates);
        if ($normalizedDates === []) {
            $fallbackYear = $this->extractYear($fallbackStartDate) ?? $activeYear;
            if ($fallbackYear > $activeYear) {
                return [
                    'current_year_days' => 0.0,
                    'future_days_by_year' => [$fallbackYear => $targetTotal],
                    'has_future_year' => true,
                ];
            }

            return [
                'current_year_days' => $targetTotal,
                'future_days_by_year' => [],
                'has_future_year' => false,
            ];
        }

        $weightsByYear = [];
        $totalWeight = 0.0;

        foreach ($normalizedDates as $dateKey) {
            $year = $this->extractYear($dateKey);
            if ($year === null) {
                continue;
            }

            $payStatus = strtoupper(trim((string) ($selectedDatePayStatus[$dateKey] ?? LeaveApplication::PAY_MODE_WITH_PAY)));
            if ($payStatus === LeaveApplication::PAY_MODE_WITHOUT_PAY) {
                continue;
            }

            $coverage = strtolower(trim((string) ($selectedDateCoverage[$dateKey] ?? 'whole')));
            $weight = $coverage === 'half' ? 0.5 : 1.0;

            $weightsByYear[$year] = round(($weightsByYear[$year] ?? 0.0) + $weight, 3);
            $totalWeight = round($totalWeight + $weight, 3);
        }

        if ($weightsByYear === [] || $totalWeight <= 0.0) {
            $fallbackYear = $this->extractYear($normalizedDates[0]) ?? $this->extractYear($fallbackStartDate) ?? $activeYear;
            if ($fallbackYear > $activeYear) {
                return [
                    'current_year_days' => 0.0,
                    'future_days_by_year' => [$fallbackYear => $targetTotal],
                    'has_future_year' => true,
                ];
            }

            return [
                'current_year_days' => $targetTotal,
                'future_days_by_year' => [],
                'has_future_year' => false,
            ];
        }

        ksort($weightsByYear);
        $scale = abs($totalWeight - $targetTotal) > 0.0001 ? ($targetTotal / $totalWeight) : 1.0;

        $currentYearDays = 0.0;
        $futureDaysByYear = [];
        $allocatedTotal = 0.0;
        $yearKeys = array_keys($weightsByYear);
        $lastYearKey = end($yearKeys);

        foreach ($weightsByYear as $year => $weight) {
            $scaled = $year === $lastYearKey
                ? round(max($targetTotal - $allocatedTotal, 0.0), 3)
                : round($weight * $scale, 3);
            $allocatedTotal = round($allocatedTotal + $scaled, 3);

            if ($scaled <= 0.0) {
                continue;
            }

            if ($year > $activeYear) {
                $futureDaysByYear[$year] = round(($futureDaysByYear[$year] ?? 0.0) + $scaled, 3);
            } else {
                $currentYearDays = round($currentYearDays + $scaled, 3);
            }
        }

        return [
            'current_year_days' => $currentYearDays,
            'future_days_by_year' => $futureDaysByYear,
            'has_future_year' => $futureDaysByYear !== [],
        ];
    }

    public function getCommittedDaysForFutureYear(
        string $employeeControlNo,
        int $leaveTypeId,
        int $targetYear,
        ?int $exceptAppId = null
    ): float {
        $candidates = $this->controlNoCandidates($employeeControlNo);
        if ($candidates === [] || $leaveTypeId <= 0) {
            return 0.0;
        }

        $committed = 0.0;

        if ($this->tableExists()) {
            $deferredQuery = LeaveDeferredDeduction::query()
                ->whereIn('employee_control_no', $candidates)
                ->where('leave_type_id', $leaveTypeId)
                ->where('target_year', $targetYear)
                ->where('status', LeaveDeferredDeduction::STATUS_PENDING);

            if ($exceptAppId !== null && $exceptAppId > 0) {
                $deferredQuery->where('leave_application_id', '<>', $exceptAppId);
            }

            $committed += (float) $deferredQuery->sum('days');
        }

        $pendingQuery = LeaveApplication::query()
            ->whereIn('employee_control_no', $candidates)
            ->where('leave_type_id', $leaveTypeId)
            ->where('is_monetization', false)
            ->whereIn('status', [
                LeaveApplication::STATUS_PENDING_ADMIN,
                LeaveApplication::STATUS_PENDING_HR,
            ])
            ->whereRaw(
                'UPPER(LTRIM(RTRIM(COALESCE(pay_mode, ?)))) <> ?',
                [LeaveApplication::PAY_MODE_WITH_PAY, LeaveApplication::PAY_MODE_WITHOUT_PAY]
            );

        if ($exceptAppId !== null && $exceptAppId > 0) {
            $pendingQuery->where('id', '<>', $exceptAppId);
        }

        $activeYear = $this->resolveActiveBalanceYear($employeeControlNo, $leaveTypeId);
        $effectiveActiveYear = min($activeYear, $targetYear - 1);

        foreach ($pendingQuery->get() as $pendingApp) {
            $deductibleDays = round(max((float) ($pendingApp->deductible_days ?? $pendingApp->total_days ?? 0.0), 0.0), 3);
            if ($deductibleDays <= 0.0) {
                continue;
            }

            $split = $this->splitDeductibleDaysByYear(
                $pendingApp->resolvedSelectedDates(),
                is_array($pendingApp->selected_date_coverage) ? $pendingApp->selected_date_coverage : null,
                is_array($pendingApp->selected_date_pay_status) ? $pendingApp->selected_date_pay_status : null,
                $deductibleDays,
                $pendingApp->start_date?->toDateString(),
                $effectiveActiveYear
            );

            $committed += (float) ($split['future_days_by_year'][$targetYear] ?? 0.0);
        }

        return round(max($committed, 0.0), 3);
    }

    /**
     * Batch-compute committed days for a future year across multiple employees and leave types.
     *
     * @param  array<int, string>  $employeeControlNos
     * @param  array<int, int>  $leaveTypeIds
     * @param  array<string, array<int, int>>  $activeYearsByEmployeeAndType
     * @return array<string, array<int, float>>
     */
    public function getCommittedDaysForEmployeesFutureYear(
        array $employeeControlNos,
        array $leaveTypeIds,
        int $targetYear,
        array $activeYearsByEmployeeAndType = []
    ): array {
        $normalizedTypeIds = array_values(array_unique(array_filter(
            array_map('intval', $leaveTypeIds),
            static fn (int $id): bool => $id > 0
        )));
        if ($normalizedTypeIds === []) {
            return [];
        }

        $allCandidates = [];
        foreach ($employeeControlNos as $controlNo) {
            foreach ($this->controlNoCandidates((string) $controlNo) as $candidate) {
                $allCandidates[$candidate] = true;
            }
        }
        $candidateList = array_keys($allCandidates);
        if ($candidateList === []) {
            return [];
        }

        $committed = [];
        $candidateChunks = array_chunk($candidateList, 1000);

        if ($this->tableExists()) {
            foreach ($candidateChunks as $chunk) {
                $rows = LeaveDeferredDeduction::query()
                    ->whereIn('employee_control_no', $chunk)
                    ->whereIn('leave_type_id', $normalizedTypeIds)
                    ->where('target_year', $targetYear)
                    ->where('status', LeaveDeferredDeduction::STATUS_PENDING)
                    ->select(['employee_control_no', 'leave_type_id', 'days'])
                    ->get();

                foreach ($rows as $row) {
                    $normalizedKey = $this->normalizeControlNoKey((string) $row->employee_control_no);
                    $typeId = (int) $row->leave_type_id;
                    $committed[$normalizedKey][$typeId] = round(
                        ($committed[$normalizedKey][$typeId] ?? 0.0) + (float) $row->days,
                        3
                    );
                }
            }
        }

        $defaultActiveYear = min((int) Carbon::now()->year, $targetYear - 1);

        foreach ($candidateChunks as $chunk) {
            $pendingApps = LeaveApplication::query()
                ->whereIn('employee_control_no', $chunk)
                ->whereIn('leave_type_id', $normalizedTypeIds)
                ->where('is_monetization', false)
                ->whereIn('status', [
                    LeaveApplication::STATUS_PENDING_ADMIN,
                    LeaveApplication::STATUS_PENDING_HR,
                ])
                ->whereRaw(
                    'UPPER(LTRIM(RTRIM(COALESCE(pay_mode, ?)))) <> ?',
                    [LeaveApplication::PAY_MODE_WITH_PAY, LeaveApplication::PAY_MODE_WITHOUT_PAY]
                )
                ->get();

            foreach ($pendingApps as $pendingApp) {
                $deductibleDays = round(max((float) ($pendingApp->deductible_days ?? $pendingApp->total_days ?? 0.0), 0.0), 3);
                if ($deductibleDays <= 0.0) {
                    continue;
                }

                $normalizedKey = $this->normalizeControlNoKey((string) $pendingApp->employee_control_no);
                $typeId = (int) $pendingApp->leave_type_id;
                $activeYear = $activeYearsByEmployeeAndType[$normalizedKey][$typeId] ?? $defaultActiveYear;
                $effectiveActiveYear = min($activeYear, $targetYear - 1);

                $split = $this->splitDeductibleDaysByYear(
                    $pendingApp->resolvedSelectedDates(),
                    is_array($pendingApp->selected_date_coverage) ? $pendingApp->selected_date_coverage : null,
                    is_array($pendingApp->selected_date_pay_status) ? $pendingApp->selected_date_pay_status : null,
                    $deductibleDays,
                    $pendingApp->start_date?->toDateString(),
                    $effectiveActiveYear
                );

                $futureDays = (float) ($split['future_days_by_year'][$targetYear] ?? 0.0);
                if ($futureDays <= 0.0) {
                    continue;
                }

                $committed[$normalizedKey][$typeId] = round(
                    ($committed[$normalizedKey][$typeId] ?? 0.0) + $futureDays,
                    3
                );
            }
        }

        return $committed;
    }

    public function getAvailableQuotaForFutureYear(
        string $employeeControlNo,
        LeaveType $leaveType,
        int $targetYear,
        ?int $exceptAppId = null
    ): float {
        $maxDays = round(max((float) ($leaveType->max_days ?? 0), 0.0), 3);
        $committed = $this->getCommittedDaysForFutureYear(
            $employeeControlNo,
            (int) $leaveType->id,
            $targetYear,
            $exceptAppId
        );

        return round(max($maxDays - $committed, 0.0), 3);
    }

    public function getReservedDeferredVacationDays(
        string $employeeControlNo,
        int $vacationLeaveTypeId,
        ?int $exceptAppId = null
    ): float {
        if (! $this->tableExists() || $vacationLeaveTypeId <= 0) {
            return 0.0;
        }

        $candidates = $this->controlNoCandidates($employeeControlNo);
        if ($candidates === []) {
            return 0.0;
        }

        $query = LeaveDeferredDeduction::query()
            ->whereIn('employee_control_no', $candidates)
            ->where('leave_type_id', $vacationLeaveTypeId)
            ->where('is_linked_vacation', true)
            ->where('status', LeaveDeferredDeduction::STATUS_PENDING);

        if ($exceptAppId !== null && $exceptAppId > 0) {
            $query->where('leave_application_id', '<>', $exceptAppId);
        }

        return round(max((float) $query->sum('days'), 0.0), 3);
    }

    /**
     * @param  array<int, float>  $futureDaysByYear
     */
    public function recordPendingDeferredDeductions(
        LeaveApplication $app,
        string $employeeControlNo,
        int $leaveTypeId,
        array $futureDaysByYear,
        bool $isForcedLeave,
        ?int $vacationLeaveTypeId
    ): void {
        if (! $this->tableExists() || $futureDaysByYear === []) {
            return;
        }

        foreach ($futureDaysByYear as $targetYear => $days) {
            $normalizedDays = round(max((float) $days, 0.0), 3);
            if ($normalizedDays <= 0.0 || (int) $targetYear <= 0) {
                continue;
            }

            LeaveDeferredDeduction::query()->updateOrCreate(
                [
                    'leave_application_id' => (int) $app->id,
                    'leave_type_id' => $leaveTypeId,
                    'target_year' => (int) $targetYear,
                ],
                [
                    'employee_control_no' => $employeeControlNo,
                    'days' => $normalizedDays,
                    'is_linked_vacation' => false,
                    'status' => LeaveDeferredDeduction::STATUS_PENDING,
                    'applied_at' => null,
                    'cancelled_at' => null,
                ]
            );

            if ($isForcedLeave && $vacationLeaveTypeId !== null && $vacationLeaveTypeId > 0 && $vacationLeaveTypeId !== $leaveTypeId) {
                LeaveDeferredDeduction::query()->updateOrCreate(
                    [
                        'leave_application_id' => (int) $app->id,
                        'leave_type_id' => $vacationLeaveTypeId,
                        'target_year' => (int) $targetYear,
                    ],
                    [
                        'employee_control_no' => $employeeControlNo,
                        'days' => $normalizedDays,
                        'is_linked_vacation' => true,
                        'status' => LeaveDeferredDeduction::STATUS_PENDING,
                        'applied_at' => null,
                        'cancelled_at' => null,
                    ]
                );
            }
        }
    }

    public function cancelPendingDeferredDeductions(int $applicationId): void
    {
        if (! $this->tableExists() || $applicationId <= 0) {
            return;
        }

        LeaveDeferredDeduction::query()
            ->where('leave_application_id', $applicationId)
            ->where('status', LeaveDeferredDeduction::STATUS_PENDING)
            ->update([
                'status' => LeaveDeferredDeduction::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * Reduce or cancel pending deferred deductions for recalled dates before restoring balances.
     *
     * @param  array<int, string>  $recalledDateKeys
     * @return array{remaining_date_keys: array<int, string>, deferred_days_reduced: float}
     */
    public function reducePendingDeferredDeductionsForRecalledDates(
        LeaveApplication $app,
        array $recalledDateKeys,
        bool $isForcedLeave,
        ?int $vacationLeaveTypeId
    ): array {
        $normalizedRecallDates = $this->normalizeDateKeys($recalledDateKeys);
        if (! $this->tableExists() || $normalizedRecallDates === []) {
            return [
                'remaining_date_keys' => $normalizedRecallDates,
                'deferred_days_reduced' => 0.0,
            ];
        }

        $pendingRows = LeaveDeferredDeduction::query()
            ->where('leave_application_id', (int) $app->id)
            ->where('status', LeaveDeferredDeduction::STATUS_PENDING)
            ->get();

        if ($pendingRows->isEmpty()) {
            return [
                'remaining_date_keys' => $normalizedRecallDates,
                'deferred_days_reduced' => 0.0,
            ];
        }

        $pendingYears = $pendingRows
            ->pluck('target_year')
            ->map(static fn ($y): int => (int) $y)
            ->unique()
            ->values()
            ->all();

        $coverageMap = is_array($app->selected_date_coverage) ? $app->selected_date_coverage : [];
        $payStatusMap = is_array($app->selected_date_pay_status) ? $app->selected_date_pay_status : [];

        $remainingDateKeys = [];
        $recalledDaysByPendingYear = [];
        $deferredDaysReduced = 0.0;

        foreach ($normalizedRecallDates as $dateKey) {
            $year = $this->extractYear($dateKey);
            if ($year !== null && in_array($year, $pendingYears, true)) {
                $payStatus = strtoupper(trim((string) ($payStatusMap[$dateKey] ?? LeaveApplication::PAY_MODE_WITH_PAY)));
                if ($payStatus !== LeaveApplication::PAY_MODE_WITHOUT_PAY) {
                    $weight = strtolower(trim((string) ($coverageMap[$dateKey] ?? 'whole'))) === 'half' ? 0.5 : 1.0;
                    $recalledDaysByPendingYear[$year] = round(($recalledDaysByPendingYear[$year] ?? 0.0) + $weight, 3);
                }

                continue;
            }

            $remainingDateKeys[] = $dateKey;
        }

        foreach ($recalledDaysByPendingYear as $year => $daysToReduce) {
            if ($daysToReduce <= 0.0) {
                continue;
            }

            $yearRows = $pendingRows->where('target_year', (int) $year);
            foreach ($yearRows as $row) {
                if (! $row instanceof LeaveDeferredDeduction) {
                    continue;
                }

                $originalDays = (float) $row->days;
                $newDays = round(max($originalDays - $daysToReduce, 0.0), 3);
                if ($newDays <= 0.0) {
                    $row->days = 0.0;
                    $row->status = LeaveDeferredDeduction::STATUS_CANCELLED;
                    $row->cancelled_at = now();
                    $row->save();
                } else {
                    $row->days = $newDays;
                    $row->save();
                }

                if (! $row->is_linked_vacation) {
                    $deferredDaysReduced = round($deferredDaysReduced + min($originalDays, $daysToReduce), 3);
                }
            }
        }

        return [
            'remaining_date_keys' => $remainingDateKeys,
            'deferred_days_reduced' => $deferredDaysReduced,
        ];
    }

    /**
     * Apply all PENDING deferred deductions for a given target year during leave:reset.
     *
     * @return array{rows_evaluated: int, rows_applied: int, total_days_applied: float, total_uncovered: float}
     */
    public function applyDeferredDeductionsForYear(int $targetYear): array
    {
        $summary = [
            'rows_evaluated' => 0,
            'rows_applied' => 0,
            'total_days_applied' => 0.0,
            'total_uncovered' => 0.0,
        ];

        if (! $this->tableExists()) {
            return $summary;
        }

        $resetDate = Carbon::createFromDate($targetYear, 1, 1)->toDateString();

        LeaveDeferredDeduction::query()
            ->where('target_year', $targetYear)
            ->where('status', LeaveDeferredDeduction::STATUS_PENDING)
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($targetYear, $resetDate, &$summary): void {
                foreach ($rows as $row) {
                    if (! $row instanceof LeaveDeferredDeduction) {
                        continue;
                    }

                    $summary['rows_evaluated']++;

                    DB::transaction(function () use ($row, $targetYear, $resetDate, &$summary): void {
                        $locked = LeaveDeferredDeduction::query()
                            ->where('id', $row->id)
                            ->where('status', LeaveDeferredDeduction::STATUS_PENDING)
                            ->lockForUpdate()
                            ->first();

                        if (! $locked) {
                            return;
                        }

                        $application = LeaveApplication::query()->find((int) $locked->leave_application_id);
                        if (
                            ! $application
                            || ! in_array($application->status, [LeaveApplication::STATUS_APPROVED], true)
                        ) {
                            $locked->status = LeaveDeferredDeduction::STATUS_CANCELLED;
                            $locked->cancelled_at = now();
                            $locked->save();

                            return;
                        }

                        $requiredDays = round(max((float) $locked->days, 0.0), 3);
                        if ($requiredDays <= 0.0) {
                            $locked->status = LeaveDeferredDeduction::STATUS_CANCELLED;
                            $locked->cancelled_at = now();
                            $locked->save();

                            return;
                        }

                        $candidates = $this->controlNoCandidates((string) $locked->employee_control_no);
                        $leaveBalance = LeaveBalance::query()
                            ->whereIn('employee_control_no', $candidates)
                            ->where('leave_type_id', (int) $locked->leave_type_id)
                            ->lockForUpdate()
                            ->first();

                        if (! $leaveBalance && ! $locked->is_linked_vacation) {
                            $leaveType = LeaveType::query()->find((int) $locked->leave_type_id);
                            $leaveBalance = LeaveBalance::create([
                                'employee_control_no' => (string) $locked->employee_control_no,
                                'leave_type_id' => (int) $locked->leave_type_id,
                                'leave_type_name' => $leaveType?->name,
                                'year' => $targetYear,
                                'balance' => round((float) ($leaveType?->max_days ?? 0), 3),
                            ]);
                        }

                        $availableDays = $leaveBalance ? round(max((float) $leaveBalance->balance, 0.0), 3) : 0.0;
                        $daysToApply = round(min($requiredDays, $availableDays), 3);
                        $uncoveredDays = round(max($requiredDays - $daysToApply, 0.0), 3);

                        if ($leaveBalance && $daysToApply > 0.0) {
                            $leaveBalance->balance = round(max((float) $leaveBalance->balance - $daysToApply, 0.0), 3);
                            $leaveBalance->year = $targetYear;
                            $leaveBalance->save();

                            $source = 'DEFERRED_APP_'.$application->id;
                            LeaveBalanceAccrualHistory::updateOrCreate(
                                [
                                    'leave_balance_id' => $leaveBalance->id,
                                    'accrual_date' => $resetDate,
                                    'source' => $source,
                                ],
                                [
                                    'employee_control_no' => (string) $leaveBalance->employee_control_no,
                                    'employee_name' => $leaveBalance->employee_name,
                                    'leave_type_name' => $leaveBalance->leave_type_name,
                                    'credits_added' => -$daysToApply,
                                ]
                            );

                            if ($locked->is_linked_vacation) {
                                DB::table('tblLeaveApplications')
                                    ->where('id', $application->id)
                                    ->update([
                                        'linked_vacation_leave_deducted_days' => round(
                                            (float) ($application->linked_vacation_leave_deducted_days ?? 0.0) + $daysToApply,
                                            3
                                        ),
                                        'updated_at' => now(),
                                    ]);
                            } elseif (LeaveType::isForcedLeaveType(null, (int) $locked->leave_type_id)) {
                                DB::table('tblLeaveApplications')
                                    ->where('id', $application->id)
                                    ->update([
                                        'linked_forced_leave_deducted_days' => round(
                                            (float) ($application->linked_forced_leave_deducted_days ?? 0.0) + $daysToApply,
                                            3
                                        ),
                                        'updated_at' => now(),
                                    ]);
                            }

                            $summary['rows_applied']++;
                            $summary['total_days_applied'] = round($summary['total_days_applied'] + $daysToApply, 3);
                        }

                        if ($uncoveredDays > 0.0) {
                            $summary['total_uncovered'] = round($summary['total_uncovered'] + $uncoveredDays, 3);
                        }

                        $locked->status = LeaveDeferredDeduction::STATUS_APPLIED;
                        $locked->applied_at = now();
                        $locked->save();
                    });
                }
            });

        return $summary;
    }

    /**
     * @param  array<int, int>  $applicationIds
     * @return array<int, array<int, LeaveDeferredDeduction>>
     */
    public function getPendingDeferredByApplicationIds(array $applicationIds): array
    {
        if (! $this->tableExists() || $applicationIds === []) {
            return [];
        }

        $grouped = [];
        $rows = LeaveDeferredDeduction::query()
            ->whereIn('leave_application_id', array_values(array_unique(array_filter($applicationIds))))
            ->where('status', LeaveDeferredDeduction::STATUS_PENDING)
            ->get();

        foreach ($rows as $row) {
            $appId = (int) $row->leave_application_id;
            $grouped[$appId][] = $row;
        }

        return $grouped;
    }

    /**
     * @param  array<int, int>  $applicationIds
     * @return array<int, array<int, LeaveDeferredDeduction>>
     */
    public function getDeferredByApplicationIds(array $applicationIds): array
    {
        if (! $this->tableExists() || $applicationIds === []) {
            return [];
        }

        $grouped = [];
        $rows = LeaveDeferredDeduction::query()
            ->whereIn('leave_application_id', array_values(array_unique(array_filter($applicationIds))))
            ->whereIn('status', [
                LeaveDeferredDeduction::STATUS_PENDING,
                LeaveDeferredDeduction::STATUS_APPLIED,
            ])
            ->get();

        foreach ($rows as $row) {
            $appId = (int) $row->leave_application_id;
            $grouped[$appId][] = $row;
        }

        return $grouped;
    }

    public function tableExists(): bool
    {
        return Schema::hasTable('tblLeaveDeferredDeductions');
    }

    /**
     * @param  array<int, string>|null  $selectedDates
     * @return array<int, string>
     */
    private function normalizeDateKeys(?array $selectedDates): array
    {
        if (! is_array($selectedDates) || $selectedDates === []) {
            return [];
        }

        $keys = [];
        foreach ($selectedDates as $value) {
            $raw = trim((string) $value);
            if ($raw === '') {
                continue;
            }

            try {
                $keys[] = Carbon::parse($raw)->toDateString();
            } catch (\Throwable) {
                continue;
            }
        }

        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }

    private function extractYear(?string $dateValue): ?int
    {
        $raw = trim((string) $dateValue);
        if ($raw === '') {
            return null;
        }

        try {
            return (int) Carbon::parse($raw)->year;
        } catch (\Throwable) {
            return null;
        }
    }

    private function normalizeControlNoKey(string $controlNo): string
    {
        $trimmed = trim($controlNo);
        if ($trimmed === '') {
            return '';
        }

        if (preg_match('/^\d+$/', $trimmed)) {
            $stripped = ltrim($trimmed, '0');

            return $stripped !== '' ? $stripped : '0';
        }

        return $trimmed;
    }

    /**
     * @return array<int, string>
     */
    private function controlNoCandidates(string $controlNo): array
    {
        $trimmed = trim($controlNo);
        if ($trimmed === '') {
            return [];
        }

        $candidates = [$trimmed];
        $stripped = ltrim($trimmed, '0');
        if ($stripped !== '' && $stripped !== $trimmed) {
            $candidates[] = $stripped;
        }
        if (ctype_digit($trimmed) && strlen($trimmed) < 6) {
            $candidates[] = str_pad($trimmed, 6, '0', STR_PAD_LEFT);
        }

        return array_values(array_unique($candidates));
    }
}
