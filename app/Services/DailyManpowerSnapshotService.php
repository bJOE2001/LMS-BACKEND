<?php

namespace App\Services;

use App\Models\Attendance\AttendanceRawLog;
use App\Models\Attendance\DailyTimeRecord;
use App\Models\Leave\LeaveApplication;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Computes daily workforce attendance snapshot (Present / Absent / On Leave + breakdown)
 * for a target date: On Leave comes strictly from tblLeaveApplications, and Present comes
 * strictly from BIO_DB (DTR + raw punches).
 */
class DailyManpowerSnapshotService
{
    // Fallback leave type label when an approved leave has no type name.
    public const DEFAULT_LEAVE_TYPE = 'Other Leave';

    /** @var array<int, string> */
    // DTR status values that represent leave (not counted as Present).
    private const LEAVE_DTR_STATUSES = [
        DailyTimeRecord::STATUS_ON_LEAVE,
        DailyTimeRecord::STATUS_ON_LEAVE_AM,
        DailyTimeRecord::STATUS_ON_LEAVE_PM,
        DailyTimeRecord::STATUS_HALF_DAY,
    ];

    /** @var array<int, string> */
    // DTR status values that do NOT count an employee as Present.
    private const NON_PRESENT_DTR_STATUSES = [
        DailyTimeRecord::STATUS_ABSENT,
        DailyTimeRecord::STATUS_PENDING,
        DailyTimeRecord::STATUS_HOLIDAY,
        DailyTimeRecord::STATUS_REST_DAY,
        'RESTDAY',
    ];

    /**
     * Build the daily manpower snapshot for the given date (defaults to today).
     *
     * Precedence rule: Present overrides On Leave, and Absent fills the remainder
     * of active employees.
     *
     * @param  array<int, true>  $cancelledLogAppIdLookup
     * @return array{
     *     date: string,
     *     total_active: int,
     *     present_count: int,
     *     absent_count: int,
     *     on_leave_count: int,
     *     present_percentage: float,
     *     absent_percentage: float,
     *     on_leave_percentage: float,
     *     on_leave_breakdown: array<int, array{label: string, count: int}>
     * }
     */
    public function buildForDate(int $activeEmployeeCount, array $cancelledLogAppIdLookup = [], ?string $date = null): array
    {
        // Use passed date or fall back to today's YYYY-MM-DD date.
        $targetDate = $date ?? now()->toDateString();

        // Guard against negative employee headcounts.
        $totalActive = max($activeEmployeeCount, 0);

        // Sole source for On Leave: load approved leaves covering $targetDate mapped as [employeeKey => leaveTypeLabel].
        $leaveTypeByEmployee = $this->loadApprovedLeaveTypesForDate($targetDate, $cancelledLogAppIdLookup);

        // Sole source for Present: collect Present employees from BIO_DB (DTR + raw biometric punches).
        $presentEmployees = $this->collectPresentEmployeesForDate($targetDate);

        // Cap Present count so it never exceeds total active employees.
        $presentCount = min(count($presentEmployees), $totalActive);

        // Precedence rule: Present overrides On Leave to avoid double-counting.
        $onLeaveOnly = array_diff_key($leaveTypeByEmployee, $presentEmployees);

        // Cap On Leave count to the remaining active headcount.
        $onLeaveCount = min(count($onLeaveOnly), max($totalActive - $presentCount, 0));

        // Keep breakdown entries in sync if On Leave count was capped.
        if (count($onLeaveOnly) > $onLeaveCount) {
            $onLeaveOnly = array_slice($onLeaveOnly, 0, $onLeaveCount, true);
        }

        // Remaining active employees with neither attendance nor leave count as Absent.
        $absentCount = max($totalActive - $presentCount - $onLeaveCount, 0);

        // Return exact dashboard snapshot payload with rounded percentages and leave breakdown.
        return [
            'date' => $targetDate,
            'total_active' => $totalActive,
            'present_count' => $presentCount,
            'absent_count' => $absentCount,
            'on_leave_count' => $onLeaveCount,
            'present_percentage' => $this->toPercentage($presentCount, $totalActive),
            'absent_percentage' => $this->toPercentage($absentCount, $totalActive),
            'on_leave_percentage' => $this->toPercentage($onLeaveCount, $totalActive),
            'on_leave_breakdown' => $this->groupLeaveBreakdown($onLeaveOnly),
        ];
    }

    /**
     * Normalize an employee control number by trimming and stripping leading zeros.
     */
    public function normalizeEmployeeKey(?string $controlNo): string
    {
        // Trim whitespace; return empty string if blank or null.
        $raw = trim((string) ($controlNo ?? ''));
        if ($raw === '') {
            return '';
        }

        // Strip leading zeros so padded control numbers (e.g. '00101') match unpadded PINs ('101').
        $unpadded = ltrim($raw, '0');

        // Preserve '0' if the control number consisted solely of zeros.
        return $unpadded !== '' ? $unpadded : '0';
    }

    /**
     * Determine whether an approved leave application applies to the given ISO date.
     */
    public function applicationCoversDate(object $application, string $date): bool
    {
        // Decode JSON selected_dates string or accept an already-decoded array.
        $selectedDates = is_string($application->selected_dates ?? null) && $application->selected_dates !== ''
            ? json_decode($application->selected_dates, true)
            : (is_array($application->selected_dates ?? null) ? $application->selected_dates : []);

        // When explicit non-consecutive dates exist, check only those dates (ignoring start..end range).
        if (is_array($selectedDates) && $selectedDates !== []) {
            foreach ($selectedDates as $selectedDate) {
                if (substr(trim((string) $selectedDate), 0, 10) === $date) {
                    return true;
                }
            }

            return false;
        }

        // Otherwise normalize start_date and end_date to ISO strings and check inclusive range.
        $startStr = $this->toIsoDate($application->start_date ?? null);
        $endStr = $this->toIsoDate($application->end_date ?? null);

        return $startStr !== null && $endStr !== null && $startStr <= $date && $endStr >= $date;
    }

    /**
     * Determine whether a DTR record counts the employee as Present.
     */
    public function isPresentDtrRecord(DailyTimeRecord $dtr): bool
    {
        // Any recorded punch in the 4 time slots means the employee reported for work.
        $hasPunches = $dtr->am_arrival !== null
            || $dtr->am_departure !== null
            || $dtr->pm_arrival !== null
            || $dtr->pm_departure !== null;

        // Normalize status text for case-insensitive matching against known status lists.
        $normalizedStatus = strtoupper(trim((string) ($dtr->status ?? '')));

        // Any punch OR an active status outside Leave/Non-Present lists (e.g. PRESENT, O.B., T.O.) counts as Present.
        return $hasPunches
            || (
                $normalizedStatus !== ''
                && ! in_array($normalizedStatus, self::LEAVE_DTR_STATUSES, true)
                && ! in_array($normalizedStatus, self::NON_PRESENT_DTR_STATUSES, true)
            );
    }

    /**
     * Group employees on leave by leave type name, sorted descending by count.
     *
     * @param  array<string, string>  $leaveTypeByEmployee
     * @return array<int, array{label: string, count: int}>
     */
    public function groupLeaveBreakdown(array $leaveTypeByEmployee): array
    {
        // Tally employee counts per leave type label.
        $countsByType = [];

        foreach ($leaveTypeByEmployee as $leaveTypeLabel) {
            $label = trim((string) $leaveTypeLabel);
            // Fall back to default label if empty.
            if ($label === '') {
                $label = self::DEFAULT_LEAVE_TYPE;
            }
            $countsByType[$label] = ($countsByType[$label] ?? 0) + 1;
        }

        // Convert key-value counts into a list of {label, count} entries.
        $breakdown = [];
        foreach ($countsByType as $label => $count) {
            $breakdown[] = [
                'label' => $label,
                'count' => $count,
            ];
        }

        // Sort descending by employee count, breaking ties alphabetically (case-insensitive).
        usort($breakdown, static function (array $a, array $b): int {
            if ($b['count'] !== $a['count']) {
                return $b['count'] <=> $a['count'];
            }

            return strcasecmp($a['label'], $b['label']);
        });

        return $breakdown;
    }

    /**
     * Load active approved leave applications covering the target date, keyed by employee key.
     *
     * @param  array<int, true>  $cancelledLogAppIdLookup
     * @return array<string, string>
     */
    private function loadApprovedLeaveTypesForDate(string $date, array $cancelledLogAppIdLookup): array
    {
        // Query approved leave rows whose date range or selected_dates JSON pre-filter matches $date.
        $rows = DB::table('tblLeaveApplications as la')
            ->leftJoin('tblLeaveTypes as lt', 'lt.id', '=', 'la.leave_type_id')
            ->where('la.status', LeaveApplication::STATUS_APPROVED)
            ->where(function ($query) use ($date): void {
                $query->where(function ($rangeQuery) use ($date): void {
                    $rangeQuery->where('la.start_date', '<=', $date)
                        ->where('la.end_date', '>=', $date);
                })->orWhere('la.selected_dates', 'like', '%'.$date.'%');
            })
            ->get([
                'la.id',
                'la.employee_control_no',
                'la.remarks',
                'la.start_date',
                'la.end_date',
                'la.selected_dates',
                'lt.name as leave_type_name',
            ]);

        $leaveTypeByEmployee = [];
        foreach ($rows as $application) {
            // Exclude leaves marked cancelled in logs or remarks.
            if ($this->isCancelledApplication($application, $cancelledLogAppIdLookup)) {
                continue;
            }

            // Verify exact date coverage (since SQL LIKE and date ranges may include non-matching selected_dates).
            if (! $this->applicationCoversDate($application, $date)) {
                continue;
            }

            // Build normalized employee key, falling back to unique application key if control number is missing.
            $key = $this->normalizeEmployeeKey($application->employee_control_no) ?: 'leave-app-'.$application->id;

            // Record the first matching leave type per employee to prevent duplicate counting.
            if (! isset($leaveTypeByEmployee[$key])) {
                $leaveTypeName = trim((string) ($application->leave_type_name ?? ''));
                $leaveTypeByEmployee[$key] = $leaveTypeName !== '' ? $leaveTypeName : self::DEFAULT_LEAVE_TYPE;
            }
        }

        return $leaveTypeByEmployee;
    }

    /**
     * Check whether a leave row has been cancelled via audit logs or remark prefix.
     *
     * @param  array<int, true>  $cancelledLogAppIdLookup
     */
    private function isCancelledApplication(object $application, array $cancelledLogAppIdLookup): bool
    {
        // Fast O(1) check against preloaded cancelled application IDs from audit logs.
        if (isset($cancelledLogAppIdLookup[(int) $application->id])) {
            return true;
        }

        // Also treat rows whose remarks start with 'cancelled' (case-insensitive) as cancelled.
        return (bool) preg_match('/^cancelled\b/i', trim((string) ($application->remarks ?? '')));
    }

    /**
     * Collect employees with Present attendance signals from BIO_DB (DTR + raw punches).
     *
     * @return array<string, true>
     */
    private function collectPresentEmployeesForDate(string $date): array
    {
        $presentEmployees = [];

        try {
            // Load all calculated DTR rows for $date from BIO_DB.
            $dtrs = DailyTimeRecord::query()
                ->where('record_date', $date)
                ->get(['employee_control_no', 'status', 'am_arrival', 'am_departure', 'pm_arrival', 'pm_departure']);

            foreach ($dtrs as $dtr) {
                // Skip DTR rows without a valid control number.
                $key = $this->normalizeEmployeeKey($dtr->employee_control_no);
                if ($key === '') {
                    continue;
                }

                // Mark employee as Present when DTR has punches or a working status.
                if ($this->isPresentDtrRecord($dtr)) {
                    $presentEmployees[$key] = true;
                }
            }

            // Also inspect unvoided raw biometric punches for $date to catch live taps before DTR calculation.
            $rawLogs = AttendanceRawLog::query()
                ->active()
                ->whereDate('punch_time', $date)
                ->get(['employee_control_no', 'biometric_pin']);

            foreach ($rawLogs as $rawLog) {
                $key = $this->normalizeEmployeeKey($rawLog->employee_control_no ?: $rawLog->biometric_pin);
                if ($key !== '') {
                    $presentEmployees[$key] = true;
                }
            }
        } catch (\Throwable $e) {
            // Log BIO_DB failure and return partial signals so approved leaves still render cleanly.
            Log::warning('BIO_DB unavailable during daily manpower snapshot', [
                'date' => $date,
                'error' => $e->getMessage(),
            ]);
        }

        return $presentEmployees;
    }

    /**
     * Parse a mixed date value into a YYYY-MM-DD string.
     */
    private function toIsoDate(mixed $value): ?string
    {
        // Return null immediately for empty/null values.
        if ($value === null || $value === '') {
            return null;
        }

        // Format Carbon / DateTime objects directly.
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        // Trim string representation and bail if empty.
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        // Fast path: slice leading YYYY-MM-DD without invoking strtotime().
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $raw) === 1) {
            return substr($raw, 0, 10);
        }

        // Fallback: parse other readable date formats via strtotime().
        $ts = strtotime($raw);

        return $ts !== false ? date('Y-m-d', $ts) : null;
    }

    /**
     * Compute a rounded percentage out of total (0.0 when total is zero).
     */
    private function toPercentage(int $part, int $total): float
    {
        // Prevent divide-by-zero and round percentage to 2 decimal places.
        return $total > 0 ? round(($part / $total) * 100, 2) : 0.0;
    }
}
