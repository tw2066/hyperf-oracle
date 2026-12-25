<?php

declare(strict_types=1);

namespace HyperfTest\Database\Oracle\Integration;

use Hyperf\Database\Exception\UniqueConstraintViolationException;
use Hyperf\Database\Oracle\Connectors\OracleConnector;
use Hyperf\Database\Oracle\OracleSqlConnection;
use Hyperf\Database\Oracle\Schema\OracleBlueprint;
use Hyperf\Database\Schema\Column;
use PHPUnit\Framework\TestCase;

class OracleIntegrationTest extends TestCase
{
    private ?OracleSqlConnection $connection = null;

    private string $usersTable = 'it_hyperf_users';

    private string $ordersTable = 'it_hyperf_orders';

    private string $viewName = 'it_hyperf_active_users';

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('pdo_oci')) {
            $this->markTestSkipped('ext-pdo_oci is not installed.');
        }

        if (getenv('ORACLE_TEST_ENABLE') !== '1') {
            $this->markTestSkipped('Set ORACLE_TEST_ENABLE=1 to run real Oracle integration tests.');
        }

        $config = [
            'driver' => 'oracle',
            'host' => getenv('ORACLE_HOST') ?: '127.0.0.1',
            'port' => getenv('ORACLE_PORT') ?: '1521',
            'service_name' => getenv('ORACLE_SERVICE_NAME') ?: 'FREEPDB1',
            'database' => getenv('ORACLE_DATABASE') ?: 'FREEPDB1',
            'username' => getenv('ORACLE_USERNAME') ?: 'hyperf',
            'password' => getenv('ORACLE_PASSWORD') ?: 'hyperf_password',
            'charset' => getenv('ORACLE_CHARSET') ?: 'AL32UTF8',
            'timezone' => '+00:00',
            'prefix' => '',
            'auto_commit' => true,
        ];

        $pdo = (new OracleConnector())->connect($config);
        $this->connection = new OracleSqlConnection($pdo, $config['database'], $config['prefix'], $config);

        $this->cleanupObjects();
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            $this->cleanupObjects();
            $this->connection->disconnect();
            $this->connection = null;
        }

        parent::tearDown();
    }

    public function testConnectionAndSessionSettings(): void
    {
        $row = $this->connection->selectOne('SELECT 1 AS val, SESSIONTIMEZONE AS tz FROM DUAL');
        $data = array_change_key_case((array) $row, CASE_LOWER);

        $this->assertSame(1, (int) $data['val']);
        $this->assertSame('+00:00', trim((string) $data['tz']));
    }

    public function testSchemaLifecycleAndHyperf32Introspection(): void
    {
        $schema = $this->connection->getSchemaBuilder();

        // Dropping a non-existent table should succeed cleanly.
        $schema->dropIfExists($this->usersTable);
        $this->assertFalse($schema->hasTable($this->usersTable));

        $schema->create($this->usersTable, static function (OracleBlueprint $table): void {
            $table->increments('id');
            $table->string('email', 120)->unique();
            $table->string('name', 80)->nullable();
            $table->integer('status')->default(1);
            $table->index('status', 'it_users_status_idx');
        });

        $schema->create($this->ordersTable, function (OracleBlueprint $table): void {
            $table->increments('id');
            $table->integer('user_id');
            $table->decimal('amount', 10, 2)->default(0);
            $table->foreign('user_id', 'it_orders_user_fk')->references('id')->on($this->usersTable)->onDelete('cascade');
        });

        $this->connection->statement(
            sprintf(
                'CREATE OR REPLACE VIEW %s AS SELECT "ID", "EMAIL" FROM %s WHERE "STATUS" = 1',
                strtoupper($this->viewName),
                strtoupper($this->usersTable)
            )
        );

        $this->assertTrue($schema->hasTable($this->usersTable));
        $this->assertTrue($schema->hasTable($this->ordersTable));

        // getTables & getAllTables
        $tables = $schema->getTables();
        $tableNames = array_column($tables, 'name');
        $this->assertContains($this->usersTable, $tableNames);

        $allTables = array_map(
            static fn ($row) => strtolower((string) reset($row)),
            array_map(static fn ($row) => (array) $row, $schema->getAllTables())
        );
        $this->assertContains($this->usersTable, $allTables);

        // getViews & hasView
        $this->assertTrue($schema->hasView($this->viewName));
        $viewNames = array_column($schema->getViews(), 'name');
        $this->assertContains($this->viewName, $viewNames);

        // getColumnListing & hasColumn
        $columns = $schema->getColumnListing($this->usersTable);
        $this->assertSame(['id', 'email', 'name', 'status'], $columns);
        $this->assertTrue($schema->hasColumn($this->usersTable, 'email'));

        // getColumnTypeListing (used by gen:model)
        $typeListing = $schema->getColumnTypeListing($this->usersTable);
        $this->assertCount(4, $typeListing);
        $byCol = [];
        foreach ($typeListing as $col) {
            $byCol[strtolower((string) $col['column_name'])] = $col;
        }
        $this->assertSame('varchar', $byCol['email']['data_type']);

        // getColumns (used by Hyperf 3.2 InitTableCollectorListener)
        $schemaColumns = $schema->getColumns();
        $this->assertNotEmpty($schemaColumns);
        $this->assertInstanceOf(Column::class, $schemaColumns[0]);
        $matched = array_values(array_filter(
            $schemaColumns,
            fn (Column $c): bool => strtolower($c->getTable()) === $this->usersTable && $c->getName() === 'email'
        ));
        $this->assertCount(1, $matched);
        $this->assertFalse($matched[0]->isNullable());

        // getIndexes & hasIndex
        $indexes = $schema->getIndexes($this->usersTable);
        $this->assertNotEmpty($indexes);
        $this->assertTrue($schema->hasIndex($this->usersTable, 'it_users_status_idx'));

        // getForeignKeys
        $foreignKeys = $schema->getForeignKeys($this->ordersTable);
        $this->assertCount(1, $foreignKeys);
        $this->assertSame('it_orders_user_fk', $foreignKeys[0]['name']);
        $this->assertSame($this->usersTable, $foreignKeys[0]['foreign_table']);
        $this->assertSame(['user_id'], $foreignKeys[0]['columns']);
        $this->assertSame(['id'], $foreignKeys[0]['foreign_columns']);

        // dropIfExists cleans up table, trigger, sequence
        $schema->dropIfExists($this->ordersTable);
        $schema->dropIfExists($this->usersTable);
        $this->assertFalse($schema->hasTable($this->usersTable));
    }

    public function testCrudInsertGetIdBatchInsertAndUniqueConstraintException(): void
    {
        $schema = $this->connection->getSchemaBuilder();
        $schema->create($this->usersTable, static function (OracleBlueprint $table): void {
            $table->increments('id');
            $table->string('email', 120)->unique();
            $table->string('name', 80)->nullable();
            $table->integer('status')->default(1);
        });

        // insertGetId via auto-increment trigger + sequence
        $id1 = $this->connection->table($this->usersTable)->insertGetId([
            'email' => 'alice@example.com',
            'name' => 'Alice',
            'status' => 1,
        ]);
        $id2 = $this->connection->table($this->usersTable)->insertGetId([
            'email' => 'bob@example.com',
            'name' => 'Bob',
            'status' => 1,
        ]);

        $this->assertGreaterThan(0, $id1);
        $this->assertGreaterThan($id1, $id2);

        // Batch insert using SELECT ... FROM DUAL UNION ALL
        $inserted = $this->connection->table($this->usersTable)->insert([
            ['email' => 'carol@example.com', 'name' => 'Carol', 'status' => 1],
            ['email' => 'dave@example.com', 'name' => 'Dave', 'status' => 2],
        ]);
        $this->assertTrue($inserted);
        $this->assertSame(4, $this->connection->table($this->usersTable)->count());

        // Update & select variadic columns
        $affected = $this->connection->table($this->usersTable)
            ->where('id', $id1)
            ->update(['name' => 'Alice Updated']);
        $this->assertSame(1, $affected);

        $row = $this->connection->table($this->usersTable)
            ->select('id', 'name')
            ->where('id', $id1)
            ->first();
        $this->assertSame('Alice Updated', $row->name);

        // Unique constraint violation maps to Hyperf 3.2 UniqueConstraintViolationException
        try {
            $this->connection->table($this->usersTable)->insert([
                'email' => 'alice@example.com',
                'name' => 'Duplicate',
                'status' => 1,
            ]);
            $this->fail('Expected UniqueConstraintViolationException was not thrown.');
        } catch (UniqueConstraintViolationException $e) {
            $this->assertStringContainsString('ORA-00001', $e->getMessage());
        }

        // Delete
        $deleted = $this->connection->table($this->usersTable)->where('id', $id2)->delete();
        $this->assertSame(1, $deleted);
        $this->assertSame(3, $this->connection->table($this->usersTable)->count());
    }

    public function testPaginationOffsetUnionSubqueriesAndWhereInOver1000(): void
    {
        $schema = $this->connection->getSchemaBuilder();
        $schema->create($this->usersTable, static function (OracleBlueprint $table): void {
            $table->integer('id')->primary();
            $table->string('name', 80);
            $table->integer('status')->default(1);
        });

        $rows = [];
        for ($i = 1; $i <= 15; ++$i) {
            $rows[] = ['id' => $i, 'name' => 'User ' . $i, 'status' => $i % 2 === 0 ? 2 : 1];
        }
        $this->connection->table($this->usersTable)->insert($rows);

        // limit + offset
        $page2 = $this->connection->table($this->usersTable)
            ->orderBy('id')
            ->offset(5)
            ->limit(4)
            ->get();
        $this->assertSame([6, 7, 8, 9], array_map(static fn ($r) => (int) $r->id, $page2->all()));

        // offset only (previously broken with rownum <= offset and rn >= offset + 1)
        $after10 = $this->connection->table($this->usersTable)
            ->orderBy('id')
            ->offset(10)
            ->get();
        $this->assertSame([11, 12, 13, 14, 15], array_map(static fn ($r) => (int) $r->id, $after10->all()));

        // union + limit/offset
        $u1 = $this->connection->table($this->usersTable)->select('id')->where('id', '<=', 3);
        $u2 = $this->connection->table($this->usersTable)->select('id')->where('id', '>=', 13);
        $unionRows = $u1->union($u2)->orderBy('id')->offset(1)->limit(3)->get();
        $this->assertSame([2, 3, 13], array_map(static fn ($r) => (int) $r->id, $unionRows->all()));

        // fromSub without unsupported AS keyword
        $sub = $this->connection->table($this->usersTable)->select('id', 'status')->where('status', 1);
        $subCount = $this->connection->table($sub, 'active_sub')->count();
        $this->assertSame(8, $subCount);

        // whereIn > 1000 items (avoids ORA-01795)
        $ids = range(1, 1050);
        $inCount = $this->connection->table($this->usersTable)->whereIn('id', $ids)->count();
        $this->assertSame(15, $inCount);

        // whereIntegerNotInRaw > 1000 items (uses AND across chunks, not OR)
        $notInIds = range(10, 1050);
        $notInCount = $this->connection->table($this->usersTable)->whereIntegerNotInRaw('id', $notInIds)->count();
        $this->assertSame(9, $notInCount);
    }

    public function testTransactionsCommitAndRollback(): void
    {
        $schema = $this->connection->getSchemaBuilder();
        $schema->create($this->usersTable, static function (OracleBlueprint $table): void {
            $table->integer('id')->primary();
            $table->string('name', 80);
        });

        $this->connection->beginTransaction();
        $this->connection->table($this->usersTable)->insert(['id' => 1, 'name' => 'Rolled Back']);
        $this->connection->rollBack();
        $this->assertSame(0, $this->connection->table($this->usersTable)->count());

        $this->connection->beginTransaction();
        $this->connection->table($this->usersTable)->insert(['id' => 2, 'name' => 'Committed']);
        $this->connection->commit();
        $this->assertSame(1, $this->connection->table($this->usersTable)->count());
    }

    private function cleanupObjects(): void
    {
        if ($this->connection === null) {
            return;
        }

        try {
            $this->connection->statement(sprintf(
                "BEGIN EXECUTE IMMEDIATE 'DROP VIEW %s'; EXCEPTION WHEN OTHERS THEN IF SQLCODE != -942 THEN RAISE; END IF; END;",
                strtoupper($this->viewName)
            ));
        } catch (\Throwable) {
        }

        $schema = $this->connection->getSchemaBuilder();
        $schema->dropIfExists($this->ordersTable);
        $schema->dropIfExists($this->usersTable);
    }
}
