<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Stdnum\Global\Isbn13;
use Stdnum\Global\Isni;
use Stdnum\Global\Issn;
use Stdnum\Global\Ror;
use Stdnum\Online\Crossref\CrossrefClient;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\Ror\RorClient;
use Stdnum\Online\Transport;
use Stdnum\Tests\Online\FakeHttp;

it('encodes the same five diagnostic fields for every outcome and never the value', function (Outcome $outcome) {
    $value = $outcome === Outcome::Found ? (object) ['key' => 'PRIVATE'] : null;
    $closed = $outcome === Outcome::Discontinued;
    $result = new Result('Example', new DateTimeImmutable('2026-06-15T14:00:07.25+02:00'), $outcome, $value, $closed ? null : 200, $closed ? null : 17);
    $expected = '{"source":"Example","observedAt":"2026-06-15T12:00:07Z","outcome":"'.$outcome->value.'","httpStatus":200,"retryAfterSeconds":17}';
    if ($closed) {
        $expected = '{"source":"Example","observedAt":"2026-06-15T12:00:07Z","outcome":"discontinued","httpStatus":null,"retryAfterSeconds":null}';
    }
    expect(json_encode($result))->toBe($expected)
        ->and(json_last_error())->toBe(JSON_ERROR_NONE)
        ->and(json_encode($result, JSON_THROW_ON_ERROR))->toBe($expected)
        ->and(json_encode(['context' => $result], JSON_THROW_ON_ERROR))->toBe('{"context":'.$expected.'}');
})->with(Outcome::cases());

it('keeps nulls in the encoded diagnostics', function () {
    $result = new Result('Example', new DateTimeImmutable('2026-06-15T12:00:00Z'), Outcome::GateFailure);
    expect(json_encode($result))->toBe('{"source":"Example","observedAt":"2026-06-15T12:00:00Z","outcome":"gate_failure","httpStatus":null,"retryAfterSeconds":null}');
});

// Stored or exchanged values. Renaming one breaks consumers.
it('publishes a stable text value for each outcome', function () {
    expect(array_column(Outcome::cases(), 'value', 'name'))->toBe([
        'Found' => 'found', 'Unknown' => 'unknown', 'NotFound' => 'not_found', 'Removed' => 'removed',
        'OutOfScope' => 'out_of_scope', 'ConfigurationError' => 'configuration_error', 'Malformed' => 'malformed', 'Ambiguous' => 'ambiguous',
        'ServiceError' => 'service_error', 'AccessDenied' => 'access_denied', 'Throttled' => 'throttled',
        'Unavailable' => 'unavailable', 'Timeout' => 'timeout', 'TransportError' => 'transport_error', 'Discontinued' => 'discontinued',
        'Redirect' => 'redirect', 'TooLarge' => 'too_large',
        'LocalThrottle' => 'local_throttle', 'GateFailure' => 'gate_failure',
    ]);
});

it('refuses contradictory results without repeating their content', function (Outcome $outcome, ?object $value, ?int $retry) {
    try {
        new Result('Example', new DateTimeImmutable(), $outcome, $value, null, $retry);
        test()->fail('A contradictory result was accepted.');
    } catch (InvalidArgumentException $error) {
        expect($error->getMessage())->not->toContain('PRIVATE')->and($error->getPrevious())->toBeNull();
    }
})->with([
    'miss with a value' => [Outcome::NotFound, (object) ['PRIVATE' => true], null],
    'found without a value' => [Outcome::Found, null, null],
    'negative delay' => [Outcome::Throttled, null, -1],
]);

// A page answers the query even when no result matches, so its emptiness is not a NotFound.
it('returns an empty page as Found', function (Closure $query, string $list) {
    $result = $query((new FakeHttp([
        'number_of_results' => 0, 'items' => [],
        'status' => 'ok', 'message-type' => 'work-list', 'message' => ['total-results' => 0, 'items' => []],
    ]))->transport());
    expect($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->{$list})->toBe([])
        ->and($result->value->totalCandidates)->toBe(0)
        ->and($result->value->partial)->toBeFalse();
})->with([
    'works()' => [static fn (Transport $transport) => (new CrossrefClient($transport))->works(new Issn('0000-0027')), 'works'],
    'worksByIsbn()' => [static fn (Transport $transport) => (new CrossrefClient($transport))->worksByIsbn(new Isbn13('9780000000064')), 'works'],
    'byIsni()' => [static fn (Transport $transport) => (new RorClient($transport))->byIsni(new Isni('0000000000000028'), institutional: true), 'matches'],
]);

// Encoding the value itself is an explicit choice of the application.
it('encodes a value only when the application selects it', function () {
    $result = new Result('Example', new DateTimeImmutable('@0'), Outcome::Found, new Ror('000000195'));
    expect(json_encode($result, JSON_THROW_ON_ERROR))->not->toContain('000000195')
        ->and(json_encode(['ror' => $result]))->not->toContain('000000195')
        ->and(json_encode($result->value, JSON_THROW_ON_ERROR))->toBe('"000000195"');
});

it('never attaches a fresh HTTP status or retry advice to a discontinued service', function () {
    $now = new DateTimeImmutable();
    expect(fn () => new Result('Closed', $now, Outcome::Discontinued, httpStatus: 200))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new Result('Closed', $now, Outcome::Discontinued, retryAfterSeconds: 30))->toThrow(InvalidArgumentException::class);
});
