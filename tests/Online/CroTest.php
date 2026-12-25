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

it('reads the complete reply of the register', function () {
    $column = static fn (string $id, string $type): array => ['id' => $id, 'type' => $type, 'info' => ['label' => 'Example', 'notes' => 'Example', 'type_override' => '']];
    $http = new FakeHttp(['help' => 'https://opendata.cro.ie/api/3/action/help_show?name=datastore_search', 'success' => true, 'result' => [
        'fields' => [$column('company_num', 'numeric'), $column('company_status', 'text'), $column('company_status_date', 'timestamp'), $column('comp_dissolved_date', 'timestamp')],
        'filters' => ['company_num' => 765432],
        'include_total' => true,
        'limit' => 2,
        'records_format' => 'objects',
        'resource_id' => '3fef41bc-b8f4-4b10-8434-ce51c29b1bba',
        'total_estimation_threshold' => null,
        'records' => [['company_num' => 765432, 'company_status' => 'Normal ', 'company_status_date' => null, 'comp_dissolved_date' => null]],
        '_links' => ['start' => '/api/3/action/datastore_search?limit=2', 'next' => '/api/3/action/datastore_search?limit=2&offset=2'],
        'total' => 1,
        'total_was_estimated' => false,
    ]]);
    $result = (new CroClient($http->transport()))->status(new CroCompanyNumber('765432'));
    expect($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->status)->toBe('Normal')
        ->and($result->value->issues)->toBe([]);
});

it('accepts an echoed CRO filter only when it describes the same query', function (mixed $filters, bool $same) {
    $row = ['company_num' => 765432, 'company_status' => 'Normal'];
    foreach ([[[], Outcome::NotFound], [[$row], Outcome::Found], [[$row, $row], Outcome::Ambiguous]] as [$records, $answer]) {
        $http = new FakeHttp(['success' => true, 'result' => [
            'total' => count($records), 'records' => $records, 'filters' => $filters,
        ]]);
        $result = (new CroClient($http->transport()))->status(new CroCompanyNumber('765432'));
        expect($result->outcome)->toBe($same ? $answer : Outcome::Malformed)
            ->and($result->value !== null)->toBe($same && $answer === Outcome::Found);
    }
})->with([
    'number' => [['company_num' => 765432], true],
    'text' => [['company_num' => '765432'], true],
    'one number in a list' => [['company_num' => [765432]], true],
    'one text in a list' => [['company_num' => ['765432']], true],
    'JSON text' => ['{"company_num":765432}', true],
    'JSON text with a list' => ['{"company_num": ["765432"]}', true],
    'another number' => [['company_num' => 765431], false],
    'another number in a list' => [['company_num' => [765431]], false],
    'another number in JSON text' => ['{"company_num":765431}', false],
    'a second number' => [['company_num' => [765432, 765431]], false],
    'repeated name in JSON text' => ['{"company_num":765431,"company_num":765432}', false],
    'no number' => [['company_num' => []], false],
    'nested list' => [['company_num' => [[765432]]], false],
    'named value' => [['company_num' => ['eq' => 765432]], false],
    'padded number' => [['company_num' => '0765432'], false],
    'padded number in a list' => [['company_num' => ['0765432']], false],
    'truth value' => [['company_num' => true], false],
    'missing value' => [['company_num' => null], false],
    'another condition' => [['company_num' => 765432, 'company_status' => 'Normal'], false],
    'another column' => [['company_name' => 765432], false],
    'empty filter' => [new stdClass(), false],
    'list of filters' => [[['company_num' => 765432]], false],
    'bare number' => [765432, false],
    'text that is not JSON' => ['company_num', false],
    'null' => [null, false],
]);

it('never reads the row of another company, whatever the filter says', function (int|string $number) {
    $http = new FakeHttp(['success' => true, 'result' => [
        'total' => 1, 'records' => [['company_num' => $number, 'company_status' => 'Normal']], 'filters' => ['company_num' => 765432],
    ]]);
    expect((new CroClient($http->transport()))->status(new CroCompanyNumber('765432'))->outcome)->toBe(Outcome::Malformed);
})->with([765431, '0765432', '765432 ']);
