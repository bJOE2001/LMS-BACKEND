<?php

namespace Tests\Feature;

use App\Models\HrisEmployee;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class HrisEmployeeDeduplicationTest extends TestCase
{
    public function test_deduplicated_office_subquery_collapses_duplicate_office_codes_into_single_row(): void
    {
        Config::set('database.connections.hr', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge('hr');

        Schema::connection('hr')->create('xPersonal', function (Blueprint $table): void {
            $table->string('ControlNo', 64);
            $table->string('Surname', 100);
            $table->string('Firstname', 100);
        });

        Schema::connection('hr')->create('vwpartitionforseparated', function (Blueprint $table): void {
            $table->string('ControlNo', 64);
            $table->string('OffCode', 20);
            $table->string('Office', 255);
        });

        Schema::connection('hr')->create('yOffice', function (Blueprint $table): void {
            $table->string('Codes', 20);
            $table->string('Descriptions', 255);
            $table->string('Abbr', 255)->nullable();
            $table->string('Active', 10)->default('1');
        });

        DB::connection('hr')->table('xPersonal')->insert([
            ['ControlNo' => '018405', 'Surname' => 'AALA', 'Firstname' => 'MOIRA HEATHER'],
            ['ControlNo' => '000001', 'Surname' => 'DELA CRUZ', 'Firstname' => 'JUAN'],
        ]);

        DB::connection('hr')->table('vwpartitionforseparated')->insert([
            ['ControlNo' => '018405', 'OffCode' => '00002', 'Office' => 'OFFICE OF THE SANGGUNIANG PANLUNGSOD'],
            ['ControlNo' => '000001', 'OffCode' => '00001', 'Office' => 'CITY ACCOUNTANT OFFICE'],
        ]);

        DB::connection('hr')->table('yOffice')->insert([
            ['Codes' => '00001', 'Descriptions' => 'CITY ACCOUNTANT OFFICE', 'Abbr' => '', 'Active' => '1'],
            ['Codes' => ' 00001 ', 'Descriptions' => 'CITY ACCOUNTANT OFFICE', 'Abbr' => 'CACCO', 'Active' => '1'],
            ['Codes' => '00002', 'Descriptions' => 'OFFICE OF THE SANGGUNIANG PANLUNGSOD', 'Abbr' => 'SP LEGISLATIVE', 'Active' => '1'],
            ['Codes' => '00002', 'Descriptions' => 'OFFICE OF THE SANGGUNIANG PANLUNGSOD', 'Abbr' => 'SP LEGISLATIVE', 'Active' => '1'],
        ]);

        $joinMethod = new ReflectionMethod(HrisEmployee::class, 'joinDeduplicatedOfficeAcronym');
        $baseQuery = DB::connection('hr')
            ->table('xPersonal as xp')
            ->join('vwpartitionforseparated as vp', 'xp.ControlNo', '=', 'vp.ControlNo')
            ->select('xp.ControlNo as control_no', 'vp.Office as office');

        /** @var Builder $query */
        $query = $joinMethod->invoke(null, $baseQuery, 'vp.OffCode');
        $rows = $query->orderBy('xp.ControlNo')->get();

        $this->assertCount(2, $rows);
        $this->assertSame('000001', $rows[0]->control_no);
        $this->assertSame('CACCO', $rows[0]->officeAcronym);
        $this->assertSame('018405', $rows[1]->control_no);
        $this->assertSame('SP LEGISLATIVE', $rows[1]->officeAcronym);
    }

    public function test_employee_queries_use_grouped_office_subquery_instead_of_direct_yoffice_join(): void
    {
        $sql = HrisEmployee::query(true, true)->toSql();

        $this->assertStringContainsString('group by LTRIM(RTRIM(Codes))', $sql);
        $this->assertStringContainsString('MAX(NULLIF(LTRIM(RTRIM(CAST(Abbr AS VARCHAR(255))))', $sql);
        $this->assertStringNotContainsString('left join [yOffice] as [yo]', $sql);
    }

    public function test_deduplicate_employee_rows_collapses_duplicates_and_preserves_order_and_fields(): void
    {
        $dedupeMethod = new ReflectionMethod(HrisEmployee::class, 'deduplicateEmployeeRows');

        /** @var array<int, array<string, mixed>> $result */
        $result = $dedupeMethod->invoke(null, [
            [
                'control_no' => '018405',
                'surname' => 'AALA',
                'firstname' => 'MOIRA HEATHER',
                'officeAcronym' => null,
            ],
            [
                'control_no' => '18405',
                'surname' => 'AALA',
                'firstname' => 'MOIRA HEATHER',
                'officeAcronym' => 'SP LEGISLATIVE',
            ],
            [
                'control_no' => '018389',
                'surname' => 'AALA',
                'firstname' => 'REX JASPER',
                'officeAcronym' => 'SP LEGISLATIVE',
            ],
            [
                'control_no' => '',
                'surname' => 'UNASSIGNED',
                'firstname' => 'ROW',
            ],
        ]);

        $this->assertCount(3, $result);
        $this->assertSame('018405', $result[0]['control_no']);
        $this->assertSame('SP LEGISLATIVE', $result[0]['officeAcronym']);
        $this->assertSame('018389', $result[1]['control_no']);
        $this->assertSame('UNASSIGNED', $result[2]['surname']);
    }
}
