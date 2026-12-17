<?php

namespace App\Http\Resources\Leave;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/**
 * Normalizes a formatted leave application payload into a pure snake_case detail contract.
 */
class LeaveApplicationResource extends JsonResource
{
    public static $wrap = null;

    /**
     * Map of legacy camelCase / variant keys to their canonical snake_case key.
     *
     * @var array<string, string>
     */
    private const CANONICAL_ALIAS_MAP = [
        'leaveType' => 'leave_type_name',
        'startDate' => 'start_date',
        'endDate' => 'end_date',
        'rawStatus' => 'raw_status',
        'dateFiled' => 'date_filed',
        'filedAt' => 'filed_at',
        'createdAt' => 'created_at',
        'queueGroupStatus' => 'queue_group_status',
        'queueGroupPriority' => 'queue_group_priority',
        'queueStageKey' => 'queue_stage_key',
        'queueStagePriority' => 'queue_stage_priority',
        'pendingUpdateRequestedAt' => 'pending_update_requested_at',
        'pendingUpdateRequestedBy' => 'pending_update_requested_by',
        'pendingUpdateReason' => 'pending_update_reason',
        'pendingUpdateActionType' => 'pending_update_action_type',
        'pendingUpdatePreviousStatus' => 'pending_update_previous_status',
        'selectedDateHalfDayPortion' => 'selected_date_half_day_portion',
        'selected_date_half_day_period' => 'selected_date_half_day_portion',
        'selectedDateHalfDayPeriod' => 'selected_date_half_day_portion',
        'selected_date_halfday_period' => 'selected_date_half_day_portion',
        'monetizationLeaveCredits' => 'monetization_leave_credits',
        'withPayDays' => 'with_pay_days',
        'withoutPayDays' => 'without_pay_days',
        'leaveBalance' => 'leave_balance',
        'certificationLeaveCredits' => 'certification_leave_credits',
        'receivedAt' => 'received_at',
        'hr_received_at' => 'received_at',
        'cmoCbmoReviewedAt' => 'cmo_cbmo_reviewed_at',
        'releasedAt' => 'released_at',
        'hr_released_at' => 'released_at',
        'receivedBy' => 'received_by',
        'hr_received_by' => 'received_by',
        'cmoCbmoReviewedBy' => 'cmo_cbmo_reviewed_by',
        'releasedBy' => 'released_by',
        'hr_released_by' => 'released_by',
        'hasHrReceived' => 'has_hr_received',
        'hasCmoCbmoReviewed' => 'has_cmo_cbmo_reviewed',
        'hasHrReleased' => 'has_hr_released',
        'recallEffectiveDate' => 'recall_effective_date',
        'recallSelectedDates' => 'recall_selected_dates',
        'employeeName' => 'employee_name',
        'officeAcronym' => 'office_acronym',
        'hrisOfficeAcronym' => 'hris_office_acronym',
        'filedBy' => 'filed_by',
        'adminActionBy' => 'admin_action_by',
        'hrActionBy' => 'hr_action_by',
        'recallActionBy' => 'recall_action_by',
        'disapprovedBy' => 'disapproved_by',
        'cancelledBy' => 'cancelled_by',
        'processedBy' => 'processed_by',
        'reviewedAt' => 'reviewed_at',
        'adminActionAt' => 'admin_action_at',
        'hrActionAt' => 'hr_action_at',
        'recallActionAt' => 'recall_action_at',
        'disapprovedAt' => 'disapproved_at',
        'cancelledAt' => 'cancelled_at',
    ];

    /**
     * Legacy duplicate keys removed once canonical values are promoted.
     *
     * @var array<int, string>
     */
    private const DUPLICATE_KEYS = [
        'leaveBalances',
        'employee_leave_balances',
        'logs',
        'updateRequests',
        'documentVerification',
        'detailsOfLeave',
        'selectedDateDeduction',
        'deductible_days_by_date',
        'selectedDateWithoutPay',
        'without_pay_days_by_date',
        'wop_days_by_date',
        'applicantName',
        'applicant_name',
    ];

    /**
     * Numeric identifier fields that should consistently serialize as nullable integers.
     *
     * @var array<int, string>
     */
    private const INTEGER_ID_KEYS = [
        'id',
        'leave_type_id',
        'applicant_admin_id',
        'admin_id',
        'hr_id',
    ];

    /**
     * Transform the leave application payload into a pure snake_case detail array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payload = is_array($this->resource) ? $this->resource : (array) $this->resource;

        $payload = $this->promoteCanonicalAliases($payload, self::CANONICAL_ALIAS_MAP);

        foreach (self::INTEGER_ID_KEYS as $key) {
            if (array_key_exists($key, $payload)) {
                $payload[$key] = $this->toNullableInt($payload[$key]);
            }
        }

        if (array_key_exists('details_of_leave', $payload)) {
            $payload['details_of_leave'] = $this->decodeDetailsOfLeave($payload['details_of_leave']);
        }

        if (array_key_exists('hr_approved_at', $payload) || array_key_exists('hr_action_at', $payload)) {
            $payload['hr_action_at'] = $payload['hr_action_at'] ?? $payload['hr_approved_at'] ?? null;
        }

        if (array_key_exists('status_history', $payload) && is_array($payload['status_history'])) {
            $payload['status_history'] = $this->normalizeStatusHistory($payload['status_history']);
        }

        if (isset($payload['employee']) && is_array($payload['employee'])) {
            $payload['employee'] = $this->normalizeEmployee($payload['employee']);
        }

        return Arr::except($payload, array_merge(self::DUPLICATE_KEYS, array_keys(self::CANONICAL_ALIAS_MAP)));
    }

    /**
     * Promote legacy alias values into their canonical keys when missing or null.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $aliasMap
     * @return array<string, mixed>
     */
    protected function promoteCanonicalAliases(array $payload, array $aliasMap): array
    {
        foreach ($aliasMap as $legacyKey => $canonicalKey) {
            if (! array_key_exists($legacyKey, $payload)) {
                continue;
            }

            if (! array_key_exists($canonicalKey, $payload) || $payload[$canonicalKey] === null) {
                $payload[$canonicalKey] = $payload[$legacyKey];
            }
        }

        return $payload;
    }

    /**
     * Normalize nested employee object to pure snake_case keys.
     *
     * @param  array<string, mixed>  $employee
     * @return array<string, mixed>
     */
    protected function normalizeEmployee(array $employee): array
    {
        $employee = $this->promoteCanonicalAliases($employee, [
            'officeAcronym' => 'office_acronym',
            'hrisOfficeAcronym' => 'hris_office_acronym',
        ]);

        unset($employee['officeAcronym'], $employee['hrisOfficeAcronym']);

        return $employee;
    }

    /**
     * Normalize numeric identifier values into nullable integers.
     */
    protected function toNullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return (int) $value;
    }

    /**
     * Decode JSON-encoded leave details strings into structured arrays while preserving plain text.
     *
     * @return array<mixed>|string|null
     */
    protected function decodeDetailsOfLeave(mixed $value): array|string|null
    {
        if (is_array($value)) {
            return $value === [] ? null : $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        $decoded = json_decode($trimmed, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded === [] ? null : $decoded;
        }

        return $value;
    }

    /**
     * Remove duplicate actor label keys from workflow status history entries.
     *
     * @param  array<int, mixed>  $entries
     * @return array<int, mixed>
     */
    protected function normalizeStatusHistory(array $entries): array
    {
        return array_map(function (mixed $entry): mixed {
            if (! is_array($entry)) {
                return $entry;
            }

            if (! array_key_exists('actor_name', $entry) || $entry['actor_name'] === null) {
                $entry['actor_name'] = $entry['action_by_name'] ?? $entry['action_by'] ?? null;
            }

            unset($entry['action_by_name'], $entry['action_by']);

            return $entry;
        }, $entries);
    }
}
