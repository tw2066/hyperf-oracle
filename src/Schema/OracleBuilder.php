<?php

declare(strict_types=1);

namespace Hyperf\Database\Oracle\Schema;

use Closure;
use Hyperf\Database\Connection;
use Hyperf\Database\Oracle\Query\Processors\OracleProcessor;
use Hyperf\Database\Oracle\Schema\Grammars\OracleGrammar;
use Hyperf\Database\Schema\Builder;

use function Hyperf\Collection\head;

/**
 * @property OracleGrammar $grammar
 */
class OracleBuilder extends Builder
{
    protected OracleAutoIncrementHelper $helper;

    protected OraclePreferences $ctxPreferences;

    public function __construct(Connection $connection)
    {
        parent::__construct($connection);
        $this->ctxPreferences = new OraclePreferences($connection);
        $this->helper = new OracleAutoIncrementHelper($connection);
    }

    /**
     * Create a new table on the schema.
     *
     * @param string $table
     */
    public function create($table, Closure $callback): void
    {
        $blueprint = $this->createBlueprint($table);

        $blueprint->create();

        $callback($blueprint);

        $this->ctxPreferences->createPreferences($blueprint);

        $this->build($blueprint);

        $this->helper->createAutoIncrementObjects($blueprint, $table);
    }

    /**
     * Create a database in the schema.
     */
    public function createDatabase(string $name): bool
    {
        return false;
    }

    /**
     * Indicate that the table should be dropped if it exists.
     *
     * @param string $table
     */
    public function dropIfExists($table): void
    {
        $this->helper->dropAutoIncrementObjects($table);
        $this->ctxPreferences->dropPreferencesByTable($table);
        parent::dropIfExists($table);
    }

    /**
     * Drop a database from the schema if the database exists.
     *
     * @param string $name
     */
    public function dropDatabaseIfExists($name): bool
    {
        return false;
    }

    /**
     * Determine if the given table exists.
     *
     * @param string $table
     */
    public function hasTable($table): bool
    {
        [$schema, $table] = $this->parseSchemaAndTable($table);

        $table = $this->connection->getTablePrefix() . $table;

        return count($this->connection->selectFromWriteConnection(
            $this->grammar->compileTableExists(),
            [$schema, $table]
        )) > 0;
    }

    /**
     * Get the tables that belong to the database.
     */
    public function getTables(): array
    {
        return $this->connection->getPostProcessor()->processTables(
            $this->connection->selectFromWriteConnection(
                $this->grammar->compileTables($this->getDefaultSchema())
            )
        );
    }

    /**
     * Get the views that belong to the database.
     */
    public function getViews(): array
    {
        return $this->connection->getPostProcessor()->processViews(
            $this->connection->selectFromWriteConnection(
                $this->grammar->compileViews($this->getDefaultSchema())
            )
        );
    }

    /**
     * Determine if the given view exists.
     */
    public function hasView(string $view): bool
    {
        [$schema, $view] = $this->parseSchemaAndTable($view);

        $view = $this->connection->getTablePrefix() . $view;

        foreach ($this->getViews() as $value) {
            $schemaMatches = empty($value['schema']) || strtolower($schema) === strtolower((string) $value['schema']);
            if (strtolower($view) === strtolower((string) $value['name']) && $schemaMatches) {
                return true;
            }
        }

        return false;
    }

    /**
     * Drop all tables from the database.
     */
    public function dropAllTables(): void
    {
        $this->ctxPreferences->dropAllPreferences();

        $this->connection->statement(
            $this->grammar->compileDropAllTables()
        );
    }

    /**
     * Drop all views from the database.
     */
    public function dropAllViews(): void
    {
        $views = [];

        foreach ($this->getAllViews() as $row) {
            $row = (array) $row;

            $views[] = reset($row);
        }

        if (empty($views)) {
            return;
        }

        $this->connection->statement(
            $this->grammar->compileDropAllViews($views)
        );
    }

    /**
     * Drop all types from the database.
     */
    public function dropAllTypes(): void
    {
        $types = [];

        foreach ($this->getAllTypes() as $row) {
            $row = (array) $row;

            $types[] = reset($row);
        }

        if (empty($types)) {
            return;
        }

        $this->connection->statement(
            $this->grammar->compileDropAllTypes($types),
        );
    }

    /**
     * Get all of the table names for the database.
     */
    public function getAllTables(): array
    {
        return $this->connection->select(
            $this->grammar->compileGetAllTables($this->getSchemas())
        );
    }

    /**
     * Get all of the view names for the database.
     */
    public function getAllViews(): array
    {
        return $this->connection->select(
            $this->grammar->compileGetAllViews($this->getSchemas())
        );
    }

    /**
     * Get all of the type names for the database.
     */
    public function getAllTypes(): array
    {
        return [];
    }

    /**
     * Get the columns for the current schema.
     */
    public function getColumns(): array
    {
        $results = $this->connection->selectFromWriteConnection(
            $this->grammar->compileColumns(),
            [$this->getDefaultSchema()]
        );

        return $this->connection->getPostProcessor()->processColumns($results);
    }

    /**
     * Get the column listing for a given table.
     *
     * @param string $table
     */
    public function getColumnListing($table): array
    {
        [$schema, $table] = $this->parseSchemaAndTable($table);

        $table = $this->connection->getTablePrefix() . $table;

        $results = $this->connection->selectFromWriteConnection(
            $this->grammar->compileColumnListing(),
            [$schema, $table]
        );

        return $this->connection->getPostProcessor()->processColumnListing($results);
    }

    /**
     * Get the column type listing for a given table.
     */
    public function getColumnTypeListing(string $table, ?string $database = null): array
    {
        [$schema, $table] = $this->parseSchemaAndTable($table);
        $owner = $database ?: $schema;
        $table = $this->connection->getTablePrefix() . $table;

        $results = $this->connection->select(
            $this->grammar->compileColumnListing(),
            [$owner, $table]
        );

        /** @var OracleProcessor $processor */
        $processor = $this->connection->getPostProcessor();

        return array_map(static function (array $result): array {
            if (isset($result['mysql_data_type'])) {
                $result['data_type'] = $result['mysql_data_type'];
            }
            if (isset($result['mysql_type_name'])) {
                $result['type_name'] = $result['mysql_type_name'];
            }

            return $result;
        }, $processor->processListing($results));
    }

    /**
     * Get the indexes for a given table.
     */
    public function getIndexes(string $table): array
    {
        [$schema, $table] = $this->parseSchemaAndTable($table);

        $table = $this->connection->getTablePrefix() . $table;

        return $this->connection->getPostProcessor()->processIndexes(
            $this->connection->selectFromWriteConnection(
                $this->grammar->compileIndexes($schema, $table)
            )
        );
    }

    /**
     * Get the foreign keys for a given table.
     */
    public function getForeignKeys(string $table): array
    {
        [$schema, $table] = $this->parseSchemaAndTable($table);

        $table = $this->connection->getTablePrefix() . $table;

        return $this->connection->getPostProcessor()->processForeignKeys(
            $this->connection->selectFromWriteConnection(
                $this->grammar->compileForeignKeys($schema, $table)
            )
        );
    }

    protected function createBlueprint($table, ?Closure $callback = null): OracleBlueprint
    {
        $blueprint = new OracleBlueprint($table, $callback);
        $blueprint->setTablePrefix($this->connection->getTablePrefix());
        $blueprint->setMaxLength($this->grammar->getMaxLength());

        return $blueprint;
    }

    /**
     * Get the configured schemas for the connection.
     */
    protected function getSchemas(): array
    {
        $schemas = array_filter((array) $this->connection->getConfig('schema'));

        if (! empty($schemas)) {
            return array_values($schemas);
        }

        $default = $this->getDefaultSchema();

        return $default !== '' ? [$default] : [];
    }

    /**
     * Resolve the default Oracle owner/schema name from configuration.
     */
    protected function getDefaultSchema(): string
    {
        $schema = $this->connection->getConfig('schema');
        if (is_array($schema)) {
            $schema = head($schema);
        }

        if (is_string($schema) && $schema !== '') {
            return $schema;
        }

        foreach (['prefix_schema', 'username', 'database'] as $key) {
            $value = $this->connection->getConfig($key);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return (string) $this->connection->getDatabaseName();
    }

    /**
     * Parse the table name and extract the schema and table.
     *
     * @param string $table
     */
    protected function parseSchemaAndTable($table): array
    {
        $parts = explode('.', $table);

        if (count($parts) > 1) {
            return [array_shift($parts), implode('.', $parts)];
        }

        return [$this->getDefaultSchema(), $table];
    }
}
