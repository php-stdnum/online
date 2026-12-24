<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\CZ\Ico;
use Stdnum\CZ\Psc;
use Stdnum\CZ\Vat;
use Stdnum\Online\Ares\AresClient;
use Stdnum\Online\Outcome;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\Tests\Online\ServiceAssertions;

// Synthetic ARES EkonomickySubjektZaklad records.
it('requires the exact ARES ico, keeping the legal form and distinguishing an omitted date', function () {
    $record = ['ico' => '12345679','pravniForma' => '112','datumAktualizace' => '2024-02-29','obchodniJmeno' => 'PRIVATE'];
    $http = new FakeHttp($record, ['icoId' => '12345679'], ['ico' => '00000000'], ['ico' => '12345679','datumZaniku' => '2023-02-29']);
    $client = new AresClient($http->transport());
    $id = new Ico('12345679');
    expect($client->lookup($id, false)->outcome)->toBe(Outcome::OutOfScope)->and($http->requests)->toBe([]);
    $result = $client->lookup($id, true);
    ServiceAssertions::assertRedacted($result->value, '12345679');
    expect((string) $http->requests[0]->getUri())->toBe('https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty/12345679')
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($result->value->legalForm)->toBe('112')->and($result->value->updated)->toBe('2024-02-29')
        ->and($result->value->ended)->toBeNull()->and($result->value->partial)->toBeFalse()
        ->and(serialize($result))->not->toContain('PRIVATE');
    expect($client->lookup($id, true)->outcome)->toBe(Outcome::Malformed)
        ->and($client->lookup($id, true)->outcome)->toBe(Outcome::Malformed)
        ->and($client->lookup($id, true)->value->partial)->toBeTrue();
});

// Czech Statistical Office, code list 56, every row that names a natural person,
// including those closed between 2009 and 2013. List 149 (ROS) has its own code 100.
it('excludes every ARES legal form of a natural person', function (array $forms) {
    $http = new FakeHttp($forms + ['ico' => '12345679', 'dic' => 'CZ12345679', 'datumVzniku' => '2001-02-03',
        'sidlo' => ['kodStatu' => 'CZ', 'standardizaceAdresy' => true, 'psc' => 12345]]);
    $result = (new AresClient($http->transport()))->lookup(new Ico('12345679'), true);
    expect($result->outcome)->toBe(Outcome::OutOfScope)->and($result->value)->toBeNull();
})->with([
    ...array_map(fn (string $code) => [['pravniForma' => $code]], ['101', '102', '103', '104', '105', '106', '107', '108', '424', '425']),
    [['pravniForma' => '112', 'pravniFormaRos' => '100']],
    [['pravniForma' => '000', 'pravniFormaRos' => '100']],
    [['pravniFormaRos' => '424']],
    [['pravniForma' => null, 'pravniFormaRos' => '425']],
]);

// List 56 defines 000 as "Zatím neurčeno", not determined yet. ARES lists the same label as 0.
it('withholds the postcode and DIČ while the legal form is undetermined', function (mixed $form, ?string $reported) {
    $http = new FakeHttp(['ico' => '12345679', 'pravniForma' => $form, 'dic' => 'CZ12345679', 'datumAktualizace' => '2024-02-29',
        'sidlo' => ['kodStatu' => 'CZ', 'standardizaceAdresy' => true, 'psc' => 12345]]);
    $unit = (new AresClient($http->transport()))->lookup(new Ico('12345679'), true)->value;
    expect($unit->legalForm)->toBe($reported)
        ->and($unit->seatPostalCode)->toBeNull()
        ->and($unit->reportedDic)->toBeNull()
        ->and($unit->partial)->toBeTrue()
        ->and($unit->updated)->toBe('2024-02-29');
})->with([['000', '000'], ['0', null], [null, null], ['', null], [112, null], ['11', null], ['1120', null]]);

it('keeps the public fields of legal persons, their branches and other organizations', function (string $form, ?string $ros) {
    $http = new FakeHttp(['ico' => '12345679', 'pravniForma' => $form, 'pravniFormaRos' => $ros, 'dic' => 'CZ12345679', 'datumAktualizace' => '2024-02-29',
        'datumVzniku' => '2001-02-03', 'datumZaniku' => '2023-04-05', 'sidlo' => ['kodStatu' => 'CZ', 'standardizaceAdresy' => true, 'psc' => 12345]]);
    $unit = (new AresClient($http->transport()))->lookup(new Ico('12345679'), true)->value;
    expect($unit->legalForm)->toBe($form)
        ->and($unit->updated)->toBe('2024-02-29')
        ->and($unit->formed)->toBe('2001-02-03')
        ->and($unit->ended)->toBe('2023-04-05')
        ->and($unit->seatPostalCode->value)->toBe('12345')
        ->and($unit->reportedDic->value)->toBe('12345679')
        ->and($unit->partial)->toBeFalse();
})->with([['112', '112'], ['121', null], ['421', '421'], ['325', '325'], ['706', '706']]);

// ARES Adresa, RÚIAN standardization and ČSÚ CZEMALFA 1186.
// The integer PSČ is distinct from foreign or nonstandard pscTxt.
it('reads a standardized domestic Czech seat postcode without guessing or padding digits', function () {
    $base = ['ico' => '12345679', 'pravniForma' => '112', 'datumAktualizace' => '2025-01-03'];
    $office = ['kodStatu' => 'CZ', 'standardizaceAdresy' => true, 'psc' => 12345, 'textovaAdresa' => 'OMIT'];
    $row = fn ($fields) => ['sidlo' => $fields + $office] + $base;
    $http = new FakeHttp(
        $row(['nazevStatu' => 'Česká republika']),
        $row(['kodStatu' => 'SK']),
        $row(['pscTxt' => '12345']),
        $row(['standardizaceAdresy' => false]),
        $row(['psc' => 1234]),
        $row(['psc' => '12345']),
        $row(['nazevStatu' => 'Other']),
        $row(['kodStatu' => null]),
        ['pravniForma' => null] + $row([]),
        $row(['psc' => null, 'pscTxt' => '123 45']),
        $row(['psc' => null]),
        ['sidlo' => 'OMIT'] + $base,
        $base,
    );
    $client = new AresClient($http->transport());
    $read = fn () => $client->lookup(new Ico('12345679'), true)->value;
    $unit = $read();
    expect($unit->seatPostalCode->value ?? null)->toBe('12345')
        ->and($unit->seatPostalCode)->toBeInstanceOf(Psc::class)
        ->and(serialize($unit))->not->toContain('OMIT')
        ->and($unit->partial)->toBeFalse();
    foreach ([false, true, true, true, true, true, true, true, true, false, true, false] as $partial) {
        $other = $read();
        expect($other->seatPostalCode)->toBeNull()->and($other->partial)->toBe($partial);
    }
    expect($http->requests)->toHaveCount(13);
});

// ARES EkonomickySubjektZaklad.dic is a reported tax key. The distinct
// dicSkDph group identifier and DPH data-source flags do not supply this field.
it('keeps only an explicit Czech legal entity DIČ echo and never derives it from an IČO', function () {
    $base = ['ico' => '12345679', 'pravniForma' => '112', 'datumAktualizace' => '2025-01-03'];
    $http = new FakeHttp(
        ['dic' => 'CZ12345679', 'dicSkDph' => 'OMIT'] + $base,
        $base,
        ['dicSkDph' => 'CZ12345679'] + $base,
        ['dic' => 'CZ00000000'] + $base,
        ['dic' => 'CZ123456790'] + $base,
        ['dic' => '12345679'] + $base,
        ['dic' => 'CZ12345679', 'pravniForma' => null] + $base,
    );
    $client = new AresClient($http->transport());
    $read = fn () => $client->lookup(new Ico('12345679'), true)->value;
    $unit = $read();
    expect($unit->reportedDic->value ?? null)->toBe('12345679')
        ->and($unit->reportedDic)->toBeInstanceOf(Vat::class)
        ->and($unit->partial)->toBeFalse()
        ->and(serialize($unit))->not->toContain('OMIT');
    foreach ([false, false, true, true, true, true] as $partial) {
        $other = $read();
        expect($other->reportedDic)->toBeNull()->and($other->partial)->toBe($partial);
    }
    expect($http->requests)->toHaveCount(7);
});

// ARES technical documentation v08, sections 2.1.1 and 2.1.2, schema Chyba.
it('reads an ARES miss only from its own error object', function (string $body, Outcome $expected, int $status = 404) {
    $http = new FakeHttp(new Response($status, [], $body));
    $result = (new AresClient($http->transport()))->lookup(new Ico('12345679'), true);
    expect($result->outcome)->toBe($expected)->and($result->httpStatus)->toBe($status);
})->with([
    ['{"kod":"NENALEZENO"}', Outcome::ServiceError, 400],
    ['{"kod":"NENALEZENO","subKod":"VYSTUP_SUBJEKT_NENALEZEN","popis":"PRIVATE"}', Outcome::NotFound],
    ['{"kod":"NENALEZENO"}', Outcome::NotFound],
    'organization form' => ['{"kod":"NENALEZENO","pravniForma":"112"}', Outcome::Unavailable],
    'conflicting record' => ['{"kod":"NENALEZENO","ico":"12345679"}', Outcome::Unavailable],
    'unrelated metadata' => ['{"kod":"NENALEZENO","details":{"trace":"EXAMPLE"}}', Outcome::NotFound],
    'proxy' => ['{"status":404,"message":"No route"}', Outcome::Unavailable],
    ['{"kod":"OBECNA_CHYBA"}', Outcome::Unavailable],
    ['["NENALEZENO"]', Outcome::Unavailable],
    ['<html>NENALEZENO</html>', Outcome::Unavailable],
    ['', Outcome::Unavailable],
]);

it('marks each unusable ARES date without losing the others', function (string $field, ?string $value) {
    $dates = ['datumAktualizace' => '2025-01-03', 'datumVzniku' => '2001-02-03', 'datumZaniku' => '2023-04-05'];
    $http = new FakeHttp(['ico' => '12345679', 'pravniForma' => '112', $field => $value] + $dates);
    $unit = (new AresClient($http->transport()))->lookup(new Ico('12345679'), true)->value;
    $dates[$field] = null;
    expect([$unit->updated, $unit->formed, $unit->ended])->toBe(array_values($dates))->and($unit->partial)->toBeTrue();
})->with([['datumAktualizace', null], ['datumAktualizace', '2025-02-29'], ['datumVzniku', '2001-2-3'], ['datumZaniku', '2023-04-31']]);

it('separates the ARES form filter from diagnostic redaction', function (array $fields, Outcome $expected, ?bool $partial) {
    $http = new FakeHttp($fields + [
        'ico' => '12345679', 'dic' => 'CZ12345679', 'datumAktualizace' => '2024-02-29',
        'sidlo' => ['kodStatu' => 'CZ', 'standardizaceAdresy' => true, 'psc' => 54321],
    ]);
    $result = (new AresClient($http->transport()))->lookup(new Ico('12345679'), true);
    expect($result->outcome)->toBe($expected)
        ->and($result->value?->partial)->toBe($partial)
        ->and($result->value?->seatPostalCode?->value)->toBe($partial === false ? '54321' : null)
        ->and($result->value?->reportedDic?->value)->toBe($partial === false ? '12345679' : null);
    $diagnostics = json_encode($result, JSON_THROW_ON_ERROR).print_r($result, true);
    foreach (['12345679', '54321', '2024-02-29'] as $witness) {
        expect($diagnostics)->not->toContain($witness);
    }
})->with([
    'excluded' => [['pravniForma' => '101'], Outcome::OutOfScope, null],
    'absent' => [[], Outcome::Found, true],
    'malformed' => [['pravniForma' => 'ABC'], Outcome::Found, true],
    'unlisted' => [['pravniForma' => '999'], Outcome::Found, false],
]);

it('checks the ARES echo before interpreting the legal form or disclosing fields', function () {
    $http = new FakeHttp(['ico' => '00000000', 'pravniForma' => '101', 'dic' => 'CZ12345679']);
    $result = (new AresClient($http->transport()))->lookup(new Ico('12345679'), true);
    expect($result->outcome)->toBe(Outcome::Malformed)->and($result->value)->toBeNull();
});

it('reports an ARES transport failure without a provider response', function () {
    $http = new FakeHttp(new RuntimeException('PRIVATE'));
    $result = (new AresClient($http->transport()))->lookup(new Ico('12345679'), true);
    ServiceAssertions::assertTransportFailure($result, $http);
});

it('declines an ARES miss that carries any field of a record', function (string $field) {
    $http = new FakeHttp(new Response(404, [], json_encode(['kod' => 'NENALEZENO', $field => 'EXAMPLE'], JSON_THROW_ON_ERROR)));
    expect((new AresClient($http->transport()))->lookup(new Ico('12345679'), true)->outcome)->toBe(Outcome::Unavailable);
})->with(['ico', 'pravniForma', 'pravniFormaRos', 'dic', 'sidlo', 'datumVzniku', 'datumZaniku', 'datumAktualizace']);

// Only an explicit flag says that the address follows the standard.
it('withholds an ARES postcode without the standardization flag', function () {
    $http = new FakeHttp(['ico' => '12345679', 'pravniForma' => '112', 'datumAktualizace' => '2025-01-03', 'sidlo' => ['kodStatu' => 'CZ', 'psc' => 12345]]);
    $unit = (new AresClient($http->transport()))->lookup(new Ico('12345679'), true)->value;
    expect($unit->seatPostalCode)->toBeNull()->and($unit->partial)->toBeTrue();
});

// The echo is the eight-digit key. A shorter or numeric spelling names no subject.
it('refuses an ARES echo that lost its leading zeros', function (string|int $echo) {
    $http = new FakeHttp(['ico' => $echo, 'pravniForma' => '112', 'datumAktualizace' => '2025-01-03']);
    expect((new AresClient($http->transport()))->lookup(new Ico('00123455'), true)->outcome)->toBe(Outcome::Malformed);
})->with(['123455', 123455]);
