<?php

namespace Tests\Feature;

use App\Models\Attendance\DailyTimeRecord;
use App\Models\Department;
use App\Models\DepartmentAdmin;
use App\Models\EmployeeDepartmentAssignment;
use App\Models\HRAccount;
use App\Models\HrisEmployee;
use App\Models\HrisOffice;
use App\Models\Leave\LeaveApplication;
use App\Models\Leave\LeaveType;
use App\Models\WorkScheduleSetting;
use App\Services\Attendance\DtrCalculationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DtrLeaveAutoSyncTest extends TestCase
{
    private Department $department;

    private DepartmentAdmin $deptAdmin;

    private LeaveType $vacationLeave;

    private DtrCalculationService $dtrService;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        HrisOffice::flushCache();
        HrisEmployee::flushCache();

        Config::set('database.default', 'sqlsrv');
        Config::set('database.connections.hr', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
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

        DB::purge('hr');
        DB::purge('sqlsrv');
        DB::purge('bio');

        $this->createSchemas();
        $this->seedFixtures();

        $this->dtrService = app(DtrCalculationService::class);
    }

    public function test_pending_leave_does_not_mark_absent_dtr_as_on_leave(): void
    {
        DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-12-01',
            'day_of_week' => 'Tuesday',
            'rendered_hours' => 0.00,
            'status' => DailyTimeRecord::STATUS_ABSENT,
            'is_adjusted' => false,
        ]);

        LeaveApplication::query()->create([
            'employee_control_no' => '022936',
            'employee_name' => 'BASADRE, BELLY JOE B.',
            'leave_type_id' => $this->vacationLeave->id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-01',
            'total_days' => 1.0,
            'status' => 'PENDING_HR',
            'pay_mode' => 'WP',
            'selected_dates' => ['2026-12-01'],
        ]);

        $records = $this->dtrService->calculateForEmployeeRange('022936', '2026-12-01', '2026-12-01');

        $row = $records->first();
        $this->assertNotNull($row);
        $this->assertSame(DailyTimeRecord::STATUS_ABSENT, $row->status);
        $this->assertNull($row->leave_application_id);
        $this->assertNull($row->leave_type_code);
    }

    public function test_existing_absent_dtr_automatically_updates_to_on_leave_when_leave_is_approved(): void
    {
        $absentDtr = DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-12-02',
            'day_of_week' => 'Wednesday',
            'rendered_hours' => 0.00,
            'status' => DailyTimeRecord::STATUS_ABSENT,
            'is_adjusted' => false,
        ]);

        $leave = LeaveApplication::query()->create([
            'employee_control_no' => '022936',
            'employee_name' => 'BASADRE, BELLY JOE B.',
            'leave_type_id' => $this->vacationLeave->id,
            'start_date' => '2026-12-02',
            'end_date' => '2026-12-02',
            'total_days' => 1.0,
            'status' => 'APPROVED',
            'pay_mode' => 'WP',
            'selected_dates' => ['2026-12-02'],
        ]);

        // forceRecalculate is false (default UI load behavior): stale check must trigger auto-recalculation
        $records = $this->dtrService->calculateForEmployeeRange('022936', '2026-12-02', '2026-12-02');

        $row = $records->first();
        $this->assertNotNull($row);
        $this->assertSame(DailyTimeRecord::STATUS_ON_LEAVE, $row->status);
        $this->assertSame('VL', $row->leave_type_code);
        $this->assertSame($leave->id, (int) $row->leave_application_id);
        $this->assertSame(8.0, (float) $row->rendered_hours);

        $absentDtr->refresh();
        $this->assertSame(DailyTimeRecord::STATUS_ON_LEAVE, $absentDtr->status);
    }

    public function test_non_contiguous_selected_dates_only_mark_selected_days_on_leave(): void
    {
        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $dateStr) {
            DailyTimeRecord::query()->create([
                'employee_control_no' => '022936',
                'department_id' => $this->department->id,
                'record_date' => $dateStr,
                'rendered_hours' => 0.00,
                'status' => DailyTimeRecord::STATUS_ABSENT,
                'is_adjusted' => false,
            ]);
        }

        $leave = LeaveApplication::query()->create([
            'employee_control_no' => '022936',
            'employee_name' => 'BASADRE, BELLY JOE B.',
            'leave_type_id' => $this->vacationLeave->id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-03',
            'total_days' => 2.0,
            'status' => 'APPROVED',
            'pay_mode' => 'WP',
            'selected_dates' => ['2026-12-01', '2026-12-03'],
        ]);

        $records = $this->dtrService->calculateForEmployeeRange('022936', '2026-12-01', '2026-12-03')
            ->keyBy(static fn (DailyTimeRecord $r): string => substr((string) $r->record_date, 0, 10));

        $this->assertSame(DailyTimeRecord::STATUS_ON_LEAVE, $records['2026-12-01']->status);
        $this->assertSame($leave->id, (int) $records['2026-12-01']->leave_application_id);

        $this->assertSame(DailyTimeRecord::STATUS_ABSENT, $records['2026-12-02']->status);
        $this->assertNull($records['2026-12-02']->leave_application_id);

        $this->assertSame(DailyTimeRecord::STATUS_ON_LEAVE, $records['2026-12-03']->status);
        $this->assertSame($leave->id, (int) $records['2026-12-03']->leave_application_id);
    }

    public function test_half_day_approved_leave_updates_existing_dtr_to_half_day_leave_status(): void
    {
        DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-12-04',
            'am_arrival' => null,
            'am_departure' => null,
            'pm_arrival' => '13:00:00',
            'pm_departure' => '17:00:00',
            'undertime_minutes' => 240,
            'rendered_hours' => 4.00,
            'status' => DailyTimeRecord::STATUS_PRESENT,
            'is_adjusted' => false,
        ]);

        $leave = LeaveApplication::query()->create([
            'employee_control_no' => '022936',
            'employee_name' => 'BASADRE, BELLY JOE B.',
            'leave_type_id' => $this->vacationLeave->id,
            'start_date' => '2026-12-04',
            'end_date' => '2026-12-04',
            'total_days' => 0.5,
            'status' => 'APPROVED',
            'pay_mode' => 'WP',
            'selected_dates' => ['2026-12-04'],
            'selected_date_coverage' => ['2026-12-04' => 'half'],
            'selected_date_half_day_portion' => ['2026-12-04' => 'morning'],
        ]);

        $records = $this->dtrService->calculateForEmployeeRange('022936', '2026-12-04', '2026-12-04');

        $row = $records->first();
        $this->assertNotNull($row);
        $this->assertSame(DailyTimeRecord::STATUS_ON_LEAVE_AM, $row->status);
        $this->assertSame('VL', $row->leave_type_code);
        $this->assertSame($leave->id, (int) $row->leave_application_id);
        $this->assertSame(0, (int) $row->undertime_minutes);
    }

    public function test_recalled_leave_reverts_existing_on_leave_dtr_back_to_absent(): void
    {
        $leave = LeaveApplication::query()->create([
            'employee_control_no' => '022936',
            'employee_name' => 'BASADRE, BELLY JOE B.',
            'leave_type_id' => $this->vacationLeave->id,
            'start_date' => '2026-12-02',
            'end_date' => '2026-12-02',
            'total_days' => 1.0,
            'status' => 'APPROVED',
            'pay_mode' => 'WP',
            'selected_dates' => ['2026-12-02'],
        ]);

        DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-12-02',
            'day_of_week' => 'Wednesday',
            'rendered_hours' => 8.00,
            'status' => DailyTimeRecord::STATUS_ON_LEAVE,
            'leave_type_code' => 'VL',
            'leave_application_id' => $leave->id,
            'is_adjusted' => false,
        ]);

        // Leave gets recalled / cancelled
        $leave->update(['status' => 'RECALLED']);

        $records = $this->dtrService->calculateForEmployeeRange('022936', '2026-12-02', '2026-12-02');

        $row = $records->first();
        $this->assertNotNull($row);
        $this->assertSame(DailyTimeRecord::STATUS_ABSENT, $row->status);
        $this->assertNull($row->leave_application_id);
        $this->assertNull($row->leave_type_code);
        $this->assertSame(0.0, (float) $row->rendered_hours);
    }

    public function test_sync_dates_for_employee_immediately_updates_existing_absent_rows_in_database(): void
    {
        $dtr = DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-12-03',
            'day_of_week' => 'Thursday',
            'rendered_hours' => 0.00,
            'status' => DailyTimeRecord::STATUS_ABSENT,
            'is_adjusted' => false,
        ]);

        $leave = LeaveApplication::query()->create([
            'employee_control_no' => '022936',
            'employee_name' => 'BASADRE, BELLY JOE B.',
            'leave_type_id' => $this->vacationLeave->id,
            'start_date' => '2026-12-03',
            'end_date' => '2026-12-03',
            'total_days' => 1.0,
            'status' => 'APPROVED',
            'pay_mode' => 'WP',
            'selected_dates' => ['2026-12-03'],
        ]);

        $dates = $this->dtrService->extractDatesFromLeaveApplication($leave);
        $this->dtrService->syncDatesForEmployee('022936', $dates);

        $dtr->refresh();
        $this->assertSame(DailyTimeRecord::STATUS_ON_LEAVE, $dtr->status);
        $this->assertSame('VL', $dtr->leave_type_code);
        $this->assertSame($leave->id, (int) $dtr->leave_application_id);
        $this->assertSame(8.0, (float) $dtr->rendered_hours);
    }

    public function test_whole_day_remark_overrides_store_standard_present_status_and_preserve_remarks(): void
    {
        Sanctum::actingAs($this->deptAdmin);

        // Whole-day O.B. override
        $this->postJson('/api/attendance/dtr/override', [
            'employee_control_no' => '022936',
            'date' => '2026-12-01',
            'remark' => 'O.B.',
            'adjusted_slots' => [
                'am_arrival' => 'O.B.',
                'am_departure' => 'O.B.',
                'pm_arrival' => 'O.B.',
                'pm_departure' => 'O.B.',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('dtr.status', DailyTimeRecord::STATUS_PRESENT)
            ->assertJsonPath('dtr.adjustment_remarks', 'O.B.')
            ->assertJsonPath('dtr.rendered_hours', '8.00');

        // Whole-day W.S override
        $this->postJson('/api/attendance/dtr/override', [
            'employee_control_no' => '022936',
            'date' => '2026-12-02',
            'remark' => 'W.S',
            'adjusted_slots' => [
                'am_arrival' => 'W.S',
                'am_departure' => 'W.S',
                'pm_arrival' => 'W.S',
                'pm_departure' => 'W.S',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('dtr.status', DailyTimeRecord::STATUS_PRESENT)
            ->assertJsonPath('dtr.adjustment_remarks', 'W.S')
            ->assertJsonPath('dtr.rendered_hours', '8.00');

        // Mixed AM O.F. + PM TEST remark
        $this->postJson('/api/attendance/dtr/override', [
            'employee_control_no' => '022936',
            'date' => '2026-12-03',
            'remark' => 'TEST',
            'adjusted_slots' => [
                'am_arrival' => 'O.F.',
                'am_departure' => 'O.F.',
                'pm_arrival' => 'TEST',
                'pm_departure' => 'TEST',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('dtr.status', DailyTimeRecord::STATUS_PRESENT)
            ->assertJsonPath('dtr.adjustment_remarks', 'O.F. / TEST')
            ->assertJsonPath('dtr.rendered_hours', '8.00');

        // Explicit RESTDAY or ABSENT remark still stores REST_DAY / ABSENT with 0 hours
        $this->postJson('/api/attendance/dtr/override', [
            'employee_control_no' => '022936',
            'date' => '2026-12-04',
            'remark' => 'RESTDAY',
            'adjusted_slots' => [
                'am_arrival' => 'RESTDAY',
                'am_departure' => 'RESTDAY',
                'pm_arrival' => 'RESTDAY',
                'pm_departure' => 'RESTDAY',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('dtr.status', DailyTimeRecord::STATUS_REST_DAY)
            ->assertJsonPath('dtr.adjustment_remarks', 'RESTDAY')
            ->assertJsonPath('dtr.rendered_hours', '0.00');

        $this->postJson('/api/attendance/dtr/override', [
            'employee_control_no' => '022936',
            'date' => '2026-12-05',
            'remark' => 'ABSENT',
            'adjusted_slots' => [
                'am_arrival' => 'ABSENT',
                'am_departure' => 'ABSENT',
                'pm_arrival' => 'ABSENT',
                'pm_departure' => 'ABSENT',
            ],
        ])
            ->assertOk()
            ->assertJsonPath('dtr.status', DailyTimeRecord::STATUS_ABSENT)
            ->assertJsonPath('dtr.adjustment_remarks', 'ABSENT')
            ->assertJsonPath('dtr.rendered_hours', '0.00');
    }

    private function createSchemas(): void
    {
        Schema::connection('hr')->create('yOffice', function (Blueprint $table): void {
            $table->string('Codes', 20)->primary();
            $table->string('Descriptions', 255);
            $table->string('Abbr', 255)->nullable();
            $table->string('Active', 10)->default('1');
        });

        Schema::connection('hr')->create('xService', function (Blueprint $table): void {
            $table->string('ControlNo', 64);
            $table->string('Charges', 200)->nullable();
            $table->date('FromDate')->nullable();
            $table->date('ToDate')->nullable();
            $table->integer('Grades')->nullable();
        });

        Schema::connection('sqlsrv')->create('tblDepartments', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name', 255);
            $table->unsignedInteger('main_department_id')->nullable();
            $table->boolean('is_inactive')->default(false);
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblHRAccounts', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('full_name', 150);
            $table->string('position', 150)->nullable();
            $table->string('username', 100)->unique();
            $table->string('password');
            $table->boolean('must_change_password')->default(false);
            $table->unsignedInteger('active_personal_access_token_id')->nullable();
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblDepartmentAdmins', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('department_id');
            $table->string('full_name', 150);
            $table->string('username', 100)->unique();
            $table->string('password');
            $table->boolean('must_change_password')->default(false);
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblEmployeeDepartmentAssignments', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('employee_control_no', 64);
            $table->unsignedInteger('department_id');
            $table->unsignedInteger('assigned_by_department_admin_id')->nullable();
            $table->timestamp('assigned_at')->nullable();
            $table->string('surname', 100)->nullable();
            $table->string('firstname', 100)->nullable();
            $table->string('middlename', 100)->nullable();
            $table->string('department', 50)->nullable();
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblWorkScheduleSettings', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('setting_key', 64)->unique();
            $table->string('work_start_time', 10);
            $table->string('work_end_time', 10);
            $table->string('break_start_time', 10)->nullable();
            $table->string('break_end_time', 10)->nullable();
            $table->decimal('working_hours_per_day', 5, 2);
            $table->decimal('whole_day_leave_deduction', 6, 3);
            $table->decimal('half_day_leave_deduction', 6, 3);
            $table->text('notes')->nullable();
            $table->unsignedInteger('updated_by_hr_account_id')->nullable();
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblEmployeeWorkScheduleOverrides', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('employee_control_no', 64);
            $table->string('employee_name', 150)->nullable();
            $table->string('office', 150)->nullable();
            $table->string('designation', 150)->nullable();
            $table->string('status', 50)->nullable();
            $table->string('work_start_time', 10);
            $table->string('work_end_time', 10);
            $table->string('break_start_time', 10)->nullable();
            $table->string('break_end_time', 10)->nullable();
            $table->decimal('working_hours_per_day', 5, 2);
            $table->decimal('whole_day_leave_deduction', 6, 3);
            $table->decimal('half_day_leave_deduction', 6, 3);
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('updated_by_hr_account_id')->nullable();
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblLeaveTypes', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name', 150);
            $table->string('code', 30)->nullable();
            $table->boolean('requires_balance')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblLeaveApplications', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('employee_control_no', 64);
            $table->string('employee_name', 150)->nullable();
            $table->unsignedInteger('leave_type_id');
            $table->date('start_date');
            $table->date('end_date');
            $table->decimal('total_days', 5, 2)->default(1);
            $table->string('status', 30)->default('PENDING');
            $table->string('pay_mode', 10)->default('WP');
            $table->boolean('is_monetization')->default(false);
            $table->json('monetization_leave_credits')->nullable();
            $table->decimal('deductible_days', 5, 2)->default(0);
            $table->decimal('without_pay_days', 5, 2)->default(0);
            $table->decimal('cto_deducted_hours', 6, 2)->nullable();
            $table->string('commutation', 30)->nullable();
            $table->json('selected_dates')->nullable();
            $table->json('selected_date_pay_status')->nullable();
            $table->json('selected_date_coverage')->nullable();
            $table->json('selected_date_half_day_portion')->nullable();
            $table->json('selected_date_deduction')->nullable();
            $table->json('selected_date_without_pay')->nullable();
            $table->text('details_of_leave')->nullable();
            $table->timestamps();
        });

        Schema::connection('bio')->create('tblAttendanceLogs', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('device_serial_number', 50)->nullable();
            $table->string('biometric_pin', 64);
            $table->string('employee_control_no', 64)->nullable();
            $table->dateTime('punch_time');
            $table->smallInteger('punch_state')->default(0);
            $table->smallInteger('verify_type')->default(15);
            $table->string('sync_source', 20)->default('ADMS');
            $table->string('raw_payload', 255)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by_hr_account_id')->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->timestamps();
        });

        Schema::connection('bio')->create('tblDailyTimeRecords', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('employee_control_no', 64);
            $table->unsignedBigInteger('department_id')->nullable();
            $table->date('record_date');
            $table->string('day_of_week', 15)->nullable();
            $table->string('am_arrival', 20)->nullable();
            $table->string('am_departure', 20)->nullable();
            $table->string('pm_arrival', 20)->nullable();
            $table->string('pm_departure', 20)->nullable();
            $table->string('ot_arrival', 20)->nullable();
            $table->string('ot_departure', 20)->nullable();
            $table->integer('late_minutes')->default(0);
            $table->integer('undertime_minutes')->default(0);
            $table->integer('overtime_minutes')->default(0);
            $table->decimal('rendered_hours', 5, 2)->default(0.00);
            $table->string('status', 30)->default('PRESENT');
            $table->string('leave_type_code', 20)->nullable();
            $table->unsignedBigInteger('leave_application_id')->nullable();
            $table->boolean('is_adjusted')->default(false);
            $table->string('adjustment_reason', 50)->nullable();
            $table->text('adjustment_remarks')->nullable();
            $table->unsignedBigInteger('adjusted_by_admin_id')->nullable();
            $table->string('adjusted_slots', 150)->nullable();
            $table->string('workload_undertaken', 500)->nullable();
            $table->string('workload_quantity', 100)->nullable();
            $table->timestamps();

            $table->unique(['employee_control_no', 'record_date'], 'UQ_tblDailyTimeRecords_control_no_date');
        });

        Schema::connection('bio')->create('tblHolidays', function (Blueprint $table): void {
            $table->increments('id');
            $table->date('holiday_date');
            $table->string('name', 150);
            $table->string('type', 30)->default('REGULAR');
            $table->boolean('is_recurring')->default(false);
            $table->boolean('is_active')->default(true);
            $table->text('description')->nullable();
            $table->timestamps();
        });
    }

    private function seedFixtures(): void
    {
        DB::connection('hr')->table('yOffice')->insert([
            'Codes' => '002',
            'Descriptions' => 'City Information and Communications Technology Management Office',
            'Abbr' => 'CICTMO',
            'Active' => '1',
        ]);

        $this->department = Department::query()->create([
            'name' => 'City Information and Communications Technology Management Office',
            'is_inactive' => false,
        ]);

        WorkScheduleSetting::query()->create([
            'setting_key' => WorkScheduleSetting::GLOBAL_SETTING_KEY,
            'work_start_time' => '08:00',
            'work_end_time' => '17:00',
            'break_start_time' => '12:00',
            'break_end_time' => '13:00',
            'working_hours_per_day' => 8.0,
            'whole_day_leave_deduction' => 1.0,
            'half_day_leave_deduction' => 0.5,
        ]);

        $this->vacationLeave = LeaveType::query()->create([
            'name' => 'Vacation Leave',
            'code' => 'VL',
            'requires_balance' => true,
            'is_active' => true,
        ]);

        HRAccount::query()->create([
            'full_name' => 'HR Officer',
            'position' => 'HR Officer',
            'username' => 'hr_officer',
            'password' => 'secret',
            'must_change_password' => false,
        ]);

        $this->deptAdmin = DepartmentAdmin::query()->create([
            'department_id' => $this->department->id,
            'full_name' => 'CICTMO Admin',
            'username' => 'cictmo_admin',
            'password' => 'secret',
            'must_change_password' => false,
        ]);

        EmployeeDepartmentAssignment::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
        ]);

        $hrisRows = [
            [
                'control_no' => '022936',
                'surname' => 'BASADRE',
                'firstname' => 'BELLY JOE',
                'middlename' => 'B.',
                'designation' => 'COMPUTER OPERATOR',
                'office' => $this->department->name,
                'officeAcronym' => 'CICTMO',
                'status' => 'CONTRACTUAL',
            ],
        ];

        $version = (string) Cache::get('hris_employees.cache_version', 'v4');
        Cache::put("hris_employees.v5.{$version}.all.all", $hrisRows, now()->addMinutes(5));

        foreach ([['022936'], ['22936'], ['022936', '22936']] as $keys) {
            $lookupValues = collect($keys)
                ->map(static fn (string $value): string => trim($value))
                ->unique()
                ->sort()
                ->values()
                ->all();
            Cache::put(
                "hris_employees.v5.{$version}.directory_lookup.".md5(implode('|', $lookupValues)).'.active',
                $hrisRows,
                now()->addMinutes(5)
            );
            Cache::put(
                "hris_employees.v5.{$version}.directory_lookup.".md5(implode('|', $lookupValues)).'.all',
                $hrisRows,
                now()->addMinutes(5)
            );
        }
    }
}
