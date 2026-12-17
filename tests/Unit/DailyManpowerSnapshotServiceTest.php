<?php

namespace Tests\Unit;

use App\Models\Attendance\AttendanceRawLog;
use App\Models\Attendance\DailyTimeRecord;
use App\Models\Leave\LeaveApplication;
use App\Services\DailyManpowerSnapshotService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DailyManpowerSnapshotServiceTest extends TestCase
{
    private DailyManpowerSnapshotService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new DailyManpowerSnapshotService;
    }

    public function test_normalize_employee_key_strips_leading_zeros_and_handles_empty_values(): void
    {
        $this->assertSame('101', $this->service->normalizeEmployeeKey('00101'));
        $this->assertSame('0', $this->service->normalizeEmployeeKey('000'));
        $this->assertSame('', $this->service->normalizeEmployeeKey('   '));
        $this->assertSame('', $this->service->normalizeEmployeeKey(null));
    }

    public function test_application_covers_date_checks_selected_dates_and_date_ranges(): void
    {
        $selectedApp = (object) [
            'selected_dates' => json_encode(['2026-12-10', '2026-12-15']),
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
        ];
        $this->assertTrue($this->service->applicationCoversDate($selectedApp, '2026-12-15'));
        $this->assertFalse($this->service->applicationCoversDate($selectedApp, '2026-12-14'));

        $rangeApp = (object) [
            'selected_dates' => null,
            'start_date' => '2026-12-14',
            'end_date' => '2026-12-16',
        ];
        $this->assertTrue($this->service->applicationCoversDate($rangeApp, '2026-12-15'));
        $this->assertFalse($this->service->applicationCoversDate($rangeApp, '2026-12-17'));
    }

    public function test_is_present_dtr_record_distinguishes_present_from_leave_and_absent(): void
    {
        $punchedDtr = new DailyTimeRecord([
            'am_arrival' => '08:00:00',
            'status' => DailyTimeRecord::STATUS_ABSENT,
        ]);
        $this->assertTrue($this->service->isPresentDtrRecord($punchedDtr));

        $obDtr = new DailyTimeRecord([
            'status' => DailyTimeRecord::STATUS_OFFICIAL_BUSINESS,
        ]);
        $this->assertTrue($this->service->isPresentDtrRecord($obDtr));

        $leaveDtr = new DailyTimeRecord([
            'status' => DailyTimeRecord::STATUS_ON_LEAVE,
        ]);
        $this->assertFalse($this->service->isPresentDtrRecord($leaveDtr));

        $absentDtr = new DailyTimeRecord([
            'status' => DailyTimeRecord::STATUS_ABSENT,
        ]);
        $this->assertFalse($this->service->isPresentDtrRecord($absentDtr));
    }

    public function test_group_leave_breakdown_groups_sorts_and_falls_back_to_other_leave(): void
    {
        $breakdown = $this->service->groupLeaveBreakdown([
            '101' => 'Vacation Leave',
            '102' => 'Sick Leave',
            '103' => 'Vacation Leave',
            '104' => '',
        ]);

        $this->assertSame([
            ['label' => 'Vacation Leave', 'count' => 2],
            ['label' => 'Other Leave', 'count' => 1],
            ['label' => 'Sick Leave', 'count' => 1],
        ], $breakdown);
    }

    public function test_build_for_date_applies_present_over_leave_precedence_and_excludes_cancelled_leaves(): void
    {
        Config::set('database.default', 'sqlsrv');
        Config::set('database.connections.sqlsrv', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        Config::set('database.connections.bio', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        DB::purge('sqlsrv');
        DB::purge('bio');

        Schema::connection('sqlsrv')->create('tblLeaveTypes', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::connection('sqlsrv')->create('tblLeaveApplications', function (Blueprint $table): void {
            $table->id();
            $table->string('employee_control_no')->nullable();
            $table->unsignedBigInteger('leave_type_id')->nullable();
            $table->string('status');
            $table->string('remarks')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->text('selected_dates')->nullable();
        });
        Schema::connection('bio')->create('tblDailyTimeRecords', function (Blueprint $table): void {
            $table->id();
            $table->string('employee_control_no');
            $table->date('record_date');
            $table->string('status')->nullable();
            $table->string('am_arrival')->nullable();
            $table->string('am_departure')->nullable();
            $table->string('pm_arrival')->nullable();
            $table->string('pm_departure')->nullable();
            $table->timestamps();
        });
        Schema::connection('bio')->create('tblAttendanceLogs', function (Blueprint $table): void {
            $table->id();
            $table->string('employee_control_no')->nullable();
            $table->string('biometric_pin')->nullable();
            $table->dateTime('punch_time');
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();
        });

        DB::connection('sqlsrv')->table('tblLeaveTypes')->insert([
            ['id' => 1, 'name' => 'Vacation Leave'],
            ['id' => 2, 'name' => 'Sick Leave'],
        ]);

        $date = '2026-12-15';
        DB::connection('sqlsrv')->table('tblLeaveApplications')->insert([
            // 00101: On Leave (Vacation Leave) AND punched in -> Present wins
            [
                'id' => 1,
                'employee_control_no' => '00101',
                'leave_type_id' => 1,
                'status' => LeaveApplication::STATUS_APPROVED,
                'remarks' => 'Approved',
                'start_date' => $date,
                'end_date' => $date,
                'selected_dates' => null,
            ],
            // 00102: On Leave (Sick Leave)
            [
                'id' => 2,
                'employee_control_no' => '00102',
                'leave_type_id' => 2,
                'status' => LeaveApplication::STATUS_APPROVED,
                'remarks' => 'Approved',
                'start_date' => $date,
                'end_date' => $date,
                'selected_dates' => null,
            ],
            // 00103: Cancelled via audit log lookup -> excluded
            [
                'id' => 3,
                'employee_control_no' => '00103',
                'leave_type_id' => 1,
                'status' => LeaveApplication::STATUS_APPROVED,
                'remarks' => 'Approved',
                'start_date' => $date,
                'end_date' => $date,
                'selected_dates' => null,
            ],
            // 00104: Cancelled via remarks prefix -> excluded
            [
                'id' => 4,
                'employee_control_no' => '00104',
                'leave_type_id' => 1,
                'status' => LeaveApplication::STATUS_APPROVED,
                'remarks' => 'Cancelled by employee',
                'start_date' => $date,
                'end_date' => $date,
                'selected_dates' => null,
            ],
        ]);

        DailyTimeRecord::query()->create([
            'employee_control_no' => '00101',
            'record_date' => $date,
            'status' => DailyTimeRecord::STATUS_PRESENT,
            'am_arrival' => '08:00:00',
        ]);
        DailyTimeRecord::query()->create([
            'employee_control_no' => '00105',
            'record_date' => $date,
            'status' => DailyTimeRecord::STATUS_ON_LEAVE,
        ]);
        AttendanceRawLog::query()->create([
            'employee_control_no' => '00106',
            'biometric_pin' => '106',
            'punch_time' => $date.' 07:55:00',
            'voided_at' => null,
        ]);

        $snapshot = $this->service->buildForDate(10, [3 => true], $date);

        $this->assertSame($date, $snapshot['date']);
        $this->assertSame(10, $snapshot['total_active']);
        $this->assertSame(2, $snapshot['present_count']); // 00101, 00106
        $this->assertSame(1, $snapshot['on_leave_count']); // 00102 (Sick); 00105 DTR-only ON_LEAVE is ignored
        $this->assertSame(7, $snapshot['absent_count']);
        $this->assertSame([
            ['label' => 'Sick Leave', 'count' => 1],
        ], $snapshot['on_leave_breakdown']);
    }
}
