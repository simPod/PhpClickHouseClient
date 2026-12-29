<?php

declare(strict_types=1);

namespace SimPod\ClickHouseClient\Tests\Client;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use SimPod\ClickHouseClient\Client\Http\RequestFactory;
use SimPod\ClickHouseClient\Client\PsrClickHouseClient;
use SimPod\ClickHouseClient\Format\JsonCompact;
use SimPod\ClickHouseClient\Tests\TestCaseBase;
use SimPod\ClickHouseClient\Tests\WithClient;

#[CoversClass(RequestFactory::class)]
#[CoversClass(PsrClickHouseClient::class)]
#[CoversClass(JsonCompact::class)]
#[CoversClass(\SimPod\ClickHouseClient\Output\JsonCompact::class)]
final class PsrClickHouseClientTest extends TestCaseBase
{
    use WithClient;

    public function testExecuteQueryTransformsStreamedInputUsingBoundParameters(): void
    {
        self::$client->executeQuery('CREATE TABLE doubled (value UInt32) ENGINE = Memory');

        self::$client->executeQuery(
            <<<'CLICKHOUSE'
            INSERT INTO doubled
            SELECT value * {factor:UInt32} + :offset
            FROM input('value UInt32')
            FORMAT TabSeparated
            CLICKHOUSE,
            params: ['factor' => 2, 'offset' => 1],
            input: new Psr17Factory()->createStream("1\n2\n"),
        );

        $output = self::$client->select('SELECT value FROM doubled ORDER BY value', new JsonCompact());

        self::assertSame([[3], [5]], $output->data);
    }
}
