<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\FI\Postinumero;
use Stdnum\FI\Ytunnus;
use Stdnum\Online\Outcome;
use Stdnum\Online\Prh\BusinessStatus;
use Stdnum\Online\Prh\Company;
use Stdnum\Online\Prh\PrhClient;
use Stdnum\Online\Prh\VatRole;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\Tests\Online\ServiceAssertions;

// Synthetic MOD11 completions of 0123450 and 0123451. Fields follow
// PRH v3 Company and RegisteredEntry, STATUS3, REK and REK_KDI.
function finnishOrganization(array $fields = []): array
{
    return ['totalResults' => 1, 'companies' => [$fields + [
        'businessId' => ['value' => '0123450-3'],
        'tradeRegisterStatus' => '1',
        'status' => '2',
        'lastModified' => '2025-06-11T12:15:12',
        'registeredEntries' => [],
        'addresses' => [['street' => 'discarded']],
    ]]];
}

it('keeps concurrent PRH roles, their intervals and notification-only entries separate', function (): void {
    $http = new FakeHttp(finnishOrganization(['registeredEntries' => [
        ['register' => '1', 'type' => '1'],
        ['register' => '6', 'type' => '80', 'registrationDate' => '2021-08-01', 'endDate' => '2024-12-01'],
        ['register' => '6', 'type' => '82', 'registrationDate' => '2021-08-02', 'endDate' => null],
        ['register' => '6', 'type' => '87', 'registrationDate' => '2021-08-03'],
        ['register' => '6', 'type' => 'V80', 'registrationDate' => '2021-08-03'],
    ]]));
    $result = (new PrhClient($http->transport()))->lookup(new Ytunnus('01234503'));
    ServiceAssertions::assertRedacted($result->value, '01234503');
    expect($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->businessId->value)->toBe('01234503')
        ->and($result->value->tradeRegisterStatus)->toBe('1')
        ->and($result->value->businessStatus)->toBe(BusinessStatus::Valid)
        ->and($result->value->lastModified)->toBe('2025-06-11T12:15:12')
        ->and($result->value->partial)->toBeFalse()
        ->and(serialize($result))->not->toContain('discarded')
        ->and($http->requests)->toHaveCount(1)
        ->and((string) $http->requests[0]->getUri())->toBe('https://avoindata.prh.fi/opendata-ytj-api/v3/companies?businessId=0123450-3')
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity']);
    $entries = $result->value->vatEntries;
    expect(array_column($entries, 'role'))->toBe([VatRole::Business, VatRole::ImmovableProperty, VatRole::EuServicesNotification, VatRole::GroupMember])
        ->and($entries[0]->start)->toBe('2021-08-01')
        ->and($entries[0]->end)->toBe('2024-12-01')
        ->and($entries[1]->start)->toBe('2021-08-02')
        ->and($entries[1]->end)->toBeNull();
});

it('preserves pending and partial PRH histories without inferring tax registration', function (): void {
    $http = new FakeHttp(
        finnishOrganization(['status' => '1', 'tradeRegisterStatus' => '0']),
        finnishOrganization(['status' => '5', 'registeredEntries' => [
            ['register' => '6', 'type' => '85', 'registrationDate' => '2021-01-01'],
            ['register' => '6', 'type' => '99'],
            ['register' => '6', 'type' => '80', 'registrationDate' => '2021-04-31', 'endDate' => '2022-01-01'],
            ['register' => '6', 'type' => '82', 'registrationDate' => '2021-03-01', 'endDate' => '2020-03-01'],
            ['register' => '6', 'type' => '42'],
            ['register' => '6'],
            true,
        ]]),
        finnishOrganization(['registeredEntries' => null, 'status' => '94', 'tradeRegisterStatus' => '🙃', 'lastModified' => 'bad']),
    );
    $client = new PrhClient($http->transport());
    $key = new Ytunnus('01234503');
    $pending = $client->lookup($key)->value;
    expect($pending->businessStatus)->toBe(BusinessStatus::Pending)
        ->and($pending->tradeRegisterStatus)->toBe('0')
        ->and($pending->vatEntries)->toBe([]);
    $partial = $client->lookup($key)->value;
    expect($partial->businessStatus)->toBe(BusinessStatus::Invalidated)
        ->and($partial->partial)->toBeTrue()
        ->and(array_column($partial->vatEntries, 'role'))->toBe([VatRole::ForeignCompanyNotification, VatRole::Business, VatRole::ImmovableProperty])
        ->and($partial->vatEntries[1]->start)->toBeNull()
        ->and($partial->vatEntries[1]->end)->toBe('2022-01-01')
        ->and($partial->vatEntries[2]->end)->toBeNull();
    $unknown = $client->lookup($key)->value;
    expect($unknown->partial)->toBeTrue()
        ->and($unknown->vatEntries)->toBeNull()
        ->and($unknown->businessStatus)->toBeNull()
        ->and($unknown->tradeRegisterStatus)->toBeNull()
        ->and($unknown->lastModified)->toBeNull();
});

it('distinguishes no PRH record, wrong key and ambiguous candidates', function (): void {
    $row = finnishOrganization()['companies'][0];
    $http = new FakeHttp(
        ['totalResults' => 0, 'companies' => []],
        finnishOrganization(['businessId' => ['value' => '0123451-1']]),
        ['totalResults' => 2, 'companies' => [$row, $row]],
        new Response(404),
        ['totalResults' => 1, 'companies' => []],
    );
    $client = new PrhClient($http->transport());
    foreach ([Outcome::NotFound, Outcome::Malformed, Outcome::Ambiguous, Outcome::Unavailable, Outcome::Malformed] as $expected) {
        expect($client->lookup(new Ytunnus('01234503'))->outcome)->toBe($expected);
    }
    expect($http->requests)->toHaveCount(5);
});

// PRH v3 Company.addresses and Address (type 1 street, type 2 postal).
it('keeps domestic Finnish street and mailing postcodes separate without retaining addresses', function () {
    $street = ['type' => 1, 'country' => 'FI', 'postCode' => '00123', 'street' => 'OMIT'];
    $mail = ['type' => 2, 'country' => 'FI', 'postCode' => '00124', 'postOfficeBox' => 'OMIT'];
    $row = fn ($entries) => finnishOrganization(['addresses' => $entries]);
    $http = new FakeHttp(
        $row([$mail, $street]),
        $row([['country' => 'SE'] + $mail]),
        $row([]),
        $row([$mail, ['postCode' => '00125'] + $mail]),
        $row([['postCode' => 12345] + $street, $mail]),
        $row([['country' => 'XX1'] + $street]),
        $row([['type' => '1'] + $street]),
        $row([$mail, $street, $mail]),
        $row([['postCode' => '0012A'] + $mail]),
    );
    $client = new PrhClient($http->transport());
    $read = fn () => $client->lookup(new Ytunnus('01234503'))->value;
    $unit = $read();
    expect($unit->streetPostalCode->value ?? null)->toBe('00123')
        ->and($unit->mailingPostalCode->value)->toBe('00124')
        ->and($unit->streetPostalCode)->toBeInstanceOf(Postinumero::class)
        ->and(serialize($unit))->not->toContain('OMIT')
        ->and($unit->partial)->toBeFalse();
    foreach ([false, false, true, true, true, true, true, true] as $i => $partial) {
        $other = $read();
        expect($other->streetPostalCode)->toBeNull()
            ->and($other->mailingPostalCode?->value)->toBe($i === 3 ? '00124' : null)
            ->and($other->partial)->toBe($partial);
    }
    expect($http->requests)->toHaveCount(9);
});

// The fallback is a heuristic for a missing Address.country. The tokens here are synthetic.
it('uses consistent municipality codes only when the country is missing', function (array $fields, ?string $code, int $role) {
    $address = $fields + ['type' => $role, 'postCode' => '00123', 'source' => '0'];
    $unit = (new PrhClient((new FakeHttp(finnishOrganization(['addresses' => [$address]])))->transport()))->lookup(new Ytunnus('01234503'))->value;
    expect($unit->streetPostalCode?->value)->toBe($role === 1 ? $code : null)
        ->and($unit->mailingPostalCode?->value)->toBe($role === 2 ? $code : null)
        ->and($unit->partial)->toBe($code === null);
})->with([
    'both languages' => [['postOffices' => [['city' => 'OMIT', 'languageCode' => '1', 'municipalityCode' => '091'], ['city' => 'OMIT', 'languageCode' => '2', 'municipalityCode' => '091']]], '00123'],
    'one language' => [['postOffices' => [['city' => 'OMIT', 'languageCode' => '1'], ['city' => 'OMIT', 'languageCode' => '2', 'municipalityCode' => '091']]], '00123'],
    'explicit null country' => [['country' => null, 'postOffices' => [['municipalityCode' => '091']]], '00123'],
    'blank country' => [['country' => '', 'postOffices' => [['municipalityCode' => '091']]], '00123'],
    'no municipality' => [['postOffices' => [['city' => 'OMIT', 'languageCode' => '1', 'municipalityCode' => null]]], null],
    'other municipality form' => [['postOffices' => [['municipalityCode' => '91'], ['municipalityCode' => 91], true]], null],
    'no post office' => [['postOffices' => []], null],
    'unreadable post offices' => [['postOffices' => 'OMIT'], null],
    'malformed country' => [['country' => 'fi', 'postOffices' => [['municipalityCode' => '091']]], null],
    'conflicting codes' => [['postOffices' => [['municipalityCode' => '000'], ['municipalityCode' => '999']]], null],
    'malformed code alongside digits' => [['postOffices' => [['municipalityCode' => '091'], ['municipalityCode' => 'abc']]], null],
    'null alongside digits' => [['postOffices' => [['municipalityCode' => null], ['municipalityCode' => '091']]], '00123'],
])->with([1, 2]);

it('gives an explicit PRH country precedence and withholds repeated roles', function (string $country, int $role) {
    $address = ['country' => $country, 'postCode' => '00123', 'type' => $role,
        'postOffices' => [['municipalityCode' => '000'], ['municipalityCode' => '999']]];
    $http = new FakeHttp(
        finnishOrganization(['addresses' => [$address]]),
        finnishOrganization(['addresses' => [$address, $address]]),
    );
    $client = new PrhClient($http->transport());
    $key = new Ytunnus('01234503');
    $unit = $client->lookup($key)->value;
    expect($unit->streetPostalCode?->value)->toBe($country === 'FI' && $role === 1 ? '00123' : null)
        ->and($unit->mailingPostalCode?->value)->toBe($country === 'FI' && $role === 2 ? '00123' : null)
        ->and($unit->partial)->toBeFalse();
    $duplicate = $client->lookup($key)->value;
    expect($duplicate->streetPostalCode)->toBeNull()
        ->and($duplicate->mailingPostalCode)->toBeNull()
        ->and($duplicate->partial)->toBeTrue();
})->with(['FI', 'SE', 'ZZ'])->with([1, 2]);

it('separates a foreign address from one whose country is missing or unreadable', function (mixed $country, bool $partial) {
    $address = ['type' => 1, 'postCode' => '00123'] + ($country === false ? [] : ['country' => $country]);
    $unit = (new PrhClient((new FakeHttp(finnishOrganization(['addresses' => [$address]])))->transport()))->lookup(new Ytunnus('01234503'))->value;
    expect($unit->streetPostalCode)->toBeNull()
        ->and($unit->mailingPostalCode)->toBeNull()
        ->and($unit->partial)->toBe($partial)
        ->and($unit->businessStatus)->toBe(BusinessStatus::Valid);
})->with([
    'foreign' => ['SE', false],
    'null' => [null, true], 'absent' => [false, true], 'blank' => ['', true],
    'lower case' => ['fi', true], 'name' => ['Finland', true], 'number' => [246, true],
]);

it('ignores an address without a postcode and marks an unknown business status', function () {
    $empty = ['type' => 1, 'postCode' => '', 'freeAddressLine' => 'OMIT'];
    $http = new FakeHttp(finnishOrganization(['addresses' => [$empty]]), finnishOrganization(['status' => '3']), finnishOrganization());
    $client = new PrhClient($http->transport());
    $read = fn () => $client->lookup(new Ytunnus('01234503'))->value;
    $foreign = $read();
    expect($foreign->streetPostalCode)->toBeNull()->and($foreign->partial)->toBeFalse();
    $unknown = $read();
    expect($unknown->businessStatus)->toBeNull()->and($unknown->partial)->toBeTrue()
        ->and($read()->partial)->toBeFalse();
});

it('reports a PRH transport failure without a provider response', function () {
    $http = new FakeHttp(new RuntimeException('PRIVATE'));
    $result = (new PrhClient($http->transport()))->lookup(new Ytunnus('01234503'));
    ServiceAssertions::assertTransportFailure($result, $http);
});

it('requires both the PRH total and the result list', function (array $fields) {
    $http = new FakeHttp($fields);
    $result = (new PrhClient($http->transport()))->lookup(new Ytunnus('01234503'));
    expect($result->outcome)->toBe(Outcome::Malformed)->and($result->value)->toBeNull();
})->with([
    'missing total' => [['companies' => []]],
    'missing list' => [['totalResults' => 0]],
    'null total' => [['totalResults' => null, 'companies' => []]],
    'null list' => [['totalResults' => 0, 'companies' => null]],
]);

it('refuses a provider timestamp followed by a line break', function () {
    $http = new FakeHttp(['totalResults' => 1, 'companies' => [['businessId' => ['value' => '0123450-3'], 'tradeRegisterStatus' => '1',
        'status' => '2', 'lastModified' => "2025-06-11T12:15:12\n", 'registeredEntries' => []]]]);
    $company = (new PrhClient($http->transport()))->lookup(new Ytunnus('01234503'))->value;
    expect($company?->lastModified)->toBeNull()->and($company?->partial)->toBeTrue();
});

function lookupFinnishCompany(array $fields = []): Company
{
    $http = new FakeHttp(finnishOrganization($fields));

    return (new PrhClient($http->transport()))->lookup(new Ytunnus('01234503'))->value;
}

it('keeps each documented trade register status', function (string $status) {
    $company = lookupFinnishCompany(['tradeRegisterStatus' => $status]);
    expect($company->tradeRegisterStatus)->toBe($status)->and($company->partial)->toBeFalse();
})->with(['0', '1', '2', '3', '4']);

// A registration can end on the day it started.
it('keeps a VAT registration of one day', function () {
    $company = lookupFinnishCompany(['registeredEntries' => [['register' => '6', 'type' => '80', 'registrationDate' => '2024-03-01', 'endDate' => '2024-03-01']]]);
    expect($company->vatEntries[0]->end)->toBe('2024-03-01')->and($company->partial)->toBeFalse();
});

// A missing or null address list is not a gap in the described fields.
it('reads a company without addresses as complete', function () {
    $company = lookupFinnishCompany(['addresses' => null]);
    expect($company->streetPostalCode)->toBeNull()->and($company->mailingPostalCode)->toBeNull()->and($company->partial)->toBeFalse();
});

// Each gap alone marks the record.
it('marks a Finnish company partial for each single gap', function (array $fields) {
    expect(lookupFinnishCompany()->partial)->toBeFalse()->and(lookupFinnishCompany($fields)->partial)->toBeTrue();
})->with([
    'entry without a start' => [['registeredEntries' => [['register' => '6', 'type' => '80']]]],
    'end before the start' => [['registeredEntries' => [['register' => '6', 'type' => '80', 'registrationDate' => '2021-03-01', 'endDate' => '2020-03-01']]]],
    'unreadable modification instant' => [['lastModified' => 'bad']],
    'unknown trade register status' => [['tradeRegisterStatus' => '9']],
    'unreadable entry' => [['registeredEntries' => [true]]],
]);
