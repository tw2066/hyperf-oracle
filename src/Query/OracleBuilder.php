<?php

declare(strict_types=1);

namespace Hyperf\Database\Oracle\Query;

use Closure;
use Hyperf\Contract\Arrayable;
use Hyperf\Database\Model\Builder as ModelBuilder;
use Hyperf\Database\Model\Model;
use Hyperf\Database\Model\Relations\Relation;
use Hyperf\Database\Oracle\Query\Grammars\OracleGrammar;
use Hyperf\Database\Oracle\Query\Processors\OracleProcessor;
use Hyperf\Database\Query\Builder;
use Hyperf\Database\Query\Expression;
use InvalidArgumentException;

class OracleBuilder extends Builder
{
    /**
     * Where between columns.
     *
     * @param string $column
     * @param string $boolean
     * @param bool $not
     */
    public function whereBetweenColumns($column, array $values, $boolean = 'and', $not = false): static
    {
        $type = 'betweenColumns';

        $this->wheres[] = compact('type', 'column', 'values', 'boolean', 'not');

        return $this;
    }

    /**
     * Get the count of the total records for the paginator.
     *
     * @param array $columns
     */
    public function getCountForPagination($columns = ['*']): int
    {
        $results = $this->runPaginationCountQuery($columns);

        // Once we have run the pagination count query, we will get the resulting count and
        // take into account what type of query it was. When there is a group by we will
        // just return the count of the entire results set since that will be correct.
        if (! isset($results[0])) {
            return 0;
        }

        if (is_object($results[0])) {
            return (int) (property_exists($results[0], 'AGGREGATE') ? $results[0]->AGGREGATE : $results[0]->aggregate);
        }

        return (int) array_change_key_case((array) $results[0])['aggregate'];
    }

    /**
     * Insert a new record and get the value of the primary key.
     */
    public function insertLob(array $values, array $binaries, ?string $sequence = 'id'): int
    {
        /** @var OracleGrammar $grammar */
        $grammar = $this->grammar;
        $sql = $grammar->compileInsertLob($this, $values, $binaries, $sequence);

        $values = $this->cleanBindings($values);
        $binaries = $this->cleanBindings($binaries);

        /** @var OracleProcessor $processor */
        $processor = $this->processor;

        return $processor->saveLob($this, $sql, $values, $binaries);
    }

    /**
     * Update a new record with blob field.
     */
    public function updateLob(array $values, array $binaries, ?string $sequence = 'id'): int
    {
        $bindings = array_values(array_merge($values, $this->getBindings()));

        /** @var OracleGrammar $grammar */
        $grammar = $this->grammar;
        $sql = $grammar->compileUpdateLob($this, $values, $binaries, $sequence);

        $values = $this->cleanBindings($bindings);
        $binaries = $this->cleanBindings($binaries);

        /** @var OracleProcessor $processor */
        $processor = $this->processor;

        return $processor->saveLob($this, $sql, $values, $binaries);
    }

    /**
     * Add a "where in" clause to the query.
     * Split one WHERE IN clause into multiple clauses each
     * with up to 1000 expressions to avoid ORA-01795.
     *
     * @param string $column
     * @param mixed $values
     * @param string $boolean
     * @param bool $not
     */
    public function whereIn($column, mixed $values, $boolean = 'and', $not = false): Builder
    {
        $type = $not ? 'NotIn' : 'In';

        if ($values instanceof Arrayable) {
            $values = $values->toArray();
        }

        if (is_array($values) && count($values) > 1000) {
            $chunks = array_chunk($values, 1000);

            return $this->where(function ($query) use ($column, $chunks, $type, $not) {
                foreach ($chunks as $ch) {
                    $sqlClause = $not ? 'where' . $type : 'orWhere' . $type;
                    $query->{$sqlClause}($column, $ch);
                }
            }, null, null, $boolean);
        }

        return parent::whereIn($column, $values, $boolean, $not);
    }

    /**
     * Set the table which the query is targeting.
     *
     * @param Builder|Closure|Expression|Model|ModelBuilder|Relation|string $table
     * @param null|string $as
     */
    public function from($table, $as = null): static
    {
        if (
            $table instanceof Builder
            || $table instanceof ModelBuilder
            || $table instanceof Model
            || $table instanceof Relation
            || $table instanceof Closure
        ) {
            /** @var static */
            return $this->fromSub($table, $as);
        }

        $this->from = $as ? "{$table} {$as}" : $table;

        return $this;
    }

    /**
     * Makes "from" fetch from a subquery.
     *
     * @param Builder|Closure|ModelBuilder|string $query
     * @param string $as
     * @throws InvalidArgumentException
     */
    public function fromSub($query, $as): Builder
    {
        [$query, $bindings] = $this->createSub($query);

        $alias = ($as !== null && $as !== '') ? ' ' . $this->grammar->wrapTable($as) : '';

        return $this->fromRaw('(' . $query . ')' . $alias, $bindings);
    }

    /**
     * Add a subquery join clause to the query.
     *
     * @param Builder|Closure|ModelBuilder|string $query
     * @param string $as
     * @param Closure|string $first
     * @param null|string $operator
     * @param null|string $second
     * @param string $type
     * @param bool $where
     * @throws InvalidArgumentException
     */
    public function joinSub($query, $as, $first, $operator = null, $second = null, $type = 'inner', $where = false): Builder
    {
        [$query, $bindings] = $this->createSub($query);

        $expression = '(' . $query . ') ' . $this->grammar->wrapTable($as);

        $this->addBinding($bindings, 'join');

        return $this->join(new Expression($expression), $first, $operator, $second, $type, $where);
    }

    /**
     * Set the columns to be selected.
     *
     * @param array|mixed $columns
     */
    public function select($columns = ['*']): static
    {
        $this->bindings['select'] = [];

        return parent::select(is_array($columns) ? $columns : func_get_args());
    }

    /**
     * Clone the query.
     */
    public function clone(): static
    {
        return clone $this;
    }

    /**
     * Run a pagination count query.
     *
     * @param array $columns
     */
    protected function runPaginationCountQuery($columns = ['*']): array
    {
        if ($this->groups || $this->havings) {
            $clone = $this->cloneForPaginationCount();

            if (is_null($clone->columns) && ! empty($this->joins)) {
                $clone->select($this->from . '.*');
            }

            return $this->newQuery()
                ->from(new Expression('(' . $clone->toSql() . ')'))
                ->mergeBindings($clone)
                ->setAggregate('count', $this->withoutSelectAliases($columns))
                ->get()->all();
        }

        $without = $this->unions ? ['orders', 'limit', 'offset'] : ['columns', 'orders', 'limit', 'offset'];

        return $this->cloneWithout($without)
            ->cloneWithoutBindings($this->unions ? ['order'] : ['select', 'order'])
            ->setAggregate('count', $this->withoutSelectAliases($columns))
            ->get()->all();
    }

    /**
     * Run the query as a "select" statement against the connection.
     */
    protected function runSelect(): array
    {
        if ($this->lock) {
            $this->connection->beginTransaction();
            try {
                $result = $this->connection->select($this->toSql(), $this->getBindings(), ! $this->useWritePdo);
                $this->connection->commit();

                return $result;
            } catch (\Throwable $e) {
                $this->connection->rollBack();
                throw $e;
            }
        }

        return $this->connection->select($this->toSql(), $this->getBindings(), ! $this->useWritePdo);
    }
}
