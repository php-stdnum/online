<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\StreamInterface;
use Stdnum\GB\CompanyNumber;
use Stdnum\NO\Organisasjonsnummer;
use Stdnum\Online\Brreg\BrregClient;
use Stdnum\Online\CompaniesHouse\CompaniesHouseClient;
use Stdnum\Online\Krs\KrsClient;
use Stdnum\Online\Krs\Register;
use Stdnum\Online\Outcome;
use Stdnum\PL\Krs;
use Stdnum\Tests\Online\FailingStream;
use Stdnum\Tests\Online\FakeHttp;

// A synthetic Norwegian main unit can be echoed on both success and removal.
// Reading exactly the last byte need not set EOF until the next read.
it('requires a body starting at byte zero before interpreting a registry reply', function (int $status, string $prefix, bool $seekable, Outcome $expected) {
    $suffix = $status === 404 ? '' : '{"organisasjonsnummer":"987654309"}';
    $body = Stream::create($prefix.$suffix);
    if ($prefix !== '') {
        expect($body->read(18))->toBe($prefix)->and($body->tell())->toBe(18);
    }
    expect($body->eof())->toBeFalse();
    if (! $seekable) {
        $body = new class ($body) extends FailingStream {
            public function __construct(private StreamInterface $inner)
            {
            }

            public function read(mixed $length): string
            {
                return $this->inner->read($length);
            }

            public function tell(): int
            {
                return $this->inner->tell();
            }

            public function eof(): bool
            {
                return $this->inner->eof();
            }
        };
    }

    $http = new FakeHttp(new Response($status, ['Retry-After' => '7'], $body));
    $result = (new BrregClient($http->transport()))->lookup(new Organisasjonsnummer('987654309'), true);
    expect($result->outcome)->toBe($expected)
        ->and($result->httpStatus)->toBe($status)
        ->and($result->retryAfterSeconds)->toBe(7)
        ->and($http->requests)->toHaveCount(1);
})->with([
    'consumed proxy page' => [404, '<html>Proxy</html>', false, Outcome::Unavailable],
    'rewindable proxy page' => [404, '<html>Proxy</html>', true, Outcome::Unavailable],
    'consumed prefix before removal' => [410, '<html>Proxy</html>', false, Outcome::ServiceError],
    'consumed prefix before success' => [200, '<html>Proxy</html>', false, Outcome::Unavailable],
    'genuinely empty' => [404, '', false, Outcome::NotFound],
    'complete removal' => [410, '', false, Outcome::Removed],
    'complete success' => [200, '', false, Outcome::Found],
]);

it('does not read from an unverified stream position', function (?int $position, bool $seekable) {
    $body = new class ($position, $seekable) extends FailingStream {
        public int $reads = 0;

        public function __construct(private ?int $position, private bool $seekable)
        {
        }

        public function isSeekable(): bool
        {
            return $this->seekable;
        }

        public function tell(): int
        {
            return $this->position ?? throw new RuntimeException('PRIVATE');
        }

        public function read(mixed $length): string
        {
            $this->reads++;

            return '';
        }

        public function eof(): bool
        {
            return $this->reads > 0;
        }
    };
    $http = new FakeHttp(new Response(404, [], $body));
    $result = (new BrregClient($http->transport()))->lookup(new Organisasjonsnummer('987654309'), true);
    expect($result->outcome)->toBe(Outcome::Unavailable)->and($body->reads)->toBe(0);
})->with([
    'negative position' => [-1, false],
    'throwing tell' => [null, false],
    'ineffective rewind' => [18, true],
]);

it('checks the complete byte count before trusting a Norwegian reply', function (int $status, array $headers, Outcome $expected) {
    $body = $status === 404 ? '' : '{"organisasjonsnummer":"987654309"}';
    expect(strlen($body))->toBe($status === 404 ? 0 : 35);
    $http = new FakeHttp(new Response($status, $headers + ['Retry-After' => '7'], $body));
    $result = (new BrregClient($http->transport()))->lookup(new Organisasjonsnummer('987654309'), true);
    expect($result->outcome)->toBe($expected)
        ->and($result->httpStatus)->toBe($status)
        ->and($result->retryAfterSeconds)->toBe(7)
        ->and($http->requests)->toHaveCount(1);
})->with([
    'missing proxy page' => [404, ['Content-Length' => '18'], Outcome::Unavailable],
    'empty' => [404, ['Content-Length' => '0'], Outcome::NotFound],
    'short success' => [200, ['Content-Length' => '55'], Outcome::Unavailable],
    'short removal' => [410, ['Content-Length' => '55'], Outcome::ServiceError],
    'complete removal' => [410, ['Content-Length' => '35'], Outcome::Removed],
    'overlong' => [200, ['Content-Length' => '34'], Outcome::Unavailable],
    'zero declaration' => [200, ['Content-Length' => '0'], Outcome::Unavailable],
    'unsigned digits only' => [200, ['Content-Length' => '+35'], Outcome::Unavailable],
    'empty declaration' => [404, ['Content-Length' => ''], Outcome::Unavailable],
    'empty member' => [200, ['Content-Length' => '35,'], Outcome::Unavailable],
    'overflow' => [200, ['Content-Length' => str_repeat('9', 128)], Outcome::Unavailable],
    'conflicting lines' => [200, ['Content-Length' => ['34', '35']], Outcome::Unavailable],
    'conflicting later line' => [200, ['Content-Length' => ['35', '34']], Outcome::Unavailable],
    'conflicting values' => [200, ['Content-Length' => '35, 36'], Outcome::Unavailable],
    'consistent lines' => [200, ['Content-Length' => ['35', '35']], Outcome::Found],
    'consistent values' => [200, ['Content-Length' => "035,\t35"], Outcome::Found],
    'identity' => [200, ['Content-Encoding' => 'identity', 'Content-Length' => '54'], Outcome::Unavailable],
    'dechunked' => [200, ['Transfer-Encoding' => 'chunked'], Outcome::Found],
    'unresolved transfer coding' => [404, ['Transfer-Encoding' => 'gzip, chunked'], Outcome::Unavailable],
    'conflicting framing' => [200, ['Transfer-Encoding' => 'chunked', 'Content-Length' => '35'], Outcome::Unavailable],
    // A client that decodes must remove the coding and update or drop the encoded length.
    'still marked encoded' => [200, ['Content-Encoding' => 'gzip', 'Content-Length' => '35'], Outcome::Unavailable],
    'missing encoded body' => [404, ['Content-Encoding' => 'gzip'], Outcome::Unavailable],
    'decoded by client' => [200, ['X-Encoded-Content-Encoding' => 'gzip', 'X-Encoded-Content-Length' => '55'], Outcome::Found],
    'adjusted decoded length' => [200, ['X-Encoded-Content-Length' => '55', 'Content-Length' => '35'], Outcome::Found],
]);

it('uses bytes instead of characters when checking a decoded representation', function (string $length, Outcome $expected) {
    $http = new FakeHttp(new Response(200, ['Content-Length' => $length], '{"a":"ø"}'));
    $result = $http->transport()->json('Example', 'https://example.invalid/', fn ($row) => $row, 10);
    expect($result->outcome)->toBe($expected);
})->with([['9', Outcome::Unavailable], ['10', Outcome::Found]]);

it('retains the HTTP failure and delay when an error page cannot be read', function (int $status, Outcome $expected) {
    $warning = new class () extends FailingStream {
        public function read(mixed $length): string
        {
            trigger_error('PRIVATE', E_USER_WARNING);

            return '';
        }
    };
    $response = new Response($status, ['Retry-After' => '45'], $warning);
    $http = new FakeHttp($response, $response);
    $krs = (new KrsClient($http->transport()))->lookup(new Krs('0000001234'), Register::Entrepreneurs);
    $company = (new CompaniesHouseClient($http->transport()))->status(new CompanyNumber('12345'));
    foreach ([$krs, $company] as $result) {
        expect($result->outcome)->toBe($expected)
            ->and($result->httpStatus)->toBe($status)
            ->and($result->retryAfterSeconds)->toBe(45)
            ->and($result->value)->toBeNull();
    }
    expect($http->requests)->toHaveCount(2);
})->with([
    [400, Outcome::ServiceError],
    [404, Outcome::Unavailable],
    [410, Outcome::ServiceError],
    [429, Outcome::Throttled],
    [503, Outcome::Unavailable],
]);
