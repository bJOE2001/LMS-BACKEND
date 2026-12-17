<?php

namespace App\Models\Attendance;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Model representing daily processed attendance records conforming to
 * Philippine Civil Service Commission (CSC) Form 48 specifications.
 * Stored in the dedicated BIO_DB database.
 */
class DailyTimeRecord extends Model
{
    protected $connection = 'bio';

    protected $table = 'tblDailyTimeRecords';

    /** Status constants */
    public const STATUS_PRESENT = 'PRESENT';

    public const STATUS_ABSENT = 'ABSENT';

    public const STATUS_ON_LEAVE = 'ON_LEAVE';

    public const STATUS_ON_LEAVE_AM = 'ON_LEAVE_AM';

    public const STATUS_ON_LEAVE_PM = 'ON_LEAVE_PM';

    public const STATUS_HALF_DAY = 'HALF_DAY';

    public const STATUS_HOLIDAY = 'HOLIDAY';

    public const STATUS_REST_DAY = 'REST_DAY';

    public const STATUS_OFFICIAL_BUSINESS = 'OFFICIAL_BUSINESS';

    public const STATUS_PASS_SLIP = 'PASS_SLIP';

    public const STATUS_PENDING = 'PENDING';

    /** Regular CSC Form 48 slots covered by override/print locking */
    public const REGULAR_SLOTS = [
        'am_arrival',
        'am_departure',
        'pm_arrival',
        'pm_departure',
    ];

    protected $fillable = [
        'employee_control_no',
        'department_id',
        'record_date',
        'day_of_week',
        'am_arrival',
        'am_departure',
        'pm_arrival',
        'pm_departure',
        'ot_arrival',
        'ot_departure',
        'late_minutes',
        'undertime_minutes',
        'overtime_minutes',
        'rendered_hours',
        'status',
        'leave_type_code',
        'leave_application_id',
        'is_adjusted',
        'adjustment_reason',
        'adjustment_remarks',
        'adjusted_by_admin_id',
        'adjusted_slots',
        'workload_undertaken',
        'workload_quantity',
        'printed_locked_slots',
        'last_printed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'department_id' => 'integer',
            'record_date' => 'date:Y-m-d',
            'late_minutes' => 'integer',
            'undertime_minutes' => 'integer',
            'overtime_minutes' => 'integer',
            'rendered_hours' => 'decimal:2',
            'leave_application_id' => 'integer',
            'is_adjusted' => 'boolean',
            'adjusted_by_admin_id' => 'integer',
            'adjusted_slots' => 'array',
            'printed_locked_slots' => 'array',
            'last_printed_at' => 'datetime',
        ];
    }

    /**
     * Return unique valid regular slot keys currently locked by a prior DTR print.
     *
     * @return array<int, string>
     */
    public function getNormalizedPrintedLockedSlots(): array
    {
        $locked = $this->printed_locked_slots;
        if (! is_array($locked)) {
            return [];
        }

        $normalized = [];
        foreach ($locked as $slotKey) {
            $slotName = trim((string) $slotKey);
            if (in_array($slotName, self::REGULAR_SLOTS, true) && ! in_array($slotName, $normalized, true)) {
                $normalized[] = $slotName;
            }
        }

        return $normalized;
    }

    /**
     * Check whether the given regular slot is currently locked because the DTR was printed.
     */
    public function isSlotPrintedLocked(string $slotKey): bool
    {
        return in_array($slotKey, $this->getNormalizedPrintedLockedSlots(), true);
    }

    /**
     * Determine whether the given regular slot currently holds a manual override entry.
     */
    public function hasAdjustedOverrideInSlot(string $slotKey): bool
    {
        if (! in_array($slotKey, self::REGULAR_SLOTS, true)) {
            return false;
        }

        $adjusted = $this->adjusted_slots;
        if (! is_array($adjusted) || $adjusted === []) {
            return false;
        }

        $isAssoc = array_keys($adjusted) !== range(0, count($adjusted) - 1);
        $rawTime = trim((string) ($this->{$slotKey} ?? ''));

        if ($isAssoc) {
            $adjustedVal = trim((string) ($adjusted[$slotKey] ?? ''));
            if ($adjustedVal === '') {
                return false;
            }

            if (strtoupper($adjustedVal) === 'TIME') {
                return $rawTime !== '';
            }

            return true;
        }

        return in_array($slotKey, $adjusted, true) && $rawTime !== '';
    }

    public function scopeForEmployee(Builder $query, string $controlNo): Builder
    {
        return $query->where('employee_control_no', $controlNo);
    }

    public function scopeForDepartment(Builder $query, int $departmentId): Builder
    {
        return $query->where('department_id', $departmentId);
    }

    public function scopeInDateRange(Builder $query, string $startDate, string $endDate): Builder
    {
        return $query->whereBetween('record_date', [$startDate, $endDate]);
    }
}
