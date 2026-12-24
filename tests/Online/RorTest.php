<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\Global\Isni;
use Stdnum\Global\Ror;
use Stdnum\Online\Outcome;
use Stdnum\Online\Ror\Organization;
use Stdnum\Online\Ror\RorClient;
use Stdnum\Online\Ror\Status;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\Tests\Online\ServiceAssertions;

// Synthetic ROR v2 records (https://ror.readme.io/docs/fields). For n = 1..3,
// ROR controls are 98 - (100n mod 97), ISNI controls (12 - 2n) mod 11.
function syntheticRorRecord(string $id = '000000195', string $status = 'inactive'): array
{
    return [
        'id' => 'https://ror.org/'.$id,
        'status' => $status,
        'admin' => ['last_modified' => ['date' => '2024-02-29']],
        'external_ids' => [
            ['type' => 'grid', 'all' => ['0000 0000 0000 001X']],
            ['type' => 'isni', 'all' => ['0000 0000 0000 0028', '0000000000000036'], 'preferred' => null],
            ['type' => 'isni', 'all' => ['0000000000000028'], 'preferred' => '0000000000000028'],
        ],
    ];
}

it('reads every explicit institutional ISNI and retains the registry state and source date', function (): void {
    $http = new FakeHttp(syntheticRorRecord());
    $client = new RorClient($http->transport());
    expect($http->requests)->toBe([]);
    $result = $client->lookup(new Ror('000000195'));
    ServiceAssertions::assertRedacted($result->value, '000000195');
    expect($result->outcome)->toBe(Outcome::Found)
        ->and($result->source)->toContain('ROR')
        ->and($result->value->ror->value)->toBe('000000195')
        ->and($result->value->status)->toBe(Status::Inactive)
        ->and($result->value->lastModified)->toBe('2024-02-29')
        ->and(array_column($result->value->isnis, 'value'))->toBe(['0000000000000028', '0000000000000036'])
        ->and($result->value->preferredIsni->value)->toBe('0000000000000028')
        ->and($result->value->partial)->toBeFalse()
        ->and($http->requests)->toHaveCount(1)
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and((string) $http->requests[0]->getUri())->toBe('https://api.ror.org/v2/organizations/000000195')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity']);
});

it('separates no ISNI from missing or damaged fields and conflicting preferences', function (): void {
    $record = syntheticRorRecord(status: 'active');
    $bad = syntheticRorRecord(status: 'other');
    $bad['admin']['last_modified']['date'] = '2025-02-29';
    $bad['external_ids'][1]['all'][] = '0000000000000029';
    $bad['external_ids'][1]['preferred'] = '0000000000000036';
    $http = new FakeHttp(
        ['external_ids' => []] + $record,
        ['id' => '000000195'],
        $bad,
        ['external_ids' => [['type' => 'isni', 'all' => [], 'preferred' => '0000000000000028']]] + $record,
    );
    $client = new RorClient($http->transport());
    $ror = new Ror('000000195');
    $empty = $client->lookup($ror)->value;
    $missing = $client->lookup($ror)->value;
    $mixed = $client->lookup($ror)->value;
    $orphan = $client->lookup($ror)->value;
    expect($empty->status)->toBe(Status::Active)
        ->and($empty->isnis)->toBe([])
        ->and($empty->partial)->toBeFalse()
        ->and($missing->partial)->toBeTrue()
        ->and($missing->status)->toBeNull()
        ->and($mixed->isnis)->toHaveCount(2)
        ->and($mixed->partial)->toBeTrue()
        ->and($mixed->preferredIsni)->toBeNull()
        ->and($mixed->status)->toBeNull()
        ->and($mixed->lastModified)->toBeNull()
        ->and($orphan->isnis)->toBe([])
        ->and($orphan->partial)->toBeTrue();
});

it('rejects wrong ROR keys and distinguishes an HTTP miss from an invalid body', function (): void {
    $http = new FakeHttp(syntheticRorRecord('000000292'), [], new Response(404, [], '{"errors":["ROR ID \'https://ror.org/000000195\' does not exist"]}'));
    $client = new RorClient($http->transport());
    $ror = new Ror('000000195');
    expect($client->lookup($ror)->outcome)->toBe(Outcome::Malformed)
        ->and($client->lookup($ror)->outcome)->toBe(Outcome::Malformed)
        ->and($client->lookup($ror)->outcome)->toBe(Outcome::NotFound);
});

it('requires caller confirmation of institutional scope and bounds ROR pages before I/O', function (): void {
    $http = new FakeHttp();
    $client = new RorClient($http->transport());
    $isni = new Isni('0000000000000028');
    expect($client->byIsni($isni, institutional: false)->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->byIsni($isni, true, 0)->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->byIsni($isni, true, 501)->outcome)->toBe(Outcome::OutOfScope)
        ->and($http->requests)->toBe([]);
});

it('filters by exact ISNI across all statuses and paginates using the source count', function (): void {
    $one = syntheticRorRecord();
    $two = syntheticRorRecord('000000292', 'withdrawn');
    $other = syntheticRorRecord('000000389');
    $other['external_ids'] = [['type' => 'grid', 'all' => ['0000000000000036']]];
    $http = new FakeHttp(
        ['number_of_results' => 21, 'items' => array_pad([$other, $one, $two, $one], 20, $other)],
        ['number_of_results' => 21, 'items' => [$other]],
        ['number_of_results' => 0, 'items' => []],
    );
    $client = new RorClient($http->transport());
    $isni = new Isni('0000000000000036');
    $first = $client->byIsni($isni, institutional: true)->value;
    expect($http->requests)->toHaveCount(1)
        ->and((string) $http->requests[0]->getUri())->toBe('https://api.ror.org/v2/organizations?query=%220000%200000%200000%200036%22&all_status&page=1')
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($first->isni)->toBe($isni)
        ->and($first->matches)->toHaveCount(2)
        ->and($first->matches[0]->ror->value)->toBe('000000195')
        ->and($first->matches[1]->status)->toBe(Status::Withdrawn)
        ->and($first->nextPage)->toBe(2)
        ->and($first->totalCandidates)->toBe(21);
    $last = $client->byIsni($isni, true, $first->nextPage)->value;
    expect((string) $http->requests[1]->getUri())->toEndWith('&page=2')
        ->and($last->matches)->toBe([])
        ->and($last->partial)->toBeFalse()
        ->and($last->nextPage)->toBeNull()
        ->and($client->byIsni($isni, true)->value->totalCandidates)->toBe(0);
});

it('keeps damaged, contradictory, truncated and error pages distinct from an empty match', function (): void {
    $http = new FakeHttp(
        ['number_of_results' => 3, 'items' => [syntheticRorRecord(), syntheticRorRecord(status: 'active'), ['id' => 5]]],
        ['number_of_results' => 10001, 'items' => [syntheticRorRecord()]],
        ['errors' => ['outside range']],
        ['items' => []],
        ['number_of_results' => 0, 'items' => [syntheticRorRecord()]],
    );
    $client = new RorClient($http->transport());
    $isni = new Isni('0000000000000028');
    $conflicts = $client->byIsni($isni, true)->value;
    $limited = $client->byIsni($isni, true, 500)->value;
    expect($conflicts->partial)->toBeTrue()
        ->and($conflicts->matches)->toBe([])
        ->and($limited->matches)->toHaveCount(1)
        ->and($limited->partial)->toBeTrue()
        ->and($limited->nextPage)->toBeNull()
        ->and($client->byIsni($isni, true)->outcome)->toBe(Outcome::ServiceError)
        ->and($client->byIsni($isni, true)->outcome)->toBe(Outcome::Malformed)
        ->and($client->byIsni($isni, true)->outcome)->toBe(Outcome::Malformed);
});

// https://ror.readme.io/docs/relationships — links point from this record to the named role.
it('reads the five directed ROR roles without following targets or retaining labels', function (): void {
    $rows = [];
    foreach (['parent', 'child', 'related', 'successor', 'predecessor'] as $i => $role) {
        $rows[] = ['type' => $role, 'id' => 'https://ror.org/'.sprintf('000000%d%02d', $i + 2, 98 - 3 * ($i + 2)), 'label' => 'OMIT'];
    }
    $http = new FakeHttp(['relationships' => [...$rows, $rows[0]]] + syntheticRorRecord());
    $record = (new RorClient($http->transport()))->lookup(new Ror('000000195'))->value;
    expect(array_column(array_column($record->relationships ?? [], 'role'), 'value'))->toBe(array_column($rows, 'type'))
        ->and($record->relationships[0]->target->value)->toBe('000000292')
        ->and($record->relationships[4]->target->value)->toBe('000000680')
        ->and($record->partial)->toBeFalse()
        ->and(serialize($record))->not->toContain('OMIT')
        ->and($http->requests)->toHaveCount(1);
});

it('separates missing and empty links and keeps unrelated good targets on damaged ROR rows', function (): void {
    $link = ['type' => 'parent', 'id' => 'https://ror.org/000000292'];
    $bad = [['id' => '000000195'] + $link, ['type' => 'future'] + $link, [], ['id' => '000000291'] + $link];
    $http = new FakeHttp(
        syntheticRorRecord(),
        ['relationships' => []] + syntheticRorRecord(),
        ['relationships' => [...$bad, $link]] + syntheticRorRecord(),
        ['relationships' => 'bad'] + syntheticRorRecord(),
    );
    $client = new RorClient($http->transport());
    $get = fn () => $client->lookup(new Ror('000000195'))->value;
    expect($get()->relationships)->toBeNull()->and($get()->relationships)->toBe([]);
    $mixed = $get();
    expect($mixed->partial)->toBeTrue()->and($mixed->relationships)->toHaveCount(1)
        ->and($mixed->relationships[0]->role->value)->toBe('parent')
        ->and($get()->partial)->toBeTrue();
});

// The public ror-api source builds this text. Its other 404 rejects the spelling of an identifier.
it('reads a ROR miss only from the text that names the requested record', function (string $body, Outcome $expected) {
    $http = new FakeHttp(new Response(404, [], $body));
    $result = (new RorClient($http->transport()))->lookup(new Ror('000000195'));
    expect($result->outcome)->toBe($expected)->and($result->httpStatus)->toBe(404);
})->with([
    ['{"errors":["ROR ID \'https://ror.org/000000195\' does not exist"]}', Outcome::NotFound],
    'record ID' => ['{"errors":["ROR ID \'https://ror.org/000000195\' does not exist"],"id":"https://ror.org/000000195"}', Outcome::Unavailable],
    'record status' => ['{"errors":["ROR ID \'https://ror.org/000000195\' does not exist"],"status":"active"}', Outcome::Unavailable],
    'conflicting record' => ['{"errors":["ROR ID \'https://ror.org/000000195\' does not exist"],"id":"https://ror.org/000000195","status":"active"}', Outcome::Unavailable],
    'unrelated metadata' => ['{"errors":["ROR ID \'https://ror.org/000000195\' does not exist"],"meta":{"trace":"EXAMPLE"}}', Outcome::NotFound],
    'proxy' => ['{"status":404,"message":"No route"}', Outcome::Unavailable],
    ['{"errors":["ROR ID \'https://ror.org/000000292\' does not exist"]}', Outcome::Unavailable],
    ['{"errors":["\'000000195\' is not a valid ROR ID"]}', Outcome::Unavailable],
    ['{"errors":[]}', Outcome::Unavailable],
    ['{"detail":"Not found."}', Outcome::Unavailable],
    ['<html>404</html>', Outcome::Unavailable],
    ['', Outcome::Unavailable],
]);

it('keeps exact ISNIs and directed relationships when one preference is malformed', function () {
    $record = [
        'external_ids' => [
            ['type' => 'isni', 'all' => ['0000000000000028'], 'preferred' => 28],
            ['type' => 'isni', 'all' => ['0000000000000036'], 'preferred' => '0000000000000028'],
        ],
        'relationships' => [['type' => 'child', 'id' => '000000292']],
    ] + syntheticRorRecord();
    $http = new FakeHttp($record, ['number_of_results' => 1, 'items' => [$record]]);
    $client = new RorClient($http->transport());
    $organization = $client->lookup(new Ror('000000195'))->value;
    $page = $client->byIsni(new Isni('0000000000000036'), true)->value;
    expect($organization->partial)->toBeTrue()
        ->and(array_column($organization->isnis, 'value'))->toBe(['0000000000000028', '0000000000000036'])
        ->and($organization->preferredIsni->value)->toBe('0000000000000028')
        ->and($organization->relationships[0]->target->value)->toBe('000000292')
        ->and($page->partial)->toBeTrue()
        ->and($page->matches)->toEqual([$organization]);
});

it('reports a ROR transport failure without a provider response', function () {
    $http = new FakeHttp(new RuntimeException('PRIVATE'));
    $result = (new RorClient($http->transport()))->lookup(new Ror('000000195'));
    ServiceAssertions::assertTransportFailure($result, $http);
});

it('requires both the ROR total and the result list', function (array $fields) {
    $http = new FakeHttp($fields);
    $result = (new RorClient($http->transport()))->byIsni(new Isni('0000000000000028'), true);
    expect($result->outcome)->toBe(Outcome::Malformed)->and($result->value)->toBeNull();
})->with([
    'missing total' => [['items' => []]],
    'missing list' => [['number_of_results' => 0]],
    'null total' => [['number_of_results' => null, 'items' => []]],
    'null list' => [['number_of_results' => 0, 'items' => null]],
]);

function lookupRorRecord(array $fields): Organization
{
    $http = new FakeHttp($fields + syntheticRorRecord());

    return (new RorClient($http->transport()))->lookup(new Ror('000000195'))->value;
}

it('marks a ROR record partial for each single gap', function (array $fields) {
    expect(lookupRorRecord([])->partial)->toBeFalse()->and(lookupRorRecord($fields)->partial)->toBeTrue();
})->with([
    'group without a type' => [['external_ids' => [['all' => ['0000000000000028']]]]],
    'ISNI group without a list' => [['external_ids' => [['type' => 'isni', 'all' => '0000000000000028']]]],
    'impossible day' => [['admin' => ['last_modified' => ['date' => '2025-02-29']]]],
    'unknown status' => [['status' => 'other']],
]);

// ROR can declare an error with status 200.
it('reads a declared error of a ROR record as a service error', function () {
    $http = new FakeHttp(['errors' => ['EXAMPLE']]);
    expect((new RorClient($http->transport()))->lookup(new Ror('000000195'))->outcome)->toBe(Outcome::ServiceError);
});

// A 404 that also carries part of a record contradicts itself.
it('declines a ROR miss that carries any field of a record', function (string $field) {
    $body = json_encode(['errors' => ["ROR ID 'https://ror.org/000000195' does not exist"], $field => []], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $http = new FakeHttp(new Response(404, [], $body));
    expect((new RorClient($http->transport()))->lookup(new Ror('000000195'))->outcome)->toBe(Outcome::Unavailable);
})->with(['id', 'admin', 'external_ids', 'relationships']);

// A negative total is not an empty page.
it('refuses a negative ROR total', function () {
    $http = new FakeHttp(['number_of_results' => -1, 'items' => []]);
    expect((new RorClient($http->transport()))->byIsni(new Isni('0000000000000028'), true)->outcome)->toBe(Outcome::Malformed);
});

// The last page can be full while the service holds more results.
it('marks a full last ROR page partial when more results exist', function () {
    $page = fn (int $total) => (new RorClient((new FakeHttp(['number_of_results' => $total, 'items' => array_fill(0, 20, syntheticRorRecord())]))->transport()))
        ->byIsni(new Isni('0000000000000028'), true, 500)->value;
    expect($page(10000)->partial)->toBeFalse()->and($page(10001)->partial)->toBeTrue()->and($page(10001)->nextPage)->toBeNull();
});

it('reads large ROR records up to the same limit as a search page', function (int $bytes, Outcome $expected) {
    $record = json_encode(syntheticRorRecord(), JSON_THROW_ON_ERROR);
    $http = new FakeHttp(str_pad($record, $bytes));
    $result = (new RorClient($http->transport()))->lookup(new Ror('000000195'));
    expect($result->outcome)->toBe($expected);
})->with([[204800, Outcome::Found], [1048576, Outcome::Found], [1048577, Outcome::TooLarge]]);
