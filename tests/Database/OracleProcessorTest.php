<?php

declare(strict_types=1);

namespace HyperfTest\Database\Oracle\Tests\Database;

use Hyperf\Database\Oracle\OracleSqlConnection;
use Hyperf\Database\Oracle\Query\Grammars\OracleGrammar;
use Hyperf\Database\Oracle\Query\OracleBuilder;
use Hyperf\Database\Oracle\Query\Processors\OracleProcessor;
use Mockery as m;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class OracleProcessorTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function testProcessInsertGetIdWorksWithoutModelAndLogsElapsedMs(): void
    {
        $statement = m::mock(PDOStatement::class);
        $statement->shouldReceive('bindParam')->once()->with(1, 'alice@example.com', PDO::PARAM_STR);
        $statement->shouldReceive('bindParam')->once()->with(2, m::any(), PDO::PARAM_INT, 20)->andReturnUsing(
            static function ($param, &$id): bool {
                $id = 42;

                return true;
            }
        );
        $statement->shouldReceive('execute')->once()->andReturn(true);

        $pdo = m::mock(PDO::class);
        $pdo->shouldReceive('prepare')
            ->once()
            ->with('insert into "USERS" ("EMAIL") values (?) returning "ID" into ?')
            ->andReturn($statement);

        $connection = new OracleSqlConnection($pdo, 'ORCL');
        $connection->enableQueryLog();

        $builder = $connection->table('users');
        $id = $builder->insertGetId(['email' => 'alice@example.com']);

        $this->assertSame(42, $id);
        $log = $connection->getQueryLog();
        $this->assertCount(1, $log);
        $this->assertLessThan(60000, $log[0]['time']);
        $this->assertGreaterThanOrEqual(0, $log[0]['time']);
    }

    public function testProcessInsertGetIdSupportsPretendMode(): void
    {
        $pdo = m::mock(PDO::class);
        $pdo->shouldNotReceive('prepare');

        $connection = new OracleSqlConnection($pdo, 'ORCL');
        $queries = $connection->pretend(static function (OracleSqlConnection $conn): void {
            $id = $conn->table('users')->insertGetId(['email' => 'pretend@example.com']);
            self::assertSame(0, $id);
        });

        $this->assertCount(1, $queries);
        $this->assertSame('insert into "USERS" ("EMAIL") values (?) returning "ID" into ?', $queries[0]['query']);
        $this->assertSame(['pretend@example.com'], $queries[0]['bindings']);
    }

    public function testSaveLobBindsValuesAndBinariesAndLogsElapsedMs(): void
    {
        $statement = m::mock(PDOStatement::class);
        $statement->shouldReceive('bindParam')->once()->with(1, 'doc.pdf', PDO::PARAM_STR);
        $statement->shouldReceive('bindParam')->once()->with(2, 'binary-content', PDO::PARAM_LOB, -1);
        $statement->shouldReceive('bindParam')->once()->with(3, m::any(), PDO::PARAM_INT, 20)->andReturnUsing(
            static function ($param, &$id): bool {
                $id = 99;

                return true;
            }
        );
        $statement->shouldReceive('execute')->once()->andReturn(true);

        $pdo = m::mock(PDO::class);
        $pdo->shouldReceive('prepare')
            ->once()
            ->with('insert into "FILES" ("NAME", "DATA") values (?, EMPTY_BLOB()) returning "DATA", "ID" into ?, ?')
            ->andReturn($statement);

        $connection = new OracleSqlConnection($pdo, 'ORCL');
        $connection->enableQueryLog();

        $builder = new OracleBuilder($connection, new OracleGrammar(), new OracleProcessor());
        $id = $builder->from('files')->insertLob(['name' => 'doc.pdf'], ['data' => 'binary-content']);

        $this->assertSame(99, $id);
        $log = $connection->getQueryLog();
        $this->assertCount(1, $log);
        $this->assertLessThan(60000, $log[0]['time']);
    }
}
