<?php

namespace Tests\Feature\Attendance;

use App\Models\Attendance\DtrTransmittal;
use App\Models\Department;
use App\Models\DepartmentAdmin;
use App\Models\EmployeeDepartmentAssignment;
use App\Models\HRAccount;
use App\Models\HrisEmployee;
use App\Models\HrisOffice;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DtrTransmittalReferenceTest extends TestCase
{
    private Department $department;

    private Department $otherDepartment;

    private DepartmentAdmin $deptAdmin;

    private DepartmentAdmin $otherDeptAdmin;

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

    public function test_department_admin_can_crud_transmittal_charge_references_and_see_hris_charges(): void
    {
        Sanctum::actingAs($this->deptAdmin, ['*']);

        // 1. Store (create)
        $createRes = $this->postJson('/api/admin/dtr-transmittal/references', [
            'charge_name' => 'PROG - INTER-AGENCY PROGRAM',
            'program_label' => 'Job Order - Program Based (LBP ATM)',
            'rc_code' => '1101-1',
            'ac_code' => '50212990',
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('reference.charge_name', 'PROG - INTER-AGENCY PROGRAM')
            ->assertJsonPath('reference.rc_code', '1101-1')
            ->assertJsonPath('reference.ac_code', '50212990')
            ->assertJsonPath('reference.department_id', $this->department->id);

        $refId = (int) $createRes->json('reference.id');
        $this->assertTrue(DtrTransmittal::query()->where('id', $refId)->exists());

        // 2. Store same charge_name again upserts instead of failing
        $upsertRes = $this->postJson('/api/admin/dtr-transmittal/references', [
            'charge_name' => 'PROG - INTER-AGENCY PROGRAM',
            'program_label' => 'Job Order - Program Based (LBP ATM)',
            'rc_code' => '1101-01',
            'ac_code' => '50212990',
        ]);
        $upsertRes->assertStatus(200)
            ->assertJsonPath('reference.id', $refId)
            ->assertJsonPath('reference.rc_code', '1101-01');

        // 3. List returns saved reference + active CONTRACTUAL/HONORARIUM charges from pmis2027
        $listRes = $this->getJson('/api/admin/dtr-transmittal/references');
        $listRes->assertStatus(200)
            ->assertJsonCount(1, 'references')
            ->assertJsonPath('hris_charges.0', 'PROG - CMO-SECURITY PROGRAM')
            ->assertJsonPath('hris_charges.1', 'PROG - INTER-AGENCY PROGRAM');

        // 4. Update
        $updateRes = $this->postJson("/api/admin/dtr-transmittal/references/{$refId}/update", [
            'ac_code' => '5-02-12-030',
        ]);
        $updateRes->assertStatus(200)
            ->assertJsonPath('reference.ac_code', '5-02-12-030');

        // 5. Delete
        $deleteRes = $this->postJson("/api/admin/dtr-transmittal/references/{$refId}/delete");
        $deleteRes->assertStatus(200);
        $this->assertDatabaseMissing('tblDtrTransmittal', ['id' => $refId], 'bio');
    }

    public function test_department_admin_cannot_modify_another_departments_reference(): void
    {
        $otherRef = DtrTransmittal::query()->create([
            'department_id' => $this->otherDepartment->id,
            'charge_name' => 'OTHER OFFICE CHARGE',
            'rc_code' => '9999-01',
            'ac_code' => '5-02-99-999',
        ]);

        Sanctum::actingAs($this->deptAdmin, ['*']);

        $this->postJson("/api/admin/dtr-transmittal/references/{$otherRef->id}/update", [
            'rc_code' => 'HACKED',
        ])->assertStatus(404);

        $this->postJson("/api/admin/dtr-transmittal/references/{$otherRef->id}/delete")
            ->assertStatus(404);

        $this->assertSame('9999-01', $otherRef->fresh()->rc_code);
    }

    public function test_hr_account_is_forbidden_from_dept_admin_transmittal_reference_routes(): void
    {
        Sanctum::actingAs($this->hrAccount, ['*']);

        $this->getJson('/api/admin/dtr-transmittal/references')->assertStatus(403);
        $this->postJson('/api/admin/dtr-transmittal/references', [
            'charge_name' => 'PROG - TEST',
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

        Schema::connection('sqlsrv')->create('tblEmployeeDepartmentAssignments', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('employee_control_no', 64)->unique();
            $table->unsignedBigInteger('department_id');
            $table->unsignedBigInteger('assigned_by_hr_account_id')->nullable();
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

        Schema::connection('hr')->create('xService', function (Blueprint $table): void {
            $table->string('ControlNo', 64);
            $table->dateTime('FromDate')->nullable();
            $table->dateTime('ToDate')->nullable();
            $table->string('Charges', 255)->nullable();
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
        $this->department = Department::query()->create([
            'name' => 'Office of the City Information and Communications Technology Management Officer',
            'is_inactive' => false,
        ]);

        $this->otherDepartment = Department::query()->create([
            'name' => 'City Mayor Office',
            'is_inactive' => false,
        ]);

        $this->deptAdmin = DepartmentAdmin::query()->create([
            'department_id' => $this->department->id,
            'full_name' => 'Jesty G. Adolfo',
            'username' => 'cictmo_admin',
            'password' => 'secret',
            'must_change_password' => false,
        ]);

        $this->otherDeptAdmin = DepartmentAdmin::query()->create([
            'department_id' => $this->otherDepartment->id,
            'full_name' => 'CMO Admin',
            'username' => 'cmo_admin',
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

        EmployeeDepartmentAssignment::query()->create([
            'employee_control_no' => '022001',
            'department_id' => $this->department->id,
        ]);
        EmployeeDepartmentAssignment::query()->create([
            'employee_control_no' => '022002',
            'department_id' => $this->department->id,
        ]);

        DB::connection('hr')->table('xService')->insert([
            [
                'ControlNo' => '022001',
                'FromDate' => '2026-01-01 00:00:00',
                'ToDate' => '2026-12-31 00:00:00',
                'Charges' => 'PROG - INTER-AGENCY PROGRAM',
            ],
            [
                'ControlNo' => '022002',
                'FromDate' => '2026-01-01 00:00:00',
                'ToDate' => '2026-12-31 00:00:00',
                'Charges' => 'PROG - CMO-SECURITY PROGRAM',
            ],
        ]);

        $hrisRows = [
            [
                'control_no' => '022001',
                'surname' => 'ADOLFO',
                'firstname' => 'JESTY',
                'middlename' => 'G.',
                'designation' => 'DATA CONTROLLER II',
                'office' => $this->department->name,
                'officeAcronym' => 'CICT',
                'status' => 'CONTRACTUAL',
            ],
            [
                'control_no' => '022002',
                'surname' => 'BASADRE',
                'firstname' => 'BELLY JOE',
                'middlename' => 'B.',
                'designation' => 'SECURITY AIDE',
                'office' => $this->department->name,
                'officeAcronym' => 'CICT',
                'status' => 'HONORARIUM',
            ],
        ];

        $version = (string) Cache::get('hris_employees.cache_version', 'v4');
        $lookupValues = collect(['022001', '022002', '22001', '22002'])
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
