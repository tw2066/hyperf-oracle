<?php

declare(strict_types=1);

namespace Hyperf\Database\Oracle\Schema;

use Hyperf\Database\Connection;
use Hyperf\Database\Schema\Blueprint;
use Throwable;

/**
 * @see https://docs.oracle.com/en/database/oracle/oracle-database/19/ccref/CTX_DDL-package.html#GUID-0F7C39E8-E44A-421C-B40D-3B3578B507E9
 */
class OraclePreferences
{
    protected Connection $connection;

    protected array $columns = [];

    protected array $preferenceName = [];

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * Create preferences values to use in index fullText.
     */
    public function createPreferences(Blueprint $blueprint): void
    {
        $this->setPreferenceFullText($blueprint);

        $sql = $this->generateSqlCreatePreferences();

        if (! empty($sql)) {
            $this->connection->statement(
                "BEGIN {$sql} END;"
            );
        }
    }

    /**
     * Set columns and preference name to class attributes.
     */
    public function setPreferenceFullText(Blueprint $blueprint): void
    {
        $this->columns = [];
        $this->preferenceName = [];

        foreach ($blueprint->getCommands() as $value) {
            if ($value['name'] === 'fulltext' && count($value['columns']) > 1) {
                $this->columns[] = $value['columns'];
                $this->preferenceName[] = $value['index'] . '_preference';
            }
        }
    }

    /**
     * Drop preferences by specified table.
     */
    public function dropPreferencesByTable(string $table): void
    {
        $sqlDropPreferencesByTable = "BEGIN
                FOR c IN (select distinct (substr(cui.idx_name, 1, instr(cui.idx_name, '_', -1, 1) - 1) || '_preference') preference
                        from
                            ctxsys.ctx_user_indexes cui
                        where
                            cui.idx_table = ?) LOOP
                    EXECUTE IMMEDIATE 'BEGIN ctx_ddl.drop_preference(:preference); END;'
                    USING c.preference;
                END LOOP;
            END;";

        try {
            $this->connection->statement($sqlDropPreferencesByTable, [
                strtoupper($table),
            ]);
        } catch (Throwable $e) {
            if (! $this->isMissingCtxViewError($e)) {
                throw $e;
            }
        }
    }

    /**
     * Drop all user preferences.
     */
    public function dropAllPreferences(): void
    {
        $sqlDropAllPreferences = "BEGIN
                FOR c IN (SELECT pre_name FROM ctx_user_preferences) LOOP
                    EXECUTE IMMEDIATE 'BEGIN ctx_ddl.drop_preference(:pre_name); END;'
                    USING c.pre_name;
                END LOOP;
            END;";

        try {
            $this->connection->statement($sqlDropAllPreferences);
        } catch (Throwable $e) {
            if (! $this->isMissingCtxViewError($e)) {
                throw $e;
            }
        }
    }

    /**
     * Determine whether the error is caused by Oracle Text (CTXSYS) not being installed or granted.
     */
    protected function isMissingCtxViewError(Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'ORA-00942') || str_contains($message, 'ORA-06550');
    }

    /**
     * Generate script sql to create preferences.
     */
    protected function generateSqlCreatePreferences(
        ?string $objectNameOracle = 'MULTI_COLUMN_DATASTORE',
        ?string $attributeNameOracle = 'COLUMNS'
    ): string {
        $ctxDdlCreatePreferences = [];

        foreach ($this->columns as $key => $columns) {
            $preferenceName = $this->preferenceName[$key];
            $formattedColumns = $this->formatMultipleCtxColumns($columns);

            $ctxDdlCreatePreferences[] = "ctx_ddl.create_preference('{$preferenceName}', '{$objectNameOracle}');
                ctx_ddl.set_attribute('{$preferenceName}', '{$attributeNameOracle}', '{$formattedColumns}');";
        }

        return implode(' ', $ctxDdlCreatePreferences);
    }

    /**
     * Format with "implode" function columns to use in preferences.
     */
    protected function formatMultipleCtxColumns(array $columns): string
    {
        return implode(', ', $columns);
    }
}
