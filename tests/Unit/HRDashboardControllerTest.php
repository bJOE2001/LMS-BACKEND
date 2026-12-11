<?php

namespace Tests\Unit;

use App\Http\Controllers\Leave\HRDashboardController;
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

        $this->assertSame(2026, $analytics['trend_year']);
        $this->assertSame([0, 0, 2, 1, 0, 0, 0, 0, 0, 0, 0, 0], $analytics['monthly_leave_trend']);
        $this->assertSame([0, 0, 1, 1, 0, 0, 0, 0, 0, 0, 0, 0], $analytics['leave_type_monthly_trend']['Vacation Leave']);
        $this->assertSame([0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0], $analytics['leave_type_monthly_trend']['Sick Leave']);
        $this->assertSame(
            [0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0],
            $analytics['leave_type_monthly_trend_by_office']['City Human Resource Management Office']['Vacation Leave']
        );
        $this->assertSame(
            [0, 0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0],
            $analytics['leave_type_monthly_trend_by_office']['Budget Office']['Vacation Leave']
        );
        $this->assertSame('Budget Office', $analytics['office_options'][0]['value']);
        $this->assertSame('CHRMO', $analytics['office_options'][1]['label']);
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
