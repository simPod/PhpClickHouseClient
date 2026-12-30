<?php

declare(strict_types=1);

namespace SimPod\ClickHouseClient\Exception;

use Exception;
use Psr\Http\Message\ResponseInterface;

use function preg_match;
use function preg_quote;
use function substr;

use const PREG_OFFSET_CAPTURE;

final class ServerError extends Exception
{
    private function __construct(
        string $message,
        int $code,
        public readonly int $httpStatusCode,
        public readonly string|null $clickHouseExceptionName,
    ) {
        parent::__construct($message, $code);
    }

    public static function fromResponse(ResponseInterface $response): self
    {
        return self::fromResponseContent(
            $response->getBody()->__toString(),
            $response->getStatusCode(),
            (int) $response->getHeaderLine('X-ClickHouse-Exception-Code'),
        );
    }

    public static function fromResponseContent(
        string $bodyContent,
        int $httpStatusCode,
        int $errorCode = 0,
    ): self {
        if (
            $errorCode === 0
            && preg_match('~(?:^|\R)Code: (\d+)\. DB::Exception:~', $bodyContent, $codeMatches) === 1
        ) {
            $errorCode = (int) $codeMatches[1];
        }

        $exceptionName = preg_match('~\(([A-Z][A-Z_\d]+)\)~', $bodyContent, $nameMatches) === 1
            ? $nameMatches[1]
            : null;

        return new self(
            $bodyContent,
            $errorCode,
            $httpStatusCode,
            $exceptionName,
        );
    }

    public static function bodyContainsStreamedException(string $bodyContent, string $exceptionTag = ''): bool
    {
        return self::streamedExceptionOffset($bodyContent, $exceptionTag) !== null;
    }

    public static function fromTaggedResponseContent(
        string $bodyContent,
        string $exceptionTag,
        int $httpStatusCode,
    ): self|null {
        $offset = self::streamedExceptionOffset($bodyContent, $exceptionTag);

        return $offset === null ? null : self::fromResponseContent(substr($bodyContent, $offset), $httpStatusCode);
    }

    private static function streamedExceptionOffset(string $bodyContent, string $exceptionTag): int|null
    {
        $tag = $exceptionTag === '' ? '[[:alnum:]]{16}' : preg_quote($exceptionTag, '~');

        return preg_match(
            '~(?:^|\R)__exception__\R' . $tag . '\R(Code: \d+\. DB::Exception:)~',
            $bodyContent,
            $matches,
            PREG_OFFSET_CAPTURE,
        ) === 1 ? $matches[1][1] : null;
    }
}
