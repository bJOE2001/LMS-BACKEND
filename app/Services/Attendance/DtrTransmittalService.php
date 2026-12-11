<?php

namespace App\Services\Attendance;

use App\Models\Attendance\DailyTimeRecord;
use App\Models\Attendance\DtrTransmittal;
use App\Models\Department;
use App\Models\DepartmentAdmin;
use App\Models\EmployeeDepartmentAssignment;
use App\Models\HrisEmployee;
use App\Models\HrisOffice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Generates grouped DTR Transmittal sheets for a Department Admin's office
 * across Regular/Casual/Co-terminous/Elective and Job Order (CONTRACTUAL)/HONORARIUM layouts.
 */
class DtrTransmittalService
{
    private const UNASSIGNED_CHARGE_KEY = 'UNASSIGNED CHARGE';

    public function __construct(
        private readonly DtrCalculationService $dtrService
    ) {}

    /**
     * Build grouped transmittal payloads for a Department Admin and date range.
     *
     * @return array<string, mixed>
     */
    public function generate(
        DepartmentAdmin $admin,
        string $startDate,
        string $endDate,
        ?string $employmentStatus = null,
        ?string $chargeName = null,
        ?string $search = null
    ): array {
        $start = CarbonImmutable::parse($startDate)->startOfDay();
        $end = CarbonImmutable::parse($endDate)->startOfDay();
        if ($start->isAfter($end)) {
            [$start, $end] = [$end, $start];
        }

        $startStr = $start->format('Y-m-d');
        $endStr = $end->format('Y-m-d');
        $departmentId = (int) $admin->department_id;

        $department = Department::query()->with('departmentHead')->find($departmentId);
        $departmentName = trim((string) ($department?->name ?? ''));
        $departmentAcronym = $department ? (HrisOffice::acronymForDepartment($department) ?? '') : '';

        $assignedControlNos = EmployeeDepartmentAssignment::query()
            ->where('department_id', $departmentId)
            ->pluck('employee_control_no')
            ->map(static fn ($val): string => trim((string) $val))
            ->filter(static fn (string $val): bool => $val !== '')
            ->unique()
            ->values()
            ->all();

        $signatories = $this->resolveSignatories($admin, $department, $departmentAcronym);

        if ($assignedControlNos === []) {
            return [
                'department' => [
                    'id' => $departmentId,
                    'name' => $departmentName,
                    'acronym' => $departmentAcronym,
                ],
                'period' => [
                    'start_date' => $startStr,
                    'end_date' => $endStr,
                    'label' => $this->formatPeriodLabel($start, $end),
                ],
                'signatories' => $signatories,
                'available_statuses' => [],
                'available_charges' => [],
                'groups' => [],
            ];
        }

        $directory = HrisEmployee::directoryByControlNos($assignedControlNos);

        $statusFilter = $this->normalizeStatusFilter($employmentStatus);
        $chargeFilter = $chargeName !== null ? trim($chargeName) : '';
        $searchTerm = $search !== null ? mb_strtolower(trim($search)) : '';

        $programControlNos = [];
        $matchedEmployees = [];
        $availableStatusSet = [];

        foreach ($directory as $emp) {
            $rawStatus = strtoupper(trim((string) ($emp->status ?? '')));
            if ($rawStatus !== '') {
                $availableStatusSet[$rawStatus] = true;
            }
            if ($statusFilter !== null && $rawStatus !== $statusFilter) {
                continue;
            }

            if ($searchTerm !== '') {
                $fullName = mb_strtolower(trim(($emp->surname ?? '').' '.($emp->firstname ?? '').' '.($emp->middlename ?? '')));
                $desig = mb_strtolower(trim((string) ($emp->designation ?? '')));
                $cNo = mb_strtolower(trim((string) ($emp->control_no ?? '')));
                if (! str_contains($fullName, $searchTerm)
                    && ! str_contains($desig, $searchTerm)
                    && ! str_contains($cNo, $searchTerm)
                ) {
                    continue;
                }
            }

            $canonicalControlNo = trim((string) ($emp->control_no ?? ''));
            if ($canonicalControlNo === '') {
                continue;
            }

            if ($this->isProgramStatus($rawStatus)) {
                $programControlNos[] = $canonicalControlNo;
            }

            $matchedEmployees[] = $emp;
        }

        $chargesMap = $programControlNos !== []
            ? HrisEmployee::chargesByControlNos($programControlNos, $startStr, $endStr)
            : [];

        $availableCharges = array_values(array_unique(array_filter(array_map('trim', array_values($chargesMap)))));
        sort($availableCharges, SORT_NATURAL | SORT_FLAG_CASE);

        $savedReferences = DtrTransmittal::query()
            ->forDepartment($departmentId)
            ->active()
            ->get()
            ->keyBy(static fn (DtrTransmittal $ref): string => mb_strtolower(trim((string) $ref->charge_name)));

        $groupedBuckets = [];

        foreach ($matchedEmployees as $emp) {
            $canonicalControlNo = trim((string) ($emp->control_no ?? ''));
            $rawStatus = strtoupper(trim((string) ($emp->status ?? '')));
            $isProgram = $this->isProgramStatus($rawStatus);

            $empCharge = '';
            if ($isProgram) {
                $normKey = $this->normalizeControlKey($canonicalControlNo);
                $empCharge = trim((string) ($chargesMap[$normKey] ?? $chargesMap[$canonicalControlNo] ?? ''));
                if ($empCharge === '') {
                    $empCharge = self::UNASSIGNED_CHARGE_KEY;
                }
            }

            if ($chargeFilter !== '') {
                if (! $isProgram || mb_strtolower($empCharge) !== mb_strtolower($chargeFilter)) {
                    continue;
                }
            }

            $records = $this->dtrService->calculateForEmployeeRange(
                $canonicalControlNo,
                $startStr,
                $endStr,
                $departmentId,
                $emp
            );

            $metrics = $this->computeEmployeeMetrics($records);

            $row = [
                'control_no' => $canonicalControlNo,
                'name' => $this->formatTransmittalName($emp),
                'surname' => trim((string) ($emp->surname ?? '')),
                'firstname' => trim((string) ($emp->firstname ?? '')),
                'middlename' => trim((string) ($emp->middlename ?? '')),
                'designation' => $this->formatDesignation((string) ($emp->designation ?? ''), $rawStatus),
                'employment_status' => $rawStatus,
                'charge_name' => $empCharge,
                'days_worked' => $metrics['days_worked'],
                'leave_days' => $metrics['leave_days'],
                'late_minutes' => $metrics['late_minutes'],
                'late_times' => $metrics['late_times'],
            ];

            if ($isProgram) {
                $bucketKey = "program::{$rawStatus}::".mb_strtolower($empCharge);
                if (! isset($groupedBuckets[$bucketKey])) {
                    $ref = $savedReferences->get(mb_strtolower($empCharge));
                    $groupedBuckets[$bucketKey] = [
                        'key' => $bucketKey,
                        'layout' => 'job_order',
                        'employment_status' => $rawStatus,
                        'employment_status_label' => $this->formatStatusLabel($rawStatus),
                        'charge_name' => $empCharge,
                        'program_label' => $ref?->program_label ?? '',
                        'rc_code' => $ref?->rc_code ?? '',
                        'ac_code' => $ref?->ac_code ?? '',
                        'reference_id' => $ref?->id,
                        'has_saved_reference' => $ref !== null,
                        'employees' => [],
                    ];
                }
                $groupedBuckets[$bucketKey]['employees'][] = $row;
            } else {
                $bucketKey = "regular::{$rawStatus}";
                if (! isset($groupedBuckets[$bucketKey])) {
                    $groupedBuckets[$bucketKey] = [
                        'key' => $bucketKey,
                        'layout' => 'regular',
                        'employment_status' => $rawStatus,
                        'employment_status_label' => $this->formatStatusLabel($rawStatus),
                        'charge_name' => null,
                        'program_label' => null,
                        'rc_code' => null,
                        'ac_code' => null,
                        'reference_id' => null,
                        'has_saved_reference' => false,
                        'employees' => [],
                    ];
                }
                $groupedBuckets[$bucketKey]['employees'][] = $row;
            }
        }

        $groups = array_values($groupedBuckets);

        foreach ($groups as &$group) {
            usort($group['employees'], static function (array $a, array $b): int {
                return strcmp($a['name'], $b['name']);
            });
            $group['personnel_count'] = count($group['employees']);
        }
        unset($group);

        usort($groups, function (array $a, array $b): int {
            $orderA = $a['layout'] === 'regular'
                ? $this->regularStatusSortOrder((string) $a['employment_status'])
                : ($a['employment_status'] === 'HONORARIUM' ? 60 : 50);
            $orderB = $b['layout'] === 'regular'
                ? $this->regularStatusSortOrder((string) $b['employment_status'])
                : ($b['employment_status'] === 'HONORARIUM' ? 60 : 50);

            if ($orderA !== $orderB) {
                return $orderA <=> $orderB;
            }

            return strcasecmp((string) ($a['charge_name'] ?? $a['employment_status_label']), (string) ($b['charge_name'] ?? $b['employment_status_label']));
        });

        $availableStatuses = array_keys($availableStatusSet);
        usort($availableStatuses, function (string $a, string $b): int {
            $orderA = $this->statusOptionSortOrder($a);
            $orderB = $this->statusOptionSortOrder($b);
            if ($orderA !== $orderB) {
                return $orderA <=> $orderB;
            }

            return strcasecmp($a, $b);
        });
        $formattedAvailableStatuses = array_map(fn (string $status): array => [
            'value' => $status,
            'label' => $this->formatStatusLabel($status),
        ], $availableStatuses);

        return [
            'department' => [
                'id' => $departmentId,
                'name' => $departmentName,
                'acronym' => $departmentAcronym,
            ],
            'period' => [
                'start_date' => $startStr,
                'end_date' => $endStr,
                'label' => $this->formatPeriodLabel($start, $end),
            ],
            'signatories' => $signatories,
            'available_statuses' => $formattedAvailableStatuses,
            'available_charges' => $availableCharges,
            'groups' => $groups,
        ];
    }

    /**
     * Compute aggregate attendance metrics for one employee across a DTR collection.
     *
     * @param  Collection<int, DailyTimeRecord>  $records
     * @return array{days_worked: float, leave_days: float, late_minutes: int, late_times: int}
     */
    private function computeEmployeeMetrics(Collection $records): array
    {
        $daysWorked = 0.0;
        $leaveDays = 0.0;
        $lateMinutes = 0;
        $lateTimes = 0;

        foreach ($records as $record) {
            $status = strtoupper(trim((string) ($record->status ?? '')));

            if (in_array($status, [
                DailyTimeRecord::STATUS_PRESENT,
                DailyTimeRecord::STATUS_OFFICIAL_BUSINESS,
                DailyTimeRecord::STATUS_PASS_SLIP,
            ], true)) {
                $daysWorked += 1.0;
            } elseif (in_array($status, [
                DailyTimeRecord::STATUS_HALF_DAY,
                DailyTimeRecord::STATUS_ON_LEAVE_AM,
                DailyTimeRecord::STATUS_ON_LEAVE_PM,
            ], true)) {
                $daysWorked += 0.5;
            }

            if ($status === DailyTimeRecord::STATUS_ON_LEAVE) {
                $leaveDays += 1.0;
            } elseif (in_array($status, [
                DailyTimeRecord::STATUS_ON_LEAVE_AM,
                DailyTimeRecord::STATUS_ON_LEAVE_PM,
            ], true)) {
                $leaveDays += 0.5;
            }

            $mins = (int) ($record->late_minutes ?? 0);
            if ($mins > 0) {
                $lateMinutes += $mins;
                $lateTimes++;
            }
        }

        return [
            'days_worked' => round($daysWorked, 2),
            'leave_days' => round($leaveDays, 2),
            'late_minutes' => $lateMinutes,
            'late_times' => $lateTimes,
        ];
    }

    /**
     * @return array{prepared_by: array{name: string, title: string}, noted_by: array{name: string, title: string}}
     */
    private function resolveSignatories(
        DepartmentAdmin $admin,
        ?Department $department,
        string $departmentAcronym
    ): array {
        $preparedName = strtoupper(trim((string) ($admin->full_name ?? '')));
        $preparedTitle = 'Department Administrator';

        if (! empty($admin->employee_control_no)) {
            $adminEmp = HrisEmployee::findByControlNo((string) $admin->employee_control_no, true)
                ?? HrisEmployee::findByControlNo((string) $admin->employee_control_no, false);
            if ($adminEmp) {
                $mi = ! empty($adminEmp->middlename) ? ' '.strtoupper(trim((string) $adminEmp->middlename)[0]).'.' : '';
                $resolvedName = strtoupper(trim(($adminEmp->firstname ?? '').$mi.' '.($adminEmp->surname ?? '')));
                if ($resolvedName !== '') {
                    $preparedName = $resolvedName;
                }
                $desig = $this->formatDesignation((string) ($adminEmp->designation ?? ''), (string) ($adminEmp->status ?? ''));
                if ($desig !== '') {
                    $preparedTitle = $desig;
                }
            }
        }

        $notedName = '';
        $notedTitle = $departmentAcronym !== '' ? "{$departmentAcronym} HEAD" : 'DEPARTMENT HEAD';

        $head = $department?->effectiveDepartmentHead();
        if ($head) {
            $mi = ! empty($head->middlename) ? ' '.strtoupper(trim((string) $head->middlename)[0]).'.' : '';
            $resolvedHeadName = strtoupper(trim(($head->firstname ?? '').$mi.' '.($head->surname ?? '')));
            if ($resolvedHeadName === '' && ! empty($head->full_name)) {
                $resolvedHeadName = strtoupper(trim((string) $head->full_name));
            }
            $notedName = $resolvedHeadName;

            $headDesig = trim((string) ($head->designation ?? ''));
            if ($headDesig === '' && ! empty($head->control_no)) {
                $hrisHead = HrisEmployee::findByControlNo((string) $head->control_no, true)
                    ?? HrisEmployee::findByControlNo((string) $head->control_no, false);
                $headDesig = trim((string) ($hrisHead->designation ?? ''));
            }
            if ($headDesig !== '') {
                $notedTitle = $headDesig;
            }
        }

        return [
            'prepared_by' => [
                'name' => $preparedName,
                'title' => $preparedTitle,
            ],
            'noted_by' => [
                'name' => $notedName,
                'title' => $notedTitle,
            ],
        ];
    }

    private function formatTransmittalName(object $emp): string
    {
        $surname = strtoupper(trim((string) ($emp->surname ?? '')));
        $firstname = strtoupper(trim((string) ($emp->firstname ?? '')));
        $middle = trim((string) ($emp->middlename ?? ''));
        $middleInitial = $middle !== '' ? ' '.strtoupper($middle[0]).'.' : '';

        return trim("{$surname}, {$firstname}{$middleInitial}");
    }

    private function formatDesignation(string $designation, string $status): string
    {
        $cleaned = trim($designation);
        if (in_array($status, ['CONTRACTUAL', 'HONORARIUM'], true)) {
            $cleaned = trim((string) preg_replace('/\s*\((?:JOB\s*ORDER|HONORARIUM)\)\s*$/i', '', $cleaned));
        }

        return strtoupper($cleaned);
    }

    private function formatStatusLabel(string $status): string
    {
        return match ($status) {
            'REGULAR' => 'Permanent',
            'CASUAL' => 'Casual',
            'CONTRACTUAL' => 'Contractual',
            'HONORARIUM' => 'Honorarium',
            'CO-TERMINOUS' => 'Co-terminous',
            'ELECTIVE' => 'Elective',
            default => ucwords(strtolower($status)),
        };
    }

    private function regularStatusSortOrder(string $status): int
    {
        return match ($status) {
            'REGULAR' => 10,
            'CASUAL' => 20,
            'CO-TERMINOUS' => 30,
            'ELECTIVE' => 40,
            default => 45,
        };
    }

    private function statusOptionSortOrder(string $status): int
    {
        return match ($status) {
            'REGULAR' => 10,
            'CASUAL' => 20,
            'CONTRACTUAL' => 30,
            'HONORARIUM' => 40,
            'CO-TERMINOUS' => 50,
            'ELECTIVE' => 60,
            default => 99,
        };
    }

    private function isProgramStatus(string $status): bool
    {
        return in_array($status, ['CONTRACTUAL', 'HONORARIUM'], true);
    }

    private function normalizeStatusFilter(?string $status): ?string
    {
        if ($status === null) {
            return null;
        }
        $upper = strtoupper(trim($status));
        if ($upper === '' || $upper === 'ALL') {
            return null;
        }
        if ($upper === 'PERMANENT') {
            return 'REGULAR';
        }
        if ($upper === 'JOB ORDER' || $upper === 'JOB_ORDER') {
            return 'CONTRACTUAL';
        }

        return $upper;
    }

    private function normalizeControlKey(string $controlNo): string
    {
        $trimmed = trim($controlNo);
        $unpadded = ltrim($trimmed, '0');

        return $unpadded !== '' ? $unpadded : $trimmed;
    }

    private function formatPeriodLabel(CarbonImmutable $start, CarbonImmutable $end): string
    {
        if ($start->year === $end->year && $start->month === $end->month) {
            return $start->format('F j').'–'.$end->format('j, Y');
        }
        if ($start->year === $end->year) {
            return $start->format('F j').' – '.$end->format('F j, Y');
        }

        return $start->format('F j, Y').' – '.$end->format('F j, Y');
    }
}
