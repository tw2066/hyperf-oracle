<?php

declare(strict_types=1);

namespace HyperfTest\Database\Oracle\Tests\Database;

use Hyperf\Database\Oracle\OracleSqlConnection;
use Hyperf\Database\Oracle\Query\Processors\OracleProcessor;
use Hyperf\Database\Oracle\Schema\Grammars\OracleGrammar;
use Hyperf\Database\Oracle\Schema\OracleAutoIncrementHelper;
use Hyperf\Database\Oracle\Schema\OracleBuilder;
use Hyperf\Database\Schema\Column;
use Mockery as m;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class OracleSchemaBuilderTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function testHasTableUsesConfiguredUsernameAsDefaultOwnerInsteadOfPublic(): void
    {
        $connection = $this->makeMockConnection([
            'username' => 'scott',
            'database' => 'ORCL',
        ]);

        $connection->shouldReceive('selectFromWriteConnection')
            ->once()
            ->with(
                'select * from all_tables where upper(owner) = upper(?) and upper(table_name) = upper(?)',
                ['scott', 'users']
            )
            ->andReturn([(object) ['table_name' => 'USERS']]);

        $builder = new OracleBuilder($connection);
        $this->assertTrue($builder->hasTable('users'));
    }

    public function testHasTableSupportsExplicitSchemaPrefix(): void
    {
        $connection = $this->makeMockConnection(['username' => 'scott']);

        $connection->shouldReceive('selectFromWriteConnection')
            ->once()
            ->with(
                'select * from all_tables where upper(owner) = upper(?) and upper(table_name) = upper(?)',
                ['hr', 'employees']
            )
            ->andReturn([]);

        $builder = new OracleBuilder($connection);
        $this->assertFalse($builder->hasTable('hr.employees'));
    }

    public function testGetColumnListingPassesTwoBindingsMatchingSqlPlaceholders(): void
    {
        $connection = $this->makeMockConnection([
            'schema' => 'APP_OWNER',
            'database' => 'ORCL',
        ]);

        $connection->shouldReceive('selectFromWriteConnection')
            ->once()
            ->with(
                m::on(static fn (string $sql): bool => substr_count($sql, '?') === 2),
                ['APP_OWNER', 'users']
            )
            ->andReturn([
                (object) ['COLUMN_NAME' => 'ID'],
                (object) ['COLUMN_NAME' => 'EMAIL'],
            ]);

        $builder = new OracleBuilder($connection);
        $this->assertSame(['id', 'email'], $builder->getColumnListing('users'));
    }

    public function testGetColumnTypeListingSupportsDatabaseArgumentAndCaseNormalization(): void
    {
        $connection = $this->makeMockConnection(['username' => 'scott']);

        $connection->shouldReceive('select')
            ->once()
            ->with(
                m::on(static fn (string $sql): bool => substr_count($sql, '?') === 2),
                ['CUSTOM_OWNER', 'orders']
            )
            ->andReturn([
                (object) [
                    'COLUMN_NAME' => 'AMOUNT',
                    'DATA_TYPE' => 'NUMBER',
                    'MYSQL_DATA_TYPE' => 'decimal',
                    'MYSQL_TYPE_NAME' => 'DECIMAL(10,2)',
                    'COLUMN_COMMENT' => 'Order amount',
                ],
            ]);

        $builder = new OracleBuilder($connection);
        $columns = $builder->getColumnTypeListing('orders', 'CUSTOM_OWNER');

        $this->assertCount(1, $columns);
        $this->assertSame('decimal', $columns[0]['data_type']);
        $this->assertSame('DECIMAL(10,2)', $columns[0]['type_name']);
        $this->assertSame('AMOUNT', $columns[0]['column_name']);
    }

    public function testGetColumnsReturnsHyperf32ColumnInstances(): void
    {
        $connection = $this->makeMockConnection(['username' => 'scott']);

        $connection->shouldReceive('selectFromWriteConnection')
            ->once()
            ->with(
                m::on(static fn (string $sql): bool => str_contains($sql, 'all_tab_cols') && substr_count($sql, '?') === 1),
                ['scott']
            )
            ->andReturn([
                (object) [
                    'TABLE_SCHEMA' => 'SCOTT',
                    'TABLE_NAME' => 'USERS',
                    'COLUMN_NAME' => 'ID',
                    'ORDINAL_POSITION' => 1,
                    'COLUMN_DEFAULT' => null,
                    'IS_NULLABLE' => 'N',
                    'DATA_TYPE' => 'NUMBER',
                    'COLUMN_COMMENT' => 'Primary Key',
                ],
                (object) [
                    'TABLE_SCHEMA' => 'SCOTT',
                    'TABLE_NAME' => 'USERS',
                    'COLUMN_NAME' => 'EMAIL',
                    'ORDINAL_POSITION' => 2,
                    'COLUMN_DEFAULT' => "'a@b.com'",
                    'IS_NULLABLE' => 'Y',
                    'DATA_TYPE' => 'VARCHAR2',
                    'COLUMN_COMMENT' => null,
                ],
            ]);

        $builder = new OracleBuilder($connection);
        $columns = $builder->getColumns();

        $this->assertCount(2, $columns);
        $this->assertInstanceOf(Column::class, $columns[0]);
        $this->assertSame('SCOTT', $columns[0]->getSchema());
        $this->assertSame('USERS', $columns[0]->getTable());
        $this->assertSame('id', $columns[0]->getName());
        $this->assertSame(1, $columns[0]->getPosition());
        $this->assertFalse($columns[0]->isNullable());
        $this->assertSame('number', $columns[0]->getType());
        $this->assertSame('Primary Key', $columns[0]->getComment());

        $this->assertTrue($columns[1]->isNullable());
        $this->assertSame('', $columns[1]->getComment());
    }

    public function testGetTablesViewsIndexesAndForeignKeys(): void
    {
        $connection = $this->makeMockConnection(['username' => 'scott']);

        $connection->shouldReceive('selectFromWriteConnection')
            ->once()
            ->with(m::on(static fn (string $sql): bool => str_contains($sql, 'from all_tables')))
            ->andReturn([(object) ['name' => 'users', 'schema' => 'scott', 'comment' => 'Users table']]);

        $connection->shouldReceive('selectFromWriteConnection')
            ->once()
            ->with(m::on(static fn (string $sql): bool => str_contains($sql, 'from all_views')))
            ->andReturn([(object) ['name' => 'active_users', 'schema' => 'scott', 'definition' => 'select * from users']]);

        $connection->shouldReceive('selectFromWriteConnection')
            ->once()
            ->with(m::on(static fn (string $sql): bool => str_contains($sql, 'from all_indexes')))
            ->andReturn([
                (object) [
                    'NAME' => 'USERS_EMAIL_UK',
                    'COLUMNS' => 'EMAIL',
                    'TYPE' => 'NORMAL',
                    'UNIQUE' => 1,
                    'PRIMARY' => 0,
                ],
            ]);

        $connection->shouldReceive('selectFromWriteConnection')
            ->once()
            ->with(m::on(static fn (string $sql): bool => str_contains($sql, 'from all_constraints')))
            ->andReturn([
                (object) [
                    'NAME' => 'ORDERS_USER_ID_FK',
                    'COLUMNS' => 'USER_ID',
                    'FOREIGN_SCHEMA' => 'SCOTT',
                    'FOREIGN_TABLE' => 'USERS',
                    'FOREIGN_COLUMNS' => 'ID',
                    'ON_UPDATE' => null,
                    'ON_DELETE' => 'CASCADE',
                ],
            ]);

        $builder = new OracleBuilder($connection);

        $tables = $builder->getTables();
        $this->assertSame('users', $tables[0]['name']);
        $this->assertSame('scott', $tables[0]['schema']);

        $this->assertTrue($builder->hasView('active_users'));

        $indexes = $builder->getIndexes('users');
        $this->assertSame('users_email_uk', $indexes[0]['name']);
        $this->assertSame(['email'], $indexes[0]['columns']);
        $this->assertTrue($indexes[0]['unique']);
        $this->assertFalse($indexes[0]['primary']);

        $fks = $builder->getForeignKeys('orders');
        $this->assertSame('orders_user_id_fk', $fks[0]['name']);
        $this->assertSame(['user_id'], $fks[0]['columns']);
        $this->assertSame('users', $fks[0]['foreign_table']);
        $this->assertSame(['id'], $fks[0]['foreign_columns']);
        $this->assertSame('cascade', $fks[0]['on_delete']);
    }

    public function testGetAllTablesAndForeignKeyConstraintToggles(): void
    {
        $connection = $this->makeMockConnection(['username' => 'scott']);

        $connection->shouldReceive('select')
            ->once()
            ->with("select table_name from all_tables where upper(owner) in (upper('scott')) and secondary = 'N' order by table_name")
            ->andReturn([(object) ['table_name' => 'USERS']]);

        $connection->shouldReceive('statement')
            ->once()
            ->with(m::on(static fn (string $sql): bool => str_contains($sql, 'DISABLE CONSTRAINT')))
            ->andReturn(true);

        $connection->shouldReceive('statement')
            ->once()
            ->with(m::on(static fn (string $sql): bool => str_contains($sql, 'ENABLE CONSTRAINT')))
            ->andReturn(true);

        $builder = new OracleBuilder($connection);
        $this->assertCount(1, $builder->getAllTables());
        $this->assertTrue($builder->disableForeignKeyConstraints());
        $this->assertTrue($builder->enableForeignKeyConstraints());
    }

    public function testAutoIncrementHelperPreservesSuffixWhenTruncatingLongNames(): void
    {
        $pdo = m::mock(PDO::class);
        $connection = new OracleSqlConnection($pdo, 'ORCL', '', ['max_length' => 30]);
        $helper = new OracleAutoIncrementHelper($connection);

        $method = new ReflectionMethod($helper, 'createObjectName');
        $seqName = $method->invoke($helper, 'app_', 'very_long_business_orders_table', 'order_item_id', 'seq');
        $trgName = $method->invoke($helper, 'app_', 'very_long_business_orders_table', 'order_item_id', 'trg');

        $this->assertSame(30, strlen($seqName));
        $this->assertStringEndsWith('_seq', $seqName);
        $this->assertSame(30, strlen($trgName));
        $this->assertStringEndsWith('_trg', $trgName);
        $this->assertNotSame($seqName, $trgName);
    }

    private function makeMockConnection(array $config = []): m\MockInterface|OracleSqlConnection
    {
        $connection = m::mock(OracleSqlConnection::class);
        $grammar = new OracleGrammar();
        $processor = new OracleProcessor();

        $connection->shouldReceive('getDriverName')->andReturn('oracle');
        $connection->shouldReceive('getSchemaGrammar')->andReturn($grammar);
        $connection->shouldReceive('getPostProcessor')->andReturn($processor);
        $connection->shouldReceive('getTablePrefix')->andReturn($config['prefix'] ?? '');
        $connection->shouldReceive('getDatabaseName')->andReturn($config['database'] ?? '');
        $connection->shouldReceive('getConfig')->andReturnUsing(
            static fn (?string $key = null) => $key === null ? $config : ($config[$key] ?? null)
        );

        return $connection;
    }
}
