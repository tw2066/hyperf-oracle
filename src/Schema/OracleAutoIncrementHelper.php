<?php

declare(strict_types=1);

namespace Hyperf\Database\Oracle\Schema;

use Hyperf\Database\Connection;
use Hyperf\Database\Oracle\Schema\Grammars\OracleGrammar;
use Hyperf\Database\Schema\Blueprint;
use Hyperf\Support\Fluent;

class OracleAutoIncrementHelper
{
    protected Connection $connection;

    protected Trigger $trigger;

    protected Sequence $sequence;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
        $this->sequence = new Sequence($connection);
        $this->trigger = new Trigger($connection);
    }

    /**
     * Create sequence and trigger for autoIncrement support.
     */
    public function createAutoIncrementObjects(Blueprint $blueprint, string $table): void
    {
        $column = $this->getQualifiedAutoIncrementColumn($blueprint);

        if (! is_null($column)) {
            $col = (string) $column->name;
            $start = (int) ($column->start ?? $column->startingValue ?? 1);

            $prefix = $this->connection->getTablePrefix();

            $sequenceName = $this->createObjectName($prefix, $table, $col, 'seq');
            $this->sequence->create($sequenceName, $start, (bool) $column->nocache);

            $triggerName = $this->createObjectName($prefix, $table, $col, 'trg');
            $this->trigger->autoIncrement($prefix . $table, $col, $triggerName, $sequenceName);
        }
    }

    /**
     * Get qualified autoincrement column.
     */
    public function getQualifiedAutoIncrementColumn(Blueprint $blueprint): ?Fluent
    {
        foreach ($blueprint->getColumns() as $column) {
            if ($column->autoIncrement) {
                return $column;
            }
        }

        return null;
    }

    /**
     * Drop sequence and triggers if exists, autoincrement objects.
     */
    public function dropAutoIncrementObjects(string $table): void
    {
        $prefix = $this->connection->getTablePrefix();
        $col = $this->getPrimaryKey($prefix . $table);

        if ($col !== '') {
            $sequenceName = $this->createObjectName($prefix, $table, $col, 'seq');
            $this->sequence->drop($sequenceName);

            $triggerName = $this->createObjectName($prefix, $table, $col, 'trg');
            $this->trigger->drop($triggerName);
        }
    }

    /**
     * Get table's primary key.
     */
    public function getPrimaryKey(string $table): string
    {
        if ($table === '') {
            return '';
        }

        $sql = "SELECT cols.column_name
            FROM all_constraints cons, all_cons_columns cols
            WHERE upper(cols.table_name) = upper('{$table}')
                AND cons.constraint_type = 'P'
                AND cons.constraint_name = cols.constraint_name
                AND cons.owner = cols.owner
                AND cols.position = 1
                AND cons.owner = (select user from dual)
            ORDER BY cols.table_name, cols.position";
        $data = $this->connection->selectOne($sql);

        if ($data) {
            $row = array_change_key_case((array) $data, CASE_LOWER);

            return (string) ($row['column_name'] ?? '');
        }

        return '';
    }

    public function getSequence(): Sequence
    {
        return $this->sequence;
    }

    public function setSequence(Sequence $sequence): void
    {
        $this->sequence = $sequence;
    }

    public function getTrigger(): Trigger
    {
        return $this->trigger;
    }

    public function setTrigger(Trigger $trigger): void
    {
        $this->trigger = $trigger;
    }

    /**
     * Create an object name that limits to 30 or 128 chars depending on the server version,
     * preserving the type suffix (e.g. _seq / _trg).
     */
    private function createObjectName(string $prefix, string $table, string $col, string $type): string
    {
        $grammar = $this->connection->getSchemaGrammar();
        $maxLength = $grammar instanceof OracleGrammar ? $grammar->getMaxLength() : 30;

        $suffix = '_' . $type;
        $base = $prefix . $table . '_' . $col;
        $full = $base . $suffix;

        if (strlen($full) <= $maxLength) {
            return $full;
        }

        return substr($base, 0, max(1, $maxLength - strlen($suffix))) . $suffix;
    }
}
