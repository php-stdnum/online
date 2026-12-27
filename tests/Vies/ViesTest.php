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

function viesBody(bool $valid, string $error = '', ?string $name = null, ?string $address = null): string
{
    return (string) json_encode([
        'countryCode' => 'IT',
        'vatNumber' => '70000000011',
        'valid' => $valid,
        'errorWrappers' => $error === '' ? [] : [['error' => $error]],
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
    return new ViesClient(new Transport($client, new Psr17Factory(), new Psr17Factory()), $cache, VIES_TEST_SECRET, $ttl, includeTraderInfo: $cacheTraderInfo, cacheTraderInfo: $cacheTraderInfo);
}

it('accepts a matched negative response with no optional trader details', function (): void {
    $body = '{"countryCode":"DE","vatNumber":"135792460","valid":false,"requestDate":"2026-07-13T12:33:50.595Z"}';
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
    // The name is a JSON number and must read as null. The address is a string
    // and must be kept. Both show only when the caller asks for trader details.
    $body = '{"countryCode":"IT","vatNumber":"70000000011","valid":true, "name": 12345, "address": "Via Roma 1, Milano"}';
    $client = new QueueHttpClient(viesResponse(200, $body));

    $result = makeVies($client, new InMemoryCache(), cacheTraderInfo: true)->verify(viesSubject());

    expect($result->verdict)->toBe(VerificationVerdict::Positive)
        ->and($result->trader?->name)->toBeNull()
        ->and($result->trader?->address)->toBe('Via Roma 1, Milano');
});

it('requires a boolean and both matching identifiers', function (string $body): void {
    $client = new QueueHttpClient(viesResponse(200, $body));
    $result = makeVies($client, new InMemoryCache())->verify(viesSubject());
    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($result->reason)->toBe(Outcome::Malformed);
})->with([
    '{"valid":false}', '{"valid":true}', '{"countryCode":"IT","valid":false}',
    '{"vatNumber":"70000000011","valid":true}', '{"countryCode":"IT","vatNumber":"70000000011"}',
    '{"countryCode":"IT","vatNumber":"70000000011","valid":false,"userError":"VALID"}',
    '{"countryCode":"IT","vatNumber":"70000000011","valid":true,"userError":"INVALID"}',
    '{"countryCode":"IT","vatNumber":"70000000011","valid":true,"errorWrappers":{}}',
    '{"isValid":true,"userError":"VALID"}', '{"isValid":false,"userError":"INVALID"}',
]);

it('maps an unrecognized error code to undetermined, never to a negative verdict', function (): void {
    $client = new QueueHttpClient(viesResponse(200, viesBody(false, 'SOME_FUTURE_CODE')));

    $result = makeVies($client, new InMemoryCache())->verify(viesSubject());

    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($result->verdict)->not->toBe(VerificationVerdict::Negative);
});

it('maps every VIES failure to undetermined, never to a negative verdict', function (callable $arrange, Outcome $reason): void {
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
    'JSON without valid -> malformedResponse' => [
        fn () => new QueueHttpClient(viesResponse(200, '{"foo":1}')),
        Outcome::Malformed,
    ],
]);

it('builds a POST request to the VIES REST endpoint with the subject inputs', function (): void {
    $client = new QueueHttpClient(viesResponse(200, viesBody(true)));

    makeVies($client, new InMemoryCache())->verify(viesSubject('IT', '70000000011'));

    $request = $client->requests[0];
    expect($request->getMethod())->toBe('POST')
        ->and((string) $request->getUri())->toEndWith('/rest-api/check-vat-number')
        ->and((string) $request->getBody())->toBe('{"countryCode":"IT","vatNumber":"70000000011"}')
        ->and($request->getHeaderLine('Accept'))->toBe('application/json');
});

it('exposes only the supplied trader fields on a positive result', function (?string $name, ?string $address, ?string $expectedName, ?string $expectedAddress): void {
    $client = new QueueHttpClient(viesResponse(200, viesBody(true, '', $name, $address)));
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
