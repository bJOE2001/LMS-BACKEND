<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Formats the HR Dashboard API payload into consistent widget-grouped sections.
 */
class HrDashboardResource extends JsonResource
{
    public static $wrap = null;

    /**
     * Transform the dashboard payload into an array.
     *
     * @return array{
     *     filters: array{from: ?string, to: ?string, year: int, office: ?string},
     *     summary: array{
     *         total: int,
     *         pending: int,
     *         approved: int,
     *         rejected: int,
     *         recalled: int,
     *         by_employment_status: array<string, int>
     *     },
     *     manpower: array{
     *         date: string,
     *         total_active: int,
     *         present: array{count: int, percentage: float},
     *         absent: array{count: int, percentage: float},
     *         on_leave: array{count: int, percentage: float, by_type: array<int, array{label: string, count: int}>}
     *     },
     *     trends: array{
     *         year: int,
     *         office: ?string,
     *         monthly_totals: array<int, int>,
     *         by_leave_type: array<string, array<int, int>>,
     *         offices: array<int, array{label: string, value: string}>
     *     }
     * }
     */
    public function toArray(Request $request): array
    {
        $filters = is_array($this->resource['filters'] ?? null) ? $this->resource['filters'] : [];
        $summary = is_array($this->resource['summary'] ?? null) ? $this->resource['summary'] : [];
        $manpower = is_array($this->resource['manpower'] ?? null) ? $this->resource['manpower'] : [];
        $trends = is_array($this->resource['trends'] ?? null) ? $this->resource['trends'] : [];
        $year = (int) ($trends['year'] ?? now()->year);

        return [
            'filters' => [
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
                'year' => $year,
                'office' => $filters['office'] ?? null,
            ],
            'summary' => [
                'total' => (int) ($summary['total'] ?? 0),
                'pending' => (int) ($summary['pending'] ?? 0),
                'approved' => (int) ($summary['approved'] ?? 0),
                'rejected' => (int) ($summary['rejected'] ?? 0),
                'recalled' => (int) ($summary['recalled'] ?? 0),
                'by_employment_status' => $summary['by_employment_status'] ?? [
                    'elective' => 0,
                    'co_terminous' => 0,
                    'regular' => 0,
                    'casual' => 0,
                ],
            ],
            'manpower' => [
                'date' => (string) ($manpower['date'] ?? now()->toDateString()),
                'total_active' => (int) ($manpower['total_active'] ?? 0),
                'present' => [
                    'count' => (int) ($manpower['present_count'] ?? 0),
                    'percentage' => (float) ($manpower['present_percentage'] ?? 0.0),
                ],
                'absent' => [
                    'count' => (int) ($manpower['absent_count'] ?? 0),
                    'percentage' => (float) ($manpower['absent_percentage'] ?? 0.0),
                ],
                'on_leave' => [
                    'count' => (int) ($manpower['on_leave_count'] ?? 0),
                    'percentage' => (float) ($manpower['on_leave_percentage'] ?? 0.0),
                    'by_type' => $manpower['on_leave_breakdown'] ?? [],
                ],
            ],
            'trends' => [
                'year' => $year,
                'office' => $trends['office'] ?? null,
                'monthly_totals' => $trends['monthly_totals'] ?? array_fill(0, 12, 0),
                'by_leave_type' => $trends['by_leave_type'] ?? [],
                'offices' => $trends['offices'] ?? [],
            ],
        ];
    }
}
