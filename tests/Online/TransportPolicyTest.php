<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Stdnum\Online\Outcome;
use Stdnum\Online\Transport;
use Stdnum\Tests\Online\FailingStream;
use Stdnum\Tests\Online\FakeHttp;

it('requests identity content for both GET and POST without accepting stale compression headers', function () {
    $http = new FakeHttp('{}', new Response(200, ['Content-Encoding' => 'gzip', 'Content-Length' => '2'], '{}'));
    $transport = $http->transport();
    $call = fn (?string $body) => $transport->json('Example', 'https://example.invalid/', fn ($root) => $root, 8, body: $body);
    expect($call(null)->outcome)->toBe(Outcome::Found)
        ->and($call('{}')->outcome)->toBe(Outcome::Unavailable)
        ->and($http->requests)->toHaveCount(2);
    foreach (['GET', 'POST'] as $index => $method) {
        expect($http->requests[$index]->getMethod())->toBe($method)
            ->and($http->requests[$index]->getHeader('Accept-Encoding'))->toBe(['identity']);
    }
});

it('distinguishes a missing or failed factory from a failed transfer', function () {
    $factory = new class () implements RequestFactoryInterface {
        public function createRequest(string $method, $uri): RequestInterface
        {
            throw new RuntimeException('PRIVATE');
        }
    };
    $http = new FakeHttp(new RuntimeException('PRIVATE'));
    $getOnly = new Transport($http, new Psr17Factory());
    $broken = new Transport($http, $factory);
    $call = fn (Transport $transport, ?string $body) => $transport->json('Example', 'https://example.invalid/', fn ($root) => $root, 8, body: $body);
    foreach ([$call($getOnly, '{}'), $call($broken, null)] as $result) {
        expect($result->outcome->value)->toBe('configuration_error')
            ->and($result->httpStatus)->toBeNull()
            ->and(serialize($result))->not->toContain('PRIVATE');
    }
    expect($http->requests)->toBe([])
        ->and($call($getOnly, null)->outcome)->toBe(Outcome::TransportError)
        ->and($http->requests)->toHaveCount(1);
});

it('forwards other diagnostics once and restores the application handler even when it throws', function (int $level, bool $throws) {
    $stream = new class ($level) extends FailingStream {
        private bool $done = false;

        public function __construct(private int $level)
        {
        }

        public function read(mixed $length): string
        {
            if ($this->done) {
                return '';
            }
            $this->done = true;
            trigger_error('stream diagnostic', $this->level);

            return '{}';
        }

        public function eof(): bool
        {
            return $this->done;
        }
    };
    $seen = [];
    $reporting = error_reporting();
    $handler = static function (int $severity, string $message, string $file, int $line) use (&$seen, $throws): bool {
        $seen[] = [$severity, $message, $file, $line > 0, error_reporting()];
        if ($throws && $message === 'stream diagnostic') {
            throw new RuntimeException('PRIVATE');
        }

        return true;
    };
    set_error_handler($handler);
    try {
        $http = new FakeHttp(new Response(200, [], $stream));
        $result = $http->transport()->json('Example', 'https://example.invalid/', fn ($root) => $root, 8);
        trigger_error('application diagnostic', E_USER_NOTICE);
    } finally {
        restore_error_handler();
    }
    expect($seen)->toBe([
        [$level, 'stream diagnostic', __FILE__, true, $reporting],
        [E_USER_NOTICE, 'application diagnostic', __FILE__, true, $reporting],
    ])->and($result->outcome)->toBe($throws ? Outcome::TransportError : Outcome::Found)
        ->and(serialize($result))->not->toContain('PRIVATE');
})->with([[E_USER_NOTICE, false], [E_USER_DEPRECATED, false], [E_USER_NOTICE, true]]);

it('bounds JSON containers and separators before materializing an object or list', function (string $fixture, Outcome $expected) {
    // Strings can contain arbitrary punctuation. Only structural tokens count.
    $bytes = match ($fixture) {
        'containers' => '['.str_repeat('[],', 99_999).'"[{},]"]',
        'extra array' => '['.str_repeat('[],', 99_999).'[]]',
        'extra object' => '{"rows":['.str_repeat('{},', 99_998).'{}]}',
        'separators' => '{"rows":['.str_repeat('0,', 200_000).'","]}',
        'extra separator' => '{"rows":['.str_repeat('0,', 200_001).'0]}',
    };
    $http = new FakeHttp(new Response(200, ['Retry-After' => '7'], $bytes));
    $called = false;
    $parse = function () use (&$called) {
        $called = true;

        return new stdClass();
    };
    $method = $bytes[0] === '[' ? 'jsonList' : 'json';
    $result = $http->transport()->$method('Example', 'https://example.invalid/', $parse, 524288);
    expect($result->outcome)->toBe($expected)
        ->and($result->httpStatus)->toBe(200)
        ->and($result->retryAfterSeconds)->toBe(7)
        ->and($called)->toBe($expected === Outcome::Found);
})->with([
    ['containers', Outcome::Found],
    ['extra array', Outcome::TooLarge],
    ['extra object', Outcome::TooLarge],
    ['separators', Outcome::Found],
    ['extra separator', Outcome::TooLarge],
]);

it('rejects excessive nesting before scanning the width of the document', function () {
    $body = '{"rows":'.str_repeat('[', 64).str_repeat('0,', 200_001).'0'.str_repeat(']', 64).'}';
    $http = new FakeHttp($body);
    $result = $http->transport()->json('Example', 'https://example.invalid/', fn ($root) => $root, 524288);
    expect($result->outcome)->toBe(Outcome::Malformed);
});

it('compares decoded numeric JSON names as strings within the same object', function () {
    $http = new FakeHttp(
        '{"131072":1,"0131072":2,"-131072":3,"262144":4}',
        '{"131072":1,"\u003131072":2}',
    );
    $call = fn () => $http->transport()->json('Example', 'https://example.invalid/', fn ($root) => $root, 256);
    expect($call()->value)->toEqual((object) ['131072' => 1, '0131072' => 2, '-131072' => 3, '262144' => 4])
        ->and($call()->outcome)->toBe(Outcome::Malformed);
});
