<?php

namespace Tests\Unit;

use App\Http\Controllers\Leave\HRDashboardController;
use App\Http\Resources\HrDashboardResource;
use App\Models\Leave\LeaveApplication;
use Illuminate\Http\Request;
use ReflectionMethod;
use Tests\TestCase;

class HRDashboardControllerTest extends TestCase
{
    public function test_resolve_dashboard_kpi_range_handles_empty_single_and_swapped_dates(): void
    {
        $controller = new HRDashboardController;
        $method = new ReflectionMethod($controller, 'resolveDashboardKpiRange');

        $this->assertSame(
            [null, null, null, null],
            $method->invoke($controller, Request::create('/api/hr/dashboard', 'GET'))
        );

        $this->assertSame(
            ['2026-12-10', '2026-12-10', '2026-12-10 00:00:00', '2026-12-11 00:00:00'],
            $method->invoke($controller, Request::create('/api/hr/dashboard?from=2026-12-10', 'GET'))
        );

        $this->assertSame(
            ['2026-12-01', '2026-12-10', '2026-12-01 00:00:00', '2026-12-11 00:00:00'],
            $method->invoke($controller, Request::create('/api/hr/dashboard?from=2026-12-10&to=2026-12-01', 'GET'))
        );
    }

    public function test_build_dashboard_trend_analytics_aggregates_monthly_leave_types_and_offices(): void
    {
        $controller = new HRDashboardController;
        $method = new ReflectionMethod($controller, 'buildDashboardTrendAnalytics');

        $employeeDirectory = [
            '101' => (object) [
                'office' => 'City Human Resource Management Office',
                'officeAcronym' => 'CHRMO',
            ],
        ];

        $rows = [
            (object) [
                'id' => 1,
                'employee_control_no' => '00101',
                'status' => LeaveApplication::STATUS_APPROVED,
                'created_at' => '2026-03-15 09:00:00',
                'leave_type_name' => 'Vacation Leave',
                'admin_dept_name' => null,
            ],
            (object) [
                'id' => 2,
                'employee_control_no' => '00101',
                'status' => LeaveApplication::STATUS_APPROVED,
                'created_at' => '2026-03-20 10:00:00',
                'leave_type_name' => 'Sick Leave',
                'admin_dept_name' => null,
            ],
            (object) [
                'id' => 3,
                'employee_control_no' => '',
                'status' => LeaveApplication::STATUS_APPROVED,
                'created_at' => '2026-04-02 08:00:00',
                'leave_type_name' => 'Vacation Leave',
                'admin_dept_name' => 'Budget Office',
            ],
            (object) [
                'id' => 4,
                'employee_control_no' => '00101',
                'status' => LeaveApplication::STATUS_PENDING_HR,
                'created_at' => '2026-03-21 10:00:00',
                'leave_type_name' => 'Sick Leave',
                'admin_dept_name' => null,
            ],
            (object) [
                'id' => 5,
                'employee_control_no' => '00101',
                'status' => LeaveApplication::STATUS_APPROVED,
                'created_at' => '2025-12-01 10:00:00',
                'leave_type_name' => 'Sick Leave',
                'admin_dept_name' => null,
            ],
        ];

        $analytics = $method->invoke($controller, $rows, $employeeDirectory, 2026);

        $this->assertSame(2026, $analytics['year']);
        $this->assertNull($analytics['office']);
        $this->assertSame([0, 0, 2, 1, 0, 0, 0, 0, 0, 0, 0, 0], $analytics['monthly_totals']);
        $this->assertSame([0, 0, 1, 1, 0, 0, 0, 0, 0, 0, 0, 0], $analytics['by_leave_type']['Vacation Leave']);
        $this->assertSame([0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0], $analytics['by_leave_type']['Sick Leave']);
        $this->assertSame('Budget Office', $analytics['offices'][0]['value']);
        $this->assertSame('CHRMO', $analytics['offices'][1]['label']);

        // Office-filtered call scopes by_leave_type to the chosen office while preserving org monthly totals and offices
        $filteredAnalytics = $method->invoke($controller, $rows, $employeeDirectory, 2026, 'Budget Office');

        $this->assertSame('Budget Office', $filteredAnalytics['office']);
        $this->assertSame([0, 0, 2, 1, 0, 0, 0, 0, 0, 0, 0, 0], $filteredAnalytics['monthly_totals']);
        $this->assertSame(['Vacation Leave' => [0, 0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0]], $filteredAnalytics['by_leave_type']);
        $this->assertCount(2, $filteredAnalytics['offices']);
    }

    public function test_hr_dashboard_resource_formats_clean_grouped_payload(): void
    {
        $resource = new HrDashboardResource([
            'filters' => [
                'from' => '2026-12-01',
                'to' => '2026-12-15',
                'office' => 'Budget Office',
            ],
            'summary' => [
                'total' => 10,
                'pending' => 2,
                'approved' => 7,
                'rejected' => 1,
                'recalled' => 0,
                'by_employment_status' => [
                    'elective' => 1,
                    'co_terminous' => 2,
                    'regular' => 5,
                    'casual' => 2,
                ],
            ],
            'manpower' => [
                'date' => '2026-12-15',
                'total_active' => 100,
                'present_count' => 80,
                'absent_count' => 15,
                'on_leave_count' => 5,
                'present_percentage' => 80.25,
                'absent_percentage' => 14.25,
                'on_leave_percentage' => 5.5,
                'on_leave_breakdown' => [
                    ['label' => 'Vacation Leave', 'count' => 5],
                ],
            ],
            'trends' => [
                'year' => 2026,
                'office' => 'Budget Office',
                'monthly_totals' => array_fill(0, 12, 1),
                'by_leave_type' => ['Vacation Leave' => array_fill(0, 12, 1)],
                'offices' => [['label' => 'CBO', 'value' => 'Budget Office']],
            ],
        ]);

        $payload = $resource->response()->getData(true);

        $this->assertSame(['from' => '2026-12-01', 'to' => '2026-12-15', 'year' => 2026, 'office' => 'Budget Office'], $payload['filters']);
        $this->assertSame(10, $payload['summary']['total']);
        $this->assertSame(['elective' => 1, 'co_terminous' => 2, 'regular' => 5, 'casual' => 2], $payload['summary']['by_employment_status']);
        $this->assertSame(100, $payload['manpower']['total_active']);
        $this->assertSame(['count' => 80, 'percentage' => 80.25], $payload['manpower']['present']);
        $this->assertSame(['count' => 5, 'percentage' => 5.5, 'by_type' => [['label' => 'Vacation Leave', 'count' => 5]]], $payload['manpower']['on_leave']);
        $this->assertSame('Budget Office', $payload['trends']['office']);
        $this->assertArrayNotHasKey('data', $payload);
        $this->assertArrayNotHasKey('on_leave_today', $payload);
        $this->assertArrayNotHasKey('active_employees', $payload);
        $this->assertArrayNotHasKey('applications', $payload);
    }

    public function test_is_cancelled_application_row_checks_log_lookup_and_remarks(): void
    {
        $controller = new HRDashboardController;
        $method = new ReflectionMethod($controller, 'isCancelledApplicationRow');

        $this->assertTrue($method->invoke($controller, (object) ['id' => 10, 'remarks' => ''], [10 => true]));
        $this->assertTrue($method->invoke($controller, (object) ['id' => 11, 'remarks' => '  Cancelled by employee'], []));
        $this->assertFalse($method->invoke($controller, (object) ['id' => 12, 'remarks' => 'Approved'], []));
    }
}
