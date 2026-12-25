<?php

declare(strict_types=1);

namespace Hyperf\Database\Oracle;

use Exception;
use Hyperf\Database\Connection;
use Hyperf\Database\Oracle\Query\Grammars\OracleGrammar as QueryGrammar;
use Hyperf\Database\Oracle\Query\OracleBuilder as OracleQueryBuilder;
use Hyperf\Database\Oracle\Query\Processors\OracleProcessor;
use Hyperf\Database\Oracle\Schema\Grammars\OracleGrammar as SchemaGrammar;
use Hyperf\Database\Oracle\Schema\OracleBuilder as OracleSchemaBuilder;
use Hyperf\Database\Oracle\Schema\Sequence;
use Hyperf\Database\Oracle\Schema\Trigger;
use Hyperf\Stringable\Str;
use PDOStatement;
use RuntimeException;
use Throwable;

class OracleSqlConnection extends Connection
{
    protected ?Sequence $sequence = null;

    protected ?Trigger $trigger = null;

    /**
     * Begin a fluent query against a database table.
     *
     * @param mixed $table
     */
    public function table($table, ?string $as = null): OracleQueryBuilder
    {
        return $this->query()->from($table, $as);
    }

    /**
     * Get a new query builder instance.
     */
    public function query(): OracleQueryBuilder
    {
        return new OracleQueryBuilder(
            $this,
            $this->getQueryGrammar(),
            $this->getPostProcessor()
        );
    }

    /**
     * Get a schema builder instance for the connection.
     */
    public function getSchemaBuilder(): OracleSchemaBuilder
    {
        if (is_null($this->schemaGrammar)) {
            $this->useDefaultSchemaGrammar();
        }

        return new OracleSchemaBuilder($this);
    }

    /**
     * Get the sequence instance for the connection.
     */
    public function getSequence(): Sequence
    {
        if ($this->sequence === null) {
            $this->sequence = new Sequence($this);
        }

        return $this->sequence;
    }

    /**
     * Set the sequence instance for the connection.
     */
    public function setSequence(Sequence $sequence): static
    {
        $this->sequence = $sequence;

        return $this;
    }

    /**
     * Get the trigger instance for the connection.
     */
    public function getTrigger(): Trigger
    {
        if ($this->trigger === null) {
            $this->trigger = new Trigger($this);
        }

        return $this->trigger;
    }

    /**
     * Create an Oracle sequence.
     */
    public function createSequence(?string $name): bool
    {
        return $this->getSequence()->create($name);
    }

    /**
     * Drop an Oracle sequence.
     */
    public function dropSequence(?string $name): bool
    {
        return $this->getSequence()->drop($name);
    }

    /**
     * Check if an Oracle sequence exists.
     */
    public function checkSequence(?string $name): bool
    {
        return $this->getSequence()->exists($name);
    }

    /**
     * Bind values to their parameters in the given statement.
     */
    public function bindValues(PDOStatement $statement, array $bindings): void
    {
        foreach ($bindings as $key => $value) {
            $statement->bindValue(
                is_string($key) ? $key : $key + 1,
                $value
            );
        }
    }

    /**
     * Determine if the given database exception was caused by a unique constraint violation.
     */
    protected function isUniqueConstraintError(Exception $exception): bool
    {
        return str_contains($exception->getMessage(), 'ORA-00001');
    }

    /**
     * Determine if the given exception was caused by a lost connection.
     */
    protected function causedByLostConnection(Throwable $e): bool
    {
        if (parent::causedByLostConnection($e)) {
            return true;
        }

        return Str::contains($e->getMessage(), [
            'ORA-03113',
            'ORA-03114',
            'ORA-03135',
            'ORA-01089',
            'ORA-02396',
            'ORA-12537',
            'ORA-12541',
            'ORA-12571',
        ]);
    }

    /**
     * Get the default query grammar instance.
     */
    protected function getDefaultQueryGrammar(): QueryGrammar
    {
        $grammar = new QueryGrammar();

        if (! empty($this->config['prefix_schema'])) {
            $grammar->setSchemaPrefix((string) $this->config['prefix_schema']);
        }

        if (! empty($this->config['max_length'])) {
            $grammar->setMaxLength((int) $this->config['max_length']);
        }

        return $this->withTablePrefix($grammar);
    }

    /**
     * Get the default schema grammar instance.
     */
    protected function getDefaultSchemaGrammar(): SchemaGrammar
    {
        $grammar = new SchemaGrammar();

        if (! empty($this->config['prefix_schema'])) {
            $grammar->setSchemaPrefix((string) $this->config['prefix_schema']);
        }

        if (! empty($this->config['max_length'])) {
            $grammar->setMaxLength((int) $this->config['max_length']);
        }

        return $this->withTablePrefix($grammar);
    }

    /**
     * Get the default post processor instance.
     */
    protected function getDefaultPostProcessor(): OracleProcessor
    {
        return new OracleProcessor();
    }

    /**
     * Get the Doctrine DBAL driver.
     */
    protected function getDoctrineDriver()
    {
        if (class_exists(\Doctrine\DBAL\Driver\OCI8\Driver::class)) {
            return new \Doctrine\DBAL\Driver\OCI8\Driver();
        }

        if (class_exists(\Doctrine\DBAL\Driver\PDO\OCI\Driver::class)) {
            return new \Doctrine\DBAL\Driver\PDO\OCI\Driver();
        }

        throw new RuntimeException('Doctrine DBAL Oracle driver is not available. Please install "doctrine/dbal".');
    }
}
