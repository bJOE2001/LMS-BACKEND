<?php

namespace Tests\Unit;

use App\Traits\FiltersEmployeeControlNos;
use Illuminate\Database\SqlServerConnection;
use PDO;
use PHPUnit\Framework\TestCase;

class FiltersEmployeeControlNosTest extends TestCase
{
    public function test_empty_control_numbers_produces_false_predicate(): void
    {
        $helper = $this->makeHelper();
        $query = $this->makeSqlServerConnection()->table('tblAttendanceLogs');

        $helper->apply($query, ['', '   ', null]);

        $this->assertSame('select * from [tblAttendanceLogs] where 1 = 0', $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    public function test_small_control_number_list_uses_standard_where_in(): void
    {
        $helper = $this->makeHelper();
        $query = $this->makeSqlServerConnection()->table('tblAttendanceLogs');

        $values = array_map(static fn (int $i): string => (string) $i, range(1, 10));
        $helper->apply($query, $values);

        $this->assertStringContainsString('[employee_control_no] in (', $query->toSql());
        $this->assertStringNotContainsString('OPENJSON', $query->toSql());
        $this->assertCount(10, $query->getBindings());
    }

    public function test_sqlsrv_large_control_number_list_uses_single_openjson_binding(): void
    {
        $helper = $this->makeHelper();
        $query = $this->makeSqlServerConnection()->table('tblAttendanceLogs');

        $values = array_map(static fn (int $i): string => str_pad((string) $i, 6, '0', STR_PAD_LEFT), range(1, 2500));
        $helper->apply($query, $values);

        $this->assertSame(
            'select * from [tblAttendanceLogs] where [employee_control_no] IN (SELECT [value] FROM OPENJSON(?))',
            $query->toSql()
        );

        $bindings = $query->getBindings();
        $this->assertCount(1, $bindings);
        $decoded = json_decode((string) $bindings[0], true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(2500, $decoded);
        $this->assertSame('000001', $decoded[0]);
        $this->assertSame('002500', $decoded[2499]);
    }

    public function test_sqlsrv_over_5000_control_numbers_chunks_openjson_bindings_and_wraps_qualified_columns(): void
    {
        $helper = $this->makeHelper();
        $query = $this->makeSqlServerConnection()->table('tblAttendanceLogs');

        $values = array_map(static fn (int $i): string => (string) $i, range(1, 6000));
        $helper->apply($query, $values, 'tblAttendanceLogs.employee_control_no');

        $this->assertSame(
            'select * from [tblAttendanceLogs] where ([tblAttendanceLogs].[employee_control_no] IN (SELECT [value] FROM OPENJSON(?)) or [tblAttendanceLogs].[employee_control_no] IN (SELECT [value] FROM OPENJSON(?)))',
            $query->toSql()
        );

        $bindings = $query->getBindings();
        $this->assertCount(2, $bindings);
        $this->assertCount(5000, json_decode((string) $bindings[0], true, 512, JSON_THROW_ON_ERROR));
        $this->assertCount(1000, json_decode((string) $bindings[1], true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_sqlsrv_with_compatibility_level_below_130_falls_back_to_chunked_literal_in_without_openjson(): void
    {
        $helper = $this->makeHelper();
        $connection = $this->makeLiveSqlServerConnection(110);
        $query = $connection->table('tblLeaveBalances');

        $values = array_map(static fn (int $i): string => (string) $i, range(1, 1200));
        $helper->apply($query, $values);

        $sql = $query->toSql();
        $this->assertStringNotContainsString('OPENJSON', $sql);
        $this->assertStringStartsWith(
            "select * from [tblLeaveBalances] where ([employee_control_no] IN ('1', '2'",
            $sql
        );
        $this->assertStringContainsString(") or [employee_control_no] IN ('1001', '1002'", $sql);
        $this->assertSame([], $query->getBindings());
    }

    public function test_sqlsrv_literal_fallback_safely_escapes_quotes_null_bytes_and_unicode(): void
    {
        $helper = $this->makeHelper();
        $connection = $this->makeLiveSqlServerConnection(110);
        $query = $connection->table('tblLeaveBalances');

        $values = ["O'Connor\0", 'José'];
        foreach (range(1, 505) as $i) {
            $values[] = (string) $i;
        }

        $helper->apply($query, $values);

        $sql = $query->toSql();
        $this->assertStringContainsString("'O''Connor'", $sql);
        $this->assertStringContainsString("N'José'", $sql);
        $this->assertSame([], $query->getBindings());
    }

    public function test_sqlsrv_with_compatibility_level_130_or_higher_uses_openjson(): void
    {
        $helper = $this->makeHelper();
        $connection = $this->makeLiveSqlServerConnection(150);
        $query = $connection->table('tblLeaveBalances');

        $values = array_map(static fn (int $i): string => (string) $i, range(1, 600));
        $helper->apply($query, $values);

        $this->assertSame(
            'select * from [tblLeaveBalances] where [employee_control_no] IN (SELECT [value] FROM OPENJSON(?))',
            $query->toSql()
        );
        $this->assertCount(1, $query->getBindings());
    }

    private function makeSqlServerConnection(): SqlServerConnection
    {
        return new SqlServerConnection(static fn (): null => null, 'TEST_DB', '', ['driver' => 'sqlsrv']);
    }

    private function makeLiveSqlServerConnection(int $compatibilityLevel): SqlServerConnection
    {
        $pdo = $this->createStub(PDO::class);

        return new class($pdo, 'TEST_DB', '', ['driver' => 'sqlsrv'], $compatibilityLevel) extends SqlServerConnection
        {
            public function __construct(
                $pdo,
                string $database,
                string $tablePrefix,
                array $config,
                private readonly int $compatibilityLevel
            ) {
                parent::__construct($pdo, $database, $tablePrefix, $config);
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true)
            {
                return (object) ['compatibility_level' => $this->compatibilityLevel];
            }
        };
    }

    private function makeHelper(): object
    {
        return new class
        {
            use FiltersEmployeeControlNos;

            /**
             * @param  array<int, mixed>  $controlNos
             */
            public function apply(object $query, array $controlNos, string $column = 'employee_control_no'): object
            {
                return $this->whereInEmployeeControlNos($query, $controlNos, $column);
            }
        };
    }
}
