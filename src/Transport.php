<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Stdnum\Online\Internal\Json;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Internal\RetryAfter;
use Throwable;

/**
 * Invokes the PSR-18 client at most once per operation. The HTTP stack can still
 * resend a request. Supply a client without credentials, set finite timeouts
 * and disable redirects and automatic retries.
 */
final readonly class Transport
{
    use RedactsDebugInfo;

    private const JSON_ERROR_LIMITS = [400 => 8192, 404 => 8192, 410 => 8192];

    /** @param (Closure(): DateTimeImmutable)|null $clock */
    public function __construct(
        #[SensitiveParameter] private ClientInterface $client,
        #[SensitiveParameter] private RequestFactoryInterface $requests,
        #[SensitiveParameter] private ?StreamFactoryInterface $streams = null,
        #[SensitiveParameter] private ?Closure $clock = null,
    ) {
    }

    /** @internal Allows a provider to check the stream factory before reserving a request. */
    public function supportsPost(): bool
    {
        return $this->streams !== null;
    }

    /** @internal Also used to reject expired cache entries. */
    public function now(): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');

        try {
            return $this->clock === null ? new DateTimeImmutable('now', $utc) : ($this->clock)()->setTimezone($utc);
        } catch (Throwable) {
            // A callback exception can carry request data through its previous exception.
            throw new RuntimeException('Online observation clock failed.');
        }
    }

    /**
     * @internal
     * @return Result<never>
     */
    public function reject(string $source, Outcome $outcome, ?int $retryAfterSeconds = null): Result
    {
        return new Result($source, $this->now(), $outcome, retryAfterSeconds: $retryAfterSeconds);
    }

    /**
     * @internal Only call from provider adapters with a fixed HTTPS endpoint.
     * @template T of object
     * @param Closure(stdClass): (T|Outcome) $parse
     * @param array<string,string> $headers
     * @param (Closure(int, ?string): (T|Outcome|null))|null $signal Reads the documented body of an error status.
     *     The body is null when it exceeds 8 KiB. A null answer keeps the generic outcome.
     * @return Result<T>
     */
    public function json(
        string $source,
        #[SensitiveParameter] string $url,
        #[SensitiveParameter] Closure $parse,
        int $maxBytes,
        array $headers = [],
        #[SensitiveParameter] ?string $body = null,
        #[SensitiveParameter] ?Closure $signal = null,
    ): Result {
        $headers += ['Accept' => 'application/json'];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }

        return $this->send($source, $url, static function (#[SensitiveParameter] string $bytes) use ($parse): object {
            $root = Json::decode($bytes);
            if ($root instanceof Outcome) {
                return $root;
            }

            return $root instanceof stdClass ? $parse($root) : Outcome::Malformed;
        }, $maxBytes, $headers, $body, $signal, self::JSON_ERROR_LIMITS);
    }

    /**
     * @internal For endpoints returning a list at the top level.
     * @template T of object
     * @param Closure(list<mixed>): (T|Outcome) $parse
     * @param array<string,string> $headers
     * @return Result<T>
     */
    public function jsonList(
        string $source,
        #[SensitiveParameter] string $url,
        #[SensitiveParameter] Closure $parse,
        int $maxBytes,
        array $headers = [],
    ): Result {
        return $this->send($source, $url, static function (#[SensitiveParameter] string $bytes) use ($parse): object {
            $root = Json::decode($bytes);
            if ($root instanceof Outcome) {
                return $root;
            }

            return is_array($root) && array_is_list($root) ? $parse($root) : Outcome::Malformed;
        }, $maxBytes, $headers + ['Accept' => 'application/json']);
    }

    /**
     * @internal
     * @template T of object
     * @param Closure(string): (T|Outcome) $parse
     * @param array<string,string> $headers
     * @param (Closure(int, ?string): ?Outcome)|null $signal Reads HTTP 500 faults up to the normal XML limit.
     * @return Result<T>
     */
    public function xml(
        string $source,
        #[SensitiveParameter] string $url,
        #[SensitiveParameter] Closure $parse,
        int $maxBytes,
        array $headers,
        #[SensitiveParameter] string $body,
        #[SensitiveParameter] ?Closure $signal = null,
    ): Result {
        $headers += ['Accept' => 'text/xml', 'Content-Type' => 'text/xml; charset=utf-8'];

        return $this->send($source, $url, $parse, $maxBytes, $headers, $body, $signal, [500 => $maxBytes]);
    }

    /**
     * @template T of object
     * @param Closure(string): (T|Outcome) $parse
     * @param array<string,string> $headers
     * @param (Closure(int, ?string): (T|Outcome|null))|null $signal
     * @param array<int, int> $errorLimits Maximum signal body size by HTTP status.
     * @return Result<T>
     */
    private function send(
        string $source,
        #[SensitiveParameter] string $url,
        #[SensitiveParameter] Closure $parse,
        int $maxBytes,
        array $headers,
        #[SensitiveParameter] ?string $body = null,
        #[SensitiveParameter] ?Closure $signal = null,
        #[SensitiveParameter] array $errorLimits = [],
    ): Result {
        if ($body !== null && $this->streams === null) {
            return $this->reject($source, Outcome::ConfigurationError);
        }
        try {
            $request = $this->requests->createRequest($body === null ? 'GET' : 'POST', $url);
            if ($body !== null) {
                $request = $request->withBody($this->streams->createStream($body));
            }
            // Some clients decompress by default but retain the compressed length.
            $headers['Accept-Encoding'] = 'identity';
            foreach ($headers as $name => $value) {
                $request = $request->withHeader($name, $value);
            }
        } catch (Throwable) {
            return $this->reject($source, Outcome::ConfigurationError);
        }

        try {
            $response = $this->client->sendRequest($request);
            $status = self::status($response);
        } catch (Throwable) {
            // HTTP exceptions can retain the complete request and response.
            return $this->reject($source, Outcome::TransportError);
        }

        if ($status < 100 || $status > 599) {
            return $this->reject($source, Outcome::TransportError);
        }

        // A failed observation cannot start a trustworthy cooldown. Let the
        // caller keep its reservation pending instead of losing Retry-After.
        $now = $this->now();
        $retry = null;
        try {
            $retry = RetryAfter::longest($response->getHeader('Retry-After'), $now);
            $value = self::failure($status);
            if ($value === null) {
                $bytes = self::read($response, $maxBytes);
                $value = is_string($bytes) ? self::parsed($parse, $bytes) : $bytes;
            } elseif ($signal !== null && isset($errorLimits[$status])) {
                $value = self::documented($response, $status, $signal, $errorLimits[$status]) ?? $value;
            }
        } catch (Throwable) {
            $value = Outcome::TransportError;
        }

        return $value instanceof Outcome
            ? new Result($source, $now, $value, null, $status, $retry)
            : new Result($source, $now, Outcome::Found, $value, $status, $retry);
    }

    // PSR-7 1.1 uses PHPDoc return types. Enforce these two natively before
    // using the status as a result field or appending bytes to the buffer.
    private static function status(#[SensitiveParameter] ResponseInterface $response): int
    {
        return $response->getStatusCode();
    }

    private static function chunk(#[SensitiveParameter] StreamInterface $stream, int $length): string
    {
        return $stream->read($length);
    }

    private static function failure(int $status): ?Outcome
    {
        return match (true) {
            $status === 200 => null,
            $status === 401, $status === 403 => Outcome::AccessDenied,
            $status === 429 => Outcome::Throttled,
            // A route or a proxy can be missing as well as the subject.
            $status >= 500, $status === 408, $status === 404 => Outcome::Unavailable,
            $status >= 300 && $status < 400 => Outcome::Redirect,
            default => Outcome::ServiceError,
        };
    }

    /**
     * @template T of object
     * @param Closure(string): (T|Outcome) $parse
     * @return T|Outcome
     */
    private static function parsed(#[SensitiveParameter] Closure $parse, #[SensitiveParameter] string $bytes): object
    {
        try {
            return $parse($bytes);
        } catch (Throwable) {
            return Outcome::Malformed;
        }
    }

    /**
     * @template T of object
     * @param Closure(int, ?string): (T|Outcome|null) $signal
     * @return T|Outcome|null
     */
    private static function documented(#[SensitiveParameter] ResponseInterface $response, int $status, #[SensitiveParameter] Closure $signal, int $limit): ?object
    {
        try {
            $bytes = self::read($response, $limit);

            return $bytes === Outcome::Unavailable ? null : $signal($status, is_string($bytes) ? $bytes : null);
        } catch (Throwable) {
            return null;
        }
    }

    private static function read(#[SensitiveParameter] ResponseInterface $response, int $limit): string|Outcome
    {
        // A stream wrapper can report a broken transfer as a warning that names the
        // complete URL. Treat it like an exception here, then restore the handler.
        // A mask on the temporary handler would bypass the application for all
        // other diagnostics. PHP exposes the previous callback but not its mask.
        $previous = set_error_handler(static function (
            int $level,
            #[SensitiveParameter] string $message,
            #[SensitiveParameter] string $file,
            int $line,
        ) use (&$previous): bool {
            if ($level === E_WARNING || $level === E_USER_WARNING) {
                throw new RuntimeException('Unreadable response body.');
            }

            return $previous !== null && $previous($level, $message, $file, $line) !== false;
        });
        try {
            if (! self::usableCoding($response)) {
                return Outcome::Unavailable;
            }
            // Middleware may have read the last byte without setting EOF yet.
            $stream = $response->getBody();
            if ($stream->getSize() > $limit) {
                return Outcome::TooLarge;
            }
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            if ($stream->tell() !== 0) {
                return Outcome::Unavailable;
            }
            $bytes = '';
            while (true) {
                $part = self::chunk($stream, min(8192, $limit + 1 - strlen($bytes)));
                if ($part === '') {
                    return $stream->eof() === true && self::matchesLength($response, strlen($bytes)) ? $bytes : Outcome::Unavailable;
                }
                $bytes .= $part;
                if (strlen($bytes) > $limit) {
                    return Outcome::TooLarge;
                }
            }
        } finally {
            restore_error_handler();
        }
    }

    // PSR-18 clients that decode content must update the headers. A compressed
    // length cannot be checked against decoded bytes. Chunk framing is handled
    // by the client and cannot be combined with a length declaration.
    private static function usableCoding(#[SensitiveParameter] ResponseInterface $response): bool
    {
        if ($response->hasHeader('Content-Encoding') && strcasecmp(trim($response->getHeaderLine('Content-Encoding')), 'identity') !== 0) {
            return false;
        }

        return ! $response->hasHeader('Transfer-Encoding')
            || (! $response->hasHeader('Content-Length') && strcasecmp(trim($response->getHeaderLine('Transfer-Encoding')), 'chunked') === 0);
    }

    private static function matchesLength(#[SensitiveParameter] ResponseInterface $response, int $length): bool
    {
        // Compare decimal digits without casting a possibly unbounded number.
        // Repeated or combined declarations must all agree with the byte count.
        $expected = ltrim((string) $length, '0');
        foreach ($response->getHeader('Content-Length') as $line) {
            foreach (explode(',', $line) as $raw) {
                $value = trim($raw, " \t");
                if (! ctype_digit($value) || ltrim($value, '0') !== $expected) {
                    return false;
                }
            }
        }

        return true;
    }
}
