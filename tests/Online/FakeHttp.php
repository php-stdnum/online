<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Tests\Online;

use DateTimeImmutable;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Stdnum\Online\Transport;
use Throwable;

final class FakeHttp implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    private array $responses;

    public function __construct(ResponseInterface|Throwable|array|string ...$responses)
    {
        $this->responses = $responses;
    }

    public function transport(): Transport
    {
        $factory = new Psr17Factory();
        return new Transport($this, $factory, $factory, static fn () => new DateTimeImmutable('2026-06-15T12:00:00Z'));
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $next = array_shift($this->responses);
        return match (true) {
            $next instanceof Throwable => throw $next,
            $next instanceof ResponseInterface => $next,
            is_array($next) => new Response(200, [], json_encode($next, JSON_THROW_ON_ERROR)),
            is_string($next) => new Response(200, [], $next),
            default => throw new LogicException('Unexpected request'),
        };
    }
}
