<?php

namespace App\Http\Resources\Leave;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * Formats leave application rows for paginated list endpoints without heavy detail arrays or sensitive salary data.
 */
class LeaveApplicationListResource extends LeaveApplicationResource
{
    /**
     * Detail-only and sensitive fields omitted from paginated list rows.
     *
     * @var array<int, string>
     */
    private const DETAIL_ONLY_KEYS = [
        'document_verification',
        'leave_balances',
        'leaveBalance',
        'vl_balance',
        'sl_balance',
        'certificationLeaveCredits',
        'certification_leave_credits',
        'rate_mon',
        'salary',
        'terminal_leave_estimated_amount',
        'status_history',
        'update_requests',
    ];

    /**
     * Transform a list row while stripping detail-only arrays and compensation fields.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return Arr::except(parent::toArray($request), self::DETAIL_ONLY_KEYS);
    }
}
