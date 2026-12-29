<?php

declare(strict_types=1);

namespace SimPod\ClickHouseClient\Client;

use GuzzleHttp\Psr7\Message;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use SimPod\ClickHouseClient\Client\Http\RequestFactory;
use SimPod\ClickHouseClient\Client\Http\RequestOptions;
use SimPod\ClickHouseClient\Client\Http\RequestSettings;
use SimPod\ClickHouseClient\Exception\CannotInsert;
use SimPod\ClickHouseClient\Exception\ServerError;
use SimPod\ClickHouseClient\Exception\UnsupportedParamType;
use SimPod\ClickHouseClient\Exception\UnsupportedParamValue;
use SimPod\ClickHouseClient\Format\Format;
use SimPod\ClickHouseClient\Logger\SqlLogger;
use SimPod\ClickHouseClient\Output\Output;
use SimPod\ClickHouseClient\Schema\Table;
use SimPod\ClickHouseClient\Settings\EmptySettingsProvider;
use SimPod\ClickHouseClient\Settings\SettingsProvider;
use SimPod\ClickHouseClient\Sql\SqlFactory;
use SimPod\ClickHouseClient\Sql\ValueFormatter;

use function array_is_list;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_values;
use function implode;
use function is_array;
use function is_int;
use function ltrim;
use function SimPod\ClickHouseClient\absurd;
use function sprintf;
use function str_starts_with;
use function uniqid;

class PsrClickHouseClient implements ClickHouseClient
{
    private ValueFormatter $valueFormatter;

    private SqlFactory $sqlFactory;

    public function __construct(
        private ClientInterface $client,
        private RequestFactory $requestFactory,
        private SqlLogger|null $sqlLogger = null,
        private SettingsProvider $defaultSettings = new EmptySettingsProvider(),
    ) {
        $this->valueFormatter = new ValueFormatter();
        $this->sqlFactory     = new SqlFactory($this->valueFormatter);
    }

    public function executeQuery(
        string $query,
        SettingsProvider $settings = new EmptySettingsProvider(),
        array $params = [],
        StreamInterface|null $input = null,
    ): void {
        if ($params !== []) {
            $query = $this->sqlFactory->createWithParameters($query, $params);
        }

        $this->executeRequestAndClose($query, $params, $settings, $input);
    }

    public function select(
        string $query,
        Format $outputFormat,
        SettingsProvider $settings = new EmptySettingsProvider(),
    ): Output {
        try {
            return $this->selectWithParams($query, params: [], outputFormat: $outputFormat, settings: $settings);
        } catch (UnsupportedParamType | UnsupportedParamValue) {
            absurd();
        }
    }

    public function selectWithParams(
        string $query,
        array $params,
        Format $outputFormat,
        SettingsProvider $settings = new EmptySettingsProvider(),
    ): Output {
        $formatClause = $outputFormat::toSql();

        $sql = $this->sqlFactory->createWithParameters($query, $params);

        $response = $this->executeRequest(
            <<<CLICKHOUSE
            $sql
            $formatClause
            CLICKHOUSE,
            params: $params,
            settings: $settings,
        );

        $body = $response->getBody();

        try {
            return $outputFormat::output($body->__toString());
        } finally {
            $body->close();
        }
    }

    public function selectStream(
        string $query,
        Format $outputFormat,
        SettingsProvider $settings = new EmptySettingsProvider(),
    ): StreamInterface {
        try {
            return $this->selectStreamWithParams($query, params: [], outputFormat: $outputFormat, settings: $settings);
        } catch (UnsupportedParamType | UnsupportedParamValue) {
            absurd();
        }
    }

    public function selectStreamWithParams(
        string $query,
        array $params,
        Format $outputFormat,
        SettingsProvider $settings = new EmptySettingsProvider(),
    ): StreamInterface {
        $formatClause = $outputFormat::toSql();

        $sql = $this->sqlFactory->createWithParameters($query, $params);

        $response = $this->executeRequest(
            <<<CLICKHOUSE
            $sql
            $formatClause
            CLICKHOUSE,
            params: $params,
            settings: $settings,
            detectStreamedException: false,
        );

        return $response->getBody();
    }

    public function insert(
        Table|string $table,
        array $values,
        array|null $columns = null,
        SettingsProvider $settings = new EmptySettingsProvider(),
    ): void {
        if ($values === []) {
            throw CannotInsert::noValues();
        }

        if (! $table instanceof Table) {
            $table = new Table($table);
        }

        $tableName = $table->fullName();

        if (is_array($columns) && ! array_is_list($columns)) {
            $columnsSql = sprintf('(%s)', implode(',', array_keys($columns)));

            $types = array_values($columns);

            $params = [];
            $pN     = 1;
            foreach ($values as $row) {
                foreach ($row as $value) {
                    $params['p' . $pN++] = $value;
                }
            }

            $pN        = 1;
            $valuesSql = implode(
                ',',
                array_map(
                    static function (array $row) use (&$pN, $types): string {
                        return sprintf(
                            '(%s)',
                            implode(',', array_map(static function ($i) use (&$pN, $types) {
                                return sprintf('{p%d:%s}', $pN++, $types[$i]);
                            }, array_keys($row))),
                        );
                    },
                    $values,
                ),
            );

            $this->executeRequestAndClose(
                <<<CLICKHOUSE
                INSERT INTO $tableName
                $columnsSql
                VALUES $valuesSql
                CLICKHOUSE,
                params: $params,
                settings: $settings,
            );

            return;
        }

        if ($columns === null) {
            $firstRow = $values[array_key_first($values)];
            $columns  = array_keys($firstRow);
            if (is_int($columns[0])) {
                $columns = null;
            }
        }

        $columnsSql = $columns === null ? '' : sprintf('(%s)', implode(',', $columns));

        $valuesSql = implode(
            ',',
            array_map(
                fn (array $map): string => sprintf(
                    '(%s)',
                    implode(',', $this->valueFormatter->mapFormat($map)),
                ),
                $values,
            ),
        );

        try {
            $this->executeRequestAndClose(
                <<<CLICKHOUSE
                INSERT INTO $tableName
                $columnsSql
                VALUES $valuesSql
                CLICKHOUSE,
                params: [],
                settings: $settings,
            );
        } catch (UnsupportedParamType) {
            absurd();
        }
    }

    public function insertWithFormat(
        Table|string $table,
        Format $inputFormat,
        string $data,
        SettingsProvider $settings = new EmptySettingsProvider(),
    ): void {
        $formatSql = $inputFormat::toSql();

        if (! $table instanceof Table) {
            $table = new Table($table);
        }

        $tableName = $table->fullName();

        try {
            $this->executeRequestAndClose(
                <<<CLICKHOUSE
                INSERT INTO $tableName $formatSql $data
                CLICKHOUSE,
                params: [],
                settings: $settings,
            );
        } catch (UnsupportedParamType) {
            absurd();
        }
    }

    public function insertPayload(
        Table|string $table,
        Format $inputFormat,
        StreamInterface $payload,
        array $columns = [],
        SettingsProvider $settings = new EmptySettingsProvider(),
    ): void {
        if ($payload->getSize() === 0) {
            throw CannotInsert::noValues();
        }

        $formatSql = $inputFormat::toSql();

        if (! $table instanceof Table) {
            $table = new Table($table);
        }

        $tableName = $table->fullName();

        $columnsSql = $columns === [] ? '' : sprintf('(%s)', implode(',', $columns));

        try {
            $this->executeRequestAndClose(
                <<<CLICKHOUSE
                INSERT INTO $tableName $columnsSql $formatSql
                CLICKHOUSE,
                params: [],
                settings: $settings,
                input: $payload,
            );
        } catch (UnsupportedParamType) {
            absurd();
        }
    }

    /**
     * @param array<string, mixed> $params
     *
     * @throws ServerError
     * @throws ClientExceptionInterface
     * @throws UnsupportedParamType
     */
    private function executeRequest(
        string $sql,
        array $params,
        SettingsProvider $settings,
        bool $detectStreamedException = true,
        StreamInterface|null $input = null,
    ): ResponseInterface {
        $request = $this->requestFactory->prepareSqlRequest(
            $sql,
            new RequestSettings(
                $this->defaultSettings,
                $settings,
            ),
            new RequestOptions(
                $params,
            ),
            $input,
        );

        return $this->sendHttpRequest($request, $sql, $detectStreamedException);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @throws ServerError
     * @throws ClientExceptionInterface
     * @throws UnsupportedParamType
     */
    private function executeRequestAndClose(
        string $sql,
        array $params,
        SettingsProvider $settings,
        StreamInterface|null $input = null,
    ): void {
        $response = $this->executeRequest($sql, $params, $settings, detectStreamedException: false, input: $input);
        $body     = $response->getBody();

        try {
            $exceptionTag = $response->getHeaderLine('X-ClickHouse-Exception-Tag');
            if ($exceptionTag === '') {
                if ($input !== null) {
                    // Older servers can send a plain exception body for an INSERT that returns no rows.
                    $content = ltrim($body->getContents());
                    if (str_starts_with($content, 'Code: ')) {
                        $error = ServerError::fromResponseContent($content, $response->getStatusCode());
                        if ($error->getCode() !== 0) {
                            throw $error;
                        }
                    }
                }

                return;
            }

            $content   = '';
            $readError = null;
            try {
                while (($chunk = $body->read(8192)) !== '') {
                    $content .= $chunk;
                }
            } catch (RuntimeException $error) {
                // ClickHouse can end a failed response without the final HTTP chunk.
                $readError = $error;
            }

            $error = ServerError::fromTaggedResponseContent($content, $exceptionTag, $response->getStatusCode());
            if ($error !== null) {
                throw $error;
            }

            if ($readError !== null) {
                throw $readError;
            }
        } finally {
            $body->close();
        }
    }

    /**
     * @throws ClientExceptionInterface
     * @throws ServerError
     */
    private function sendHttpRequest(
        RequestInterface $request,
        string $sql,
        bool $detectStreamedException = true,
    ): ResponseInterface {
        $id = uniqid('', true);
        $this->sqlLogger?->startQuery($id, $sql);

        try {
            $response = $this->client->sendRequest($request);
        } finally {
            $this->sqlLogger?->stopQuery($id);
        }

        if ($response->getStatusCode() !== 200 || (int) $response->getHeaderLine('X-ClickHouse-Exception-Code') !== 0) {
            $body = $response->getBody();

            try {
                throw ServerError::fromResponse($response);
            } finally {
                $body->close();
            }
        }

        if (! $detectStreamedException) {
            return $response;
        }

        $exceptionTag = $response->getHeaderLine('X-ClickHouse-Exception-Tag');
        if ($exceptionTag === '') {
            return $response;
        }

        $body = $response->getBody();
        if (! $body->isSeekable()) {
            try {
                throw new RuntimeException(
                    'Cannot inspect streamed ClickHouse exceptions on a non-seekable response body.',
                );
            } finally {
                $body->close();
            }
        }

        $error = ServerError::fromTaggedResponseContent(
            $body->__toString(),
            $exceptionTag,
            $response->getStatusCode(),
        );
        if ($error !== null) {
            try {
                throw $error;
            } finally {
                $body->close();
            }
        }

        Message::rewindBody($response);

        return $response;
    }
}
