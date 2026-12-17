<?php

namespace Tests\Feature\Attendance;

use App\Models\Attendance\DailyTimeRecord;
use App\Models\Attendance\DtrDeleteRequest;
use App\Models\Attendance\DtrPrintLog;
use App\Models\Department;
use App\Models\DepartmentAdmin;
use App\Models\HRAccount;
use App\Models\HrisEmployee;
use App\Models\HrisOffice;
use App\Models\HRModulePermission;
use App\Models\WorkScheduleSetting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DtrPrintLockTest extends TestCase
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

    public function test_log_print_locks_existing_overridden_slots_in_range_and_leaves_empty_and_out_of_range_unlocked(): void
    {
        $inRange = DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-11-10',
            'day_of_week' => 'Tuesday',
            'am_arrival' => '08:00:00',
            'am_departure' => null,
            'pm_arrival' => null,
            'pm_departure' => null,
            'rendered_hours' => 4.00,
            'status' => DailyTimeRecord::STATUS_PRESENT,
            'is_adjusted' => true,
            'adjustment_reason' => 'MANUAL_OVERRIDE',
            'adjustment_remarks' => 'O.F.',
            'adjusted_slots' => ['am_arrival' => 'O.F.', 'am_departure' => 'O.F.'],
        ]);

        $outOfRange = DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-11-20',
            'day_of_week' => 'Friday',
            'am_arrival' => '08:05:00',
            'rendered_hours' => 4.00,
            'status' => DailyTimeRecord::STATUS_PRESENT,
            'is_adjusted' => true,
            'adjustment_reason' => 'MANUAL_OVERRIDE',
            'adjusted_slots' => ['am_arrival' => 'TIME'],
        ]);

        Sanctum::actingAs($this->deptAdmin);

        $this->postJson('/api/attendance/dtr/log-print', [
            'control_nos' => ['022936'],
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-15',
            'print_mode' => 'single',
        ])->assertOk()
            ->assertJsonPath('logs_count', 1)
            ->assertJsonPath('locked_slot_count', 2);

        $printLog = DtrPrintLog::query()->first();
        $this->assertNotNull($printLog);
        $this->assertSame('022936', $printLog->employee_control_no);
        $this->assertSame('single', $printLog->print_mode);
        $this->assertSame(2, $printLog->locked_slot_count);
        $this->assertSame((int) $this->deptAdmin->id, $printLog->printed_by_admin_id);

        $inRange->refresh();
        $outOfRange->refresh();

        $this->assertSame(['am_arrival', 'am_departure'], $inRange->printed_locked_slots);
        $this->assertNotNull($inRange->last_printed_at);
        $this->assertNull($outOfRange->printed_locked_slots);
        $this->assertNull($outOfRange->last_printed_at);
    }

    public function test_override_rejects_editing_clearing_or_changing_remark_on_printed_locked_slot(): void
    {
        DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-11-10',
            'day_of_week' => 'Tuesday',
            'am_arrival' => '08:00:00',
            'am_departure' => null,
            'rendered_hours' => 4.00,
            'status' => DailyTimeRecord::STATUS_PRESENT,
            'is_adjusted' => true,
            'adjustment_reason' => 'MANUAL_OVERRIDE',
            'adjusted_slots' => ['am_arrival' => 'TIME', 'am_departure' => 'O.F.'],
            'printed_locked_slots' => ['am_arrival', 'am_departure'],
            'last_printed_at' => '2026-11-15 17:00:00',
        ]);

        Sanctum::actingAs($this->deptAdmin);

        // Editing time on printed-locked slot is blocked
        $this->postJson('/api/attendance/dtr/override', [
            'employee_control_no' => '022936',
            'date' => '2026-11-10',
            'am_arrival' => '08:30 AM',
            'adjusted_slots' => ['am_arrival' => 'TIME', 'am_departure' => 'O.F.'],
        ])->assertStatus(422)
            ->assertJsonPath(
                'message',
                'Overridden entry for AM In is locked because this DTR has already been printed. Please submit a DTR Delete Request instead.'
            );

        // Clearing printed-locked time slot is blocked
        $this->postJson('/api/attendance/dtr/override', [
            'employee_control_no' => '022936',
            'date' => '2026-11-10',
            'am_arrival' => null,
            'adjusted_slots' => ['am_departure' => 'O.F.'],
        ])->assertStatus(422);

        // Changing remark on printed-locked remark slot is blocked
        $this->postJson('/api/attendance/dtr/override', [
            'employee_control_no' => '022936',
            'date' => '2026-11-10',
            'am_arrival' => '8:00 AM',
            'adjusted_slots' => ['am_arrival' => 'TIME', 'am_departure' => 'O.B.'],
        ])->assertStatus(422)
            ->assertJsonPath(
                'message',
                'Overridden entry for AM Out is locked because this DTR has already been printed. Please submit a DTR Delete Request instead.'
            );
    }

    public function test_empty_slot_on_printed_date_remains_editable_until_reprinted(): void
    {
        $dtr = DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-11-10',
            'day_of_week' => 'Tuesday',
            'am_arrival' => '08:00:00',
            'rendered_hours' => 4.00,
            'status' => DailyTimeRecord::STATUS_PRESENT,
            'is_adjusted' => true,
            'adjustment_reason' => 'MANUAL_OVERRIDE',
            'adjusted_slots' => ['am_arrival' => 'TIME'],
            'printed_locked_slots' => ['am_arrival'],
            'last_printed_at' => '2026-11-15 17:00:00',
        ]);

        Sanctum::actingAs($this->deptAdmin);

        // Fill empty PM In slot on the same printed date (omitting locked slot metadata is also preserved)
        $this->postJson('/api/attendance/dtr/override', [
            'employee_control_no' => '022936',
            'date' => '2026-11-10',
            'am_arrival' => '8:00 AM',
            'pm_arrival' => '1:00 PM',
            'adjusted_slots' => ['pm_arrival' => 'TIME'],
        ])->assertOk();

        $dtr->refresh();
        $this->assertSame('08:00:00', $dtr->am_arrival);
        $this->assertSame('13:00:00', $dtr->pm_arrival);
        $this->assertSame(['am_arrival'], $dtr->printed_locked_slots);
        $this->assertSame(['pm_arrival' => 'TIME', 'am_arrival' => 'TIME'], $dtr->adjusted_slots);

        // Newly filled PM In can still be re-edited before re-printing
        $this->postJson('/api/attendance/dtr/override', [
            'employee_control_no' => '022936',
            'date' => '2026-11-10',
            'am_arrival' => '8:00 AM',
            'pm_arrival' => '1:15 PM',
            'adjusted_slots' => ['am_arrival' => 'TIME', 'pm_arrival' => 'TIME'],
        ])->assertOk();

        $dtr->refresh();
        $this->assertSame('13:15:00', $dtr->pm_arrival);

        // Re-printing locks PM In as well
        $this->postJson('/api/attendance/dtr/log-print', [
            'control_nos' => ['022936'],
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-15',
        ])->assertOk();

        $dtr->refresh();
        $this->assertSame(['am_arrival', 'pm_arrival'], $dtr->printed_locked_slots);

        $this->postJson('/api/attendance/dtr/override', [
            'employee_control_no' => '022936',
            'date' => '2026-11-10',
            'am_arrival' => '8:00 AM',
            'pm_arrival' => '1:30 PM',
            'adjusted_slots' => ['am_arrival' => 'TIME', 'pm_arrival' => 'TIME'],
        ])->assertStatus(422);
    }

    public function test_adjust_endpoint_rejects_modifying_printed_locked_slot(): void
    {
        $dtr = DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-11-10',
            'day_of_week' => 'Tuesday',
            'am_arrival' => '08:00:00',
            'status' => DailyTimeRecord::STATUS_PRESENT,
            'is_adjusted' => true,
            'adjustment_reason' => 'MANUAL_OVERRIDE',
            'adjusted_slots' => ['am_arrival' => 'TIME'],
            'printed_locked_slots' => ['am_arrival'],
        ]);

        Sanctum::actingAs($this->deptAdmin);

        $this->postJson("/api/attendance/dtr/{$dtr->id}/adjust", [
            'am_arrival' => '08:10',
        ])->assertStatus(422)
            ->assertJsonPath(
                'message',
                'Overridden entry for AM In is locked because this DTR has already been printed. Please submit a DTR Delete Request instead.'
            );
    }

    public function test_delete_request_approve_unlocks_slot_and_restore_restores_lock_state(): void
    {
        $dtr = DailyTimeRecord::query()->create([
            'employee_control_no' => '022936',
            'department_id' => $this->department->id,
            'record_date' => '2026-11-11',
            'day_of_week' => 'Wednesday',
            'am_arrival' => '08:00:00',
            'am_departure' => '12:00:00',
            'status' => DailyTimeRecord::STATUS_PRESENT,
            'is_adjusted' => true,
            'adjustment_reason' => 'MANUAL_OVERRIDE',
            'adjusted_slots' => ['am_arrival' => 'TIME', 'am_departure' => 'TIME'],
            'printed_locked_slots' => ['am_arrival', 'am_departure'],
            'last_printed_at' => '2026-11-15 17:00:00',
        ]);

        Sanctum::actingAs($this->deptAdmin);

        $createRes = $this->postJson('/api/attendance/dtr/delete-requests', [
            'employee_control_no' => '022936',
            'date' => '2026-11-11',
            'period' => 'single',
            'slots' => ['am_arrival'],
            'reason' => 'Wrong printed override',
        ])->assertStatus(201);

        $deleteRequestId = (int) $createRes->json('delete_request.id');
        $deleteRequest = DtrDeleteRequest::query()->findOrFail($deleteRequestId);
        $this->assertTrue((bool) ($deleteRequest->previous_snapshot['am_arrival']['was_printed_locked'] ?? false));

        // HR approves -> clears slot AND unlocks am_arrival while keeping am_departure locked
        Sanctum::actingAs($this->hrAccount);

        $this->postJson("/api/attendance/dtr/delete-requests/{$deleteRequestId}/approve", [
            'hr_remarks' => 'Approved for correction.',
        ])->assertOk();

        $dtr->refresh();
        $this->assertNull($dtr->am_arrival);
        $this->assertSame(['am_departure'], $dtr->printed_locked_slots);

        // HR restores -> restores slot value AND restores printed lock state
        $this->postJson("/api/attendance/dtr/delete-requests/{$deleteRequestId}/restore", [
            'hr_remarks' => 'Restored printed override.',
        ])->assertOk();

        $dtr->refresh();
        $this->assertSame('08:00:00', $dtr->am_arrival);
        $this->assertContains('am_arrival', $dtr->printed_locked_slots);
        $this->assertContains('am_departure', $dtr->printed_locked_slots);

        // Approve again, then Dept Admin re-enters a fresh override which stays editable until next print
        $pendingSecond = DtrDeleteRequest::query()->create([
            'daily_time_record_id' => $dtr->id,
            'employee_control_no' => '022936',
            'employee_name' => 'BELLY JOE B. BASADRE',
            'department_id' => $this->department->id,
            'record_date' => '2026-11-11',
            'period' => 'single',
            'slots' => ['am_arrival'],
            'previous_snapshot' => [
                'am_arrival' => ['time' => '08:00:00', 'remark' => null, 'source' => 'override', 'was_printed_locked' => true],
            ],
            'reason' => 'Re-edit after restore',
            'status' => DtrDeleteRequest::STATUS_PENDING,
            'requested_by_admin_id' => $this->deptAdmin->id,
        ]);

        $this->postJson("/api/attendance/dtr/delete-requests/{$pendingSecond->id}/approve")
            ->assertOk();

        Sanctum::actingAs($this->deptAdmin);
        $this->postJson('/api/attendance/dtr/override', [
            'employee_control_no' => '022936',
            'date' => '2026-11-11',
            'am_arrival' => '7:55 AM',
            'am_departure' => '12:00 PM',
            'adjusted_slots' => ['am_arrival' => 'TIME', 'am_departure' => 'TIME'],
        ])->assertOk();

        $dtr->refresh();
        $this->assertSame('07:55:00', $dtr->am_arrival);
        $this->assertSame(['am_departure'], $dtr->printed_locked_slots);
    }

    public function test_hr_is_forbidden_from_dtr_bulk_print_and_log_print(): void
    {
        Sanctum::actingAs($this->hrAccount);

        $this->postJson('/api/attendance/dtr/bulk-print', [
            'control_nos' => ['022936'],
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-15',
        ])->assertStatus(403);

        $this->postJson('/api/attendance/dtr/log-print', [
            'control_nos' => ['022936'],
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-15',
        ])->assertStatus(403);
    }

    private function createSchemas(): void
    {
        Schema::connection('hr')->create('yOffice', function (Blueprint $table): void {
            $table->string('Codes', 20)->primary();
            $table->string('Descriptions', 255);
            $table->string('Abbr', 50)->nullable();
            $table->string('Active', 5)->default('1');
        });

        Schema::connection('sqlsrv')->create('tblDepartments', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name', 255);
            $table->unsignedInteger('main_department_id')->nullable();
            $table->boolean('is_inactive')->default(false);
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblDepartmentHeads', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('department_id')->nullable();
            $table->string('control_no', 64)->nullable();
            $table->string('full_name', 150)->nullable();
            $table->string('designation', 150)->nullable();
            $table->timestamps();
        });

        Schema::connection('sqlsrv')->create('tblEmployeeDepartmentAssignments', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('employee_control_no', 64);
            $table->unsignedInteger('department_id');
            $table->unsignedInteger('assigned_by_department_admin_id')->nullable();
            $table->timestamp('assigned_at')->nullable();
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

        Schema::connection('sqlsrv')->create('tblHRModulePermissions', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('hr_account_id');
            $table->string('module_key', 100);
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

        Schema::connection('bio')->create('tblBiometricDevices', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('device_name', 100);
            $table->string('serial_number', 50)->unique();
            $table->string('communication_mode', 20)->default('ADMS');
            $table->boolean('is_active')->default(true);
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
            $table->text('printed_locked_slots')->nullable();
            $table->timestamp('last_printed_at')->nullable();
            $table->timestamps();

            $table->unique(['employee_control_no', 'record_date'], 'UQ_tblDailyTimeRecords_control_no_date');
        });

        Schema::connection('bio')->create('tblDtrDeleteRequests', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedBigInteger('daily_time_record_id')->nullable();
            $table->string('employee_control_no', 50);
            $table->string('employee_name', 255)->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('office_name', 255)->nullable();
            $table->date('record_date');
            $table->string('period', 20);
            $table->text('slots');
            $table->text('previous_snapshot');
            $table->string('reason', 500);
            $table->string('status', 20)->default('pending');
            $table->unsignedBigInteger('requested_by_admin_id')->nullable();
            $table->string('requested_by_name', 255)->nullable();
            $table->unsignedBigInteger('reviewed_by_hr_id')->nullable();
            $table->string('reviewed_by_name', 255)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('hr_remarks', 500)->nullable();
            $table->timestamps();
        });

        Schema::connection('bio')->create('tblDtrPrintLogs', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('employee_control_no', 50);
            $table->unsignedBigInteger('department_id')->nullable();
            $table->date('start_date');
            $table->date('end_date');
            $table->string('print_mode', 20)->default('single');
            $table->unsignedInteger('locked_slot_count')->default(0);
            $table->unsignedBigInteger('printed_by_admin_id')->nullable();
            $table->string('printed_by_name', 255)->nullable();
            $table->timestamp('printed_at');
            $table->timestamps();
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

        $this->deptAdmin = DepartmentAdmin::query()->create([
            'department_id' => $this->department->id,
            'full_name' => 'CICTMO Admin',
            'username' => 'cictmo_admin',
            'password' => 'secret',
            'must_change_password' => false,
        ]);

        $this->hrAccount = HRAccount::query()->create([
            'full_name' => 'HR Officer',
            'position' => 'HR Officer',
            'username' => 'hr_officer',
            'password' => 'secret',
            'must_change_password' => false,
        ]);

        HRModulePermission::query()->create([
            'hr_account_id' => $this->hrAccount->id,
            'module_key' => 'dtr_delete_requests',
        ]);
        HRModulePermission::query()->create([
            'hr_account_id' => $this->hrAccount->id,
            'module_key' => 'daily_time_records',
        ]);

        $hrisRows = [[
            'control_no' => '022936',
            'surname' => 'BASADRE',
            'firstname' => 'BELLY JOE',
            'middlename' => 'B.',
            'designation' => 'COMPUTER OPERATOR',
            'office' => $this->department->name,
            'officeAcronym' => 'CICTMO',
            'status' => 'CONTRACTUAL',
        ]];

        $version = (string) Cache::get('hris_employees.cache_version', 'v4');
        Cache::put("hris_employees.v5.{$version}.all.all", $hrisRows, now()->addMinutes(5));

        $lookupValues = collect(['022936', '22936'])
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
