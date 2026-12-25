<?php

declare(strict_types=1);

namespace Hyperf\Database\Oracle\Schema;

use Hyperf\Database\Connection;

class Sequence
{
    protected Connection $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * Create an Oracle sequence.
     *
     * @param null|string $name
     * @param bool|int $max
     */
    public function create($name, int $start = 1, bool $nocache = false, int $min = 1, bool|int $max = false, int $increment = 1): bool
    {
        if (! $name) {
            return false;
        }

        $name = $this->wrap($name);
        $nocacheSql = $nocache ? 'nocache' : '';
        $maxSql = $max ? " maxvalue {$max}" : '';

        $sequenceStmt = "create sequence {$name} minvalue {$min} {$maxSql} start with {$start} increment by {$increment} {$nocacheSql}";

        return $this->connection->statement($sequenceStmt);
    }

    /**
     * Wrap sequence name with schema prefix.
     */
    public function wrap(string $name): string
    {
        if ($this->connection->getConfig('prefix_schema')) {
            return $this->connection->getConfig('prefix_schema') . '.' . $name;
        }

        return $name;
    }

    /**
     * Safely drop sequence db object.
     *
     * @param null|string $name
     */
    public function drop($name): bool
    {
        if (! $name || ! $this->exists($name)) {
            return false;
        }

        $name = $this->wrap($name);

        return $this->connection->statement("
            declare
                e exception;
                pragma exception_init(e,-02289);
            begin
                execute immediate 'drop sequence {$name}';
            exception
            when e then
                null;
            end;");
    }

    /**
     * Check if sequence exists.
     *
     * @param null|string $name
     */
    public function exists($name): bool
    {
        if (! $name) {
            return false;
        }

        $name = $this->wrap($name);

        return (bool) $this->connection->selectOne(
            "select * from all_sequences where sequence_name=upper('{$name}') and sequence_owner=upper(user)"
        );
    }

    /**
     * Get sequence next value.
     *
     * @param null|string $name
     */
    public function nextValue($name): int
    {
        if (! $name) {
            return 0;
        }

        $name = $this->wrap($name);
        $result = $this->connection->selectOne("SELECT {$name}.NEXTVAL as \"id\" FROM DUAL");

        return (int) ($result->id ?? 0);
    }

    /**
     * Same function as lastInsertId, added for clarity with Oracle SQL statement.
     *
     * @param null|string $name
     */
    public function currentValue($name): int
    {
        return $this->lastInsertId($name);
    }

    /**
     * Get Oracle sequence last inserted id.
     *
     * @param null|string $name
     */
    public function lastInsertId($name): int
    {
        if (! $name || ! $this->exists($name)) {
            return 0;
        }

        $name = $this->wrap($name);
        $result = $this->connection->selectOne("select {$name}.currval as \"id\" from dual");

        return (int) ($result->id ?? 0);
    }
}
