<?php

declare(strict_types=1);

namespace SimPod\ClickHouseClient\Tests\Client\Http;

use DateTimeImmutable;
use Generator;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SimPod\ClickHouseClient\Client\Http\RequestFactory;
use SimPod\ClickHouseClient\Client\Http\RequestOptions;
use SimPod\ClickHouseClient\Client\Http\RequestSettings;
use SimPod\ClickHouseClient\Param\ParamValueConverterRegistry;
use SimPod\ClickHouseClient\Settings\ArraySettingsProvider;
use SimPod\ClickHouseClient\Settings\EmptySettingsProvider;
use SimPod\ClickHouseClient\Tests\TestCaseBase;

use function rawurlencode;
use function sprintf;

#[CoversClass(RequestFactory::class)]
final class RequestFactoryTest extends TestCaseBase
{
    #[DataProvider('providerPrepareRequest')]
    public function testPrepareRequest(string $uri, string $expectedUri): void
    {
        $psr17Factory   = new Psr17Factory();
        $requestFactory = new RequestFactory(
            new ParamValueConverterRegistry(),
            $psr17Factory,
            $psr17Factory,
            $psr17Factory,
            $uri,
        );

        $request = $requestFactory->prepareSqlRequest(
            'SELECT 1',
            new RequestSettings(
                new ArraySettingsProvider(['max_block_size' => 1, 'query' => 'SELECT 2']),
                new ArraySettingsProvider(['database' => 'database', 'query' => 'SELECT 3']),
            ),
            new RequestOptions(
                [],
            ),
        );

        self::assertSame('POST', $request->getMethod());
        self::assertSame(
            $expectedUri,
            $request->getUri()->__toString(),
        );
        self::assertSame('SELECT 1', $request->getBody()->__toString());
    }

    /** @return Generator<string, array{string, string}> */
    public static function providerPrepareRequest(): Generator
    {
        yield 'uri with options and conflicting SQL' => [
            'http://localhost:8123?format=JSON&%51uery=SELECT%204',
            'http://localhost:8123?format=JSON&database=database&max_block_size=1',
        ];

        yield 'uri without query' => [
            'http://localhost:8123',
            'http://localhost:8123?database=database&max_block_size=1',
        ];

        yield 'empty uri' => [
            '',
            '?database=database&max_block_size=1',
        ];
    }

    public function testPrepareRequestWithInputUsesExplicitSqlAndBoundParameters(): void
    {
        $psr17Factory   = new Psr17Factory();
        $requestFactory = new RequestFactory(
            new ParamValueConverterRegistry(),
            $psr17Factory,
            $psr17Factory,
            $psr17Factory,
            'http://localhost:8123?query=base-sql&%71uery=encoded-base-sql&param_%76alue=base-value&session_id=a%2bb',
        );

        $sql     = 'INSERT INTO t SELECT {value:String} FROM input(\'x String\') FORMAT CSV';
        $payload = "a%+&\0\xFF\n";
        $input   = $psr17Factory->createStream($payload);
        $request = $requestFactory->prepareSqlRequest(
            $sql,
            new RequestSettings(
                new ArraySettingsProvider([
                    'database' => 'test',
                    'max_threads' => 1,
                    'QUERY' => 'default-sql',
                    'param_value' => 'default-value',
                ]),
                new ArraySettingsProvider([
                    'max_threads' => 2,
                    'query' => 'per-call-sql',
                    'param_value' => 'per-call-value',
                ]),
            ),
            new RequestOptions(['value' => "a b+%&=\t"]),
            $input,
        );

        self::assertSame(
            'session_id=a%2bb&query=' . rawurlencode($sql) . '&param_value=a%20b%2B%25%26%3D%5Ct'
                . '&max_threads=2&database=test',
            $request->getUri()->getQuery(),
        );
        self::assertFalse($request->hasHeader('Content-Type'));
        self::assertSame($input, $request->getBody());
        self::assertSame($payload, $request->getBody()->getContents());
    }

    public function testParamParsed(): void
    {
        $requestFactory = new RequestFactory(
            new ParamValueConverterRegistry(),
            new Psr17Factory(),
            new Psr17Factory(),
        );

        $now = new DateTimeImmutable();

        $request = $requestFactory->prepareSqlRequest(
            "SELECT {p1:String}, {p_2:DateTime('UTC')}",
            new RequestSettings(
                new EmptySettingsProvider(),
                new EmptySettingsProvider(),
            ),
            new RequestOptions(
                [
                    'p1' => 'value1',
                    'p_2' => $now,
                ],
            ),
        );

        $body = $request->getBody()->__toString();
        self::assertStringContainsString('param_p1', $body);
        self::assertMatchesRegularExpression(
            '~Content-Disposition: form-data; name="param_p_2"\r\n(?:Content-Length: \d+\r\n)?\r\n'
                . $now->getTimestamp() . '~',
            $body,
        );
    }

    public function testQuotedPlaceholderUsesPlainSqlBody(): void
    {
        $requestFactory = new RequestFactory(
            new ParamValueConverterRegistry(),
            new Psr17Factory(),
            new Psr17Factory(),
        );

        $sql     = "SELECT '{context:UnknownType}'";
        $request = $requestFactory->prepareSqlRequest(
            $sql,
            new RequestSettings(
                new EmptySettingsProvider(),
                new EmptySettingsProvider(),
            ),
            new RequestOptions(['context' => '{context:UnknownType}']),
        );

        self::assertSame($sql, $request->getBody()->__toString());
    }

    public function testMultipleNestedParamsParsed(): void
    {
        $requestFactory = new RequestFactory(
            new ParamValueConverterRegistry(),
            new Psr17Factory(),
            new Psr17Factory(),
        );

        $request = $requestFactory->prepareSqlRequest(
            'SELECT {serverIds:Array(UUID)},{sensorIds:Array(Array(UUID))}',
            new RequestSettings(
                new EmptySettingsProvider(),
                new EmptySettingsProvider(),
            ),
            new RequestOptions(
                [
                    'serverIds' => ['c8965e35-e785-4b05-a675-000000000000'],
                    'sensorIds' => [['c8965e35-e785-4b05-a675-111111111111']],
                ],
            ),
        );

        $body = $request->getBody()->__toString();
        self::assertStringContainsString('param_serverIds', $body);
        self::assertStringContainsString('param_sensorIds', $body);
    }

    public function testNestedDateTime64ParamIsQuoted(): void
    {
        $dateTime = new DateTimeImmutable('2026-07-30 12:00:00.123456+02:00');

        $requestFactory = new RequestFactory(
            new ParamValueConverterRegistry(),
            new Psr17Factory(),
            new Psr17Factory(),
        );

        $request = $requestFactory->prepareSqlRequest(
            'SELECT {inputs:Array(Tuple(DateTime64(6), UUID))}',
            new RequestSettings(
                new EmptySettingsProvider(),
                new EmptySettingsProvider(),
            ),
            new RequestOptions(
                [
                    'inputs' => [
                        [
                            $dateTime,
                            'c8965e35-e785-4b05-a675-000000000000',
                        ],
                    ],
                ],
            ),
        );

        self::assertStringContainsString(
            "('" . $dateTime->format('U.u') . "','c8965e35-e785-4b05-a675-000000000000')",
            $request->getBody()->__toString(),
        );
    }

    public function testTopLevelDateTime64ParamRemainsNumeric(): void
    {
        $requestFactory = new RequestFactory(
            new ParamValueConverterRegistry(),
            new Psr17Factory(),
            new Psr17Factory(),
        );

        $request = $requestFactory->prepareSqlRequest(
            'SELECT {value:DateTime64(6)}',
            new RequestSettings(
                new EmptySettingsProvider(),
                new EmptySettingsProvider(),
            ),
            new RequestOptions(
                [
                    'value' => new DateTimeImmutable('2026-07-30 12:00:00.123456'),
                ],
            ),
        );

        self::assertStringContainsString('1785412800.123456', $request->getBody()->__toString());
    }

    public function testNullableNestedDateTime64ParamIsQuoted(): void
    {
        $requestFactory = new RequestFactory(
            new ParamValueConverterRegistry(),
            new Psr17Factory(),
            new Psr17Factory(),
        );

        $request = $requestFactory->prepareSqlRequest(
            'SELECT {inputs:Array(Nullable(DateTime64(6)))}',
            new RequestSettings(
                new EmptySettingsProvider(),
                new EmptySettingsProvider(),
            ),
            new RequestOptions(
                [
                    'inputs' => [
                        new DateTimeImmutable('2026-07-30 12:00:00.123456'),
                    ],
                ],
            ),
        );

        self::assertStringContainsString(
            "['1785412800.123456']",
            $request->getBody()->__toString(),
        );
    }

    /** @param list<string> $values */
    #[DataProvider('provideNestedIpParameters')]
    public function testNestedIpParametersAreQuoted(string $type, array $values, string $expected): void
    {
        $requestFactory = new RequestFactory(
            new ParamValueConverterRegistry(),
            new Psr17Factory(),
            new Psr17Factory(),
        );

        $request = $requestFactory->prepareSqlRequest(
            sprintf('SELECT {inputs:Array(%s)}', $type),
            new RequestSettings(
                new EmptySettingsProvider(),
                new EmptySettingsProvider(),
            ),
            new RequestOptions(['inputs' => $values]),
        );

        self::assertStringContainsString($expected, $request->getBody()->__toString());
    }

    /** @return Generator<string, array{string, list<string>, string}> */
    public static function provideNestedIpParameters(): Generator
    {
        yield 'IPv4' => ['IPv4', ['192.0.2.1', '198.51.100.1'], "['192.0.2.1','198.51.100.1']"];
        yield 'IPv6' => ['IPv6', ['::ffff:192.0.2.1', '2001:db8::1'], "['::ffff:192.0.2.1','2001:db8::1']"];
    }
}
