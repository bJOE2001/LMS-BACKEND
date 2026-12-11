<?php

namespace App\Traits;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\SqlServerConnection;
use PDO;
use WeakMap;

trait FiltersEmployeeControlNos
{
    private const EMPLOYEE_CONTROL_NO_BINDING_LIMIT = 500;

    private const EMPLOYEE_CONTROL_NO_SQLSRV_JSON_CHUNK_SIZE = 5000;

    private const EMPLOYEE_CONTROL_NO_SQLSRV_LITERAL_CHUNK_SIZE = 1000;

    private const SQLSRV_OPENJSON_MIN_COMPATIBILITY_LEVEL = 130;

    /**
     * @var WeakMap<ConnectionInterface, bool>|null
     */
    private static ?WeakMap $sqlsrvOpenJsonSupportMap = null;

    private function whereInEmployeeControlNos(object $query, array $controlNos, string $column = 'employee_control_no'): object
    {
        $controlNos = $this->normalizeEmployeeControlNoFilterValues($controlNos);

        if ($controlNos === []) {
            return $query->whereRaw('1 = 0');
        }

        if (count($controlNos) <= self::EMPLOYEE_CONTROL_NO_BINDING_LIMIT) {
            return $query->whereIn($column, $controlNos);
        }

        $connection = method_exists($query, 'toBase')
            ? $query->toBase()->getConnection()
            : $query->getConnection();

        if ($connection->getDriverName() === 'sqlsrv') {
            $wrappedColumn = $connection->getQueryGrammar()->wrap($column);

            if ($this->supportsSqlServerOpenJson($connection)) {
                return $this->applyChunkedSqlServerRawFilter(
                    $query,
                    array_chunk($controlNos, self::EMPLOYEE_CONTROL_NO_SQLSRV_JSON_CHUNK_SIZE),
                    static fn (array $chunk): array => [
                        "{$wrappedColumn} IN (SELECT [value] FROM OPENJSON(?))",
                        [json_encode($chunk, JSON_THROW_ON_ERROR)],
                    ]
                );
            }

            return $this->applyChunkedSqlServerRawFilter(
                $query,
                array_chunk($controlNos, self::EMPLOYEE_CONTROL_NO_SQLSRV_LITERAL_CHUNK_SIZE),
                fn (array $chunk): array => [
                    "{$wrappedColumn} IN (".implode(', ', array_map($this->quoteSqlServerLiteral(...), $chunk)).')',
                    [],
                ]
            );
        }

        // Fallback chunking for non-sqlsrv drivers (e.g. SQLite in tests).
        return $query->where(function ($nestedQuery) use ($column, $controlNos): void {
            foreach (array_chunk($controlNos, self::EMPLOYEE_CONTROL_NO_BINDING_LIMIT) as $index => $chunk) {
                if ($index === 0) {
                    $nestedQuery->whereIn($column, $chunk);

                    continue;
                }

                $nestedQuery->orWhereIn($column, $chunk);
            }
        });
    }

    /**
     * @param  array<int, array<int, string>>  $chunks
     * @param  callable(array<int, string>): array{0: string, 1: array<int, mixed>}  $buildPredicate
     */
    private function applyChunkedSqlServerRawFilter(object $query, array $chunks, callable $buildPredicate): object
    {
        if (count($chunks) === 1) {
            [$sql, $bindings] = $buildPredicate($chunks[0]);

            return $query->whereRaw($sql, $bindings);
        }

        return $query->where(function ($nestedQuery) use ($chunks, $buildPredicate): void {
            foreach ($chunks as $index => $chunk) {
                [$sql, $bindings] = $buildPredicate($chunk);

                if ($index === 0) {
                    $nestedQuery->whereRaw($sql, $bindings);

                    continue;
                }

                $nestedQuery->orWhereRaw($sql, $bindings);
            }
        });
    }

    private function supportsSqlServerOpenJson(ConnectionInterface $connection): bool
    {
        if (! $connection instanceof SqlServerConnection) {
            return false;
        }

        if (self::$sqlsrvOpenJsonSupportMap === null) {
            self::$sqlsrvOpenJsonSupportMap = new WeakMap;
        }

        if (isset(self::$sqlsrvOpenJsonSupportMap[$connection])) {
            return self::$sqlsrvOpenJsonSupportMap[$connection];
        }

        $supported = $this->detectSqlServerOpenJsonSupport($connection);
        self::$sqlsrvOpenJsonSupportMap[$connection] = $supported;

        return $supported;
    }

    private function detectSqlServerOpenJsonSupport(SqlServerConnection $connection): bool
    {
        try {
            $pdo = $connection->getPdo();
        } catch (\Throwable) {
            return false;
        }

        if (! $pdo instanceof PDO) {
            return true;
        }

        try {
            $row = $connection->selectOne(
                'SELECT CAST(compatibility_level AS int) AS compatibility_level FROM sys.databases WHERE name = DB_NAME()'
            );

            if ($row !== null && isset($row->compatibility_level)) {
                return (int) $row->compatibility_level >= self::SQLSRV_OPENJSON_MIN_COMPATIBILITY_LEVEL;
            }
        } catch (\Throwable) {
            // Fall through to direct OPENJSON capability probe when sys.databases is restricted.
        }

        try {
            $connection->select('SELECT TOP 1 [value] FROM OPENJSON(?)', ['[]']);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function quoteSqlServerLiteral(string $value): string
    {
        $sanitized = str_replace(["\0", "'"], ['', "''"], $value);

        if (preg_match('/[^\x20-\x7E]/', $sanitized) === 1) {
            return "N'{$sanitized}'";
        }

        return "'{$sanitized}'";
    }

    /**
     * @param  array<int, mixed>  $controlNos
     * @return array<int, string>
     */
    private function normalizeEmployeeControlNoFilterValues(array $controlNos): array
    {
        $values = [];

        foreach ($controlNos as $controlNo) {
            $value = trim((string) ($controlNo ?? ''));
            if ($value === '' || array_key_exists($value, $values)) {
                continue;
            }

            $values[$value] = $value;
        }

        return array_values($values);
    }
}
