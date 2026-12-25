<?php

declare(strict_types=1);

namespace Hyperf\Database\Oracle\Schema\Grammars;

use Hyperf\Database\Connection;
use Hyperf\Database\Query\Expression;
use Hyperf\Database\Schema\Blueprint;
use Hyperf\Database\Schema\Grammars\Grammar;
use Hyperf\Support\Fluent;

use function Hyperf\Collection\collect;

class OracleGrammar extends Grammar
{
    /**
     * The keyword identifier wrapper format.
     */
    protected string $wrapper = '%s';

    /**
     * The possible column modifiers.
     */
    protected array $modifiers = ['Increment', 'Nullable', 'Default'];

    /**
     * The possible column serials.
     */
    protected array $serials = ['bigInteger', 'integer', 'mediumInteger', 'smallInteger', 'tinyInteger'];

    protected string $schemaPrefix = '';

    protected int $maxLength = 50;

    /**
     * If this Grammar supports schema changes wrapped in a transaction.
     */
    protected bool $transactions = true;

    /**
     * Compile a create table command.
     */
    public function compileCreate(Blueprint $blueprint, Fluent $command): string
    {
        $columns = implode(', ', $this->getColumns($blueprint));

        $sql = 'create table ' . $this->wrapTable($blueprint) . " ( {$columns}";

        /*
         * To be able to name the primary/foreign keys when the table is
         * initially created we will need to check for a primary/foreign
         * key commands and add the columns to the table's declaration
         * here so they can be created on the tables.
         */
        $sql .= $this->addForeignKeys($blueprint);

        $sql .= $this->addPrimaryKeys($blueprint);

        $sql .= ' )';

        return $sql;
    }

    public function compileCreateDatabase(string $name, Connection $connection): bool
    {
        return true;
    }

    /**
     * Compile a drop fulltext index command.
     */
    public function compileDropFullText(Blueprint $blueprint, Fluent $command): string
    {
        $columns = str_replace('"', "'", $this->columnize($command->columns));

        if (empty($columns)) {
            return $this->compileDropIndex($blueprint, $command);
        }

        $dropFullTextSql = "for idx_rec in (select idx_name from ctx_user_indexes where idx_text_name in ({$columns})) loop
            execute immediate 'drop index ' || idx_rec.idx_name;
        end loop;";

        return "begin {$dropFullTextSql} end;";
    }

    /**
     * Compile a fulltext index key command.
     */
    public function compileFullText(Blueprint $blueprint, Fluent $command): string
    {
        $tableName = $this->wrapTable($blueprint);
        $columns = $command->columns;
        $indexBaseName = $command->index;
        $preferenceName = $indexBaseName . '_preference';

        $sqlStatements = [];

        foreach ($columns as $key => $column) {
            $indexName = $indexBaseName;
            $parametersIndex = '';

            if (count($columns) > 1) {
                $indexName .= "_{$key}";
                $parametersIndex = "datastore {$preferenceName} ";
            }

            $parametersIndex .= 'sync(on commit)';

            $sql = "execute immediate 'create index {$indexName} on {$tableName} ({$column}) indextype is 
                ctxsys.context parameters (''{$parametersIndex}'')';";

            $sqlStatements[] = $sql;
        }

        return 'begin ' . implode(' ', $sqlStatements) . ' end;';
    }

    /**
     * Wrap a table in keyword identifiers.
     */
    public function wrapTable(mixed $table): string
    {
        return str_replace('"', '', parent::wrapTable(
            $table instanceof Blueprint ? $table->getTable() : $table
        ));
    }

    /**
     * Wrap a value in keyword identifiers.
     *
     * @param bool $prefixAlias
     */
    public function wrap(Expression|Fluent|string $value, $prefixAlias = false): string
    {
        if ($this->isExpression($value)) {
            return (string) $this->getValue($value);
        }

        return parent::wrap(
            $value instanceof Fluent ? strtoupper((string) $value->name) : strtoupper($value),
            $prefixAlias
        );
    }

    /**
     * Get the schema prefix.
     */
    public function getSchemaPrefix(): string
    {
        return ! empty($this->schemaPrefix) ? $this->schemaPrefix . '.' : '';
    }

    /**
     * Get max length.
     */
    public function getMaxLength(): int
    {
        return ! empty($this->maxLength) ? $this->maxLength : 30;
    }

    /**
     * Set the schema prefix.
     */
    public function setSchemaPrefix(string $prefix): void
    {
        $this->schemaPrefix = $prefix;
    }

    /**
     * Set max length.
     */
    public function setMaxLength(int $length): void
    {
        $this->maxLength = $length;
    }

    /**
     * Compile the query to determine if a table exists.
     */
    public function compileTableExists(): string
    {
        return 'select * from all_tables where upper(owner) = upper(?) and upper(table_name) = upper(?)';
    }

    /**
     * Compile the query to determine the tables.
     */
    public function compileTables(?string $schema = null): string
    {
        $ownerCondition = ! empty($schema)
            ? 'upper(t.owner) = upper(' . $this->quoteString($schema) . ')'
            : 't.owner = user';

        return 'select lower(t.table_name) as "name", lower(t.owner) as "schema", '
            . 'c.comments as "comment" '
            . 'from all_tables t '
            . 'left join all_tab_comments c on t.owner = c.owner and t.table_name = c.table_name '
            . "where {$ownerCondition} and t.secondary = 'N' "
            . 'order by t.table_name';
    }

    /**
     * Compile the SQL needed to retrieve all table names.
     */
    public function compileGetAllTables(array $schemas = []): string
    {
        if (! empty($schemas)) {
            $owners = implode(', ', array_map(fn (string $schema) => 'upper(' . $this->quoteString($schema) . ')', $schemas));

            return "select table_name from all_tables where upper(owner) in ({$owners}) and secondary = 'N' order by table_name";
        }

        return "select table_name from user_tables where secondary = 'N' order by table_name";
    }

    /**
     * Compile the query to determine the views.
     */
    public function compileViews(?string $schema = null): string
    {
        $ownerCondition = ! empty($schema)
            ? 'upper(owner) = upper(' . $this->quoteString($schema) . ')'
            : 'owner = user';

        return 'select lower(view_name) as "name", lower(owner) as "schema", text as "definition" '
            . "from all_views where {$ownerCondition} order by view_name";
    }

    /**
     * Compile the SQL needed to retrieve all view names.
     */
    public function compileGetAllViews(array $schemas = []): string
    {
        if (! empty($schemas)) {
            $owners = implode(', ', array_map(fn (string $schema) => 'upper(' . $this->quoteString($schema) . ')', $schemas));

            return "select view_name from all_views where upper(owner) in ({$owners}) order by view_name";
        }

        return 'select view_name from user_views order by view_name';
    }

    /**
     * Compile the SQL needed to drop all views.
     */
    public function compileDropAllViews(array $views = []): string
    {
        if (! empty($views)) {
            $statements = array_map(
                fn (string $view) => "EXECUTE IMMEDIATE 'DROP VIEW ' || '\"' || upper(" . $this->quoteString($view) . ") || '\"';",
                $views
            );

            return 'BEGIN ' . implode(' ', $statements) . ' END;';
        }

        return "BEGIN FOR v IN (SELECT view_name FROM user_views) LOOP EXECUTE IMMEDIATE ('DROP VIEW \"' || v.view_name || '\"'); END LOOP; END;";
    }

    /**
     * Compile the SQL needed to drop all user-defined types.
     */
    public function compileDropAllTypes(array $types = []): string
    {
        if (! empty($types)) {
            $statements = array_map(
                fn (string $type) => "EXECUTE IMMEDIATE 'DROP TYPE ' || '\"' || upper(" . $this->quoteString($type) . ") || '\" FORCE';",
                $types
            );

            return 'BEGIN ' . implode(' ', $statements) . ' END;';
        }

        return "BEGIN FOR t IN (SELECT type_name FROM user_types) LOOP EXECUTE IMMEDIATE ('DROP TYPE \"' || t.type_name || '\" FORCE'); END LOOP; END;";
    }

    /**
     * Compile the query to determine the columns for all tables in a schema.
     */
    public function compileColumns(): string
    {
        return 'select t.owner as table_schema, t.table_name as table_name, t.column_name as column_name, '
            . 't.column_id as ordinal_position, t.data_default as column_default, t.nullable as is_nullable, '
            . 't.data_type as data_type, c.comments as column_comment '
            . 'from all_tab_cols t '
            . 'left join all_col_comments c on t.owner = c.owner and t.table_name = c.table_name and t.column_name = c.column_name '
            . "where upper(t.owner) = upper(?) and t.hidden_column = 'NO' "
            . 'order by t.table_name, t.column_id';
    }

    /**
     * Compile the query to determine the indexes for a table.
     */
    public function compileIndexes(string $schema, string $table): string
    {
        return sprintf(
            'select lower(i.index_name) as "name", '
            . "listagg(lower(ic.column_name), ',') within group (order by ic.column_position) as \"columns\", "
            . 'lower(i.index_type) as "type", '
            . "case when i.uniqueness = 'UNIQUE' then 1 else 0 end as \"unique\", "
            . "case when c.constraint_type = 'P' then 1 else 0 end as \"primary\" "
            . 'from all_indexes i '
            . 'join all_ind_columns ic on i.owner = ic.index_owner and i.index_name = ic.index_name '
            . "left join all_constraints c on i.owner = c.owner and i.table_name = c.table_name and i.index_name = c.index_name and c.constraint_type = 'P' "
            . 'where upper(i.table_owner) = upper(%s) and upper(i.table_name) = upper(%s) '
            . 'group by i.index_name, i.index_type, i.uniqueness, c.constraint_type '
            . 'order by i.index_name',
            $this->quoteString($schema),
            $this->quoteString($table)
        );
    }

    /**
     * Compile the query to determine the foreign keys for a table.
     */
    public function compileForeignKeys(string $schema, string $table): string
    {
        return sprintf(
            'select lower(c.constraint_name) as "name", '
            . "listagg(lower(cc.column_name), ',') within group (order by cc.position) as \"columns\", "
            . 'lower(r.owner) as "foreign_schema", '
            . 'lower(r.table_name) as "foreign_table", '
            . "listagg(lower(rc.column_name), ',') within group (order by rc.position) as \"foreign_columns\", "
            . 'null as "on_update", '
            . 'lower(c.delete_rule) as "on_delete" '
            . 'from all_constraints c '
            . 'join all_cons_columns cc on c.owner = cc.owner and c.constraint_name = cc.constraint_name '
            . 'join all_constraints r on c.r_owner = r.owner and c.r_constraint_name = r.constraint_name '
            . 'join all_cons_columns rc on r.owner = rc.owner and r.constraint_name = rc.constraint_name and cc.position = rc.position '
            . "where c.constraint_type = 'R' and upper(c.owner) = upper(%s) and upper(c.table_name) = upper(%s) "
            . 'group by c.constraint_name, r.owner, r.table_name, c.delete_rule '
            . 'order by c.constraint_name',
            $this->quoteString($schema),
            $this->quoteString($table)
        );
    }

    /**
     * Compile the SQL statement to enable foreign key constraints.
     */
    public function compileEnableForeignKeyConstraints(): string
    {
        return "BEGIN FOR c IN (SELECT table_name, constraint_name FROM user_constraints WHERE constraint_type = 'R' AND status = 'DISABLED') LOOP EXECUTE IMMEDIATE 'ALTER TABLE \"' || c.table_name || '\" ENABLE CONSTRAINT \"' || c.constraint_name || '\"'; END LOOP; END;";
    }

    /**
     * Compile the SQL statement to disable foreign key constraints.
     */
    public function compileDisableForeignKeyConstraints(): string
    {
        return "BEGIN FOR c IN (SELECT table_name, constraint_name FROM user_constraints WHERE constraint_type = 'R' AND status = 'ENABLED') LOOP EXECUTE IMMEDIATE 'ALTER TABLE \"' || c.table_name || '\" DISABLE CONSTRAINT \"' || c.constraint_name || '\"'; END LOOP; END;";
    }

    public function compileAutoIncrementStartingValues(Blueprint $blueprint): array
    {
        return collect($blueprint->autoIncrementingStartingValues())->map(function ($value, $column) use ($blueprint) {
            return 'alter sequence ' . $blueprint->getTable() . '_' . $column . '_seq restart with ' . $value;
        })->all();
    }

    /**
     * Compile the query to determine the list of columns.
     */
    public function compileColumnExists(string $database, string $table): string
    {
        return "select column_name from all_tab_cols where upper(owner) = upper('{$database}') and upper(table_name) = upper('{$table}')";
    }

    /**
     * Compile an add column command.
     */
    public function compileAdd(Blueprint $blueprint, Fluent $command): string
    {
        $columns = implode(', ', $this->getColumns($blueprint));

        $sql = 'alter table ' . $this->wrapTable($blueprint) . " add ( {$columns}";

        $sql .= $this->addPrimaryKeys($blueprint);

        return $sql .= ' )';
    }

    /**
     * Compile a primary key command.
     */
    public function compilePrimary(Blueprint $blueprint, Fluent $command): string
    {
        $create = $this->getCommandByName($blueprint, 'create');

        if (is_null($create)) {
            $columns = $this->columnize($command->columns);

            $table = $this->wrapTable($blueprint);

            return "alter table {$table} add constraint {$command->index} primary key ({$columns})";
        }

        return '';
    }

    /**
     * Compile a foreign key command.
     */
    public function compileForeign(Blueprint $blueprint, Fluent $command): string
    {
        $create = $this->getCommandByName($blueprint, 'create');

        if (is_null($create)) {
            $table = $this->wrapTable($blueprint);

            $on = $this->wrapTable($command->on);

            // We need to prepare several of the elements of the foreign key definition
            // before we can create the SQL, such as wrapping the tables and convert
            // an array of columns to comma-delimited strings for the SQL queries.
            $columns = $this->columnize($command->columns);

            $onColumns = $this->columnize((array) $command->references);

            $sql = "alter table {$table} add constraint {$command->index} ";

            $sql .= "foreign key ( {$columns} ) references {$on} ( {$onColumns} )";

            // Once we have the basic foreign key creation statement constructed we can
            // build out the syntax for what should happen on an update or delete of
            // the affected columns, which will get something like "cascade", etc.
            if (! is_null($command->onDelete)) {
                $sql .= " on delete {$command->onDelete}";
            }

            return $sql;
        }

        return '';
    }

    /**
     * Compile a unique key command.
     */
    public function compileUnique(Blueprint $blueprint, Fluent $command): string
    {
        return 'alter table ' . $this->wrapTable($blueprint) . " add constraint {$command->index} unique ( " . $this->columnize($command->columns) . ' )';
    }

    /**
     * Compile a plain index key command.
     */
    public function compileIndex(Blueprint $blueprint, Fluent $command): string
    {
        return "create index {$command->index} on " . $this->wrapTable($blueprint) . ' ( ' . $this->columnize($command->columns) . ' )';
    }

    /**
     * Compile a drop table command.
     */
    public function compileDrop(Blueprint $blueprint, Fluent $command): string
    {
        return 'drop table ' . $this->wrapTable($blueprint);
    }

    /**
     * Compile the SQL needed to drop all tables.
     */
    public function compileDropAllTables(): string
    {
        $compiledStatements = '';

        $compiledStatements .= 'BEGIN';

        // Drop all tables
        $compiledStatements .= '
        FOR c IN (SELECT table_name FROM user_tables WHERE secondary = \'N\') LOOP
            EXECUTE IMMEDIATE (\'DROP TABLE "\' || c.table_name || \'" CASCADE CONSTRAINTS\');
        END LOOP;';

        // Drop all sequences
        $compiledStatements .= '
        FOR s IN (SELECT sequence_name FROM user_sequences) LOOP
            EXECUTE IMMEDIATE (\'DROP SEQUENCE \' || s.sequence_name);
        END LOOP;';

        $compiledStatements .= 'END;';

        return $compiledStatements;
    }

    /**
     * Compile a drop table (if exists) command.
     */
    public function compileDropIfExists(Blueprint $blueprint, Fluent $command): string
    {
        $table = $this->wrapTable($blueprint);

        return "declare c int;
            begin
               select count(*) into c from user_tables where table_name = upper('{$table}');
               if c > 0 then
                  execute immediate 'drop table {$table}';
               end if;
            end;";
    }

    /**
     * Compile a drop column command.
     */
    public function compileDropColumn(Blueprint $blueprint, Fluent $command): string
    {
        $columns = $this->wrapArray($command->columns);

        $table = $this->wrapTable($blueprint);

        return 'alter table ' . $table . ' drop ( ' . implode(', ', $columns) . ' )';
    }

    /**
     * Compile a drop primary key command.
     */
    public function compileDropPrimary(Blueprint $blueprint, Fluent $command): string
    {
        return $this->dropConstraint($blueprint, $command, 'primary');
    }

    /**
     * Compile a drop unique key command.
     */
    public function compileDropUnique(Blueprint $blueprint, Fluent $command): string
    {
        return $this->dropConstraint($blueprint, $command, 'unique');
    }

    /**
     * Compile a drop index command.
     */
    public function compileDropIndex(Blueprint $blueprint, Fluent $command): string
    {
        return $this->dropConstraint($blueprint, $command, 'index');
    }

    /**
     * Compile a drop foreign key command.
     */
    public function compileDropForeign(Blueprint $blueprint, Fluent $command): string
    {
        return $this->dropConstraint($blueprint, $command, 'foreign');
    }

    /**
     * Compile a rename table command.
     */
    public function compileRename(Blueprint $blueprint, Fluent $command): string
    {
        $from = $this->wrapTable($blueprint);

        return "alter table {$from} rename to " . $this->wrapTable($command->to);
    }

    public function compileColumnListing(): string
    {
        return "select
                '' as column_key,
                t.column_name as column_name,
                t.data_type as data_type,
                c.comments as column_comment,
                '' as extra,
                t.data_length,
                t.char_length,
                t.data_default as data_default,
                nvl(t.data_type_mod, data_type) as type_name,
                    -- 转换为MySQL data_type格式
                CASE 
                    -- 数值类型
                    WHEN data_type = 'NUMBER' AND data_scale = 0 AND data_precision IS NOT NULL AND data_precision <= 2 THEN 'tinyint'
                    WHEN data_type = 'NUMBER' AND data_scale = 0 AND data_precision IS NOT NULL AND data_precision <= 4 THEN 'smallint'
                    WHEN data_type = 'NUMBER' AND data_scale = 0 AND data_precision IS NOT NULL AND data_precision <= 9 THEN 'int'
                    WHEN data_type = 'NUMBER' AND data_scale = 0 AND data_precision IS NOT NULL AND data_precision <= 18 THEN 'bigint'
                    WHEN data_type = 'NUMBER' THEN 'decimal'
                    WHEN data_type = 'BINARY_FLOAT' THEN 'float'
                    WHEN data_type = 'BINARY_DOUBLE' THEN 'double'
                    
                    -- 字符类型
                    WHEN data_type = 'CHAR' THEN 'char'
                    WHEN data_type = 'VARCHAR2' THEN 'varchar'
                    WHEN data_type = 'NCHAR' THEN 'char'
                    WHEN data_type = 'NVARCHAR2' THEN 'varchar'
                    WHEN data_type IN ('CLOB', 'LONG', 'NCLOB') THEN 'longtext'
                    
                    -- 日期时间类型
                    WHEN data_type = 'DATE' THEN 'datetime'
                    WHEN data_type LIKE 'TIMESTAMP%' THEN 'datetime'
                    
                    -- 二进制类型
                    WHEN data_type = 'RAW' THEN 'varbinary'
                    WHEN data_type IN ('BLOB', 'LONG RAW') THEN 'longblob'
                    WHEN data_type = 'BFILE' THEN 'varchar'
                    
                    -- 特殊类型
                    WHEN data_type IN ('ROWID', 'UROWID') THEN 'char'
                    WHEN data_type = 'XMLTYPE' THEN 'longtext'
                    WHEN data_type = 'JSON' THEN 'json'
                    
                    -- 默认处理
                    ELSE 'text'
                END AS mysql_data_type,
                CASE 
                    -- 数值类型转换
                    WHEN data_type = 'NUMBER' AND data_scale = 0 AND data_precision IS NOT NULL AND data_precision <= 2 THEN 'TINYINT'
                    WHEN data_type = 'NUMBER' AND data_scale = 0 AND data_precision IS NOT NULL AND data_precision <= 4 THEN 'SMALLINT'
                    WHEN data_type = 'NUMBER' AND data_scale = 0 AND data_precision IS NOT NULL AND data_precision <= 9 THEN 'INT'
                    WHEN data_type = 'NUMBER' AND data_scale = 0 AND data_precision IS NOT NULL AND data_precision <= 18 THEN 'BIGINT'
                    WHEN data_type = 'NUMBER' AND data_scale > 0 THEN 'DECIMAL(' || data_precision || ',' || data_scale || ')'
                    WHEN data_type = 'NUMBER' THEN 'DECIMAL(38)'
                    WHEN data_type = 'BINARY_FLOAT' THEN 'FLOAT'
                    WHEN data_type = 'BINARY_DOUBLE' THEN 'DOUBLE'
                    
                    -- 字符类型转换
                    WHEN data_type = 'CHAR' THEN 'CHAR(' || data_length || ')'
                    WHEN data_type = 'VARCHAR2' THEN 'VARCHAR(' || data_length || ')'
                    WHEN data_type = 'NCHAR' THEN 'CHAR(' || char_length || ') CHARACTER SET utf8mb4'
                    WHEN data_type = 'NVARCHAR2' THEN 'VARCHAR(' || char_length || ') CHARACTER SET utf8mb4'
                    WHEN data_type IN ('CLOB', 'LONG') THEN 'LONGTEXT'
                    WHEN data_type = 'NCLOB' THEN 'LONGTEXT CHARACTER SET utf8mb4'
                    
                    -- 日期时间类型转换
                    WHEN data_type = 'DATE' THEN 'DATETIME'
                    WHEN data_type LIKE 'TIMESTAMP%' AND data_type NOT LIKE '%WITH TIME ZONE%' THEN 
                        'DATETIME(' || NVL(data_scale, 0) || ')'
                    WHEN data_type LIKE 'TIMESTAMP%' AND data_type LIKE '%WITH TIME ZONE%' THEN 
                        'DATETIME(' || NVL(data_scale, 0) || ') -- TIME ZONE: Stored separately'
                    
                    -- 二进制类型转换
                    WHEN data_type = 'RAW' THEN 'VARBINARY(' || data_length || ')'
                    WHEN data_type IN ('BLOB', 'LONG RAW') THEN 'LONGBLOB'
                    WHEN data_type = 'BFILE' THEN 'VARCHAR(4000) -- EXTERNAL FILE REFERENCE'
                    
                    -- 特殊类型
                    WHEN data_type IN ('ROWID', 'UROWID') THEN 'CHAR(18)'
                    WHEN data_type = 'XMLTYPE' THEN 'LONGTEXT'
                    WHEN data_type = 'JSON' THEN 'JSON'
                    
                    -- 默认处理
                    ELSE 'TEXT'
                END AS mysql_type_name
            from all_tab_cols t
            left join all_col_comments c on t.owner = c.owner and t.table_name = c.table_name AND t.column_name = c.column_name
            where  upper(t.owner) = upper(?)
                and upper(t.table_name) = upper(?)
            order by
                t.column_id";
    }

    /**
     * Get the primary key syntax for a table creation statement.
     */
    protected function addPrimaryKeys(Blueprint $blueprint): string
    {
        $primary = $this->getCommandByName($blueprint, 'primary');

        if (! is_null($primary)) {
            $columns = $this->columnize($primary->columns);

            return ", constraint {$primary->index} primary key ( {$columns} )";
        }

        return '';
    }

    /**
     * Compile the blueprint's column definitions.
     */
    protected function getColumns(Blueprint $blueprint): array
    {
        $columns = [];

        foreach ($blueprint->getAddedColumns() as $column) {
            // Each of the column types have their own compiler functions which are tasked
            // with turning the column definition into its SQL format for this platform
            // used by the connection. The column's modifiers are compiled and added.
            $sql = $this->wrap($column) . ' ' . $this->getType($column);

            $columns[] = $this->addModifiers($sql, $blueprint, $column);
        }

        return $columns;
    }

    /**
     * Get the foreign key syntax for a table creation statement.
     */
    protected function addForeignKeys(Blueprint $blueprint): string
    {
        $sql = '';

        $foreigns = $this->getCommandsByName($blueprint, 'foreign');

        // Once we have all the foreign key commands for the table creation statement
        // we'll loop through each of them and add them to the create table SQL we
        // are building
        foreach ($foreigns as $foreign) {
            $on = $this->wrapTable($foreign->on);

            $columns = $this->columnize($foreign->columns);

            $onColumns = $this->columnize((array) $foreign->references);

            $sql .= ", constraint {$foreign->index} foreign key ( {$columns} ) references {$on} ( {$onColumns} )";

            // Once we have the basic foreign key creation statement constructed we can
            // build out the syntax for what should happen on an update or delete of
            // the affected columns, which will get something like "cascade", etc.
            if (! is_null($foreign->onDelete)) {
                $sql .= " on delete {$foreign->onDelete}";
            }
        }

        return $sql;
    }

    protected function typeChar(Fluent $column): string
    {
        return "char({$column->length})";
    }

    protected function typeString(Fluent $column): string
    {
        return "varchar2({$column->length})";
    }

    protected function typeNvarchar2(Fluent $column): string
    {
        return "nvarchar2({$column->length})";
    }

    protected function typeText(Fluent $column): string
    {
        return 'clob';
    }

    protected function typeMediumText(Fluent $column): string
    {
        return 'clob';
    }

    protected function typeLongText(Fluent $column): string
    {
        return 'clob';
    }

    protected function typeInteger(Fluent $column): string
    {
        $length = $column->length ?: 10;

        return "number({$length},0)";
    }

    protected function typeBigInteger(Fluent $column): string
    {
        $length = $column->length ?: 19;

        return "number({$length},0)";
    }

    protected function typeMediumInteger(Fluent $column): string
    {
        $length = $column->length ?: 7;

        return "number({$length},0)";
    }

    protected function typeSmallInteger(Fluent $column): string
    {
        $length = $column->length ?: 5;

        return "number({$length},0)";
    }

    protected function typeTinyInteger(Fluent $column): string
    {
        $length = $column->length ?: 3;

        return "number({$length},0)";
    }

    protected function typeFloat(Fluent $column): string
    {
        return "number({$column->total}, {$column->places})";
    }

    protected function typeDouble(Fluent $column): string
    {
        return "number({$column->total}, {$column->places})";
    }

    protected function typeDecimal(Fluent $column): string
    {
        return "number({$column->total}, {$column->places})";
    }

    protected function typeBoolean(Fluent $column): string
    {
        return 'char(1)';
    }

    protected function typeEnum(Fluent $column): string
    {
        $length = $column->length ?: 255;

        return "varchar2({$length})";
    }

    protected function typeDate(Fluent $column): string
    {
        return 'date';
    }

    protected function typeDateTime(Fluent $column): string
    {
        return 'date';
    }

    protected function typeTime(Fluent $column): string
    {
        return 'date';
    }

    protected function typeTimestamp(Fluent $column): string
    {
        return 'timestamp';
    }

    protected function typeTimestampTz(Fluent $column): string
    {
        return 'timestamp with time zone';
    }

    protected function typeBinary(Fluent $column): string
    {
        return 'blob';
    }

    protected function typeUuid(Fluent $column): string
    {
        return 'char(36)';
    }

    protected function typeIpAddress(Fluent $column): string
    {
        return 'varchar(45)';
    }

    protected function typeMacAddress(Fluent $column): string
    {
        return 'varchar(17)';
    }

    protected function typeJson(Fluent $column): string
    {
        return 'clob';
    }

    protected function typeJsonb(Fluent $column): string
    {
        return 'clob';
    }

    /**
     * Get the SQL for a nullable column modifier.
     */
    protected function modifyNullable(Blueprint $blueprint, Fluent $column): string
    {
        // check if field is declared as enum
        $enum = '';
        if (count((array) $column->allowed) > 0) {
            $columnName = $this->wrapValue($column->name);
            $enum = " check ({$columnName} in ('" . implode("', '", $column->allowed) . "'))";
        }

        $null = $column->nullable ? ' null' : ' not null';
        $null .= $enum;

        if (! is_null($column->default)) {
            return ' default ' . $this->getDefaultValue($column->default) . $null;
        }

        return $null;
    }

    /**
     * Get the SQL for a default column modifier.
     */
    protected function modifyDefault(Blueprint $blueprint, Fluent $column): string
    {
        // implemented @modifyNullable
        return '';
    }

    /**
     * Get the SQL for an auto-increment column modifier.
     */
    protected function modifyIncrement(Blueprint $blueprint, Fluent $column): ?string
    {
        if (in_array($column->type, $this->serials, true) && $column->autoIncrement) {
            $blueprint->primary($column->name);
        }

        return null;
    }

    private function dropConstraint(Blueprint $blueprint, Fluent $command, string $type): string
    {
        $table = $this->wrapTable($blueprint);

        $index = substr((string) $command->index, 0, $this->getMaxLength());

        if ($type === 'index') {
            return "drop index {$index}";
        }

        return "alter table {$table} drop constraint {$index}";
    }
}
