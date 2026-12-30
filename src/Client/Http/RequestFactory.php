<?php

declare(strict_types=1);

namespace SimPod\ClickHouseClient\Client\Http;

use GuzzleHttp\Psr7\MultipartStream;
use InvalidArgumentException;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use SimPod\ClickHouseClient\Exception\UnsupportedParamType;
use SimPod\ClickHouseClient\Param\ParamValueConverterRegistry;
use SimPod\ClickHouseClient\Sql\NativeParameterParser;

use function array_filter;
use function array_key_exists;
use function array_map;
use function explode;
use function http_build_query;
use function implode;
use function is_string;
use function SimPod\ClickHouseClient\absurd;
use function strcasecmp;
use function urldecode;

use const ARRAY_FILTER_USE_KEY;
use const PHP_QUERY_RFC3986;

final readonly class RequestFactory
{
    private UriInterface|null $uri;

    /** @throws InvalidArgumentException */
    public function __construct(
        private ParamValueConverterRegistry $paramValueConverterRegistry,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        UriFactoryInterface|null $uriFactory = null,
        UriInterface|string $uri = '',
    ) {
        if ($uriFactory === null && $uri === '') {
            $uri = null;
        } elseif (is_string($uri)) {
            if ($uriFactory === null) {
                throw new InvalidArgumentException('UriFactoryInterface is required when `$uri` is string');
            }

            $uri = $uriFactory->createUri($uri);
        }

        $this->uri = $uri;
    }

    /** @throws UnsupportedParamType */
    public function prepareSqlRequest(
        string $sql,
        RequestSettings $requestSettings,
        RequestOptions $requestOptions,
        StreamInterface|null $input = null,
    ): RequestInterface {
        $paramToType = NativeParameterParser::parse($sql);
        $params      = [];
        foreach ($requestOptions->params as $name => $value) {
            $type = $paramToType[$name] ?? null;
            if ($type === null) {
                continue;
            }

            $params['param_' . $name] = $this->paramValueConverterRegistry->get($type)($value, $type, false);
        }

        $sqlOptions = [];
        if ($input !== null) {
            $sqlOptions = ['query' => $sql] + array_map(
                static fn ($value) => $value instanceof StreamInterface ? $value->__toString() : $value,
                $params,
            );
        }

        $request = $this->createRequest($requestSettings, $sqlOptions);

        try {
            if ($input !== null) {
                return $request->withBody($input);
            }

            if ($paramToType === []) {
                return $request->withBody($this->streamFactory->createStream($sql));
            }

            $streamElements = [['name' => 'query', 'contents' => $sql]];
            foreach ($params as $name => $value) {
                $streamElements[] = ['name' => $name, 'contents' => $value];
            }

            $body = new MultipartStream($streamElements);

            return $request->withBody($body)
                ->withHeader('Content-Type', 'multipart/form-data; boundary=' . $body->getBoundary());
        } catch (InvalidArgumentException) {
            absurd();
        }
    }

    /** @param array<string, string> $sqlOptions */
    private function createRequest(RequestSettings $requestSettings, array $sqlOptions): RequestInterface
    {
        $isOtherOption = static fn (string $name) => strcasecmp($name, 'query') !== 0
            && ! array_key_exists($name, $sqlOptions);
        $settings      = array_filter($requestSettings->settings, $isOtherOption, ARRAY_FILTER_USE_KEY);
        $query         = http_build_query($sqlOptions + $settings, '', '&', PHP_QUERY_RFC3986);

        if ($this->uri === null) {
            $uri = $query === '' ? '' : '?' . $query;
        } else {
            $uriQuery = implode('&', array_filter(
                explode('&', $this->uri->getQuery()),
                static fn (string $option) => $isOtherOption(urldecode(explode('=', $option, 2)[0])),
            ));

            try {
                $uri = $this->uri->withQuery($uriQuery . ($uriQuery !== '' && $query !== '' ? '&' : '') . $query);
            } catch (InvalidArgumentException) {
                absurd();
            }
        }

        return $this->requestFactory->createRequest('POST', $uri);
    }
}
