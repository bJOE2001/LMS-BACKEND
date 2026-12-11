<?php

namespace Tests\Feature\Attendance;

use App\Models\Attendance\DailyTimeRecord;
use App\Models\Attendance\DtrTransmittal;
use App\Models\Department;
use App\Models\DepartmentAdmin;
use App\Models\DepartmentHead;
use App\Models\EmployeeDepartmentAssignment;
use App\Models\HRAccount;
use App\Models\HrisEmployee;
use App\Models\HrisOffice;
use App\Models\WorkScheduleSetting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DtrTransmittalGenerateTest extends TestCase
{
    private Department $department;

    private DepartmentAdmin $deptAdmin;

    private HRAccount $hrAccount;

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
    }

    public function test_generate_groups_regular_contractual_and_honorarium_with_accurate_metrics_and_charge_refs(): void
    {
        Sanctum::actingAs($this->deptAdmin, ['*']);

        $res = $this->postJson('/api/admin/dtr-transmittal/generate', [
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-05',
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('department.name', 'Office of the City Information and Communications Technology Management Officer')
            ->assertJsonPath('signatories.prepared_by.name', 'JESTY G. ADOLFO')
            ->assertJsonPath('signatories.noted_by.name', 'JOSEPH NELSON N. BRIONES')
            ->assertJsonCount(3, 'available_statuses')
            ->assertJsonCount(3, 'groups');

        $this->assertSame(
            ['REGULAR', 'CONTRACTUAL', 'HONORARIUM'],
            collect($res->json('available_statuses'))->pluck('value')->all()
        );

        $groups = collect($res->json('groups'));

        // 1. Regular (Permanent): 1 full leave + 1 half-day leave = 1.5 leaves, 2 late times totaling 10 mins
        $permanent = $groups->firstWhere('employment_status', 'REGULAR');
        $this->assertNotNull($permanent);
        $this->assertSame('regular', $permanent['layout']);
        $this->assertSame(1.5, (float) $permanent['employees'][0]['leave_days']);
        $this->assertSame(10, (int) $permanent['employees'][0]['late_minutes']);
        $this->assertSame(2, (int) $permanent['employees'][0]['late_times']);

        // 2. Contractual (Job Order) grouped by Charge with BIO_DB RC/AC attached
        $jo = $groups->firstWhere('employment_status', 'CONTRACTUAL');
        $this->assertNotNull($jo);
        $this->assertSame('job_order', $jo['layout']);
        $this->assertSame('PROG - CMO-SECURITY PROGRAM', $jo['charge_name']);
        $this->assertSame('1101-01', $jo['rc_code']);
        $this->assertSame('5-02-12-030', $jo['ac_code']);
        // 2026-11-02 PRESENT (1) + 2026-11-03 HALF_DAY (0.5) + 2026-11-04 OFFICIAL_BUSINESS (1) + 2026-11-05 HOLIDAY (0) = 2.5
        $this->assertSame(2.5, (float) $jo['employees'][0]['days_worked']);
        $this->assertSame(7, (int) $jo['employees'][0]['late_minutes']);

        // 3. Honorarium separated into its own group (not mixed with CONTRACTUAL even on same charge)
        $honorarium = $groups->firstWhere('employment_status', 'HONORARIUM');
        $this->assertNotNull($honorarium);
        $this->assertSame('job_order', $honorarium['layout']);
        $this->assertSame('', $honorarium['program_label']);
        // 2026-11-02 PRESENT (1) + 2026-11-03 PASS_SLIP (1) + 2026-11-04 ABSENT (0) + 2026-11-05 REST_DAY (0) = 2.0
        $this->assertSame(2.0, (float) $honorarium['employees'][0]['days_worked']);
    }

    public function test_generate_is_forbidden_for_hr_account(): void
    {
        Sanctum::actingAs($this->hrAccount, ['*']);

        $this->postJson('/api/admin/dtr-transmittal/generate', [
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-05',
        ])->assertStatus(403);
    }

    private function createSchemas(): void
    {
        Schema::connection('sqlsrv')->create('tblDepartments', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name', 255);
            $table->boolean('is_inactive')->default(false);
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblDepartmentAdmins', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedBigInteger('department_id')->nullable();
            $table->boolean('is_default_account')->default(false);
            $table->string('employee_control_no', 50)->nullable();
            $table->string('full_name', 255)->nullable();
            $table->string('username', 100)->unique();
            $table->string('password');
            $table->boolean('must_change_password')->default(false);
            $table->unsignedBigInteger('active_personal_access_token_id')->nullable();
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblDepartmentHeads', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('control_no', 64)->nullable();
            $table->string('surname', 100)->nullable();
            $table->string('firstname', 100)->nullable();
            $table->string('middlename', 100)->nullable();
            $table->string('full_name', 255)->nullable();
            $table->string('designation', 255)->nullable();
            $table->string('office', 255)->nullable();
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblEmployeeDepartmentAssignments', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('employee_control_no', 64)->unique();
            $table->unsignedBigInteger('department_id');
            $table->unsignedBigInteger('assigned_by_hr_account_id')->nullable();
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblEmployeeWorkScheduleOverrides', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('employee_control_no', 64);
            $table->string('work_start_time', 20)->nullable();
            $table->string('work_end_time', 20)->nullable();
            $table->string('break_start_time', 20)->nullable();
            $table->string('break_end_time', 20)->nullable();
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblWorkScheduleSettings', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('setting_key', 100)->unique();
            $table->string('work_start_time', 20);
            $table->string('work_end_time', 20);
            $table->string('break_start_time', 20)->nullable();
            $table->string('break_end_time', 20)->nullable();
            $table->decimal('working_hours_per_day', 5, 2)->default(8.0);
            $table->decimal('whole_day_leave_deduction', 5, 2)->default(1.0);
            $table->decimal('half_day_leave_deduction', 5, 2)->default(0.5);
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblHRAccounts', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('full_name', 255);
            $table->string('position', 255)->nullable();
            $table->string('username', 100)->unique();
            $table->string('password');
            $table->boolean('must_change_password')->default(false);
            $table->unsignedBigInteger('active_personal_access_token_id')->nullable();
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblLeaveTypes', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name', 100);
            $table->string('code', 20)->nullable();
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblLeaveApplications', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('employee_control_no', 64);
            $table->unsignedBigInteger('leave_type_id')->nullable();
            $table->date('start_date');
            $table->date('end_date');
            $table->decimal('total_days', 5, 2)->default(1);
            $table->string('status', 30)->default('PENDING');
            $table->json('selected_dates')->nullable();
            $table->json('selected_date_coverage')->nullable();
            $table->json('selected_date_half_day_portion')->nullable();
            $table->timestamps();
        });

        Schema::connection('hr')->create('yOffice', function (Blueprint $table): void {
            $table->string('Codes', 50);
            $table->string('Descriptions', 255);
            $table->string('Abbr', 50)->nullable();
            $table->string('Active', 10)->default('1');
        });

        Schema::connection('hr')->create('xService', function (Blueprint $table): void {
            $table->string('ControlNo', 64);
            $table->dateTime('FromDate')->nullable();
            $table->dateTime('ToDate')->nullable();
            $table->string('Charges', 255)->nullable();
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
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();
        });

        Schema::connection('bio')->create('tblHolidays', function (Blueprint $table): void {
            $table->increments('id');
            $table->date('holiday_date');
            $table->string('name', 150);
            $table->string('type', 30)->default('REGULAR');
            $table->boolean('is_recurring')->default(false);
            $table->boolean('is_active')->default(true);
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

            $table->unique(['employee_control_no', 'record_date']);
        });

        Schema::connection('bio')->create('tblDtrTransmittal', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('charge_name', 255);
            $table->string('program_label', 255)->nullable();
            $table->string('rc_code', 100)->nullable();
            $table->string('ac_code', 100)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by_admin_id')->nullable();
            $table->unsignedBigInteger('updated_by_admin_id')->nullable();
            $table->timestamps();

            $table->unique(['department_id', 'charge_name']);
        });
    }

    private function seedFixtures(): void
    {
        DB::connection('hr')->table('yOffice')->insert([
            'Codes' => '001',
            'Descriptions' => 'Office of the City Information and Communications Technology Management Officer',
            'Abbr' => 'CICTMO',
            'Active' => '1',
        ]);

        $this->department = Department::query()->create([
            'name' => 'Office of the City Information and Communications Technology Management Officer',
            'is_inactive' => false,
        ]);

        DepartmentHead::query()->create([
            'department_id' => $this->department->id,
            'surname' => 'BRIONES',
            'firstname' => 'JOSEPH NELSON',
            'middlename' => 'N.',
            'designation' => 'CICTMO HEAD',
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

        $this->deptAdmin = DepartmentAdmin::query()->create([
            'department_id' => $this->department->id,
            'full_name' => 'Jesty G. Adolfo',
            'username' => 'cictmo_admin',
            'password' => 'secret',
            'must_change_password' => false,
        ]);

        $this->hrAccount = HRAccount::query()->create([
            'full_name' => 'HR Officer',
            'position' => 'HRMO III',
            'username' => 'hr_officer',
            'password' => 'secret',
            'must_change_password' => false,
        ]);

        foreach (['022101', '022102', '022103'] as $cNo) {
            EmployeeDepartmentAssignment::query()->create([
                'employee_control_no' => $cNo,
                'department_id' => $this->department->id,
            ]);
        }

        DB::connection('hr')->table('xService')->insert([
            [
                'ControlNo' => '022102',
                'FromDate' => '2026-01-01 00:00:00',
                'ToDate' => '2026-12-31 00:00:00',
                'Charges' => 'PROG - CMO-SECURITY PROGRAM',
            ],
            [
                'ControlNo' => '022103',
                'FromDate' => '2026-01-01 00:00:00',
                'ToDate' => '2026-12-31 00:00:00',
                'Charges' => 'HMO - CMO - SECURITY PROGRAM',
            ],
        ]);

        DtrTransmittal::query()->create([
            'department_id' => $this->department->id,
            'charge_name' => 'PROG - CMO-SECURITY PROGRAM',
            'program_label' => 'Job Order - Program Based (LBP -ATM)',
            'rc_code' => '1101-01',
            'ac_code' => '5-02-12-030',
        ]);

        $leaveTypeId = DB::connection('sqlsrv')->table('tblLeaveTypes')->insertGetId([
            'name' => 'Vacation Leave',
            'code' => 'VL',
        ]);

        $fullLeaveId = DB::connection('sqlsrv')->table('tblLeaveApplications')->insertGetId([
            'employee_control_no' => '022101',
            'leave_type_id' => $leaveTypeId,
            'start_date' => '2026-11-03',
            'end_date' => '2026-11-03',
            'total_days' => 1.0,
            'status' => 'APPROVED',
            'selected_dates' => json_encode(['2026-11-03']),
            'selected_date_coverage' => json_encode(['2026-11-03' => 'whole']),
        ]);

        $halfLeaveId = DB::connection('sqlsrv')->table('tblLeaveApplications')->insertGetId([
            'employee_control_no' => '022101',
            'leave_type_id' => $leaveTypeId,
            'start_date' => '2026-11-04',
            'end_date' => '2026-11-04',
            'total_days' => 0.5,
            'status' => 'APPROVED',
            'selected_dates' => json_encode(['2026-11-04']),
            'selected_date_coverage' => json_encode(['2026-11-04' => 'half']),
            'selected_date_half_day_portion' => json_encode(['2026-11-04' => 'morning']),
        ]);

        // Pre-populated daily time records for 2026-11-02 .. 2026-11-05
        $dtrRows = [
            // 022101 (REGULAR)
            ['employee_control_no' => '022101', 'record_date' => '2026-11-02', 'status' => DailyTimeRecord::STATUS_PRESENT, 'late_minutes' => 4],
            ['employee_control_no' => '022101', 'record_date' => '2026-11-03', 'status' => DailyTimeRecord::STATUS_ON_LEAVE, 'leave_type_code' => 'VL', 'leave_application_id' => $fullLeaveId, 'late_minutes' => 0],
            ['employee_control_no' => '022101', 'record_date' => '2026-11-04', 'status' => DailyTimeRecord::STATUS_ON_LEAVE_AM, 'leave_type_code' => 'VL', 'leave_application_id' => $halfLeaveId, 'late_minutes' => 6],
            ['employee_control_no' => '022101', 'record_date' => '2026-11-05', 'status' => DailyTimeRecord::STATUS_PRESENT, 'late_minutes' => 0],
            // 022102 (CONTRACTUAL)
            ['employee_control_no' => '022102', 'record_date' => '2026-11-02', 'status' => DailyTimeRecord::STATUS_PRESENT, 'late_minutes' => 7],
            ['employee_control_no' => '022102', 'record_date' => '2026-11-03', 'status' => DailyTimeRecord::STATUS_HALF_DAY, 'late_minutes' => 0],
            ['employee_control_no' => '022102', 'record_date' => '2026-11-04', 'status' => DailyTimeRecord::STATUS_OFFICIAL_BUSINESS, 'late_minutes' => 0],
            ['employee_control_no' => '022102', 'record_date' => '2026-11-05', 'status' => DailyTimeRecord::STATUS_HOLIDAY, 'late_minutes' => 0],
            // 022103 (HONORARIUM)
            ['employee_control_no' => '022103', 'record_date' => '2026-11-02', 'status' => DailyTimeRecord::STATUS_PRESENT, 'late_minutes' => 0],
            ['employee_control_no' => '022103', 'record_date' => '2026-11-03', 'status' => DailyTimeRecord::STATUS_PASS_SLIP, 'late_minutes' => 0],
            ['employee_control_no' => '022103', 'record_date' => '2026-11-04', 'status' => DailyTimeRecord::STATUS_ABSENT, 'late_minutes' => 0],
            ['employee_control_no' => '022103', 'record_date' => '2026-11-05', 'status' => DailyTimeRecord::STATUS_REST_DAY, 'late_minutes' => 0],
        ];

        foreach ($dtrRows as $row) {
            DailyTimeRecord::query()->create(array_merge([
                'department_id' => $this->department->id,
                'rendered_hours' => 8.0,
            ], $row));
        }

        $hrisRows = [
            [
                'control_no' => '022101',
                'surname' => 'SARIN',
                'firstname' => 'JOHNSON',
                'middlename' => '',
                'designation' => 'ITO I',
                'office' => $this->department->name,
                'officeAcronym' => 'CICTMO',
                'status' => 'REGULAR',
            ],
            [
                'control_no' => '022102',
                'surname' => 'BASADRE',
                'firstname' => 'BELLY JOE',
                'middlename' => 'B.',
                'designation' => 'SECURITY AIDE (JOB ORDER)',
                'office' => $this->department->name,
                'officeAcronym' => 'CICTMO',
                'status' => 'CONTRACTUAL',
            ],
            [
                'control_no' => '022103',
                'surname' => 'AGUELO',
                'firstname' => 'ROMEL',
                'middlename' => 'D.',
                'designation' => 'ADMIN ASST. II (HONORARIUM)',
                'office' => $this->department->name,
                'officeAcronym' => 'CICTMO',
                'status' => 'HONORARIUM',
            ],
        ];

        $version = (string) Cache::get('hris_employees.cache_version', 'v4');
        $lookupValues = collect(['022101', '022102', '022103', '22101', '22102', '22103'])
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
