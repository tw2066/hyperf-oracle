<?php

declare(strict_types=1);

namespace Hyperf\Database\Oracle\Query\Grammars;

use Hyperf\Database\Connection;
use Hyperf\Database\Query\Builder;
use Hyperf\Database\Query\Expression;
use Hyperf\Database\Query\Grammars\Grammar;
use Hyperf\Stringable\Str;

use function Hyperf\Collection\last;

class OracleGrammar extends Grammar
{
    /**
     * The keyword identifier wrapper format.
     */
    protected string $wrapper = '%s';

    protected string $schemaPrefix = '';

    protected int $maxLength = 30;

    /**
     * Compile an exists statement into SQL.
     */
    public function compileExists(Builder $query): string
    {
        $q = clone $query;
        $q->columns = [];
        $q->selectRaw('1 as "exists"')
            ->whereRaw('rownum = 1');

        return $this->compileSelect($q);
    }

    /**
     * Compile a select query into SQL.
     */
    public function compileSelect(Builder $query): string
    {
        if ($query->unions && $query->aggregate) {
            return $this->compileUnionAggregate($query);
        }

        // If the query does not have any columns set, we'll set the columns to the
        // * character to just get all of the columns from the database. Then we
        // can build the query and concatenate all the pieces together as one.
        $original = $query->columns;

        if (is_null($query->columns)) {
            $query->columns = ['*'];
        }

        $components = $this->compileComponents($query);

        $unions = $components['unions'] ?? null;
        unset($components['unions']);

        // To compile the query, we'll spin through each component of the query and
        // see if that component exists. If it does we'll just call the compiler
        // function for the component which is responsible for making the SQL.
        if ($this->isPaginationable($query, $components)) {
            $sql = $this->compileAnsiOffset($query, $components);
        } else {
            $sql = trim($this->concatenate($components));
        }

        if ($query->unions && $unions !== null && $unions !== '') {
            $sql = $this->wrapUnion($sql) . ' ' . trim($unions);

            if (($query->unionLimit > 0 || $query->unionOffset > 0) && ! array_key_exists('lock', $components)) {
                $sql = $this->compileUnionPagination($query, $sql);
            }
        }

        $query->columns = $original;

        return $sql;
    }

    /**
     * Compile a "between" where clause.
     *
     * @param array $where
     */
    public function whereBetweenColumns(Builder $query, $where): string
    {
        $between = $where['not'] ? 'not between' : 'between';

        $min = $this->wrap(is_array($where['values']) ? reset($where['values']) : $where['values'][0]);

        $max = $this->wrap(is_array($where['values']) ? end($where['values']) : $where['values'][1]);

        return $this->wrap($where['column']) . ' ' . $between . ' ' . $min . ' and ' . $max;
    }

    /**
     * Compile a truncate table statement into SQL.
     */
    public function compileTruncate(Builder $query): array
    {
        return ['truncate table ' . $this->wrapTable($query->from) => []];
    }

    /**
     * Wrap a value in keyword identifiers.
     *
     * @param Expression|float|int|string $value
     * @param bool $prefixAlias
     * @return float|int|string
     */
    public function wrap($value, $prefixAlias = false)
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        return parent::wrap($value, $prefixAlias);
    }

    /**
     * Wrap a table in keyword identifiers.
     *
     * @param Expression|string $table
     */
    public function wrapTable($table): string
    {
        if ($this->isExpression($table)) {
            return (string) $this->getValue($table);
        }

        if (stripos($table, ' as ') !== false) {
            $table = (string) preg_replace('/\s+as\s+/i', ' ', $table);
        }

        $segments = explode(' ', $table);
        if (count($segments) > 1) {
            $tableName = $this->wrap($this->tablePrefix . $segments[0]) . ' ' . $segments[1];
        } else {
            $tableName = $this->wrap($this->tablePrefix . $table, true);
        }

        return $this->getSchemaPrefix() . $tableName;
    }

    /**
     * Return the schema prefix.
     */
    public function getSchemaPrefix(): string
    {
        return ! empty($this->schemaPrefix) ? $this->wrapValue($this->schemaPrefix) . '.' : '';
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
     * Compile an insert and get ID statement into SQL.
     *
     * @param array $values
     * @param null|string $sequence
     */
    public function compileInsertGetId(Builder $query, $values, $sequence = 'id'): string
    {
        if (empty($sequence)) {
            $sequence = 'id';
        }

        $backtrace = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 4)[2]['object'] ?? null;

        if ($backtrace && method_exists($backtrace, 'getModel')) {
            $model = $backtrace->getModel();
            if (isset($model->sequence) && $model->sequence && ! isset($values[$model->getKeyName()]) && $model->incrementing) {
                $values[$sequence] = null;
            }
        }

        return $this->compileInsert($query, $values) . ' returning ' . $this->wrap($sequence) . ' into ?';
    }

    /**
     * Compile an insert statement into SQL.
     */
    public function compileInsert(Builder $query, array $values): string
    {
        $table = $this->wrapTable($query->from);

        if (empty($values)) {
            return "insert into {$table} () values ()";
        }

        if (! is_array(reset($values))) {
            $values = [$values];
        }

        $columns = $this->columnize(array_keys(reset($values)));

        if (count($values) > 1) {
            $insertQueries = [];
            foreach ($values as $record) {
                $insertQueries[] = 'select ' . $this->parameterize($record) . ' from dual';
            }

            return "insert into {$table} ({$columns}) " . implode(' union all ', $insertQueries);
        }

        $parameters = '(' . $this->parameterize(reset($values)) . ')';

        return "insert into {$table} ({$columns}) values {$parameters}";
    }

    /**
     * Compile an insert with blob field statement into SQL.
     *
     * @param array $values
     * @param array $binaries
     * @param null|string $sequence
     */
    public function compileInsertLob(Builder $query, $values, $binaries, $sequence = 'id'): string
    {
        if (empty($sequence)) {
            $sequence = 'id';
        }

        $table = $this->wrapTable($query->from);

        if (! is_array(reset($values))) {
            $values = [$values];
        }

        if (! is_array(reset($binaries))) {
            $binaries = [$binaries];
        }

        $columns = $this->columnize(array_keys(reset($values)));
        $binaryColumns = $this->columnize(array_keys(reset($binaries)));
        $columns .= (empty($columns) ? '' : ', ') . $binaryColumns;

        $parameters = $this->parameterize(reset($values));
        $binaryParameters = $this->parameterize(reset($binaries));

        $value = array_fill(0, count($values), $parameters);
        $binaryValue = array_fill(0, count($binaries), str_replace('?', 'EMPTY_BLOB()', $binaryParameters));

        $value = array_merge($value, $binaryValue);
        $parameters = implode(', ', array_filter($value));

        return "insert into {$table} ({$columns}) values ({$parameters}) returning " . $binaryColumns . ', ' . $this->wrap($sequence) . ' into ' . $binaryParameters . ', ?';
    }

    /**
     * Compile an update statement into SQL.
     *
     * @param null|string $sequence
     */
    public function compileUpdateLob(Builder $query, array $values, array $binaries, $sequence = 'id'): string
    {
        if (empty($sequence)) {
            $sequence = 'id';
        }

        $table = $this->wrapTable($query->from);

        // Each one of the columns in the update statements needs to be wrapped in the
        // keyword identifiers, also a place-holder needs to be created for each of
        // the values in the list of bindings so we can make the sets statements.
        $columns = [];

        foreach ($values as $key => $value) {
            $columns[] = $this->wrap($key) . ' = ' . $this->parameter($value);
        }

        $columns = implode(', ', $columns);

        // set blob variables
        if (! is_array(reset($binaries))) {
            $binaries = [$binaries];
        }
        $binaryColumns = $this->columnize(array_keys(reset($binaries)));
        $binaryParameters = $this->parameterize(reset($binaries));

        // create EMPTY_BLOB sql for each binary
        $binarySql = [];
        foreach (array_keys(reset($binaries)) as $binaryColumn) {
            $binarySql[] = $this->wrap($binaryColumn) . ' = EMPTY_BLOB()';
        }

        // prepare binary SQLs
        $binaryClause = '';
        if (count($binarySql) > 0) {
            $binaryClause = (empty($columns) ? '' : ', ') . implode(', ', $binarySql);
        }

        // If the query has any "join" clauses, we will setup the joins on the builder
        // and compile them so we can attach them to this update, as update queries
        // can get join statements to attach to other tables when they're needed.
        $joins = '';
        if (isset($query->joins)) {
            $joins = ' ' . $this->compileJoins($query, $query->joins);
        }

        // Of course, update queries may also be constrained by where clauses so we'll
        // need to compile the where clauses and attach it to the query so only the
        // intended records are updated by the SQL statements we generate to run.
        $where = $this->compileWheres($query);

        return trim("update {$table}{$joins} set {$columns}{$binaryClause} {$where}") . ' returning ' . $binaryColumns . ', ' . $this->wrap($sequence) . ' into ' . $binaryParameters . ', ?';
    }

    /**
     * Compile the random statement into SQL.
     *
     * @param string $seed
     */
    public function compileRandom($seed): string
    {
        return 'DBMS_RANDOM.RANDOM';
    }

    /**
     * Compile a delete statement with joins into SQL.
     *
     * @param string $table
     * @param string $where
     */
    protected function compileDeleteWithJoins(Builder $query, $table, $where): string
    {
        $alias = last(explode(' as ', $table));

        $joins = $this->compileJoins($query, $query->joins);

        return "delete (select * from {$alias} {$joins} {$where})";
    }

    protected function isPaginationable(Builder $query, array $components): bool
    {
        return ($query->limit > 0 || $query->offset > 0) && ! array_key_exists('lock', $components);
    }

    /**
     * Create a full ANSI offset clause for the query.
     */
    protected function compileAnsiOffset(Builder $query, array $components): string
    {
        // Improved response time with FIRST_ROWS(n) hint for ORDER BY queries
        $connection = $query->getConnection();
        if ($connection instanceof Connection && $connection->getConfig('server_version') == '12c') {
            $components['columns'] = str_replace('select', "select /*+ FIRST_ROWS({$query->limit}) */", $components['columns']);
            $offset = $query->offset ?: 0;
            $limit = $query->limit;
            $components['limit'] = "offset {$offset} rows fetch next {$limit} rows only";

            return $this->concatenate($components);
        }

        $constraint = $this->compileRowConstraint($query);

        $sql = $this->concatenate($components);

        // We are now ready to build the final SQL query so we'll create a common table
        // expression from the query and get the records with row numbers within our
        // given limit and offset value that we just put on as a query constraint.
        return $this->compileTableExpression($sql, $constraint, $query);
    }

    /**
     * Compile pagination wrapper for union queries.
     */
    protected function compileUnionPagination(Builder $query, string $sql): string
    {
        $offset = $query->unionOffset;
        $limit = $query->unionLimit;

        return $this->compileRowNumPagination($sql, $limit, $offset);
    }

    /**
     * Compile the limit / offset row constraint for a query.
     */
    protected function compileRowConstraint(Builder $query): string
    {
        $start = ($query->offset ?? 0) + 1;
        $finish = ($query->offset ?? 0) + ($query->limit ?? 0);

        if ($query->limit == 1 && is_null($query->offset)) {
            return '= 1';
        }

        if ($query->offset && is_null($query->limit)) {
            return ">= {$start}";
        }

        return "between {$start} and {$finish}";
    }

    /**
     * Compile a common table expression for a query.
     *
     * @param string $sql
     * @param string $constraint
     */
    protected function compileTableExpression($sql, $constraint, Builder $query): string
    {
        if ($query->limit == 1 && is_null($query->offset)) {
            return "select * from ({$sql}) where rownum {$constraint}";
        }

        return $this->compileRowNumPagination($sql, $query->limit, $query->offset);
    }

    /**
     * Wrap SQL with Oracle ROWNUM pagination.
     */
    protected function compileRowNumPagination(string $sql, ?int $limit, ?int $offset): string
    {
        $start = ($offset ?? 0) + 1;

        if (! is_null($limit)) {
            $finish = ($offset ?? 0) + $limit;

            return "select t2.* from ( select rownum AS \"rn\", t1.* from ({$sql}) t1 where rownum <= {$finish}) t2 where t2.\"rn\" >= {$start}";
        }

        return "select t2.* from ( select rownum AS \"rn\", t1.* from ({$sql}) t1 ) t2 where t2.\"rn\" >= {$start}";
    }

    /**
     * Wrap a union subquery in parentheses.
     *
     * @param string $sql
     */
    protected function wrapUnion($sql): string
    {
        return '(' . $sql . ')';
    }

    /**
     * @param string $value
     */
    protected function wrapJsonSelector($value): string
    {
        [$field, $path] = $this->wrapJsonFieldAndPath($value);

        return 'json_value(' . $field . $path . ')';
    }

    /**
     * Wrap a single string in keyword identifiers.
     *
     * @param string $value
     */
    protected function wrapValue($value): string
    {
        if ($value === '*') {
            return $value;
        }

        $value = Str::upper($value);

        return '"' . str_replace('"', '""', $value) . '"';
    }

    /**
     * Compile the lock into SQL.
     *
     * @param bool|string $value
     */
    protected function compileLock(Builder $query, $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if ($value) {
            return 'for update';
        }

        return '';
    }

    /**
     * Compile the "limit" portions of the query.
     *
     * @param int $limit
     */
    protected function compileLimit(Builder $query, $limit): string
    {
        return '';
    }

    /**
     * Compile the "offset" portions of the query.
     *
     * @param int $offset
     */
    protected function compileOffset(Builder $query, $offset): string
    {
        return '';
    }

    /**
     * Compile the "union" queries attached to the main query.
     */
    protected function compileUnions(Builder $query): string
    {
        $sql = '';

        foreach ($query->unions as $union) {
            $sql .= $this->compileUnion($union);
        }

        if (! empty($query->unionOrders)) {
            $sql .= ' ' . $this->compileOrders($query, $query->unionOrders);
        }

        return trim($sql);
    }

    /**
     * Compile a "where date" clause.
     *
     * @param array $where
     */
    protected function whereDate(Builder $query, $where): string
    {
        $value = $this->parameter($where['value']);

        return "trunc({$this->wrap($where['column'])}) {$where['operator']} {$value}";
    }

    /**
     * Compile a date based where clause.
     *
     * @param string $type
     * @param array $where
     */
    protected function dateBasedWhere($type, Builder $query, $where): string
    {
        $value = $this->parameter($where['value']);

        return "extract ({$type} from {$this->wrap($where['column'])}) {$where['operator']} {$value}";
    }

    /**
     * Compile a "where not in raw" clause.
     *
     * For safety, whereIntegerInRaw ensures this method is only used with integer values.
     *
     * @param array $where
     */
    protected function whereNotInRaw(Builder $query, $where): string
    {
        if (! empty($where['values'])) {
            if (is_array($where['values']) && count($where['values']) > 1000) {
                return $this->resolveClause($where['column'], $where['values'], 'not in', 'and');
            }

            return $this->wrap($where['column']) . ' not in (' . implode(', ', $where['values']) . ')';
        }

        return '1 = 1';
    }

    /**
     * Compile a "where in raw" clause.
     *
     * For safety, whereIntegerInRaw ensures this method is only used with integer values.
     *
     * @param array $where
     */
    protected function whereInRaw(Builder $query, $where): string
    {
        if (! empty($where['values'])) {
            if (is_array($where['values']) && count($where['values']) > 1000) {
                return $this->resolveClause($where['column'], $where['values'], 'in', 'or');
            }

            return $this->wrap($where['column']) . ' in (' . implode(', ', $where['values']) . ')';
        }

        return '0 = 1';
    }

    /**
     * Compile a union aggregate query into SQL.
     */
    protected function compileUnionAggregate(Builder $query): string
    {
        $sql = $this->compileAggregate($query, $query->aggregate);

        $query->aggregate = null;

        return $sql . ' from (' . $this->compileSelect($query) . ') ' . $this->wrapTable('temp_table');
    }

    private function resolveClause(mixed $column, array $values, string $type, string $boolean = 'or'): string
    {
        $chunks = array_chunk($values, 1000);
        $wrappedColumn = $this->wrap($column);
        $clauses = [];

        foreach ($chunks as $chunk) {
            $clauses[] = "{$wrappedColumn} {$type} (" . implode(', ', $chunk) . ')';
        }

        return '(' . implode(" {$boolean} ", $clauses) . ')';
    }
}
