<?php

declare(strict_types=1);

namespace HyperfTest\Database\Oracle\Tests\Database;

use Hyperf\Database\Connectors\Connector;
use Hyperf\Database\Oracle\Connectors\OracleConnector;
use Mockery as m;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class OracleConnectorTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function testConnectWithServiceNameAndSessionSettings(): void
    {
        $pdo = m::mock(PDO::class);
        $stmtTz = m::mock(PDOStatement::class);
        $stmtTz->shouldReceive('execute')->once()->andReturn(true);
        $stmtDate = m::mock(PDOStatement::class);
        $stmtDate->shouldReceive('execute')->once()->andReturn(true);
        $stmtTs = m::mock(PDOStatement::class);
        $stmtTs->shouldReceive('execute')->once()->andReturn(true);

        $pdo->shouldReceive('prepare')
            ->once()
            ->with("ALTER SESSION SET TIME_ZONE = 'Asia/Shanghai'")
            ->andReturn($stmtTz);
        $pdo->shouldReceive('prepare')
            ->once()
            ->with("ALTER SESSION SET NLS_DATE_FORMAT = 'YYYY-MM-DD HH24:MI:SS'")
            ->andReturn($stmtDate);
        $pdo->shouldReceive('prepare')
            ->once()
            ->with("ALTER SESSION SET NLS_TIMESTAMP_FORMAT = 'YYYY-MM-DD HH24:MI:SS'")
            ->andReturn($stmtTs);

        $connector = m::mock(OracleConnector::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $connector->shouldReceive('createPdoConnection')
            ->once()
            ->with(
                'oci:dbname=(DESCRIPTION = (ADDRESS = (PROTOCOL = TCP)(HOST = oracle)(PORT = 1521)) (CONNECT_DATA = (SERVER = DEDICATED) (SERVICE_NAME = XE)));charset=AL32UTF8',
                'userall',
                'password',
                m::on(static fn (array $options): bool => $options[PDO::ATTR_AUTOCOMMIT] === true)
            )
            ->andReturn($pdo);

        $config = [
            'host' => 'oracle',
            'port' => '1521',
            'service_name' => 'XE',
            'username' => 'userall',
            'password' => 'password',
            'charset' => 'AL32UTF8',
            'timezone' => 'Asia/Shanghai',
        ];

        $result = $connector->connect($config);

        $this->assertSame($pdo, $result);
    }

    public function testConnectWithSidOnlyAndDatabaseFallbackAndCustomTns(): void
    {
        $makePdo = static function (): PDO {
            $pdo = m::mock(PDO::class);
            $stmt = m::mock(PDOStatement::class);
            $stmt->shouldReceive('execute')->andReturn(true);
            $pdo->shouldReceive('prepare')->andReturn($stmt);

            return $pdo;
        };

        $connector = m::mock(OracleConnector::class)->makePartial()->shouldAllowMockingProtectedMethods();

        // SID only (no undefined variable warning for service_name)
        $connector->shouldReceive('createPdoConnection')
            ->once()
            ->with(
                'oci:dbname=(DESCRIPTION = (ADDRESS = (PROTOCOL = TCP)(HOST = 10.0.0.1)(PORT = 1521)) (CONNECT_DATA = (SERVER = DEDICATED) (SID = ORCL)))',
                'scott',
                'tiger',
                m::type('array')
            )
            ->andReturn($makePdo());

        $connector->connect([
            'host' => '10.0.0.1',
            'port' => 1521,
            'sid' => 'ORCL',
            'username' => 'scott',
            'password' => 'tiger',
        ]);

        // Fallback to database when neither service_name nor sid is configured
        $connector->shouldReceive('createPdoConnection')
            ->once()
            ->with(
                'oci:dbname=(DESCRIPTION = (ADDRESS = (PROTOCOL = TCP)(HOST = 10.0.0.2)(PORT = 1521)) (CONNECT_DATA = (SERVER = DEDICATED) (SERVICE_NAME = ORCLPDB)))',
                'scott',
                'tiger',
                m::type('array')
            )
            ->andReturn($makePdo());

        $connector->connect([
            'host' => '10.0.0.2',
            'database' => 'ORCLPDB',
            'username' => 'scott',
            'password' => 'tiger',
        ]);

        // Direct TNS override
        $connector->shouldReceive('createPdoConnection')
            ->once()
            ->with(
                'oci:dbname=//db.example.com:1521/FREEPDB1;charset=AL32UTF8',
                'scott',
                'tiger',
                m::type('array')
            )
            ->andReturn($makePdo());

        $connector->connect([
            'tns' => '//db.example.com:1521/FREEPDB1',
            'charset' => 'AL32UTF8',
            'username' => 'scott',
            'password' => 'tiger',
        ]);
    }

    public function testAutoCommitDoesNotMutateSharedConnectorOptions(): void
    {
        $pdo = m::mock(PDO::class);
        $stmt = m::mock(PDOStatement::class);
        $stmt->shouldReceive('execute')->andReturn(true);
        $pdo->shouldReceive('prepare')->andReturn($stmt);

        $connector = m::mock(OracleConnector::class)->makePartial()->shouldAllowMockingProtectedMethods();

        $capturedOptions = [];
        $connector->shouldReceive('createPdoConnection')
            ->twice()
            ->andReturnUsing(static function ($dsn, $user, $pass, $options) use (&$capturedOptions, $pdo) {
                $capturedOptions[] = $options;

                return $pdo;
            });

        $connector->connect([
            'host' => 'oracle',
            'service_name' => 'XE',
            'auto_commit' => false,
        ]);

        $connector->connect([
            'host' => 'oracle',
            'service_name' => 'XE',
        ]);

        $this->assertFalse($capturedOptions[0][PDO::ATTR_AUTOCOMMIT]);
        $this->assertTrue($capturedOptions[1][PDO::ATTR_AUTOCOMMIT]);
        $this->assertTrue($connector->getDefaultOptions()[PDO::ATTR_AUTOCOMMIT]);
    }

    public function testOptionResolution(): void
    {
        $connector = new Connector();
        $connector->setDefaultOptions([0 => 'foo', 1 => 'bar']);
        $this->assertEquals(
            [0 => 'baz', 1 => 'bar', 2 => 'boom'],
            $connector->getOptions(['options' => [0 => 'baz', 2 => 'boom']])
        );
    }
}
