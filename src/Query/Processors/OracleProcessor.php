<?php

declare(strict_types=1);

namespace Hyperf\Database\Oracle\Query\Processors;

use DateTimeInterface;
use Hyperf\Database\Connection;
use Hyperf\Database\Oracle\OracleSqlConnection;
use Hyperf\Database\Query\Builder;
use Hyperf\Database\Query\Processors\Processor;
use Hyperf\Database\Schema\Column;
use PDO;
use PDOStatement;
use RuntimeException;

class OracleProcessor extends Processor
{
    /**
     * Process an "insert get ID" query.
     *
     * @param string $sql
     * @param array $values
     * @param null|string $sequence
     * @return int
     */
    public function processInsertGetId(Builder $query, $sql, $values, $sequence = null)
    {
        /** @var Connection $connection */
        $connection = $query->getConnection();

        $connection->recordsHaveBeenModified();
        $start = microtime(true);

        if ($connection->pretending()) {
            $connection->logQuery((string) $sql, (array) $values, 0.0);

            return 0;
        }

        $id = 0;
        $parameter = 1;
        $statement = $this->prepareStatement($query, $sql);
        $values = $this->incrementBySequence($values, $sequence);
        $parameter = $this->bindValues($values, $statement, $parameter);
        $statement->bindParam($parameter, $id, PDO::PARAM_INT, 20);
        $statement->execute();

        $elapsed = round((microtime(true) - $start) * 1000, 2);
        $connection->logQuery((string) $sql, (array) $values, $elapsed);

        return (int) $id;
    }

    /**
     * Save Query with Blob returning primary key value.
     *
     * @param string $sql
     */
    public function saveLob(Builder $query, $sql, array $values, array $binaries): int
    {
        /** @var Connection $connection */
        $connection = $query->getConnection();

        $connection->recordsHaveBeenModified();
        $start = microtime(true);

        if ($connection->pretending()) {
            $connection->logQuery((string) $sql, $values, 0.0);

            return 0;
        }

        $id = 0;
        $parameter = 1;
        $statement = $this->prepareStatement($query, $sql);

        $parameter = $this->bindValues($values, $statement, $parameter);

        $countBinary = count($binaries);
        for ($i = 0; $i < $countBinary; ++$i) {
            $statement->bindParam($parameter, $binaries[$i], PDO::PARAM_LOB, -1);
            ++$parameter;
        }

        // bind output param for the returning clause.
        $statement->bindParam($parameter, $id, PDO::PARAM_INT, 20);

        if (! $statement->execute()) {
            throw new RuntimeException('Failed to execute Oracle LOB statement.');
        }

        $elapsed = round((microtime(true) - $start) * 1000, 2);
        $connection->logQuery((string) $sql, $values, $elapsed);

        return (int) $id;
    }

    /**
     * Process the results of a column listing query.
     */
    public function processColumnListing(array $results): array
    {
        return array_map(static function ($r) {
            $item = array_change_key_case((array) $r, CASE_LOWER);

            return strtolower((string) ($item['column_name'] ?? ''));
        }, $results);
    }

    /**
     * Process the results of a columns query.
     *
     * @return Column[]
     */
    public function processColumns(array $results): array
    {
        $columns = [];
        foreach ($results as $i => $value) {
            $item = array_change_key_case((array) $value, CASE_LOWER);
            $nullable = strtoupper((string) ($item['is_nullable'] ?? $item['nullable'] ?? 'N'));

            $columns[$i] = new Column(
                (string) ($item['table_schema'] ?? $item['owner'] ?? ''),
                (string) ($item['table_name'] ?? ''),
                strtolower((string) ($item['column_name'] ?? '')),
                (int) ($item['ordinal_position'] ?? $item['column_id'] ?? 0),
                $item['column_default'] ?? $item['data_default'] ?? null,
                in_array($nullable, ['Y', 'YES', '1', 'TRUE'], true),
                strtolower((string) ($item['data_type'] ?? '')),
                (string) ($item['column_comment'] ?? $item['comments'] ?? '')
            );
        }

        return $columns;
    }

    /**
     * Process the results of a column type listing query.
     */
    public function processListing(array $results): array
    {
        return array_map(static function ($result) {
            return array_change_key_case((array) $result, CASE_LOWER);
        }, $results);
    }

    /**
     * Process the results of an indexes query.
     */
    public function processIndexes(array $results): array
    {
        return array_map(static function ($result) {
            $item = array_change_key_case((array) $result, CASE_LOWER);
            $columns = $item['columns'] ?? '';

            return [
                'name' => strtolower((string) ($item['name'] ?? '')),
                'columns' => $columns === '' ? [] : array_map('strtolower', explode(',', (string) $columns)),
                'type' => strtolower((string) ($item['type'] ?? '')),
                'unique' => (bool) ($item['unique'] ?? false),
                'primary' => (bool) ($item['primary'] ?? false),
            ];
        }, $results);
    }

    /**
     * Process the results of a foreign keys query.
     */
    public function processForeignKeys(array $results): array
    {
        return array_map(static function ($result) {
            $item = array_change_key_case((array) $result, CASE_LOWER);
            $columns = $item['columns'] ?? '';
            $foreignColumns = $item['foreign_columns'] ?? '';

            return [
                'name' => strtolower((string) ($item['name'] ?? '')),
                'columns' => $columns === '' ? [] : array_map('strtolower', explode(',', (string) $columns)),
                'foreign_schema' => isset($item['foreign_schema']) ? strtolower((string) $item['foreign_schema']) : null,
                'foreign_table' => strtolower((string) ($item['foreign_table'] ?? '')),
                'foreign_columns' => $foreignColumns === '' ? [] : array_map('strtolower', explode(',', (string) $foreignColumns)),
                'on_update' => isset($item['on_update']) ? strtolower((string) $item['on_update']) : null,
                'on_delete' => isset($item['on_delete']) ? strtolower((string) $item['on_delete']) : null,
            ];
        }, $results);
    }

    /**
     * Insert a new record and get the value of the primary key.
     *
     * @param null|string $sequence
     */
    protected function incrementBySequence(array $values, $sequence): array
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 5);
        $builder = $trace[3]['object'] ?? null;
        $builderArgs = $trace[2]['args'] ?? null;

        $hasKeyValue = is_array($builderArgs)
            && isset($builderArgs[0])
            && is_array($builderArgs[0])
            && $sequence !== null
            && isset($builderArgs[0][$sequence]);

        if (! $hasKeyValue && is_object($builder) && method_exists($builder, 'getModel')) {
            $model = $builder->getModel();
            $connection = $model->getConnection();

            if (
                isset($model->sequence)
                && $model->sequence
                && $model->incrementing
                && $connection instanceof OracleSqlConnection
            ) {
                $values[] = (int) $connection->getSequence()->nextValue($model->sequence);
            }
        }

        return $values;
    }

    /**
     * Get prepared statement.
     */
    private function prepareStatement(Builder $query, string $sql): PDOStatement
    {
        /** @var Connection $connection */
        $connection = $query->getConnection();
        $pdo = $connection->getPdo();

        return $pdo->prepare($sql);
    }

    /**
     * Bind values to PDO statement.
     */
    private function bindValues(array &$values, PDOStatement $statement, int $parameter): int
    {
        $count = count($values);
        for ($i = 0; $i < $count; ++$i) {
            if (is_object($values[$i])) {
                if ($values[$i] instanceof DateTimeInterface) {
                    $values[$i] = $values[$i]->format('Y-m-d H:i:s');
                } else {
                    $values[$i] = (string) $values[$i];
                }
            }
            $type = $this->getPdoType($values[$i]);
            $statement->bindParam($parameter, $values[$i], $type);
            ++$parameter;
        }

        return $parameter;
    }

    /**
     * Get PDO Type depending on value.
     */
    private function getPdoType(mixed $value): int
    {
        if (is_int($value)) {
            return PDO::PARAM_INT;
        }

        if (is_bool($value)) {
            return PDO::PARAM_BOOL;
        }

        if (is_null($value)) {
            return PDO::PARAM_NULL;
        }

        return PDO::PARAM_STR;
    }
}
