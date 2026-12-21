<?php

namespace Tests\Feature;

use App\Models\Attendance\AttendanceRawLog;
use App\Models\Attendance\BiometricDevice;
use App\Models\Attendance\BiometricDeviceCommand;
use App\Models\Attendance\BiometricEnrollment;
use App\Models\Department;
use App\Models\HRAccount;
use App\Models\HrisEmployee;
use App\Models\HrisOffice;
use App\Models\HRModulePermission;
use App\Services\Attendance\BiometricTransferService;
use App\Services\Attendance\LanBioTemplateSyncService;
use App\Services\Attendance\NativeAdmsService;
use App\Services\Attendance\ZkSocketClient;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class BiometricCredentialTransferTest extends TestCase
{
    private Department $chrmoDepartment;

    private Department $cictmoDepartment;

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

    public function test_adms_userinfo_push_captures_encrypted_password_and_card_and_preserves_them_on_blank_updates(): void
    {
        /** @var NativeAdmsService $adms */
        $adms = app(NativeAdmsService::class);

        $pushRequest = Request::create(
            '/iclock/cdata?SN=SN-CHRMO-01&table=OPERLOG',
            'POST',
            [],
            [],
            [],
            [],
            "USER PIN=00123\tName=Juan Dela Cruz\tPri=0\tPasswd=246810\tCard=00123456\tGrp=1"
        );

        $result = $adms->handleDataPush($pushRequest, 'SN-CHRMO-01');
        $this->assertTrue($result['success']);

        $enrollment = BiometricEnrollment::query()->where('employee_control_no', '00123')->firstOrFail();
        $this->assertSame(BiometricEnrollment::STATUS_REGISTERED, $enrollment->status);
        $this->assertNotNull($enrollment->enrolled_at);
        $this->assertSame('246810', $enrollment->device_password);
        $this->assertSame('00123456', $enrollment->card_number);
        $this->assertArrayNotHasKey('device_password', $enrollment->toArray());

        $rawPassword = DB::connection('bio')
            ->table('tblBiometricEnrollments')
            ->where('employee_control_no', '00123')
            ->value('device_password');
        $this->assertNotSame('246810', $rawPassword);
        $this->assertNotEmpty($rawPassword);

        // Blank Passwd / Card=0 push must not wipe existing stored credentials
        $blankPush = Request::create(
            '/iclock/cdata?SN=SN-CHRMO-01&table=OPERLOG',
            'POST',
            [],
            [],
            [],
            [],
            "USER PIN=00123\tName=Juan Dela Cruz\tPri=0\tPasswd=\tCard=0\tGrp=1"
        );
        $adms->handleDataPush($blankPush, 'SN-CHRMO-01');

        $enrollment->refresh();
        $this->assertSame('246810', $enrollment->device_password);
        $this->assertSame('00123456', $enrollment->card_number);

        // Non-empty update replaces stored credentials
        $updatedPush = Request::create(
            '/iclock/cdata?SN=SN-CHRMO-01&table=OPERLOG',
            'POST',
            [],
            [],
            [],
            [],
            "USER PIN=00123\tName=Juan Dela Cruz\tPri=0\tPasswd=998877\tCard=77665544\tGrp=1"
        );
        $adms->handleDataPush($updatedPush, 'SN-CHRMO-01');

        $enrollment->refresh();
        $this->assertSame('998877', $enrollment->device_password);
        $this->assertSame('77665544', $enrollment->card_number);
    }

    public function test_adms_transfer_queues_credentials_and_devicecmd_scrubs_plaintext_password(): void
    {
        BiometricEnrollment::query()->create([
            'employee_control_no' => '00123',
            'employee_name' => 'Juan S. Dela Cruz',
            'device_password' => '13579',
            'card_number' => '88776655',
            'status' => BiometricEnrollment::STATUS_REGISTERED,
            'enrollment_device_sn' => 'SN-CHRMO-01',
            'enrolled_at' => now(),
            'synced_devices' => ['SN-CHRMO-01'],
        ]);

        /** @var BiometricTransferService $transferService */
        $transferService = app(BiometricTransferService::class);
        $result = $transferService->transferOnDepartmentAssignment('00123', $this->cictmoDepartment->id, $this->hrAccount->id);

        $this->assertTrue($result['transferred']);
        $this->assertTrue($result['credentials_transferred']);
        $this->assertFalse($result['requires_local_scan']);

        $command = BiometricDeviceCommand::query()
            ->where('device_serial_number', 'SN-CICTMO-01')
            ->where('command_type', BiometricDeviceCommand::CMD_DATA_USER)
            ->firstOrFail();

        $this->assertStringContainsString("Passwd=13579\t", $command->command_payload);
        $this->assertStringContainsString("Card=88776655\t", $command->command_payload);

        /** @var NativeAdmsService $adms */
        $adms = app(NativeAdmsService::class);
        $ackRequest = Request::create(
            '/iclock/devicecmd?SN=SN-CICTMO-01',
            'POST',
            [],
            [],
            [],
            [],
            "ID={$command->id}&Return=0&CMD=DATA"
        );
        $adms->handleDeviceCmd($ackRequest, 'SN-CICTMO-01');

        $command->refresh();
        $this->assertSame(BiometricDeviceCommand::STATUS_SUCCESS, $command->status);
        $this->assertStringNotContainsString('13579', $command->command_payload);
        $this->assertStringContainsString("Passwd=***\t", $command->command_payload);
        $this->assertStringContainsString("Card=88776655\t", $command->command_payload);
    }

    public function test_build_data_user_command_strips_control_characters_from_credentials(): void
    {
        $payload = BiometricDeviceCommand::buildDataUserCommand(
            '00123',
            'Juan Dela Cruz',
            0,
            "1234\tPri=14\r\n",
            "5566\tGrp=2"
        );

        $this->assertSame(
            "DATA UPDATE USERINFO PIN=00123\tName=Juan Dela Cruz\tPri=0\tPasswd=1234Pri=14\tCard=5566Grp=2\tGrp=1\tTZ=0000000100000000",
            $payload
        );
    }

    public function test_lan_pull_captures_password_and_card_only_users_and_push_forwards_and_preserves_credentials(): void
    {
        $lanDevice = BiometricDevice::query()->create([
            'device_name' => 'LAN Source',
            'serial_number' => 'SN-LAN-01',
            'ip_address' => '10.0.0.10',
            'port' => 4370,
            'communication_mode' => BiometricDevice::MODE_LAN_POLL,
            'department_id' => $this->chrmoDepartment->id,
            'department_name' => $this->chrmoDepartment->name,
            'is_active' => true,
        ]);

        $pullClient = Mockery::mock(ZkSocketClient::class);
        $pullClient->shouldReceive('connect')->once()->andReturn(true);
        $pullClient->shouldReceive('getUsers')->once()->andReturn([
            [
                'uid' => 7,
                'pin' => '00123',
                'name' => 'Juan Dela Cruz',
                'privilege' => 0,
                'password' => '54321',
                'card' => 987654,
            ],
        ]);
        $pullClient->shouldReceive('getFingerprintTemplates')->once()->andReturn([]);

        $service = new LanBioTemplateSyncService;
        $pullResult = $service->pullTemplatesFromDevice($lanDevice, null, $pullClient);

        $this->assertTrue($pullResult['success']);
        $this->assertSame(0, $pullResult['templates_saved']);
        $this->assertSame(1, $pullResult['credentials_saved']);

        $enrollment = BiometricEnrollment::query()->where('employee_control_no', '00123')->firstOrFail();
        $this->assertSame(BiometricEnrollment::STATUS_REGISTERED, $enrollment->status);
        $this->assertSame('54321', $enrollment->device_password);
        $this->assertSame('987654', $enrollment->card_number);

        // Push forwards stored password & card to target LAN device
        $pushClient = Mockery::mock(ZkSocketClient::class);
        $pushClient->shouldReceive('connect')->once()->andReturn(true);
        $pushClient->shouldReceive('getUsers')->once()->andReturn([]);
        $pushClient->shouldReceive('setUser')
            ->once()
            ->with(1, '00123', 'Juan S. Dela Cruz', 0, '54321', 987654)
            ->andReturn(true);

        $pushResult = $service->pushEmployeeToDevice($lanDevice, '00123', 'Juan S. Dela Cruz', false, $pushClient);
        $this->assertTrue($pushResult['success']);
        $this->assertTrue($pushResult['credentials_pushed']);

        // When DB has no stored credentials, existing target device credentials are preserved instead of wiped
        $enrollment->update([
            'device_password' => null,
            'card_number' => null,
        ]);

        $preserveClient = Mockery::mock(ZkSocketClient::class);
        $preserveClient->shouldReceive('connect')->once()->andReturn(true);
        $preserveClient->shouldReceive('getUsers')->once()->andReturn([
            [
                'uid' => 4,
                'pin' => '00123',
                'name' => 'Juan Dela Cruz',
                'privilege' => 0,
                'password' => '11223',
                'card' => 445566,
            ],
        ]);
        $preserveClient->shouldReceive('setUser')
            ->once()
            ->with(4, '00123', 'Juan S. Dela Cruz', 0, '11223', 445566)
            ->andReturn(true);

        $preserveResult = $service->pushEmployeeToDevice($lanDevice, '00123', 'Juan S. Dela Cruz', false, $preserveClient);
        $this->assertTrue($preserveResult['success']);
        $this->assertFalse($preserveResult['credentials_pushed']);
    }

    public function test_hr_register_marks_credential_only_employee_registered_without_leaking_password(): void
    {
        BiometricEnrollment::query()->create([
            'employee_control_no' => '00123',
            'employee_name' => 'Juan S. Dela Cruz',
            'device_password' => '654321',
            'card_number' => '11223344',
            'status' => BiometricEnrollment::STATUS_PENDING_ENROLLMENT,
        ]);

        Sanctum::actingAs($this->hrAccount);

        $response = $this->postJson('/api/hr/biometric-registration/register', [
            'employee_control_no' => '00123',
            'device_serial_number' => 'SN-CICTMO-01',
        ])->assertOk();

        $response->assertJsonPath('credentials_transferred', true);
        $response->assertJsonPath('requires_local_scan', false);
        $response->assertJsonPath('enrollment.status', BiometricEnrollment::STATUS_REGISTERED);
        $this->assertArrayNotHasKey('device_password', $response->json('enrollment'));

        $command = BiometricDeviceCommand::query()
            ->where('device_serial_number', 'SN-CICTMO-01')
            ->where('command_type', BiometricDeviceCommand::CMD_DATA_USER)
            ->firstOrFail();

        $this->assertStringContainsString("Passwd=654321\t", $command->command_payload);
        $this->assertStringContainsString("Card=11223344\t", $command->command_payload);
    }

    public function test_attendance_logs_endpoint_filters_password_verify_mode_zero(): void
    {
        AttendanceRawLog::query()->create([
            'device_serial_number' => 'SN-CHRMO-01',
            'biometric_pin' => '00123',
            'employee_control_no' => '00123',
            'punch_time' => '2026-12-21 08:00:00',
            'punch_state' => AttendanceRawLog::STATE_CHECK_IN,
            'verify_type' => AttendanceRawLog::VERIFY_PASSWORD,
            'sync_source' => 'ADMS',
        ]);

        AttendanceRawLog::query()->create([
            'device_serial_number' => 'SN-CHRMO-01',
            'biometric_pin' => '00123',
            'employee_control_no' => '00123',
            'punch_time' => '2026-12-21 17:00:00',
            'punch_state' => AttendanceRawLog::STATE_CHECK_OUT,
            'verify_type' => AttendanceRawLog::VERIFY_CARD,
            'sync_source' => 'ADMS',
        ]);

        Sanctum::actingAs($this->hrAccount);

        $this->getJson('/api/hr/attendance-logs?verify_type=0')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('logs.0.verify_type', 0)
            ->assertJsonPath('logs.0.verify_type_label', 'Password');
    }

    private function createSchemas(): void
    {
        Schema::connection('hr')->create('yOffice', function (Blueprint $table): void {
            $table->string('Codes', 20)->primary();
            $table->string('Descriptions', 255);
            $table->string('Abbr', 255)->nullable();
            $table->string('Active', 10)->default('1');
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

        Schema::connection('sqlsrv')->create('tblHRModulePermissions', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('hr_account_id');
            $table->string('module_key', 100);
            $table->unsignedInteger('granted_by_hr_account_id')->nullable();
            $table->timestamps();
        });

        Schema::connection('bio')->create('tblBiometricDevices', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('device_name', 100);
            $table->string('serial_number', 50)->unique();
            $table->string('ip_address', 45)->nullable();
            $table->integer('port')->default(4370);
            $table->string('comm_key', 50)->default('0');
            $table->string('communication_mode', 20)->default('ADMS');
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('department_name', 150)->nullable();
            $table->string('model_name', 50)->nullable();
            $table->string('firmware_version', 100)->nullable();
            $table->integer('device_user_count')->default(0);
            $table->integer('device_finger_count')->default(0);
            $table->integer('device_face_count')->default(0);
            $table->integer('device_log_count')->default(0);
            $table->dateTime('last_heartbeat_at')->nullable();
            $table->dateTime('last_sync_at')->nullable();
            $table->string('status', 30)->default('OFFLINE');
            $table->boolean('is_primary')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::connection('bio')->create('tblBiometricEnrollments', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('employee_control_no', 64)->unique();
            $table->string('employee_name', 150)->nullable();
            $table->text('device_password')->nullable();
            $table->string('card_number', 32)->nullable();
            $table->string('status', 30)->default('NOT_REGISTERED');
            $table->string('enrollment_device_sn', 50)->nullable();
            $table->timestamp('enrolled_at')->nullable();
            $table->unsignedBigInteger('enrolled_by_user_id')->nullable();
            $table->json('synced_devices')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::connection('bio')->create('tblBiometricTemplates', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('employee_control_no', 64);
            $table->string('communication_mode', 20)->default('ADMS');
            $table->string('biometric_type', 30)->default('FINGERPRINT');
            $table->integer('finger_id')->default(0);
            $table->integer('template_size')->nullable();
            $table->smallInteger('valid')->default(1);
            $table->string('template_version', 50)->default('10');
            $table->longText('template_data')->nullable();
            $table->longText('raw_payload')->nullable();
            $table->string('source_device_sn', 50)->nullable();
            $table->timestamps();
        });

        Schema::connection('bio')->create('tblBiometricDeviceCommands', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('device_serial_number', 50);
            $table->string('command_type', 50);
            $table->text('command_payload')->nullable();
            $table->string('employee_control_no', 64)->nullable();
            $table->string('employee_name', 150)->nullable();
            $table->string('status', 30)->default('PENDING');
            $table->integer('return_code')->nullable();
            $table->text('response_payload')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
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

        Schema::connection('bio')->create('tblBiometricTransferLogs', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('employee_control_no', 50);
            $table->string('employee_name', 150)->nullable();
            $table->string('action_type', 30);
            $table->unsignedInteger('from_department_id')->nullable();
            $table->string('from_office_name', 150)->nullable();
            $table->string('from_device_sn', 100)->nullable();
            $table->unsignedInteger('to_department_id')->nullable();
            $table->string('to_office_name', 150)->nullable();
            $table->string('to_device_sn', 100)->nullable();
            $table->string('status', 30);
            $table->text('remarks')->nullable();
            $table->unsignedInteger('performed_by_user_id')->nullable();
            $table->string('performed_by_name', 150)->nullable();
            $table->timestamps();
        });
    }

    private function seedFixtures(): void
    {
        DB::connection('hr')->table('yOffice')->insert([
            [
                'Codes' => '001',
                'Descriptions' => 'Office of the City Human Resource Management Officer',
                'Abbr' => 'CHRMO',
                'Active' => '1',
            ],
            [
                'Codes' => '002',
                'Descriptions' => 'City Information and Communications Technology Management Office',
                'Abbr' => 'CICTMO',
                'Active' => '1',
            ],
        ]);

        $this->chrmoDepartment = Department::query()->create([
            'name' => 'Office of the City Human Resource Management Officer',
            'is_inactive' => false,
        ]);
        $this->cictmoDepartment = Department::query()->create([
            'name' => 'City Information and Communications Technology Management Office',
            'is_inactive' => false,
        ]);

        $this->hrAccount = HRAccount::query()->create([
            'full_name' => 'HR Admin',
            'position' => 'HR Officer',
            'username' => 'hr_admin',
            'password' => 'secret',
            'must_change_password' => false,
        ]);
        HRModulePermission::query()->create([
            'hr_account_id' => $this->hrAccount->id,
            'module_key' => 'attendance_logs',
        ]);
        HRModulePermission::query()->create([
            'hr_account_id' => $this->hrAccount->id,
            'module_key' => 'employee_management',
        ]);

        BiometricDevice::query()->create([
            'device_name' => 'CHRMO Terminal',
            'serial_number' => 'SN-CHRMO-01',
            'communication_mode' => BiometricDevice::MODE_ADMS,
            'department_id' => $this->chrmoDepartment->id,
            'department_name' => $this->chrmoDepartment->name,
            'is_active' => true,
        ]);
        BiometricDevice::query()->create([
            'device_name' => 'CICTMO Terminal',
            'serial_number' => 'SN-CICTMO-01',
            'communication_mode' => BiometricDevice::MODE_ADMS,
            'department_id' => $this->cictmoDepartment->id,
            'department_name' => $this->cictmoDepartment->name,
            'is_active' => true,
        ]);

        $employeeRow = [
            'control_no' => '00123',
            'surname' => 'Dela Cruz',
            'firstname' => 'Juan',
            'middlename' => 'Santos',
            'designation' => 'CLERK',
            'office' => $this->chrmoDepartment->name,
            'officeAcronym' => 'CHRMO',
            'hris_office' => $this->chrmoDepartment->name,
            'hrisOfficeAcronym' => 'CHRMO',
            'assigned_department_id' => null,
            'assigned_department_name' => null,
            'assignedDepartmentAcronym' => null,
            'is_department_reassigned' => false,
            'rate_mon' => 20000,
            'status' => 'PERMANENT',
        ];

        $version = (string) Cache::get('hris_employees.cache_version', 'v4');
        foreach (['all', 'active'] as $activityKey) {
            Cache::put("hris_employees.v5.{$version}.all.{$activityKey}", [$employeeRow], now()->addMinutes(5));
            Cache::put(
                "hris_employees.v5.{$version}.directory_lookup.".md5('000123|00123|123').".{$activityKey}",
                [$employeeRow],
                now()->addMinutes(5)
            );
            Cache::put(
                "hris_employees.v5.{$version}.directory_lookup.".md5('00123').".{$activityKey}",
                [$employeeRow],
                now()->addMinutes(5)
            );
        }
    }
}
