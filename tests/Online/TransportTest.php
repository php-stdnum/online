<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Stdnum\Online\Outcome;
use Stdnum\Online\Transport;
use Stdnum\Tests\Online\FailingStream;
use Stdnum\Tests\Online\FakeHttp;

it('observes only an explicit bounded request, without retrying or exposing the body', function ($response, $expected, $delay = null) {
    $http = new FakeHttp($response);
    $client = $http->transport();
    expect($http->requests)->toBe([]);
    $result = $client->json('Example', 'https://example.invalid/?q=PRIVATE', fn ($root) => (object) ['ok' => true], 16);
    expect($http->requests)->toHaveCount(1)
        ->and($result->outcome->name)->toBe($expected)
        ->and($result->observedAt->getTimezone()->getName())->toBe('UTC')
        ->and($result->retryAfterSeconds)->toBe($delay)
        ->and(serialize($result))->not->toContain('PRIVATE');
})->with([
    [new Response(401), 'AccessDenied'], [new Response(403), 'AccessDenied'],
    [new Response(404), 'Unavailable'], [new Response(302, ['Location' => 'https://example.invalid']), 'Redirect'],
    [new Response(400), 'ServiceError'], [new Response(410), 'ServiceError'],
    [new Response(408), 'Unavailable'], [new Response(500), 'Unavailable'],
    [new Response(503, ['Retry-After' => 'Mon, 15 Jun 2026 12:02:00 GMT']), 'Unavailable', 120],
    [new Response(429, ['Retry-After' => '17']), 'Throttled', 17],
    [new Response(429, ['Retry-After' => 'yesterday']), 'Throttled'],
    [new RuntimeException('PRIVATE'), 'TransportError'], ['{', 'Malformed'], ['[]', 'Malformed'],
    ['{"a":"PRIVATE"} ', 'Found'], ['{"a":"PRIVATE"}  ', 'TooLarge'],
]);

it('limits a non-seekable response without trusting content length or reading to the end', function () {
    [$read,$write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    fwrite($write, str_repeat('x', 8192));
    fclose($write);
    $http = new FakeHttp(new Response(200, ['Content-Length' => '1'], $read));
    $result = $http->transport()->json('Example', 'https://example.invalid', fn () => new stdClass(), 128);
    expect($result->outcome)->toBe(Outcome::TooLarge);
    if (is_resource($read)) {
        expect(feof($read))->toBeFalse();
    }
});

it('separates top-level JSON lists from map-shaped replies and null elements', function () {
    $http = new FakeHttp('[null]', '{}', '{"0":{}}');
    $call = fn () => $http->transport()->jsonList(
        'Example',
        'https://example.invalid',
        fn (array $rows) => (object) ['count' => count($rows)],
        256,
    );
    expect($call()->value->count)->toBe(1)
        ->and($call()->outcome)->toBe(Outcome::Malformed)
        ->and($call()->outcome)->toBe(Outcome::Malformed);
});

it('keeps transport state and successful payloads out of native debug dumps', function () {
    $http = new FakeHttp('{"private":"OMIT"}');
    $transport = $http->transport();
    $result = $transport->json('Example', 'https://example.invalid/?q=PRIVATE', fn ($row) => $row, 32);
    expect($result->value->private)->toBe('OMIT')
        ->and(print_r([$transport, $result], true))->not->toMatch('/PRIVATE|OMIT/');
});

it('does not expose a failed clock callback or its exception chain', function () {
    $factory = new Psr17Factory();
    $transport = new Transport(new FakeHttp('{}'), $factory, clock: static function () {
        throw new RuntimeException('PRIVATE', previous: new RuntimeException('OMIT'));
    });
    try {
        $transport->json('Example', 'https://example.invalid/?q=PRIVATE', fn ($row) => $row, 32);
        test()->fail('An invalid clock cannot timestamp observations.');
    } catch (RuntimeException $error) {
        expect($error->getMessage())->toBe('Online observation clock failed.')
            ->and($error->getPrevious())->toBeNull();
    }
});

// A proxy or a retired route can answer 404 as well. Only the wording documented
// by a provider can establish a miss, so each adapter supplies its own reading.
it('leaves an error reply inconclusive unless the adapter recognizes its body', function (int $status, string $body, Outcome $expected) {
    $http = new FakeHttp(new Response($status, ['Retry-After' => '9'], $body));
    $signal = static fn (int $status, ?string $body): ?Outcome => match ([$status, $body]) {
        [404, '{"miss":"PRIVATE"}'] => Outcome::NotFound,
        [410, ''] => Outcome::Removed,
        [400, 'updating'] => Outcome::Unavailable,
        // Null stands for an error page over the 8 KiB limit.
        [404, null] => Outcome::Unknown,
        default => null,
    };
    $result = $http->transport()->json('Example', 'https://example.invalid/', fn ($root) => $root, 32768, signal: $signal);
    expect($result->outcome)->toBe($expected)
        ->and($result->httpStatus)->toBe($status)
        ->and($result->retryAfterSeconds)->toBe(9)
        ->and($result->value)->toBeNull()
        ->and(serialize($result))->not->toContain('PRIVATE')
        ->and($http->requests)->toHaveCount(1);
})->with([
    'documented miss' => [404, '{"miss":"PRIVATE"}', Outcome::NotFound],
    'proxy page' => [404, '<html>Not Found</html>', Outcome::Unavailable],
    'empty reply' => [404, '', Outcome::Unavailable],
    'documented removal' => [410, '', Outcome::Removed],
    'other removal page' => [410, '<html>Gone</html>', Outcome::ServiceError],
    'temporary refusal' => [400, 'updating', Outcome::Unavailable],
    'other refusal' => [400, 'invalid', Outcome::ServiceError],
    'longest error page' => [404, str_repeat(' ', 8192), Outcome::Unavailable],
    'oversized error page' => [404, str_repeat(' ', 8193), Outcome::Unknown],
    'outage carrying a miss' => [503, '{"miss":"PRIVATE"}', Outcome::Unavailable],
    'refused access carrying a miss' => [403, '{"miss":"PRIVATE"}', Outcome::AccessDenied],
]);

it('keeps the generic outcome when an error body cannot be read or interpreted', function () {
    $broken = new class () extends FailingStream {
    };
    $http = new FakeHttp(new Response(404, [], $broken), new Response(404, [], 'x'));
    $client = $http->transport();
    $call = fn ($signal) => $client->json('Example', 'https://example.invalid/', fn ($root) => $root, 32, signal: $signal)->outcome;
    expect($call(fn () => Outcome::NotFound))->toBe(Outcome::Unavailable)
        ->and($call(fn () => throw new RuntimeException('PRIVATE')))->toBe(Outcome::Unavailable);
});

it('does not take a body that ends early for a complete reply', function () {
    $short = new class () extends FailingStream {
        private bool $sent = false;

        public function read(mixed $length): string
        {
            [$part, $this->sent] = [$this->sent ? '' : '{}', true];

            return $part;
        }
    };
    $result = (new FakeHttp(new Response(200, [], $short)))->transport()->json('Example', 'https://example.invalid/', fn ($root) => $root, 32);
    expect($result->outcome)->toBe(Outcome::Unavailable)->and($result->httpStatus)->toBe(200);
});

// Symfony's stream wrapper reports a broken transfer as E_USER_WARNING with the full URL.
it('turns a warning raised while reading into an outcome and restores the application handler', function (int $level) {
    $stream = new class ($level) extends FailingStream {
        public function __construct(private int $level)
        {
        }

        public function read(mixed $length): string
        {
            $this->level === E_WARNING ? fopen('/nonexistent/PRIVATE', 'r') : trigger_error('Broken transfer for https://example.invalid/?q=PRIVATE', $this->level);

            return '{}';
        }
    };
    $seen = [];
    set_error_handler(static function (int $severity, string $message) use (&$seen): bool {
        $seen[] = $message;

        return true;
    });
    try {
        $result = (new FakeHttp(new Response(200, [], $stream)))->transport()->json('Example', 'https://example.invalid/?q=PRIVATE', fn ($root) => $root, 32);
        try {
            trigger_error('application warning', E_USER_WARNING);
        } catch (RuntimeException $leftover) {
            $seen[] = $leftover->getMessage();
        }
    } finally {
        restore_error_handler();
    }
    expect($result->outcome)->toBe(Outcome::TransportError)
        ->and($result->httpStatus)->toBe(200)
        ->and($seen)->toBe(['application warning']);
})->with([E_USER_WARNING, E_WARNING]);

it('parses an ordinary reply that a provider documents for an error status', function (int $status, Outcome $expected) {
    $http = new FakeHttp(new Response($status, ['Retry-After' => '3'], '{"id":7}'));
    $result = $http->transport()->json(
        'Example',
        'https://example.invalid/',
        fn ($root) => (object) ['id' => $root->id],
        32,
        signal: static fn (int $status, ?string $body): ?object => $status === 410 ? null : (object) ['id' => json_decode((string) $body)->id],
    );
    expect($result->outcome)->toBe($expected)->and($result->value?->id)->toBe($expected === Outcome::Found ? 7 : null)
        ->and($result->httpStatus)->toBe($status)->and($result->retryAfterSeconds)->toBe(3);
})->with([[404, Outcome::Found], [410, Outcome::ServiceError], [503, Outcome::Unavailable], [403, Outcome::AccessDenied]]);

it('never takes an ordinary reply from an error page over the limit', function () {
    $http = new FakeHttp(new Response(404, [], '{"id":7}'.str_repeat(' ', 8192)));
    $result = $http->transport()->json('Example', 'https://example.invalid/', fn ($root) => $root, 32768, signal: static fn (int $status, ?string $body): ?object => $body === null ? null : json_decode($body));
    expect($result->outcome)->toBe(Outcome::Unavailable)->and($result->value)->toBeNull();
});

it('never accepts a normal XML result on HTTP 500', function () {
    $http = new FakeHttp(new Response(500, [], '<Result>false</Result>'));
    $result = $http->transport()->xml(
        'Example',
        'https://example.invalid/',
        static fn (string $body) => (object) ['answer' => $body],
        64,
        [],
        '<Query/>',
    );

    expect($result->outcome)->toBe(Outcome::Unavailable)
        ->and($result->httpStatus)->toBe(500)
        ->and($result->value)->toBeNull();
});

it('never interprets a JSON reply as a SOAP fault on HTTP 500', function () {
    $http = new FakeHttp(new Response(500, [], '{}'));
    expect($http->transport()->json('Example', 'https://example.invalid/', fn () => Outcome::ServiceError, 32)->outcome)->toBe(Outcome::Unavailable);
});

it('rewinds a body that another component has read and refuses one it cannot rewind', function () {
    $read = new Response(200, [], '{"count":3}');
    $read->getBody()->getContents();
    $forward = new class () extends FailingStream {
        public function read(mixed $length): string
        {
            return '';
        }

        public function eof(): bool
        {
            return true;
        }

        public function tell(): int
        {
            return 11;
        }
    };
    $http = new FakeHttp($read, new Response(200, [], $forward), new Response(404, [], $forward));
    $signals = 0;
    $call = function () use ($http, &$signals) {
        return $http->transport()->json('Example', 'https://example.invalid', fn ($row) => $row, 32, signal: function () use (&$signals) {
            $signals++;

            return Outcome::NotFound;
        });
    };
    expect($call()->value->count)->toBe(3)
        ->and($call()->outcome)->toBe(Outcome::Unavailable)
        ->and($call()->outcome)->toBe(Outcome::Unavailable)
        ->and($signals)->toBe(0);
});

it('keeps the provider delay when the body breaks during the transfer', function () {
    $http = new FakeHttp(new Response(200, ['Retry-After' => '7'], new FailingStream()));
    $result = $http->transport()->json('Example', 'https://example.invalid', fn ($row) => $row, 32);
    expect($result->outcome)->toBe(Outcome::TransportError)->and($result->httpStatus)->toBe(200)->and($result->retryAfterSeconds)->toBe(7);
});

// Exception traces and error reports print arguments. Only fixed or numeric ones may appear.
it('marks every argument that can carry a subject or a reply as sensitive', function () {
    $plain = ['bool', 'int', 'DateTimeImmutable', 'Outcome', 'Register', 'VerificationVerdict', 'CacheOperation'];
    $fixed = ['$source', '$headers', '$kind', '$method', '$state', '$file'];
    $seen = $marked = 0;
    $open = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src', FilesystemIterator::SKIP_DOTS)) as $file) {
        $tokens = array_values(array_filter(PhpToken::tokenize(file_get_contents($file->getPathname())), static fn ($token) => ! $token->isIgnorable()));
        for ($i = 0; $i < count($tokens); $i++) {
            if (! $tokens[$i]->is([T_FN, T_FUNCTION])) {
                continue;
            }
            while ($tokens[$i]->text !== '(') {
                $i++;
            }
            $depth = 0;
            $sensitive = false;
            $types = [];
            do {
                $token = $tokens[$i];
                $depth += match ($token->text) {
                    '(', '[', '#[' => 1,
                    ')', ']' => -1,
                    default => 0,
                };
                if (str_ends_with($token->text, 'SensitiveParameter')) {
                    $sensitive = true;
                } elseif ($token->is(T_VARIABLE) && $depth === 1) {
                    $seen++;
                    $marked += (int) $sensitive;
                    if (! $sensitive && ! in_array($token->text, $fixed, true) && array_intersect($types, $plain) === []) {
                        $open[] = $file->getFilename().' '.$token->text;
                    }
                    $sensitive = false;
                    $types = [];
                } elseif ($depth === 1) {
                    $types[] = $token->text;
                }
                $i++;
            } while ($depth > 0);
        }
    }
    expect($open)->toBe([])->and($seen)->toBeGreaterThan(50)->and($marked)->toBeGreaterThan(25);
});

it('reports every redirect status as a redirect', function (int $status) {
    $http = new FakeHttp(new Response($status, ['Location' => 'https://example.invalid/'], '{}'));
    expect($http->transport()->json('Example', 'https://example.invalid/', fn ($root) => $root, 32)->outcome)->toBe(Outcome::Redirect);
})->with([300, 303, 307, 308, 399]);

it('reads a successful answer only from status 200', function (int $status) {
    $http = new FakeHttp(new Response($status, [], '{"a":1}'));
    $result = $http->transport()->json('Example', 'https://example.invalid/', fn ($root) => $root, 32);
    expect($result->outcome)->toBe(Outcome::ServiceError)->and($result->value)->toBeNull();
})->with([201, 203, 204, 206, 299]);

it('asks the body for one byte beyond the bound and no more', function () {
    $stream = new class () extends FailingStream {
        public int $asked = 0;

        public function read(mixed $length): string
        {
            $this->asked += $length;

            return str_repeat(' ', $length);
        }
    };
    $http = new FakeHttp(new Response(200, [], $stream));
    expect($http->transport()->json('Example', 'https://example.invalid/', fn ($root) => $root, 10000)->outcome)->toBe(Outcome::TooLarge)
        ->and($stream->asked)->toBe(10001);
});

it('recognizes a plain body whatever the case of its coding', function (string $header, string $value) {
    $http = new FakeHttp(new Response(200, [$header => $value], '{}'));
    expect($http->transport()->json('Example', 'https://example.invalid/', fn ($root) => $root, 32)->outcome)->toBe(Outcome::Found);
})->with([['Content-Encoding', 'Identity'], ['Transfer-Encoding', 'Chunked']]);

it('lets an application handler without a return value consume a diagnostic', function () {
    $stream = new class () extends FailingStream {
        private bool $sent = false;

        public function read(mixed $length): string
        {
            trigger_error('stream notice', E_USER_NOTICE);
            [$part, $this->sent] = [$this->sent ? '' : '{}', true];

            return $part;
        }

        public function eof(): bool
        {
            return true;
        }
    };
    $seen = [];
    set_error_handler(static function (int $level, string $message) use (&$seen): void {
        $seen[] = $message;
    });
    error_clear_last();
    ob_start();
    try {
        $result = (new FakeHttp(new Response(200, [], $stream)))->transport()->json('Example', 'https://example.invalid/', fn ($root) => $root, 32);
        $last = error_get_last();
    } finally {
        ob_end_clean();
        restore_error_handler();
        error_clear_last();
    }
    expect($result->outcome)->toBe(Outcome::Found)->and($seen)->toBe(['stream notice', 'stream notice'])->and($last)->toBeNull();
});

it('timestamps an observation in UTC whatever the zone of the host', function () {
    $zone = date_default_timezone_get();
    date_default_timezone_set('Pacific/Kiritimati');
    try {
        $result = (new Transport(new FakeHttp('{}'), new Psr17Factory()))->json('Example', 'https://example.invalid/', fn ($root) => $root, 32);
    } finally {
        date_default_timezone_set($zone);
    }
    expect($result->observedAt->getTimezone()->getName())->toBe('UTC');
});

it('turns an unexpected adapter failure into a malformed reply', function () {
    $transport = (new FakeHttp('{}'))->transport();
    $result = null;
    expect(function () use ($transport, &$result) {
        $result = $transport->json('Example', 'https://example.invalid/', fn () => throw new RuntimeException('PRIVATE'), 32);
    })->not->toThrow(RuntimeException::class);
    expect($result?->outcome)->toBe(Outcome::Malformed)->and($result?->httpStatus)->toBe(200);
});

// PSR-7 1.1 uses PHPDoc for these return types. Version 2 enforces them in PHP.
it('rejects invalid HTTP statuses before interpreting the body', function (mixed $status) {
    $reply = $this->createStub(ResponseInterface::class);
    $reply->method('getStatusCode')->willReturnCallback(static fn () => $status);
    $reply->method('getHeader')->willReturn([]);
    $transport = (new FakeHttp($reply))->transport();
    $call = fn () => $transport->json('Example', 'https://example.invalid/', fn ($root) => $root, 32);
    $result = null;
    expect(function () use ($call, &$result) {
        $result = $call();
    })->not->toThrow(Throwable::class);
    expect($result->outcome)->toBe(Outcome::TransportError)
        ->and($result->httpStatus)->toBeNull()
        ->and($result->value)->toBeNull();
})->with(['200', 0, 99, 600, 1000]);

it('stops at the first non-string read even when the stream would keep returning false', function () {
    $reads = 0;
    $stream = $this->createStub(StreamInterface::class);
    $stream->method('getSize')->willReturn(null);
    $stream->method('isSeekable')->willReturn(false);
    $stream->method('tell')->willReturn(0);
    $stream->method('read')->willReturnCallback(static function () use (&$reads) {
        // Bound the test itself even if the invalid read is retried.
        return match (++$reads) {
            1 => '{}',
            2 => false,
            default => throw new RuntimeException('Unexpected extra read.'),
        };
    });
    $reply = new Response(200, ['Retry-After' => '42'], $stream);
    $result = (new FakeHttp($reply))->transport()->json('Example', 'https://example.invalid/', fn ($root) => $root, 32);
    expect($reads)->toBe(2)
        ->and($result->outcome)->toBe(Outcome::TransportError)
        ->and($result->httpStatus)->toBe(200)
        ->and($result->retryAfterSeconds)->toBe(42)
        ->and($result->value)->toBeNull();
});
