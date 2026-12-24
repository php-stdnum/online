<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\GB\CompanyNumber;
use Stdnum\Online\CompaniesHouse\CompaniesHouseClient;
use Stdnum\Online\Outcome;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\Tests\Online\ServiceAssertions;

// Synthetic profiles shaped by the Companies House URI Customer Guide pp. 3–9.
it('requests the Companies House URI in JSON and keeps the exact provider status', function (string $input, string $key, ?string $status) {
    $record = ['CompanyNumber' => $key, 'RegAddress' => ['AddressLine1' => 'OMITTED']];
    if ($status !== null) {
        $record['CompanyStatus'] = $status;
    }
    $http = new FakeHttp(['primaryTopic' => $record]);
    $registry = new CompaniesHouseClient($http->transport());
    expect($http->requests)->toBe([]);
    $result = $registry->status(new CompanyNumber($input));
    ServiceAssertions::assertRedacted($result->value, $key);

    expect($http->requests)->toHaveCount(1)
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and((string) $http->requests[0]->getUri())->toBe('https://data.companieshouse.gov.uk/doc/company/'.$key)
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($http->requests[0]->getHeaderLine('Accept'))->toBe('application/json')
        ->and($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->company->compact())->toBe($key)
        ->and($result->value->status)->toBe($status)
        ->and($result->observedAt->format('c'))->toBe('2026-06-15T12:00:00+00:00')
        ->and($result->source)->toContain('Companies House')
        ->and(serialize($result))->not->toContain('OMITTED');
})->with([
    ['12345', '00012345', 'Active'],
    ['sc012345', 'SC012345', 'Dissolved'],
    ['R0123456', 'R0123456', 'In Admin / Receiver Manager'],
    ['LP012345', 'LP012345', 'Unfamiliar Status'],
    ['NI012345', 'NI012345', null],
]);

it('declines company prefixes outside the URI status profile before I/O', function (string $number) {
    $http = new FakeHttp();
    $result = (new CompaniesHouseClient($http->transport()))->status(new CompanyNumber($number));

    expect($result->outcome)->toBe(Outcome::OutOfScope)->and($http->requests)->toBe([]);
})->with(['RC123456', 'IP123456', 'ZZ123456', 'NILLP123', 'R1234567']);

it('does not infer company status from other keys or a failed URI request', function ($response, string $expected) {
    $http = new FakeHttp($response);
    $result = (new CompaniesHouseClient($http->transport()))->status(new CompanyNumber('12345'));

    expect($result->outcome->name)->toBe($expected)
        ->and($result->value)->toBeNull()->and($http->requests)->toHaveCount(1);
})->with([
    [['primaryTopic' => ['CompanyNumber' => '12345', 'CompanyStatus' => 'Active']], 'Malformed'],
    [['primaryTopic' => ['CompanyNumber' => '00012346', 'CompanyStatus' => 'Active']], 'Malformed'],
    [['primaryTopic' => ['CompanyNumber' => 12345]], 'Malformed'],
    [['primaryTopic' => ['CompanyNumber' => '00012345', 'CompanyStatus' => true]], 'Malformed'],
    [['primaryTopic' => ['CompanyNumber' => '00012345', 'CompanyStatus' => '  ']], 'Malformed'],
    [['company_number' => '00012345', 'company_status' => 'active'], 'Malformed'],
    ['<html>Unavailable</html>', 'Malformed'],
    // The customer guide documents the 404 for an unknown number but nothing that sets it apart.
    [new Response(404), 'Unknown'],
    [new Response(404, [], '<html>Not Found</html>'), 'Unknown'],
    [new Response(404, [], str_repeat('x', 8193)), 'Unknown'],
    [new Response(410), 'ServiceError'],
    [new Response(503), 'Unavailable'],
    [str_repeat('x', 65537), 'TooLarge'],
]);

it('reports a Companies House transport failure without a provider response', function () {
    $http = new FakeHttp(new RuntimeException('PRIVATE'));
    $result = (new CompaniesHouseClient($http->transport()))->status(new CompanyNumber('12345'));
    ServiceAssertions::assertTransportFailure($result, $http);
});

it('refuses a company status that contains a control character', function (string $control) {
    $http = new FakeHttp(['primaryTopic' => ['CompanyNumber' => '00012345', 'CompanyStatus' => 'Act'.$control.'ive']]);
    expect((new CompaniesHouseClient($http->transport()))->status(new CompanyNumber('12345'))->outcome)->toBe(Outcome::Malformed);
})->with([["\x00"], ["\x1F"], ["\x7F"]]);

it('queries each Companies House register that reports a status', function (string $number) {
    $http = new FakeHttp(['primaryTopic' => ['CompanyNumber' => $number, 'CompanyStatus' => 'Active']]);
    expect((new CompaniesHouseClient($http->transport()))->status(new CompanyNumber($number))->value?->status)->toBe('Active');
})->with(['00012345', 'R0123456', ...array_map(
    static fn (string $prefix) => $prefix.'012345',
    ['AC', 'ZC', 'FC', 'GE', 'LP', 'OC', 'SE', 'SA', 'SZ', 'SF', 'GS', 'SL', 'SO', 'SC', 'ES', 'NA', 'NZ', 'NF', 'GN', 'NL', 'NC', 'NI', 'EN'],
)]);
