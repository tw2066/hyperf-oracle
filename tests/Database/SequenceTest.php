<?php

declare(strict_types=1);

namespace HyperfTest\Database\Oracle\Tests\Database;

use Hyperf\Database\Connection;
use Hyperf\Database\Oracle\Schema\Sequence;
use Mockery as m;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

class SequenceTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function testItWillCreateSequence(): void
    {
        $connection = $this->getConnection();
        $sequence = new Sequence($connection);
        $connection->shouldReceive('getConfig')->andReturn('sequence_config');
        $connection->shouldReceive('statement')->andReturn(true);

        $success = $sequence->create('users_id_seq');
        $this->assertTrue($success);
    }

    public function testItCanWrapSequenceNameWithSchemaPrefix(): void
    {
        $connection = $this->getConnection();
        $connection->shouldReceive('getConfig')->andReturn('schema_prefix');

        $sequence = new Sequence($connection);
        $name = $sequence->wrap('users_id_seq');
        $this->assertEquals('schema_prefix.users_id_seq', $name);
    }

    public function testItWillDropSequence(): void
    {
        $sequence = m::mock(Sequence::class);
        $sequence->shouldReceive('drop')->with('users_id_seq')->andReturn(true);
        $sequence->shouldReceive('exists')->with('users_id_seq')->andReturn(false);

        $success = $sequence->drop('users_id_seq');
        $this->assertTrue($success);
    }

    public function testExistsReturnsBoolean(): void
    {
        $connection = $this->getConnection();
        $connection->shouldReceive('getConfig')->with('prefix_schema')->andReturn(null);
        $connection->shouldReceive('selectOne')->once()->andReturn((object) ['sequence_name' => 'USERS_ID_SEQ']);

        $sequence = new Sequence($connection);
        $this->assertTrue($sequence->exists('users_id_seq'));
        $this->assertFalse($sequence->exists(null));
    }

    protected function getConnection()
    {
        return m::mock(Connection::class);
    }
}
