<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\IE\CroCompanyNumber;
use Stdnum\Online\Cro\CroClient;
use Stdnum\Online\Outcome;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\Tests\Online\ServiceAssertions;

// Synthetic rows from the CRO Company Records data dictionary (CKAN).
it('queries only the four CRO status fields and preserves optional dates', function () {
    $http = new FakeHttp(['success' => true, 'result' => ['total' => 1, 'records' => [[
        'company_num' => 765432,
        'company_status' => 'Dissolved   ',
        'company_status_date' => '2024-02-29T00:00:00',
        'comp_dissolved_date' => '2024-03-01',
        'company_address_1' => 'OMITTED',
    ]]]]);
    $registry = new CroClient($http->transport());
    expect($http->requests)->toBe([]);
    $result = $registry->status(new CroCompanyNumber('765432'));
    ServiceAssertions::assertRedacted($result->value, '765432', 'Dissolved');

    $request = $http->requests[0];
    parse_str($request->getUri()->getQuery(), $params);
    expect($http->requests)->toHaveCount(1)
        ->and($request->getMethod())->toBe('GET')
        ->and((string) $request->getUri()->withQuery(''))->toBe('https://opendata.cro.ie/api/3/action/datastore_search')
        ->and($request->getHeader('Accept'))->toBe(['application/json'])
        ->and($request->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($params)->toBe([
            'resource_id' => '3fef41bc-b8f4-4b10-8434-ce51c29b1bba',
            'filters' => '{"company_num":765432}',
            'fields' => 'company_num,company_status,company_status_date,comp_dissolved_date',
            'limit' => '2',
        ])
        ->and($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->company->compact())->toBe('765432')
        ->and($result->value->resourceId)->toBe($params['resource_id'])
        ->and($result->value->status)->toBe('Dissolved')
        ->and($result->value->statusDate)->toBe('2024-02-29')
        ->and($result->value->dissolutionDate)->toBe('2024-03-01')
        ->and($result->value->issues)->toBe([])
        ->and($result->source)->toContain('Companies Registration Office')
        ->and(serialize($result))->not->toContain('OMITTED');
});

it('allows a verified CRO resource rotation while preserving absent and malformed fields', function ($fields, ?string $status, array $issues) {
    $resource = '12345678-0000-4000-8000-0123456789ab';
    $http = new FakeHttp(['success' => true, 'result' => [
        'resource_id' => $resource, 'total' => 1, 'records' => [['company_num' => '765432'] + $fields],
    ]]);
    $result = (new CroClient($http->transport(), resourceId: $resource))->status(new CroCompanyNumber('765432'));

    expect($http->requests)->toHaveCount(1)
        ->and($http->requests[0]->getUri()->getQuery())->toContain('resource_id='.$resource)
        ->and($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->status)->toBe($status)
        ->and($result->value->statusDate)->toBeNull()
        ->and($result->value->dissolutionDate)->toBeNull()
        ->and($result->value->issues)->toBe($issues);
})->with([
    [['company_status' => 'Normal  ', 'company_status_date' => null], 'Normal', []],
    [[], null, []],
    [['company_status' => true], null, ['company_status']],
    [['company_status' => 'New wording', 'company_status_date' => '2025-02-29T00:00:00', 'comp_dissolved_date' => '2023-02-28T28:01:00'], 'New wording', ['company_status_date', 'comp_dissolved_date']],
]);

it('declines a lossy numeric CRO filter or a non-UUID resource locally', function (string $number, string $resource, string $outcome) {
    $http = new FakeHttp();
    $result = (new CroClient($http->transport(), $resource))->status(new CroCompanyNumber($number));

    expect($result->outcome->value)->toBe($outcome)->and($result->httpStatus)->toBeNull()->and($http->requests)->toBe([]);
})->with([
    ['0765432', '3fef41bc-b8f4-4b10-8434-ce51c29b1bba', 'out_of_scope'],
    ['765432', 'https://other.invalid', 'configuration_error'],
    ['765432', '3fef41bc-b8f4-4b10-8434-ce51c29b1bba&limit=1000', 'configuration_error'],
]);

it('keeps an ambiguous CRO result distinct from a missing company or resource failure', function ($response, string $expected) {
    $http = new FakeHttp($response);
    $result = (new CroClient($http->transport()))->status(new CroCompanyNumber('765432'));

    expect($result->outcome->name)->toBe($expected)
        ->and($result->value)->toBeNull()->and($http->requests)->toHaveCount(1);
})->with([
    [['success' => true, 'result' => ['total' => 0, 'records' => []]], 'NotFound'],
    [['success' => true, 'result' => ['total' => 2, 'records' => [['company_num' => 765432], ['company_num' => 765432]]]], 'Ambiguous'],
    [['success' => true, 'result' => ['total' => 3, 'records' => [['company_num' => 765432], ['company_num' => 765432]]]], 'Ambiguous'],
    [['success' => true, 'result' => ['total' => 2, 'records' => [['company_num' => 765432], ['company_num' => 765431]]]], 'Malformed'],
    [['success' => true, 'result' => ['total' => 1, 'records' => ['765432']]], 'Malformed'],
    [['success' => true, 'result' => ['total' => 1, 'records' => [['company_num' => 765431]]]], 'Malformed'],
    [['success' => true, 'result' => ['total' => 1, 'records' => [['company_num' => '0765432']]]], 'Malformed'],
    [['success' => true, 'result' => ['total' => 1, 'records' => []]], 'Malformed'],
    [['success' => true, 'result' => ['total' => 0, 'records' => [['company_num' => 765432]]]], 'Malformed'],
    [['success' => true, 'result' => ['total' => 0]], 'Malformed'],
    [['success' => true, 'result' => ['resource_id' => '12345678-0000-4000-8000-0123456789ab', 'total' => 0, 'records' => []]], 'Malformed'],
    [['success' => false, 'result' => ['total' => 0, 'records' => []]], 'ServiceError'],
    [new Response(404), 'Unavailable'],
    [new Response(503), 'Unavailable'],
    [str_repeat('x', 65537), 'TooLarge'],
]);

it('compares the echoed CRO UUID without regard to letter case', function (mixed $echo, Outcome $expected) {
    $resource = '12345678-0000-4000-8000-0123456789AB';
    $http = new FakeHttp(['success' => true, 'result' => [
        'resource_id' => $echo, 'total' => 1, 'records' => [['company_num' => 765432]],
    ]]);
    $result = (new CroClient($http->transport(), resourceId: $resource))->status(new CroCompanyNumber('765432'));
    expect($result->outcome)->toBe($expected)
        ->and($http->requests[0]->getUri()->getQuery())->toContain('resource_id=12345678-0000-4000-8000-0123456789ab');
})->with([
    ['12345678-0000-4000-8000-0123456789ab', Outcome::Found],
    ['12345678-0000-4000-8000-0123456789Ab', Outcome::Found],
    ['12345678-0000-4000-8000-0123456789ac', Outcome::Malformed],
    [null, Outcome::Malformed],
    [[], Outcome::Malformed],
]);

it('reports a CRO transport failure without a provider response', function () {
    $http = new FakeHttp(new RuntimeException('PRIVATE'));
    $result = (new CroClient($http->transport()))->status(new CroCompanyNumber('765432'));
    ServiceAssertions::assertTransportFailure($result, $http);
});

it('requires both the CRO total and the result list', function (array $fields) {
    $http = new FakeHttp(['success' => true, 'result' => $fields]);
    $result = (new CroClient($http->transport()))->status(new CroCompanyNumber('765432'));
    expect($result->outcome)->toBe(Outcome::Malformed)->and($result->value)->toBeNull();
})->with([
    'missing total' => [['records' => []]],
    'missing list' => [['total' => 0]],
    'null total' => [['total' => null, 'records' => []]],
    'null list' => [['total' => 0, 'records' => null]],
]);

it('names CRO fields that could not be read', function () {
    $http = new FakeHttp(['success' => true, 'result' => ['total' => 1, 'records' => [[
        'company_num' => 765432, 'company_status' => 0, 'company_status_date' => '2025-02-29',
    ]]]]);
    $record = (new CroClient($http->transport()))->status(new CroCompanyNumber('765432'))->value;
    expect($record->issues)->toBe(['company_status', 'company_status_date']);
});

it('checks an echoed CRO filter before interpreting the row count', function (mixed $filters, bool $matches) {
    $rows = [['company_num' => 765432, 'company_status' => 'Normal']];
    foreach ([[], $rows] as $records) {
        $http = new FakeHttp(['success' => true, 'result' => [
            'total' => count($records), 'records' => $records, 'filters' => $filters,
        ]]);
        $result = (new CroClient($http->transport()))->status(new CroCompanyNumber('765432'));
        $expected = $records === [] ? Outcome::NotFound : Outcome::Found;
        expect($result->outcome)->toBe($matches ? $expected : Outcome::Malformed)
            ->and($result->value !== null)->toBe($matches && $records !== []);
    }
})->with([
    'numeric echo' => [['company_num' => 765432], true],
    'text echo' => [['company_num' => '765432'], true],
    'different number' => [['company_num' => 765431], false],
    'padded number' => [['company_num' => '0765432'], false],
    'wrong type' => [['company_num' => true], false],
    'another condition' => [['company_num' => 765432, 'company_status' => 'Normal'], false],
    'empty filter' => [new stdClass(), false],
    'null filter' => [null, false],
]);
