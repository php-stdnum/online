<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Stdnum\EU\Vat;
use Stdnum\Online\Outcome;
use Stdnum\Online\Transport;
use Stdnum\Online\VerificationVerdict;
use Stdnum\Online\Vies\ViesClient;
use Stdnum\Tests\Vies\Support\InMemoryCache;
use Stdnum\Tests\Vies\Support\QueueHttpClient;
use Stdnum\Tests\Vies\Support\TransportException;

const VIES_TEST_SECRET = 'test-cache-key-secret';

function viesResponse(int $status, string $body): ResponseInterface
{
    $factory = new Psr17Factory();

    return $factory->createResponse($status)->withBody($factory->createStream($body));
}

function viesBody(bool $isValid, string $userError = '', ?string $name = null, ?string $address = null): string
{
    return (string) json_encode([
        'isValid' => $isValid,
        'userError' => $userError,
        'name' => $name ?? '---',
        'address' => $address ?? '---',
    ]);
}

function viesSubject(string $country = 'IT', string $number = '70000000011'): Vat
{
    return new Vat($country.$number);
}

function makeVies(QueueHttpClient $client, InMemoryCache $cache, int $ttl = 3600, bool $cacheTraderInfo = false): ViesClient
{
    return new ViesClient(new Transport($client, new Psr17Factory()), $cache, VIES_TEST_SECRET, $ttl, includeTraderInfo: $cacheTraderInfo, cacheTraderInfo: $cacheTraderInfo);
}

it('interprets the genuine VIES REST negative payload shape as a negative verdict', function (): void {
    // Adapted from the live REST service on 2026-07-13 for a synthetic
    // number (DE 135792460) — the real completed-negative shape
    // (isValid:false + userError "INVALID"), including the fields the interpreter
    // ignores. No real trader data appears.
    $body = <<<'JSON'
    {
      "isValid": false,
      "requestDate": "2026-07-13T12:33:50.595Z",
      "userError": "INVALID",
      "name": "---",
      "address": "---",
      "requestIdentifier": "",
      "originalVatNumber": "135792460",
      "vatNumber": "135792460",
      "viesApproximate": {
        "name": "---", "street": "---", "postalCode": "---", "city": "---",
        "companyType": "---", "matchName": 3, "matchStreet": 3,
        "matchPostalCode": 3, "matchCity": 3, "matchCompanyType": 3
      }
    }
    JSON;
    $client = new QueueHttpClient(viesResponse(200, $body));

    $result = makeVies($client, new InMemoryCache())->verify(viesSubject('DE', '135792460'));

    expect($result->verdict)->toBe(VerificationVerdict::Negative)
        ->and($result->verdict)->not->toBe(VerificationVerdict::Undetermined)
        ->and($result->trader)->toBeNull();
});

it('maps a valid VIES response to exists, carrying trader info (when trader exposure is opted in)', function (): void {
    $client = new QueueHttpClient(viesResponse(200, viesBody(true, '', 'ACME S.r.l.', 'Via Roma 1, Milano')));

    $result = makeVies($client, new InMemoryCache(), cacheTraderInfo: true)->verify(viesSubject());

    expect($result->verdict)->toBe(VerificationVerdict::Positive)
        ->and($result->trader?->name)->toBe('ACME S.r.l.')
        ->and($result->trader?->address)->toBe('Via Roma 1, Milano');
});

it('treats masked "---" trader fields as absent', function (): void {
    $client = new QueueHttpClient(viesResponse(200, viesBody(true))); // name/address = "---"

    $result = makeVies($client, new InMemoryCache())->verify(viesSubject());

    expect($result->verdict)->toBe(VerificationVerdict::Positive)
        ->and($result->trader)->toBeNull();
});

it('treats a non-string trader field as absent (defensive parsing)', function (): void {
    // A VIES body whose `name` is a JSON number, not a string: cleanField() must
    // return null for it rather than assume a string, while a genuine string
    // `address` is still carried through. Trader exposure is opted in so the
    // parsed shape is observable on the return value.
    $body = '{"isValid": true, "userError": "", "name": 12345, "address": "Via Roma 1, Milano"}';
    $client = new QueueHttpClient(viesResponse(200, $body));

    $result = makeVies($client, new InMemoryCache(), cacheTraderInfo: true)->verify(viesSubject());

    expect($result->verdict)->toBe(VerificationVerdict::Positive)
        ->and($result->trader?->name)->toBeNull()
        ->and($result->trader?->address)->toBe('Via Roma 1, Milano');
});

it('maps the service\'s real negative (isValid=false + userError INVALID) to a negative verdict', function (): void {
    $client = new QueueHttpClient(viesResponse(200, viesBody(false, 'INVALID')));

    $result = makeVies($client, new InMemoryCache())->verify(viesSubject());

    expect($result->verdict)->toBe(VerificationVerdict::Negative)
        ->and($result->verdict)->not->toBe(VerificationVerdict::Undetermined);
});

it('never declares a number absent without the explicit INVALID tag', function (callable $arrange): void {
    /** @var QueueHttpClient $client */
    $client = $arrange();

    $result = makeVies($client, new InMemoryCache())->verify(viesSubject());

    // The dangerous inverse: absent declared on no verdict.
    expect($result->verdict)->not->toBe(VerificationVerdict::Negative)
        ->and($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($result->reason)->toBe(Outcome::Malformed);
})->with([
    // A bare isValid:false with no userError is not the service's real negative
    // shape — it must not collapse to "not exists".
    'bare isValid:false (empty userError)' => fn () => new QueueHttpClient(viesResponse(200, viesBody(false, ''))),
    // A userError present but not a string is a schema fault (once silently
    // coerced to "" and turned into a false "not exists").
    'wrong-typed userError (array)' => fn () => new QueueHttpClient(viesResponse(200, '{"isValid":false,"userError":["INVALID"]}')),
    'wrong-typed userError on a positive' => fn () => new QueueHttpClient(viesResponse(200, '{"isValid":true,"userError":null}')),
    // A userError that contradicts isValid is malformed, not a verdict.
    'contradiction: VALID + isValid:false' => fn () => new QueueHttpClient(viesResponse(200, viesBody(false, 'VALID'))),
    'contradiction: INVALID + isValid:true' => fn () => new QueueHttpClient(viesResponse(200, viesBody(true, 'INVALID'))),
]);

it('trusts a positive verdict whether tagged VALID or left empty', function (string $body): void {
    $client = new QueueHttpClient(viesResponse(200, $body));

    expect(makeVies($client, new InMemoryCache())->verify(viesSubject())->verdict)->toBe(VerificationVerdict::Positive);
})->with([
    'explicit VALID' => viesBody(true, 'VALID', 'ACME', 'Milano'),
    'empty userError' => viesBody(true, '', 'ACME', 'Milano'),
    'omitted userError' => '{"isValid":true}',
]);

it('maps an unrecognized non-empty userError to undetermined, never to a negative verdict', function (): void {
    $client = new QueueHttpClient(viesResponse(200, viesBody(false, 'SOME_FUTURE_CODE')));

    $result = makeVies($client, new InMemoryCache())->verify(viesSubject());

    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($result->verdict)->not->toBe(VerificationVerdict::Negative);
});

it('maps every VIES userError / failure to undetermined, never to a negative verdict', function (callable $arrange, Outcome $reason): void {
    /** @var QueueHttpClient $client */
    $client = $arrange();

    $result = makeVies($client, new InMemoryCache())->verify(viesSubject());

    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($result->verdict)->not->toBe(VerificationVerdict::Negative)   // the crucial distinction
        ->and($result->reason)->toBe($reason);
})->with([
    'MS_UNAVAILABLE -> serviceUnavailable' => [
        fn () => new QueueHttpClient(viesResponse(200, viesBody(false, 'MS_UNAVAILABLE'))),
        Outcome::Unavailable,
    ],
    'TIMEOUT -> timeout' => [
        fn () => new QueueHttpClient(viesResponse(200, viesBody(false, 'TIMEOUT'))),
        Outcome::Timeout,
    ],
    'MS_MAX_CONCURRENT_REQ -> rateLimited' => [
        fn () => new QueueHttpClient(viesResponse(200, viesBody(false, 'MS_MAX_CONCURRENT_REQ'))),
        Outcome::Throttled,
    ],
    'HTTP 429 -> rateLimited' => [
        fn () => new QueueHttpClient(viesResponse(429, '')),
        Outcome::Throttled,
    ],
    'HTTP 500 -> serviceUnavailable' => [
        fn () => new QueueHttpClient(viesResponse(500, '')),
        Outcome::Unavailable,
    ],
    'transport exception -> transportError' => [
        fn () => new QueueHttpClient(new TransportException('connection refused')),
        Outcome::TransportError,
    ],
    'non-JSON body -> malformedResponse' => [
        fn () => new QueueHttpClient(viesResponse(200, 'not json at all')),
        Outcome::Malformed,
    ],
    'JSON without isValid -> malformedResponse' => [
        fn () => new QueueHttpClient(viesResponse(200, '{"foo":1}')),
        Outcome::Malformed,
    ],
]);

it('builds a GET request to the VIES REST endpoint with the subject inputs', function (): void {
    $client = new QueueHttpClient(viesResponse(200, viesBody(true)));

    makeVies($client, new InMemoryCache())->verify(viesSubject('IT', '70000000011'));

    $request = $client->requests[0];
    expect($request->getMethod())->toBe('GET')
        ->and((string) $request->getUri())->toContain('/rest-api/ms/IT/vat/70000000011')
        ->and($request->getHeaderLine('Accept'))->toBe('application/json');
});

it('exposes only the supplied trader fields on an explicit VALID result', function (?string $name, ?string $address, ?string $expectedName, ?string $expectedAddress): void {
    $client = new QueueHttpClient(viesResponse(200, viesBody(true, 'VALID', $name, $address)));
    $result = makeVies($client, new InMemoryCache(), cacheTraderInfo: true)->verify(viesSubject());

    expect($result->verdict)->toBe(VerificationVerdict::Positive)
        ->and($result->trader === null)->toBe($expectedName === null && $expectedAddress === null)
        ->and($result->trader?->name)->toBe($expectedName)
        ->and($result->trader?->address)->toBe($expectedAddress);
})->with([
    'name only' => [' Sample trader ', '  ', 'Sample trader', null],
    'address only' => [' --- ', ' Sample address ', null, 'Sample address'],
    'both withheld' => ['---', '', null, null],
]);
