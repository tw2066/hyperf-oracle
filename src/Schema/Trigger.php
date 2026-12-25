<?php

declare(strict_types=1);

namespace Hyperf\Database\Oracle\Schema;

use Hyperf\Database\Connection;

class Trigger
{
    protected Connection $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * Create auto increment trigger for a table.
     */
    public function autoIncrement(string $table, string $column, string $triggerName, string $sequenceName): bool
    {
        if (! ($table && $column && $triggerName && $sequenceName)) {
            return false;
        }

        $prefixSchema = $this->connection->getConfig('prefix_schema');
        if ($prefixSchema) {
            $table = $prefixSchema . '.' . $table;
            $triggerName = $prefixSchema . '.' . $triggerName;
            $sequenceName = $prefixSchema . '.' . $sequenceName;
        }

        $table = $this->wrapValue($table);
        $column = $this->wrapValue($column);

        return $this->connection->statement("
            create trigger {$triggerName}
            before insert on {$table}
            for each row
                begin
            if :new.{$column} is null then
                select {$sequenceName}.nextval into :new.{$column} from dual;
            end if;
            end;");
    }

    /**
     * Safely drop trigger db object.
     */
    public function drop(string $name): bool
    {
        if (! $name) {
            return false;
        }

        return $this->connection->statement("declare
                e exception;
                pragma exception_init(e,-4080);
            begin
                execute immediate 'drop trigger {$name}';
            exception
            when e then
                null;
            end;");
    }

    /**
     * Wrap value if reserved word.
     */
    protected function wrapValue(string $value): string
    {
        return strtoupper($value);
    }
}
