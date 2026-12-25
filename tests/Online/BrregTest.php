<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\NO\Organisasjonsnummer;
use Stdnum\NO\Postnummer;
use Stdnum\Online\Brreg\BrregClient;
use Stdnum\Online\Outcome;
use Stdnum\Tests\Online\FailingStream;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\Tests\Online\ServiceAssertions;

// Synthetic mod-11 vectors over 98765430 and 98765431, wire fields
// from Brønnøysundregistrene's Enhetsregisteret v2 documentation.
it('reads the exact Norwegian main unit and its explicit MVA indicator only', function (): void {
    $unit = [
        'organisasjonsnummer' => '987654309',
        'organisasjonsform' => ['kode' => 'AS'],
        'registrertIMvaregisteret' => false,
        'frivilligMvaRegistrertBeskrivelser' => ['discarded'],
        'navn' => 'discarded',
    ];
    $http = new FakeHttp($unit, [
        'registrertIMvaregisteret' => true,
        'registreringsdatoMerverdiavgiftsregisteret' => '2025-03-01',
    ] + $unit);
    $client = new BrregClient($http->transport());
    $number = new Organisasjonsnummer('987 654 309');
    $result = $client->lookup($number, institutional: true);
    ServiceAssertions::assertRedacted($result->value, '987654309');
    expect($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->number->value)->toBe('987654309')
        ->and($result->value->vatRegistered)->toBeFalse()
        ->and($result->value->deletedOn)->toBeNull()
        ->and($result->value->vatRegisteredOn)->toBeNull()
        ->and($result->value->partial)->toBeFalse()
        ->and($result->source)->toContain('Brønnøysundregistrene')
        ->and(serialize($result))->not->toContain('discarded')
        ->and($http->requests)->toHaveCount(1)
        ->and((string) $http->requests[0]->getUri())->toBe('https://data.brreg.no/enhetsregisteret/api/enheter/987654309')
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($http->requests[0]->getHeaderLine('Accept'))->toBe('application/vnd.brreg.enhetsregisteret.enhet.v2+json;charset=UTF-8');

    $positive = $client->lookup($number, true)->value;
    expect($positive->vatRegistered)->toBeTrue()
        ->and($positive->vatRegisteredOn)->toBe('2025-03-01')
        ->and($positive->deletedOn)->toBeNull();
});

it('treats omitted and non-boolean MVA as unknown while preserving valid fields', function (): void {
    $row = ['organisasjonsnummer' => '987654309', 'organisasjonsform' => ['kode' => 'AS']];
    $http = new FakeHttp(
        $row,
        $row + ['registrertIMvaregisteret' => 'false'],
        $row + ['registrertIMvaregisteret' => true, 'slettedato' => '2023-02-29'],
    );
    $client = new BrregClient($http->transport());
    $key = new Organisasjonsnummer('987654309');
    foreach ([0, 1] as $_) {
        $record = $client->lookup($key, true)->value;
        expect($record->vatRegistered)->toBeNull()->and($record->partial)->toBeTrue();
    }
    $record = $client->lookup($key, true)->value;
    expect($record->vatRegistered)->toBeTrue()->and($record->deletedOn)->toBeNull()->and($record->partial)->toBeTrue();
});

it('refuses private Norwegian requests and does not infer presence from a mismatched unit', function (): void {
    $http = new FakeHttp(
        ['organisasjonsnummer' => '987654317'],
        ['organisasjonsnummer' => '987654309', 'organisasjonsform' => ['kode' => 'ENK']],
        str_repeat('x', 262145),
    );
    $client = new BrregClient($http->transport());
    $key = new Organisasjonsnummer('987654309');
    expect($client->lookup($key, false)->outcome)->toBe(Outcome::OutOfScope)
        ->and($http->requests)->toBeEmpty()
        ->and($client->lookup($key, true)->outcome)->toBe(Outcome::Malformed)
        ->and($client->lookup($key, true)->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->lookup($key, true)->outcome)->toBe(Outcome::TooLarge);
});

// Brønnøysundregistrene, Organisasjonsformer, PERS (other natural persons).
it('excludes a PERS record even after an institutional declaration', function () {
    $http = new FakeHttp(['organisasjonsnummer' => '987654309', 'organisasjonsform' => ['kode' => 'PERS']]);
    $result = (new BrregClient($http->transport()))->lookup(new Organisasjonsnummer('987654309'), true);
    expect($result->outcome)->toBe(Outcome::OutOfScope)->and($result->value)->toBeNull();
});

// Enhetsregisteret v2, Hent enhet på organisasjonsnummer, Enhet and FADR.
// Synthetic routing strings exercise the explicit country and address role.
it('reads only a domestic business postcode for a Norwegian main unit', function () {
    $base = ['organisasjonsnummer' => '987654309', 'organisasjonsform' => ['kode' => 'AS'],
        'registrertIMvaregisteret' => true, 'postadresse' => ['postnummer' => '0124', 'landkode' => 'NO']];
    $office = ['landkode' => 'NO', 'postnummer' => '0123', 'adresse' => ['OMIT']];
    $row = ['forretningsadresse' => $office] + $base;
    $http = new FakeHttp(
        $row,
        $base,
        ['forretningsadresse' => ['landkode' => 'DK'] + $office] + $base,
        ['forretningsadresse' => ['postnummer' => 123]] + $base,
        ['slettedato' => '2025-01-02'] + $row,
        ['paategninger' => [['infotype' => 'FADR']]] + $row,
        ['forretningsadresse' => ['postnummer' => 1234] + $office] + $base,
        ['forretningsadresse' => ['postnummer' => '12A4'] + $office] + $base,
        ['paategninger' => 'FADR'] + $row,
        ['paategninger' => ['FADR']] + $row,
        ['paategninger' => [['infotype' => null]]] + $row,
    );
    $client = new BrregClient($http->transport());
    $read = fn () => $client->lookup(new Organisasjonsnummer('987654309'), true)->value;
    $unit = $read();
    expect($unit->businessPostalCode->value ?? null)->toBe('0123')
        ->and($unit->businessPostalCode)->toBeInstanceOf(Postnummer::class)
        ->and(serialize($unit))->not->toMatch('/OMIT|0124/')
        ->and($unit->partial)->toBeFalse();
    foreach ([false, false, true, false, true, true, true, true, true, true] as $partial) {
        $other = $read();
        expect($other->businessPostalCode)->toBeNull()->and($other->partial)->toBe($partial);
    }
    expect($http->requests)->toHaveCount(11);
});

// Enhetsregisteret v2, SlettetEnhet. It allows no VAT flag and no address.
it('reads a deleted unit as complete although it no longer reports MVA', function () {
    $deleted = ['respons_klasse' => 'SlettetEnhet', 'organisasjonsnummer' => '987654309', 'navn' => 'OMIT',
        'organisasjonsform' => ['kode' => 'AS', 'beskrivelse' => 'OMIT'], 'slettedato' => '2024-03-09'];
    $http = new FakeHttp(
        $deleted,
        ['slettedato' => '2023-02-29'] + $deleted,
        ['registrertIMvaregisteret' => 'false'] + $deleted,
        ['organisasjonsform' => ['kode' => 'ENK']] + $deleted,
    );
    $client = new BrregClient($http->transport());
    $read = fn () => $client->lookup(new Organisasjonsnummer('987654309'), true);
    $unit = $read()->value;
    expect($unit->deletedOn)->toBe('2024-03-09')
        ->and($unit->vatRegistered)->toBeNull()
        ->and($unit->vatRegisteredOn)->toBeNull()
        ->and($unit->businessPostalCode)->toBeNull()
        ->and($unit->partial)->toBeFalse()
        ->and(serialize($unit))->not->toContain('OMIT')
        ->and($read()->value->partial)->toBeTrue()
        ->and($read()->value->partial)->toBeTrue()
        ->and($read()->outcome)->toBe(Outcome::OutOfScope);
});

// The schema gives a deleted unit no MVA flag. If a reply carries both anyway, neither fact is lost.
it('keeps the MVA flag of a deleted unit next to its deletion date', function (bool $flag) {
    $http = new FakeHttp(['organisasjonsnummer' => '987654309', 'organisasjonsform' => ['kode' => 'AS'],
        'slettedato' => '2024-03-09', 'registrertIMvaregisteret' => $flag]);
    $unit = (new BrregClient($http->transport()))->lookup(new Organisasjonsnummer('987654309'), true)->value;
    expect($unit->deletedOn)->toBe('2024-03-09')
        ->and($unit->vatRegistered)->toBe($flag)
        ->and($unit->partial)->toBeFalse();
})->with([true, false]);

// Enhetsregisteret v2, Feilhåndtering (404 without content) and GoneEnhet (410).
it('separates an unknown Norwegian unit from a removed one and from other errors', function (int $status, string $body, Outcome $expected) {
    $http = new FakeHttp(new Response($status, [], $body));
    $result = (new BrregClient($http->transport()))->lookup(new Organisasjonsnummer('987654309'), true);
    expect($result->outcome)->toBe($expected)->and($result->httpStatus)->toBe($status)->and($result->value)->toBeNull();
})->with([
    [404, '', Outcome::NotFound],
    [404, ' ', Outcome::Unavailable],
    [404, str_repeat('x', 8193), Outcome::Unavailable],
    [404, '<html>Not Found</html>', Outcome::Unavailable],
    [404, '{}', Outcome::Unavailable],
    [410, '{"organisasjonsnummer":"987654309","slettedato":"2024-03-09"}', Outcome::Removed],
    [410, '{"organisasjonsnummer":"987654317","slettedato":"2024-03-09"}', Outcome::ServiceError],
    [410, '', Outcome::ServiceError],
    [400, '', Outcome::ServiceError],
]);

it('withholds the MVA flag and postcode while the Norwegian form is unconfirmed', function (mixed $form, ?string $deleted = null) {
    $http = new FakeHttp(['organisasjonsnummer' => '987654309', 'organisasjonsform' => $form, 'registrertIMvaregisteret' => true,
        'registreringsdatoMerverdiavgiftsregisteret' => '2025-03-01', 'slettedato' => $deleted, 'forretningsadresse' => ['landkode' => 'NO', 'postnummer' => '0150']]);
    $unit = (new BrregClient($http->transport()))->lookup(new Organisasjonsnummer('987654309'), true)->value;
    expect($unit->vatRegistered)->toBeNull()
        ->and($unit->vatRegisteredOn)->toBeNull()
        ->and($unit->deletedOn)->toBe($deleted)
        ->and($unit->businessPostalCode)->toBeNull()
        ->and($unit->partial)->toBeTrue();
})->with([[null], ['AS'], [['kode' => '']], [['beskrivelse' => 'AS']], [null, '2025-03-02']]);

it('marks an unusable MVA registration date without losing the flag', function (mixed $date) {
    $http = new FakeHttp(['organisasjonsnummer' => '987654309', 'organisasjonsform' => ['kode' => 'AS'],
        'registrertIMvaregisteret' => true, 'registreringsdatoMerverdiavgiftsregisteret' => $date]);
    $unit = (new BrregClient($http->transport()))->lookup(new Organisasjonsnummer('987654309'), true)->value;
    expect($unit->vatRegistered)->toBeTrue()->and($unit->vatRegisteredOn)->toBeNull()->and($unit->partial)->toBeTrue();
})->with(['2023-02-29', '01.02.2024', 20240201]);

// A log middleware reads the body before the client does. An empty remainder is not an empty reply.
it('reads the whole Norwegian reply after a middleware has consumed it', function () {
    $consumed = static function (int $status, string $body): Response {
        $response = new Response($status, [], $body);
        $response->getBody()->getContents();

        return $response;
    };
    $http = new FakeHttp(
        $consumed(404, '<html>Proxy</html>'),
        $consumed(404, ''),
        $consumed(410, '{"organisasjonsnummer":"987654309"}'),
        $consumed(200, '{"organisasjonsnummer":"987654309","organisasjonsform":{"kode":"AS"},"registrertIMvaregisteret":true}'),
        new Response(404, [], new FailingStream()),
    );
    $client = new BrregClient($http->transport());
    foreach ([Outcome::Unavailable, Outcome::NotFound, Outcome::Removed, Outcome::Found, Outcome::Unavailable] as $expected) {
        expect($client->lookup(new Organisasjonsnummer('987654309'), true)->outcome)->toBe($expected);
    }
});

it('separates the Norwegian form filter from diagnostic redaction', function (array $fields, Outcome $expected, ?bool $partial) {
    $http = new FakeHttp($fields + [
        'organisasjonsnummer' => '987654309', 'registrertIMvaregisteret' => true,
        'forretningsadresse' => ['landkode' => 'NO', 'postnummer' => '0123'],
    ]);
    $result = (new BrregClient($http->transport()))->lookup(new Organisasjonsnummer('987654309'), true);
    expect($result->outcome)->toBe($expected)
        ->and($result->value?->partial)->toBe($partial)
        ->and($result->value?->vatRegistered)->toBe($partial === false ? true : null)
        ->and($result->value?->businessPostalCode?->value)->toBe($partial === false ? '0123' : null);
    $diagnostics = json_encode($result, JSON_THROW_ON_ERROR).print_r($result, true);
    foreach (['987654309', '0123'] as $witness) {
        expect($diagnostics)->not->toContain($witness);
    }
})->with([
    'excluded' => [['organisasjonsform' => ['kode' => 'ENK']], Outcome::OutOfScope, null],
    'absent' => [[], Outcome::Found, true],
    'malformed' => [['organisasjonsform' => ['kode' => 123]], Outcome::Found, true],
    'unlisted' => [['organisasjonsform' => ['kode' => 'ZZZ']], Outcome::Found, false],
    'unrecognized text' => [['organisasjonsform' => ['kode' => '??']], Outcome::Found, false],
]);

it('declines a Norwegian miss when the body ends before the declared first byte', function () {
    $http = new FakeHttp(new Response(404, ['Content-Length' => '1']));
    $result = (new BrregClient($http->transport()))->lookup(new Organisasjonsnummer('987654309'), true);
    expect($result->outcome)->toBe(Outcome::Unavailable)->and($result->httpStatus)->toBe(404);
});

it('reports a Brreg transport failure without a provider response', function () {
    $http = new FakeHttp(new RuntimeException('PRIVATE'));
    $result = (new BrregClient($http->transport()))->lookup(new Organisasjonsnummer('987654309'), true);
    ServiceAssertions::assertTransportFailure($result, $http);
});

it('refuses a provider date followed by a line break', function () {
    $http = new FakeHttp(['organisasjonsnummer' => '987654309', 'organisasjonsform' => ['kode' => 'AS'], 'slettedato' => "2024-03-09\n"]);
    $unit = (new BrregClient($http->transport()))->lookup(new Organisasjonsnummer('987654309'), true)->value;
    expect($unit?->deletedOn)->toBeNull()->and($unit?->partial)->toBeTrue();
});

it('does not read a documented error from a page nested beyond the depth limit', function (int $levels, Outcome $expected) {
    $body = '{"organisasjonsnummer":"987654309","x":'.str_repeat('[', $levels - 1).str_repeat(']', $levels - 1).'}';
    $http = new FakeHttp(new Response(410, [], $body));
    expect((new BrregClient($http->transport()))->lookup(new Organisasjonsnummer('987654309'), true)->outcome)->toBe($expected);
})->with([[15, Outcome::Removed], [16, Outcome::ServiceError]]);
