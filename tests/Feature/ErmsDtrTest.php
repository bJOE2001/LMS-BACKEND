<?php

namespace Tests\Feature;

use App\Models\Attendance\AttendanceRawLog;
use App\Models\Attendance\DailyTimeRecord;
use App\Models\Department;
use App\Models\DepartmentAdmin;
use App\Models\EmployeeDepartmentAssignment;
use App\Models\HrisEmployee;
use App\Models\HrisOffice;
use App\Models\WorkScheduleSetting;
use App\Services\WorkScheduleService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ErmsDtrTest extends TestCase
{
    private const ERMS_API_KEY = 'test-erms-secret-key';

    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        HrisOffice::flushCache();
        HrisEmployee::flushCache();
        app(WorkScheduleService::class)->clearScheduleCache();

        Config::set('erms.keys', [self::ERMS_API_KEY]);
        Config::set('erms.trusted_origins', []);
        Config::set('erms.allowed_ips', []);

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

    public function test_erms_dtr_requires_valid_erms_key_or_trusted_origin(): void
    {
        $this->getJson('/api/erms/dtr/022936?year=2026&month=11')
            ->assertStatus(403)
            ->assertJsonPath('code', 'ERMS_UNAUTHORIZED');

        $this->withHeaders([
            'X-ERMS-KEY' => 'wrong-key',
        ])->getJson('/api/erms/dtr/022936?year=2026&month=11')
            ->assertStatus(403)
            ->assertJsonPath('code', 'ERMS_UNAUTHORIZED');
    }

    public function test_erms_dtr_rejects_non_pulled_employee(): void
    {
        $this->withHeaders([
            'X-ERMS-KEY' => self::ERMS_API_KEY,
        ])->getJson('/api/erms/dtr/00789?year=2026&month=11')
            ->assertStatus(403)
            ->assertJsonPath('can_access_leave_modules', false);
    }

    public function test_erms_dtr_returns_404_for_missing_employee(): void
    {
        $this->withHeaders([
            'X-ERMS-KEY' => self::ERMS_API_KEY,
        ])->getJson('/api/erms/dtr/999999?year=2026&month=11')
            ->assertStatus(404);
    }

    public function test_erms_dtr_returns_slim_monthly_dtr_for_pulled_employee_including_unpadded_control_no(): void
    {
        // Normal on-time punches
        DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-11-02',
            'day_of_week' => 'Monday',
            'am_arrival' => '07:44:27',
            'am_departure' => '12:05:00',
            'pm_arrival' => '12:55:00',
            'pm_departure' => '17:01:00',
            'late_minutes' => 0,
            'undertime_minutes' => 0,
            'overtime_minutes' => 0,
            'rendered_hours' => 8.00,
            'status' => DailyTimeRecord::STATUS_PRESENT,
            'is_adjusted' => false,
        ]);

        // 08:00:59 AM is still on time per CSC Form 48 minute-level rule; 13:10:00 PM is late
        DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-11-03',
            'day_of_week' => 'Tuesday',
            'am_arrival' => '08:00:59',
            'am_departure' => '12:00:00',
            'pm_arrival' => '13:10:00',
            'pm_departure' => '17:00:00',
            'late_minutes' => 10,
            'undertime_minutes' => 0,
            'overtime_minutes' => 0,
            'rendered_hours' => 7.83,
            'status' => DailyTimeRecord::STATUS_PRESENT,
            'is_adjusted' => false,
        ]);

        // Late on both AM and PM
        DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-11-04',
            'day_of_week' => 'Wednesday',
            'am_arrival' => '08:05:00',
            'am_departure' => '12:00:00',
            'pm_arrival' => '13:10:00',
            'pm_departure' => '17:00:00',
            'late_minutes' => 15,
            'undertime_minutes' => 0,
            'overtime_minutes' => 0,
            'rendered_hours' => 7.75,
            'status' => DailyTimeRecord::STATUS_PRESENT,
            'is_adjusted' => false,
        ]);

        // Adjusted Official Business waives tardiness and preserves adjusted_slots & remarks
        DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-11-05',
            'day_of_week' => 'Thursday',
            'am_arrival' => '08:30:00',
            'am_departure' => '12:00:00',
            'pm_arrival' => '13:15:00',
            'pm_departure' => '17:00:00',
            'late_minutes' => 0,
            'undertime_minutes' => 0,
            'overtime_minutes' => 0,
            'rendered_hours' => 8.00,
            'status' => DailyTimeRecord::STATUS_OFFICIAL_BUSINESS,
            'is_adjusted' => true,
            'adjustment_reason' => 'OFFICIAL_BUSINESS',
            'adjustment_remarks' => 'O.B. Seminar',
            'adjusted_slots' => ['am_arrival' => 'O.B.', 'pm_arrival' => 'O.B.'],
        ]);

        // Request using unpadded variant "22936"
        $response = $this->withHeaders([
            'X-ERMS-KEY' => self::ERMS_API_KEY,
        ])->getJson('/api/erms/dtr/22936?year=2026&month=11');

        $response->assertOk()
            ->assertJsonPath('employee_control_no', '022936')
            ->assertJsonPath('is_contractual', true)
            ->assertJsonPath('period.year', 2026)
            ->assertJsonPath('period.month', 11)
            ->assertJsonPath('period.month_name', 'November')
            ->assertJsonPath('period.days_in_month', 30)
            ->assertJsonPath('schedule.work_start_time', '08:00:00')
            ->assertJsonPath('schedule.break_end_time', '13:00:00')
            ->assertJsonMissingPath('department_heads')
            ->assertJsonMissingPath('devices')
            ->assertJsonMissingPath('pending_delete_requests');

        $records = collect($response->json('records'))->keyBy('record_date');

        $this->assertFalse($records['2026-11-02']['am_late']);
        $this->assertFalse($records['2026-11-02']['pm_late']);

        $this->assertFalse($records['2026-11-03']['am_late']);
        $this->assertTrue($records['2026-11-03']['pm_late']);

        $this->assertTrue($records['2026-11-04']['am_late']);
        $this->assertTrue($records['2026-11-04']['pm_late']);

        $this->assertFalse($records['2026-11-05']['am_late']);
        $this->assertFalse($records['2026-11-05']['pm_late']);
        $this->assertSame('O.B. Seminar', $records['2026-11-05']['adjustment_remarks']);
        $this->assertSame(['am_arrival' => 'O.B.', 'pm_arrival' => 'O.B.'], $records['2026-11-05']['adjusted_slots']);
    }

    public function test_erms_dtr_allows_active_department_admin_employee_without_assignment(): void
    {
        AttendanceRawLog::query()->create([
            'device_serial_number' => 'DEV-01',
            'biometric_pin' => '00999',
            'employee_control_no' => '00999',
            'punch_time' => '2026-11-02 07:55:00',
            'punch_state' => 0,
            'verify_type' => 15,
            'sync_source' => 'ADMS',
        ]);

        $response = $this->withHeaders([
            'X-ERMS-KEY' => self::ERMS_API_KEY,
        ])->getJson('/api/erms/dtr/00999?year=2026&month=11');

        $response->assertOk()
            ->assertJsonPath('employee_control_no', '00999')
            ->assertJsonPath('is_contractual', false);

        $records = collect($response->json('records'))->keyBy('record_date');
        $this->assertSame('07:55:00', $records['2026-11-02']['am_arrival']);
        $this->assertFalse($records['2026-11-02']['am_late']);
    }

    public function test_erms_accomplishment_requires_erms_key_pulled_access_and_contractual_or_honorarium_status(): void
    {
        $payload = [
            'employee_control_no' => '022936',
            'entries' => [
                ['date' => '2026-11-02', 'workload' => 'Monitoring CCTV'],
            ],
        ];

        // Missing key
        $this->postJson('/api/erms/dtr/accomplishment', $payload)
            ->assertStatus(403)
            ->assertJsonPath('code', 'ERMS_UNAUTHORIZED');

        // Non-existent employee
        $this->withHeaders(['X-ERMS-KEY' => self::ERMS_API_KEY])
            ->postJson('/api/erms/dtr/accomplishment', [
                'employee_control_no' => '999999',
                'entries' => [
                    ['date' => '2026-11-02', 'workload' => 'Monitoring CCTV'],
                ],
            ])
            ->assertStatus(404);

        // Unpulled employee
        $this->withHeaders(['X-ERMS-KEY' => self::ERMS_API_KEY])
            ->postJson('/api/erms/dtr/accomplishment', [
                'employee_control_no' => '00789',
                'entries' => [
                    ['date' => '2026-11-02', 'workload' => 'Monitoring CCTV'],
                ],
            ])
            ->assertStatus(403)
            ->assertJsonPath('can_access_leave_modules', false);

        // Pulled REGULAR employee is rejected
        $this->withHeaders(['X-ERMS-KEY' => self::ERMS_API_KEY])
            ->postJson('/api/erms/dtr/accomplishment', [
                'employee_control_no' => '00999',
                'entries' => [
                    ['date' => '2026-11-02', 'workload' => 'Admin work'],
                ],
            ])
            ->assertStatus(403);
    }

    public function test_erms_accomplishment_saves_and_clears_workload_for_contractual_and_honorarium_without_touching_quantity_or_punches(): void
    {
        DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-11-02',
            'day_of_week' => 'Monday',
            'am_arrival' => '07:50:00',
            'am_departure' => '12:00:00',
            'pm_arrival' => '12:50:00',
            'pm_departure' => '17:00:00',
            'rendered_hours' => 8.00,
            'status' => DailyTimeRecord::STATUS_PRESENT,
            'workload_undertaken' => 'Old task',
            'workload_quantity' => '8 hrs',
        ]);

        DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-11-03',
            'day_of_week' => 'Tuesday',
            'am_arrival' => '07:55:00',
            'am_departure' => '12:00:00',
            'pm_arrival' => '12:55:00',
            'pm_departure' => '17:00:00',
            'rendered_hours' => 8.00,
            'status' => DailyTimeRecord::STATUS_PRESENT,
            'workload_undertaken' => 'To be cleared',
        ]);

        // Contractual employee updates day 2 and clears day 3
        $this->withHeaders(['X-ERMS-KEY' => self::ERMS_API_KEY])
            ->postJson('/api/erms/dtr/accomplishment', [
                'employee_control_no' => '22936',
                'entries' => [
                    ['date' => '2026-11-02', 'workload' => 'Security patrol & logbook'],
                    ['date' => '2026-11-03', 'workload' => '   '],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Workload saved successfully.');

        $day2 = DailyTimeRecord::query()
            ->where('employee_control_no', '022936')
            ->where('record_date', '2026-11-02')
            ->firstOrFail();
        $this->assertSame('Security patrol & logbook', $day2->workload_undertaken);
        $this->assertSame('8 hrs', $day2->workload_quantity);
        $this->assertSame('07:50:00', $day2->am_arrival);

        $day3 = DailyTimeRecord::query()
            ->where('employee_control_no', '022936')
            ->where('record_date', '2026-11-03')
            ->firstOrFail();
        $this->assertNull($day3->workload_undertaken);

        // Reflected on GET /api/erms/dtr/{controlNo}
        $getResponse = $this->withHeaders(['X-ERMS-KEY' => self::ERMS_API_KEY])
            ->getJson('/api/erms/dtr/022936?year=2026&month=11')
            ->assertOk();
        $records = collect($getResponse->json('records'))->keyBy('record_date');
        $this->assertSame('Security patrol & logbook', $records['2026-11-02']['workload_undertaken']);
        $this->assertNull($records['2026-11-03']['workload_undertaken']);

        // Honorarium employee is also allowed
        $this->withHeaders(['X-ERMS-KEY' => self::ERMS_API_KEY])
            ->postJson('/api/erms/dtr/accomplishment', [
                'employee_control_no' => '00888',
                'entries' => [
                    ['date' => '2026-11-02', 'workload' => 'Honorarium field duty'],
                ],
            ])
            ->assertOk();

        $honRecord = DailyTimeRecord::query()
            ->where('employee_control_no', '00888')
            ->where('record_date', '2026-11-02')
            ->firstOrFail();
        $this->assertSame('Honorarium field duty', $honRecord->workload_undertaken);
    }

    public function test_erms_dtr_supports_cross_month_start_and_end_date_range_with_45_day_cap(): void
    {
        DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-11-26',
            'day_of_week' => 'Thursday',
            'am_arrival' => '07:50:00',
            'am_departure' => '12:00:00',
            'pm_arrival' => '12:55:00',
            'pm_departure' => '17:00:00',
            'rendered_hours' => 8.00,
            'status' => DailyTimeRecord::STATUS_PRESENT,
            'workload_undertaken' => 'Nov cutoff task',
        ]);

        DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-12-03',
            'day_of_week' => 'Thursday',
            'am_arrival' => '07:55:00',
            'am_departure' => '12:00:00',
            'pm_arrival' => '12:50:00',
            'pm_departure' => '17:00:00',
            'rendered_hours' => 8.00,
            'status' => DailyTimeRecord::STATUS_PRESENT,
            'workload_undertaken' => 'Dec cutoff task',
        ]);

        $response = $this->withHeaders(['X-ERMS-KEY' => self::ERMS_API_KEY])
            ->getJson('/api/erms/dtr/022936?start_date=2026-11-26&end_date=2026-12-10');

        $response->assertOk()
            ->assertJsonPath('period.start_date', '2026-11-26')
            ->assertJsonPath('period.end_date', '2026-12-10');

        $records = collect($response->json('records'))->keyBy('record_date');
        $this->assertTrue($records->has('2026-11-26'));
        $this->assertTrue($records->has('2026-12-03'));
        $this->assertSame('Nov cutoff task', $records['2026-11-26']['workload_undertaken']);
        $this->assertSame('Dec cutoff task', $records['2026-12-03']['workload_undertaken']);

        // Reject range exceeding 45 days
        $this->withHeaders(['X-ERMS-KEY' => self::ERMS_API_KEY])
            ->getJson('/api/erms/dtr/022936?start_date=2026-10-01&end_date=2026-12-10')
            ->assertStatus(422);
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

        Schema::connection('sqlsrv')->create('tblDepartmentAdmins', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('department_id');
            $table->string('employee_control_no', 64)->nullable();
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
            $table->string('adjusted_slots', 255)->nullable();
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

        EmployeeDepartmentAssignment::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'assigned_at' => now(),
            'surname' => 'BASADRE',
            'firstname' => 'BELLY JOE',
            'middlename' => 'B.',
        ]);

        EmployeeDepartmentAssignment::query()->create([
            'employee_control_no' => '00888',
            'department_id' => $this->department->id,
            'assigned_at' => now(),
            'surname' => 'HONOR',
            'firstname' => 'ANA',
            'middlename' => 'L.',
        ]);

        DepartmentAdmin::query()->create([
            'department_id' => $this->department->id,
            'employee_control_no' => '00999',
            'full_name' => 'Dept Admin User',
            'username' => 'dept_admin_00999',
            'password' => 'secret',
            'must_change_password' => false,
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
            [
                'control_no' => '00789',
                'surname' => 'UNPULLED',
                'firstname' => 'PEDRO',
                'middlename' => 'S.',
                'designation' => 'CLERK I',
                'office' => $this->department->name,
                'officeAcronym' => 'CICTMO',
                'status' => 'REGULAR',
            ],
            [
                'control_no' => '00999',
                'surname' => 'ADMIN',
                'firstname' => 'MARIA',
                'middlename' => 'C.',
                'designation' => 'ADMINISTRATIVE OFFICER',
                'office' => $this->department->name,
                'officeAcronym' => 'CICTMO',
                'status' => 'REGULAR',
            ],
            [
                'control_no' => '00888',
                'surname' => 'HONOR',
                'firstname' => 'ANA',
                'middlename' => 'L.',
                'designation' => 'INSTRUCTOR',
                'office' => $this->department->name,
                'officeAcronym' => 'CICTMO',
                'status' => 'HONORARIUM',
            ],
        ];

        $version = (string) Cache::get('hris_employees.cache_version', 'v4');
        Cache::put("hris_employees.v5.{$version}.all.all", $hrisRows, now()->addMinutes(5));
        Cache::put("hris_employees.v5.{$version}.all.active", $hrisRows, now()->addMinutes(5));

        foreach ($hrisRows as $row) {
            $raw = $row['control_no'];
            $unpadded = ltrim($raw, '0');
            $padded = str_pad($unpadded, max(6, strlen($raw)), '0', STR_PAD_LEFT);
            $variantOrders = [
                [$raw, $unpadded, $padded],
                [$unpadded, $raw, $padded],
                [$padded, $unpadded, $raw],
            ];

            foreach ($variantOrders as $order) {
                $lookupValues = collect($order)
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();
                $hash = md5(implode('|', $lookupValues));

                Cache::put("hris_employees.v5.{$version}.directory_lookup.{$hash}.active", [$row], now()->addMinutes(5));
                Cache::put("hris_employees.v5.{$version}.directory_lookup.{$hash}.all", [$row], now()->addMinutes(5));
            }
        }

        $missingHash = md5(implode('|', ['999999']));
        Cache::put("hris_employees.v5.{$version}.directory_lookup.{$missingHash}.active", [], now()->addMinutes(5));
        Cache::put("hris_employees.v5.{$version}.directory_lookup.{$missingHash}.inactive", [], now()->addMinutes(5));
        Cache::put("hris_employees.v5.{$version}.directory_lookup.{$missingHash}.all", [], now()->addMinutes(5));
    }
}
