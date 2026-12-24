<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\Online\Krs\KrsClient;
use Stdnum\Online\Krs\Register;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\PL\Krs;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\Tests\Online\ServiceAssertions;

// Synthetic OdpisAktualny envelope. National NIP uses the weighted
// remainder of the nine digits 123456780. REGON is deliberately invalid.
function polishExtract(array $header = [], array $identifiers = ['nip' => '1234567802']): array
{
    return ['odpis' => [
        'naglowekA' => $header + [
            'numerKRS' => '0000001234',
            'rejestr' => 'RejP',
            'stanZDnia' => '29.02.2024',
            'dataCzasOdpisu' => '05.03.2024 12:01:07',
        ],
        'dane' => [
            'dzial1' => ['danePodmiotu' => ['identyfikatory' => $identifiers + ['regon' => '12345678900000']]],
            'dzial2' => ['reprezentacja' => 'discarded'],
        ],
    ]];
}

it('reads exact KRS P and national NIP independently of invalid optional REGON', function (): void {
    $http = new FakeHttp(polishExtract());
    $result = (new KrsClient($http->transport()))->lookup(new Krs('0000001234'), Register::Entrepreneurs);
    ServiceAssertions::assertRedacted($result->value, '0000001234', '1234567802');

    expect($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->krs->value)->toBe('0000001234')
        ->and($result->value->register)->toBe(Register::Entrepreneurs)
        ->and($result->value->asOf)->toBe('2024-02-29')
        ->and($result->value->generatedAt)->toBe('2024-03-05T12:01:07')
        ->and($result->value->nip->value)->toBe('1234567802')
        ->and($result->value->partial)->toBeFalse()
        ->and(serialize($result))->not->toMatch('/12345678900000|discarded/')
        ->and($http->requests)->toHaveCount(1)
        ->and((string) $http->requests[0]->getUri())->toBe('https://api-krs.ms.gov.pl/api/krs/OdpisAktualny/0000001234?rejestr=P&format=json')
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity']);
});

it('limits KRS S to the extract even if NIP would parse', function (): void {
    $http = new FakeHttp(polishExtract(['rejestr' => 'RejS']));
    $client = new KrsClient($http->transport());
    $key = new Krs('0000001234');
    $result = $client->lookup($key, Register::Associations);
    expect($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->register)->toBe(Register::Associations)
        ->and($result->value->asOf)->toBe('2024-02-29')
        ->and($result->value->nip)->toBeNull()
        ->and($result->value->partial)->toBeFalse()
        ->and($http->requests[0]->getUri()->getQuery())->toBe('rejestr=S&format=json')
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($http->requests)->toHaveCount(1);
});

it('rejects mismatched KRS and registry, retaining an extract when dates or NIP are unusable', function (): void {
    $http = new FakeHttp(
        polishExtract(['numerKRS' => '1234']),
        polishExtract(['rejestr' => 'RejS']),
        polishExtract(['stanZDnia' => '29.02.2023', 'dataCzasOdpisu' => '05.03.2024 25:00:00']),
        polishExtract([], ['nip' => '1234567803']),
        polishExtract([], []),
        polishExtract([], ['nip' => 'PL1234567802']),
        ['odpis' => ['naglowekA' => ['numerKRS' => '0000001234']]],
    );
    $client = new KrsClient($http->transport());
    $key = new Krs('0000001234');
    $lookup = fn () => $client->lookup($key, Register::Entrepreneurs);
    expect($lookup()->outcome)->toBe(Outcome::Malformed)
        ->and($lookup()->outcome)->toBe(Outcome::Malformed);
    $dates = $lookup()->value;
    expect($dates->asOf)->toBeNull()
        ->and($dates->generatedAt)->toBeNull()
        ->and($dates->nip->value)->toBe('1234567802')
        ->and($dates->partial)->toBeTrue();
    foreach ([true, false, true] as $partial) {
        $extract = $lookup()->value;
        expect($extract->asOf)->toBe('2024-02-29')
            ->and($extract->nip)->toBeNull()
            ->and($extract->partial)->toBe($partial);
    }
    expect($lookup()->outcome)->toBe(Outcome::Malformed);
});

it('marks a malformed optional KRS branch as partial without losing a valid header', function (): void {
    $payload = polishExtract();
    $payload['odpis']['dane']['dzial1'] = 'discarded';
    $result = (new KrsClient((new FakeHttp($payload))->transport()))->lookup(new Krs('0000001234'), Register::Entrepreneurs);
    expect($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->asOf)->toBe('2024-02-29')
        ->and($result->value->nip)->toBeNull()
        ->and($result->value->partial)->toBeTrue();
});

// The KRS page documents "404 – podmiot nie znaleziony" without a body, so a gateway or a
// retired route can send the same reply, even as a standard problem object.
it('leaves every KRS 404 undecided', function (string $body) {
    $http = new FakeHttp(new Response(404, ['Content-Type' => 'application/problem+json'], $body));
    $result = (new KrsClient($http->transport()))->lookup(new Krs('0000001234'), Register::Entrepreneurs);
    expect($result->outcome)->toBe(Outcome::Unknown)->and($result->value)->toBeNull()->and($result->httpStatus)->toBe(404);
})->with([
    ['{"type":"https://tools.ietf.org/html/rfc7231#section-6.5.4","title":"Not Found","status":404,"traceId":"PRIVATE"}'],
    ['<html>404</html>'],
    [str_repeat(' ', 8193)],
    [''],
]);

it('reports a KRS transport failure without a provider response', function () {
    $http = new FakeHttp(new RuntimeException('PRIVATE'));
    $result = (new KrsClient($http->transport()))->lookup(new Krs('0000001234'), Register::Entrepreneurs);
    ServiceAssertions::assertTransportFailure($result, $http);
});

function krsLookup(array $header): Result
{
    $extract = polishExtract($header);
    if (array_key_exists('rejestr', $header) && $header['rejestr'] === null) {
        unset($extract['odpis']['naglowekA']['rejestr']);
    }
    $http = new FakeHttp($extract);

    return (new KrsClient($http->transport()))->lookup(new Krs('0000001234'), Register::Entrepreneurs);
}

it('accepts each spelling of the KRS register echo and an absent one', function (?string $echo) {
    $result = krsLookup(['rejestr' => $echo]);
    expect($result->outcome)->toBe(Outcome::Found)->and($result->value->partial)->toBeFalse();
})->with(['RejP', 'P', null]);

// Each unusable date alone marks the extract.
it('marks a KRS extract partial for each single unusable date', function (array $header, ?string $asOf, ?string $generatedAt) {
    $extract = krsLookup($header)->value;
    expect($extract->asOf)->toBe($asOf)->and($extract->generatedAt)->toBe($generatedAt)->and($extract->partial)->toBeTrue();
})->with([
    'impossible day' => [['stanZDnia' => '29.02.2023'], null, '2024-03-05T12:01:07'],
    'day with a time' => [['stanZDnia' => '29.02.2024 12:01:07'], null, '2024-03-05T12:01:07'],
    'impossible instant' => [['dataCzasOdpisu' => '05.03.2024 25:00:00'], '2024-02-29', null],
    'instant without a time' => [['dataCzasOdpisu' => '05.03.2024'], '2024-02-29', null],
]);
