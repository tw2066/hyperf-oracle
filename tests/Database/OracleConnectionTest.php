<?php

declare(strict_types=1);

namespace HyperfTest\Database\Oracle\Tests\Database;

use Exception;
use Hyperf\Database\Connection;
use Hyperf\Database\Exception\UniqueConstraintViolationException;
use Hyperf\Database\Oracle\ConfigProvider;
use Hyperf\Database\Oracle\Connectors\OracleConnector;
use Hyperf\Database\Oracle\Listener\RegisterConnectorListener;
use Hyperf\Database\Oracle\OracleSqlConnection;
use Hyperf\Database\Oracle\Query\Grammars\OracleGrammar as QueryGrammar;
use Hyperf\Database\Oracle\Query\OracleBuilder as OracleQueryBuilder;
use Hyperf\Database\Oracle\Query\Processors\OracleProcessor;
use Hyperf\Database\Oracle\Schema\Grammars\OracleGrammar as SchemaGrammar;
use Hyperf\Database\Oracle\Schema\OracleBuilder as OracleSchemaBuilder;
use Hyperf\Database\Oracle\Schema\Sequence;
use Hyperf\Database\Oracle\Schema\Trigger;
use Hyperf\Framework\Event\BootApplication;
use Mockery as m;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionMethod;

class OracleConnectionTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function testConfigProviderAndListenerRegistration(): void
    {
        $config = (new ConfigProvider())();
        $this->assertSame(OracleConnector::class, $config['dependencies']['db.connector.oracle']);
        $this->assertContains(RegisterConnectorListener::class, $config['listeners']);

        $container = m::mock(ContainerInterface::class);
        $listener = new RegisterConnectorListener($container);
        $this->assertSame([BootApplication::class], $listener->listen());

        $listener->process(new BootApplication());
        $resolver = Connection::getResolver('oracle');
        $this->assertNotNull($resolver);

        $pdo = m::mock(PDO::class);
        $conn = $resolver($pdo, 'ORCL', 'pre_', ['driver' => 'oracle', 'username' => 'scott']);
        $this->assertInstanceOf(OracleSqlConnection::class, $conn);
    }

    public function testQueryAndSchemaBuildersUseOracleImplementations(): void
    {
        $pdo = m::mock(PDO::class);
        $connection = new OracleSqlConnection($pdo, 'ORCL', 'pre_', [
            'driver' => 'oracle',
            'prefix_schema' => 'app_schema',
            'max_length' => 128,
        ]);

        $queryBuilder = $connection->query();
        $this->assertInstanceOf(OracleQueryBuilder::class, $queryBuilder);
        $this->assertInstanceOf(OracleQueryBuilder::class, $connection->table('users'));
        $this->assertInstanceOf(QueryGrammar::class, $connection->getQueryGrammar());
        $this->assertInstanceOf(OracleProcessor::class, $connection->getPostProcessor());
        $this->assertSame('"APP_SCHEMA".', $connection->getQueryGrammar()->getSchemaPrefix());
        $this->assertSame(128, $connection->getQueryGrammar()->getMaxLength());

        $schemaBuilder = $connection->getSchemaBuilder();
        $this->assertInstanceOf(OracleSchemaBuilder::class, $schemaBuilder);
        $this->assertInstanceOf(SchemaGrammar::class, $connection->getSchemaGrammar());
        $this->assertSame('app_schema.', $connection->getSchemaGrammar()->getSchemaPrefix());
        $this->assertSame(128, $connection->getSchemaGrammar()->getMaxLength());

        $this->assertInstanceOf(Sequence::class, $connection->getSequence());
        $this->assertInstanceOf(Trigger::class, $connection->getTrigger());
    }

    public function testTableQueryFromSubAndWhereInThousandsUseOracleBuilder(): void
    {
        $pdo = m::mock(PDO::class);
        $connection = new OracleSqlConnection($pdo, 'ORCL');

        $sub = $connection->table('orders')->select('user_id');
        $sql = $connection->table($sub, 'o')->toSql();
        $this->assertSame('select * from (select "USER_ID" from "ORDERS") "O"', $sql);

        $inSql = $connection->table('users')->whereIn('id', range(1, 1001))->toSql();
        $this->assertStringContainsString(' or "ID" in (?)', $inSql);
    }

    public function testUniqueConstraintErrorThrowsUniqueConstraintViolationException(): void
    {
        $pdo = m::mock(PDO::class);
        $pdo->shouldReceive('prepare')->andThrow(new Exception('SQLSTATE[HY000]: General error: 1 OCIStmtExecute: ORA-00001: unique constraint (SCOTT.USERS_EMAIL_UK) violated'));

        $connection = new OracleSqlConnection($pdo, 'ORCL', '', ['name' => 'oracle']);

        $this->expectException(UniqueConstraintViolationException::class);
        $connection->insert('insert into "USERS" ("EMAIL") values (?)', ['a@b.com']);
    }

    public function testDetectsOracleLostConnections(): void
    {
        $pdo = m::mock(PDO::class);
        $connection = new OracleSqlConnection($pdo, 'ORCL');

        $method = new ReflectionMethod($connection, 'causedByLostConnection');

        $this->assertTrue($method->invoke($connection, new Exception('ORA-03113: end-of-file on communication channel')));
        $this->assertTrue($method->invoke($connection, new Exception('ORA-03114: not connected to ORACLE')));
        $this->assertTrue($method->invoke($connection, new Exception('ORA-03135: connection lost contact')));
        $this->assertTrue($method->invoke($connection, new Exception('ORA-02396: exceeded maximum idle time')));
        $this->assertTrue($method->invoke($connection, new Exception('ORA-12537: TNS:connection closed')));
        $this->assertFalse($method->invoke($connection, new Exception('ORA-00942: table or view does not exist')));
    }

    public function testCreateSequence(): void
    {
        $connection = m::mock(OracleSqlConnection::class);
        $connection->shouldReceive('createSequence')->with('posts_id_seq')->once()->andReturn(true);
        $this->assertTrue($connection->createSequence('posts_id_seq'));
    }

    public function testCreateSequenceInvalidName(): void
    {
        $connection = m::mock(OracleSqlConnection::class);
        $connection->shouldReceive('createSequence')->with(null)->once()->andReturn(false);
        $this->assertFalse($connection->createSequence(null));
    }

    public function testDropSequence(): void
    {
        $connection = m::mock(OracleSqlConnection::class);
        $connection->shouldReceive('dropSequence')->with('posts_id_seq')->once()->andReturn(true);
        $connection->shouldReceive('checkSequence')->with('posts_id_seq')->once()->andReturn(true);
        $connection->checkSequence('posts_id_seq');
        $this->assertTrue($connection->dropSequence('posts_id_seq'));
    }

    public function testDropSequenceInvalidName(): void
    {
        $connection = m::mock(OracleSqlConnection::class);
        $connection->shouldReceive('dropSequence')->with(null)->once()->andReturn(false);
        $connection->shouldReceive('checkSequence')->with(null)->once()->andReturn(true);
        $connection->checkSequence(null);
        $this->assertFalse($connection->dropSequence(null));
    }
}
