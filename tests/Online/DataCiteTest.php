<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\Global\Doi;
use Stdnum\Global\Isbn10;
use Stdnum\Global\Isbn13;
use Stdnum\Global\Issn;
use Stdnum\Online\DataCite\ContainerRole;
use Stdnum\Online\DataCite\DataCiteClient;
use Stdnum\Online\DataCite\FindableRecord;
use Stdnum\Online\DataCite\VersionRole;
use Stdnum\Online\Outcome;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\Tests\Online\ServiceAssertions;

// Synthetic DataCite REST v2 envelope. Relation direction follows Metadata
// Schema 4.7, property 12.b, from the registered object to the related object.
function dataCiteRecord(array $attributes = [], array $keys = []): array
{
    return ['data' => $keys + [
        'id' => '10.1234/EXAMPLE', 'type' => 'dois',
        'attributes' => $attributes + [
            'doi' => '10.1234/example', 'state' => 'findable',
            'types' => ['resourceTypeGeneral' => 'Dataset'],
            'updated' => '2024-02-29T22:15:31.123Z',
            'relatedIdentifiers' => [],
            'relatedItems' => [],
            'descriptions' => [['description' => 'OMIT']],
        ],
    ]];
}

it('reads Findable metadata and keeps version and new edition edges distinct and directed', function (): void {
    $parent = ['relatedIdentifierType' => 'DOI', 'relationType' => 'IsVersionOf', 'relatedIdentifier' => '10.1234/Parent'];
    $http = new FakeHttp(dataCiteRecord(['relatedIdentifiers' => [
        ['relationType' => 'IsNewVersionOf', 'relatedIdentifier' => '10.1234/previous'] + $parent,
        $parent,
        ['relatedIdentifier' => '10.1234/PARENT'] + $parent,
        ['relatedIdentifierType' => 'URL'] + $parent,
        ['relationType' => 'HasVersion'] + $parent,
    ]]));
    $client = new DataCiteClient($http->transport());
    expect($http->requests)->toBe([]);
    $doi = new Doi('10.1234/example');
    $result = $client->lookup($doi);
    ServiceAssertions::assertRedacted($result->value, '10.1234/example', '10.1234/previous');
    $record = $result->value;
    expect($http->requests)->toHaveCount(1)
        ->and((string) $http->requests[0]->getUri())->toBe('https://api.datacite.org/dois/10.1234/example?publisher=true')
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($http->requests[0]->getHeader('User-Agent'))->toBe(['php-stdnum'])
        ->and($http->requests[0]->getHeaderLine('Accept'))->toBe('application/vnd.api+json')
        ->and($result->outcome)->toBe(Outcome::Found)
        ->and($result->source)->toContain('DataCite')
        ->and($record->doi->value)->toBe($doi->value)
        ->and($record->resourceTypeGeneral)->toBe('Dataset')
        ->and($record->updated)->toBe('2024-02-29T22:15:31.123Z')
        ->and($record->versions)->toHaveCount(2)
        ->and($record->versions[0]->role)->toBe(VersionRole::IsNewVersionOf)
        ->and($record->versions[0]->target->value)->toBe('10.1234/previous')
        ->and($record->versions[1]->role)->toBe(VersionRole::IsVersionOf)
        ->and($record->versions[1]->target->value)->toBe('10.1234/parent')
        ->and($record->otherDoiRelations)->toBe(1)
        ->and($record->partial)->toBeFalse()
        ->and(serialize($record))->not->toContain('OMIT');
});

it('guards both source DOI fields, record type, errors and exact public state without fallback', function (): void {
    $http = new FakeHttp(
        dataCiteRecord(keys: ['id' => '10.1234/b']),
        dataCiteRecord(['doi' => '10.1234/b']),
        dataCiteRecord(keys: ['type' => 'clients']),
        dataCiteRecord(['state' => 'registered']),
        dataCiteRecord(['state' => null]),
        ['errors' => [['title' => 'OMIT']]] + dataCiteRecord(),
        new Response(404, [], '{"errors":[{"status":"404","title":"The resource you are looking for doesn\'t exist."}]}'),
    );
    $client = new DataCiteClient($http->transport());
    $doi = new Doi('10.1234/example');
    foreach ([...array_fill(0, 5, Outcome::Malformed), Outcome::ServiceError, Outcome::NotFound] as $expected) {
        expect($client->lookup($doi)->outcome)->toBe($expected);
    }
    expect($http->requests)->toHaveCount(7);
});

it('retains the independent DataCite record and valid edges despite damaged optional fields', function (): void {
    $parent = ['relatedIdentifierType' => 'DOI', 'relationType' => 'IsVersionOf', 'relatedIdentifier' => '10.1234/Parent'];
    $http = new FakeHttp(
        dataCiteRecord(['updated' => '2025-02-29T22:15:31Z', 'types' => [], 'relatedIdentifiers' => [
            $parent, ['relatedIdentifier' => 'bad'] + $parent, [], ['relationType' => null] + $parent,
        ]]),
        dataCiteRecord(['relatedIdentifiers' => null]),
        dataCiteRecord(),
    );
    $client = new DataCiteClient($http->transport());
    $doi = new Doi('10.1234/example');
    $damaged = $client->lookup($doi)->value;
    $missing = $client->lookup($doi)->value;
    $empty = $client->lookup($doi)->value;
    expect($damaged->versions)->toHaveCount(1)
        ->and($damaged->partial)->toBeTrue()
        ->and($damaged->resourceTypeGeneral)->toBeNull()
        ->and($damaged->updated)->toBeNull()
        ->and($missing->versions)->toBeNull()
        ->and($missing->partial)->toBeTrue()
        ->and($empty->versions)->toBe([])
        ->and($empty->partial)->toBeFalse();
});

it('encodes the DataCite suffix and refuses dot segments before I/O', function (): void {
    $http = new FakeHttp(dataCiteRecord(['doi' => '10.1234/a/?#%'], ['id' => '10.1234/a/?#%']));
    $client = new DataCiteClient($http->transport());
    expect($client->lookup(new Doi('10.1234/a/../b'))->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->lookup(new Doi('10.1234/A/?#%'))->outcome)->toBe(Outcome::Found)
        ->and($http->requests)->toHaveCount(1)
        ->and((string) $http->requests[0]->getUri())->toBe('https://api.datacite.org/dois/10.1234/a%2F%3F%23%25?publisher=true');
});

it('omits text in the resource type code even on a Findable DOI', function (): void {
    $http = new FakeHttp(dataCiteRecord(['types' => ['resourceTypeGeneral' => 'OMIT text']]));
    $result = (new DataCiteClient($http->transport()))->lookup(new Doi('10.1234/example'));
    expect($result->value->resourceTypeGeneral)->toBeNull()
        ->and($result->value->partial)->toBeTrue()
        ->and(serialize($result))->not->toContain('OMIT');
});

// https://support.datacite.org/docs/datacite-rest-api-affiliation-and-publisher-default-change
it('reads only a declared publisher ROR, independently of affiliations and version links', function (): void {
    $publisher = [
        'name' => 'OMIT', 'schemeUri' => 'https://ror.org',
        'publisherIdentifierScheme' => 'ROR', 'publisherIdentifier' => 'https://ror.org/000000195',
    ];
    $http = new FakeHttp(
        dataCiteRecord(['publisher' => $publisher, 'relatedIdentifiers' => null]),
        dataCiteRecord(['publisher' => 'https://ror.org/000000195']),
        dataCiteRecord(['publisher' => ['publisherIdentifierScheme' => 'ISNI'] + $publisher]),
        dataCiteRecord(['publisher' => ['schemeUri' => 'https://example.invalid'] + $publisher]),
        dataCiteRecord(['publisher' => ['publisherIdentifier' => '000000194'] + $publisher]),
        dataCiteRecord(['publisher' => $publisher]),
        dataCiteRecord(['publisher' => ['publisherIdentifierScheme' => null] + $publisher]),
        dataCiteRecord(['publisher' => ['name' => 'OMIT']]),
        dataCiteRecord(['publisher' => null]),
    );
    $client = new DataCiteClient($http->transport());
    $lookup = fn () => $client->lookup(new Doi('10.1234/example'))->value;
    $first = $lookup();
    expect($first->publisherRor->value ?? null)->toBe('000000195')
        ->and($first->versions)->toBeNull()->and($first->partial)->toBeTrue()
        ->and(serialize($first))->not->toContain('OMIT')
        ->and($text = $lookup())->publisherRor->toBeNull()->and($text->partial)->toBeTrue()
        ->and($isni = $lookup())->publisherRor->toBeNull()->and($isni->partial)->toBeFalse();
    foreach (range(1, 2) as $i) {
        $invalid = $lookup();
        expect($invalid->publisherRor)->toBeNull()->and($invalid->partial)->toBeTrue();
    }
    $good = $lookup();
    expect($good->publisherRor->value)->toBe('000000195')->and($good->partial)->toBeFalse();
    foreach ([true, false, false] as $partial) {
        $other = $lookup();
        expect($other->publisherRor)->toBeNull()->and($other->partial)->toBe($partial);
    }
    expect($http->requests)->toHaveCount(9);
});

// DataCite Schema 4.7, property 12.a ISBN/ISSN and 12.b IsPartOf/IsPublishedIn.
// https://datacite-metadata-schema.readthedocs.io/en/4.7/appendices/appendix-1/relatedIdentifierType/
// https://datacite-metadata-schema.readthedocs.io/en/4.7/appendices/appendix-1/relationType/
it('keeps publication containers separate from citations, inverses, and version links', function (): void {
    $book = ['relatedIdentifierType' => 'ISBN', 'relatedIdentifier' => '0-000-00006-X', 'relationType' => 'IsPartOf'];
    $serial = ['relatedIdentifierType' => 'ISSN', 'relatedIdentifier' => '0000-0019', 'relationType' => 'IsPublishedIn'];
    $http = new FakeHttp(dataCiteRecord(['relatedIdentifiers' => [
        $book,
        ['relatedIdentifier' => '000000006x'] + $book,
        ['relatedIdentifier' => '9780000000064'] + $book,
        $serial,
        ['relationType' => 'IsPartOf'] + $serial,
        ['relationType' => 'Cites'] + $book,
        ['relationType' => 'HasPart'] + $book,
        ['relatedIdentifierType' => 'URL', 'relatedIdentifier' => 'https://example.invalid/OMIT'] + $serial,
        ['relatedIdentifierType' => 'DOI', 'relatedIdentifier' => '10.1234/other'] + $serial,
        ['relatedIdentifierType' => 'DOI', 'relatedIdentifier' => '10.1234/parent', 'relationType' => 'IsVersionOf'],
    ]]));
    $record = (new DataCiteClient($http->transport()))->lookup(new Doi('10.1234/example'))->value;
    expect($record->containers ?? null)->toHaveCount(4)
        ->and($record->containers[0]->role)->toBe(ContainerRole::IsPartOf)
        ->and($record->containers[0]->target)->toBeInstanceOf(Isbn10::class)
        ->and($record->containers[0]->target->value)->toBe('000000006X')
        ->and($record->containers[1]->target)->toBeInstanceOf(Isbn13::class)
        ->and($record->containers[1]->target->value)->toBe('9780000000064')
        ->and($record->containers[2]->role)->toBe(ContainerRole::IsPublishedIn)
        ->and($record->containers[2]->target)->toBeInstanceOf(Issn::class)
        ->and($record->containers[2]->target->value)->toBe('00000019')
        ->and($record->containers[3]->role)->toBe(ContainerRole::IsPartOf)
        ->and($record->versions)->toHaveCount(1)
        ->and($record->otherDoiRelations)->toBe(1)
        ->and($record->partial)->toBeFalse()
        ->and($http->requests)->toHaveCount(1);
});

it('flags malformed container metadata without casting numbers or guessing another identifier type', function (): void {
    $serial = ['relatedIdentifierType' => 'ISSN', 'relatedIdentifier' => '0000-0019', 'relationType' => 'IsPublishedIn'];
    $http = new FakeHttp(
        dataCiteRecord(['relatedIdentifiers' => [$serial, ['relatedIdentifier' => '0000-0010'] + $serial]]),
        dataCiteRecord(['relatedIdentifiers' => [['relatedIdentifierType' => 'ISBN'] + $serial]]),
        dataCiteRecord(['relatedIdentifiers' => [['relatedIdentifierType' => 'ISBN', 'relatedIdentifier' => 9780000000064] + $serial]]),
        dataCiteRecord(['relatedIdentifiers' => [['relationType' => null] + $serial]]),
        dataCiteRecord(['relatedIdentifiers' => null]),
        dataCiteRecord(),
    );
    $client = new DataCiteClient($http->transport());
    $lookup = fn () => $client->lookup(new Doi('10.1234/example'))->value;
    $mixed = $lookup();
    expect($mixed->partial)->toBeTrue()->and($mixed->containers)->toHaveCount(1);
    foreach (range(1, 3) as $i) {
        $invalid = $lookup();
        expect($invalid->partial)->toBeTrue()->and($invalid->containers)->toBe([]);
    }
    expect($lookup()->containers)->toBeNull()->and($lookup()->containers)->toBe([]);
});

// DataCite Schema 4.7, property 12.a: EISSN is an electronic and LISSN a linking ISSN.
it('reads electronic and linking serial identifiers as ISSNs without repeating a target', function () {
    $serial = ['relatedIdentifierType' => 'EISSN', 'relatedIdentifier' => '0000-0019', 'relationType' => 'IsPublishedIn'];
    $http = new FakeHttp(dataCiteRecord(['relatedIdentifiers' => [
        $serial,
        ['relatedIdentifierType' => 'LISSN'] + $serial,
        ['relatedIdentifierType' => 'LISSN', 'relatedIdentifier' => '0000-0027'] + $serial,
        ['relatedIdentifierType' => 'EISSN', 'relatedIdentifier' => '0000-0010'] + $serial,
    ]]));
    $record = (new DataCiteClient($http->transport()))->lookup(new Doi('10.1234/example'))->value;
    expect(array_map(fn ($link) => [$link->role, $link->target::class, $link->target->value], $record->containers))->toBe([
        [ContainerRole::IsPublishedIn, Issn::class, '00000019'],
        [ContainerRole::IsPublishedIn, Issn::class, '00000027'],
    ])->and($record->partial)->toBeTrue();
});

// DataCite Schema 4.7, property 20 and 20.a. The API nests the identifier inside each related item.
it('joins containers described as related items with those given as related identifiers', function () {
    $item = ['relatedItemType' => 'Journal', 'relationType' => 'IsPublishedIn', 'titles' => [['title' => 'OMIT']],
        'relatedItemIdentifier' => ['relatedItemIdentifier' => '0000-0019', 'relatedItemIdentifierType' => 'ISSN']];
    $id = fn (string $type, mixed $value) => ['relatedItemIdentifier' => ['relatedItemIdentifier' => $value, 'relatedItemIdentifierType' => $type]];
    $known = ['relatedIdentifierType' => 'ISSN', 'relatedIdentifier' => '0000-0019', 'relationType' => 'IsPublishedIn'];
    $http = new FakeHttp(
        dataCiteRecord(['relatedIdentifiers' => [$known], 'relatedItems' => [
            $item, $id('ISBN', '9780000000064') + ['relationType' => 'IsPartOf'] + $item, $id('EISSN', '0000-0027') + $item,
            ['relationType' => 'Cites'] + $item, $id('DOI', '10.1234/book') + $item, array_diff_key($item, ['relatedItemIdentifier' => 0]),
        ]]),
        dataCiteRecord(['relatedItems' => [$item, $id('ISSN', '0000-0010') + $item]]),
        dataCiteRecord(['relatedItems' => [$id('ISSN', 19) + $item, 'OMIT', ['relatedItemIdentifier' => 'OMIT'] + $item]]),
        dataCiteRecord(['relatedItems' => null, 'relatedIdentifiers' => [$known]]),
        dataCiteRecord(['relatedItems' => [$item], 'relatedIdentifiers' => null]),
    );
    $client = new DataCiteClient($http->transport());
    $read = function () use ($client): array {
        $record = $client->lookup(new Doi('10.1234/example'))->value;
        expect(serialize($record))->not->toContain('OMIT');

        return [$record->containers === null ? null : array_map(fn ($link) => $link->role->value.' '.$link->target->value, $record->containers), $record->partial];
    };
    expect($read())->toBe([['IsPublishedIn 00000019', 'IsPartOf 9780000000064', 'IsPublishedIn 00000027'], false])
        ->and($read())->toBe([['IsPublishedIn 00000019'], true])
        ->and($read())->toBe([[], true])
        ->and($read())->toBe([['IsPublishedIn 00000019'], true])
        ->and($read())->toBe([['IsPublishedIn 00000019'], true]);
});

// DataCite documents the 404 text. Its public source shows the JSON:API error object around it.
it('reads a DataCite miss only from its own error object', function (string $body, Outcome $expected) {
    $http = new FakeHttp(new Response(404, [], $body));
    $result = (new DataCiteClient($http->transport()))->lookup(new Doi('10.1234/example'));
    expect($result->outcome)->toBe($expected)->and($result->httpStatus)->toBe(404);
})->with([
    ['{"errors":[{"status":"404","title":"The resource you are looking for doesn\'t exist."}]}', Outcome::NotFound],
    'null primary data' => ['{"errors":[{"status":"404","title":"The resource you are looking for doesn\'t exist."}],"data":null}', Outcome::Unavailable],
    'conflicting record' => ['{"errors":[{"status":"404","title":"The resource you are looking for doesn\'t exist."}],"data":{"type":"dois","id":"10.1234/example","attributes":{"state":"findable","doi":"10.1234/example"}}}', Outcome::Unavailable],
    'unrelated metadata' => ['{"errors":[{"status":"404","title":"The resource you are looking for doesn\'t exist."}],"meta":{"trace":"EXAMPLE"}}', Outcome::NotFound],
    'proxy' => ['{"status":404,"message":"No route"}', Outcome::Unavailable],
    ['{"errors":[{"status":"404","title":"Not Found"}]}', Outcome::Unavailable],
    ['{"errors":[{"status":"404"}]}', Outcome::Unavailable],
    ['{"errors":[{"status":"503","title":"The resource you are looking for doesn\'t exist."}]}', Outcome::Unavailable],
    ['{"errors":[{"status":"404","title":"The resource you are looking for doesn\'t exist."},{"status":"500"}]}', Outcome::Unavailable],
    ['{"errors":"404"}', Outcome::Unavailable],
    ['{}', Outcome::Unavailable],
    ['<html>404</html>', Outcome::Unavailable],
    ['', Outcome::Unavailable],
]);

it('flags an unreadable publisher scheme without losing independent publication links', function (array $publisher, bool $partial, ?string $expected) {
    $version = ['relatedIdentifierType' => 'DOI', 'relationType' => 'IsVersionOf', 'relatedIdentifier' => '10.1234/parent'];
    $book = ['relatedIdentifierType' => 'ISBN', 'relationType' => 'IsPartOf', 'relatedIdentifier' => '9780000000064'];
    $serial = ['relationType' => 'IsPublishedIn', 'relatedItemIdentifier' => [
        'relatedItemIdentifierType' => 'ISSN', 'relatedItemIdentifier' => '0000-0019',
    ]];
    $http = new FakeHttp(dataCiteRecord([
        'publisher' => $publisher + ['publisherIdentifier' => 'https://ror.org/000000195'],
        'relatedIdentifiers' => [$version, $book, $version],
        'relatedItems' => [$serial, $serial],
    ]));
    $result = (new DataCiteClient($http->transport()))->lookup(new Doi('10.1234/example'));
    expect($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->publisherRor?->value)->toBe($expected)
        ->and($result->value->versions)->toHaveCount(1)
        ->and($result->value->versions[0]->target->value)->toBe('10.1234/parent')
        ->and(array_column(array_column($result->value->containers, 'target'), 'value'))->toBe(['9780000000064', '00000019'])
        ->and($result->value->partial)->toBe($partial);
})->with([
    'number' => [['publisherIdentifierScheme' => 1], true, null],
    'boolean' => [['publisherIdentifierScheme' => false], true, null],
    'object' => [['publisherIdentifierScheme' => ['type' => 'ROR']], true, null],
    'blank' => [['publisherIdentifierScheme' => ' '], true, null],
    'lowercase ROR' => [['publisherIdentifierScheme' => 'ror'], true, null],
    'padded ROR' => [['publisherIdentifierScheme' => ' ROR'], true, null],
    'ROR URL as scheme' => [['publisherIdentifierScheme' => 'https://ror.org'], true, null],
    'ROR URL with slash' => [['publisherIdentifierScheme' => 'HTTP://ROR.ORG/'], true, null],
    'unrelated URL' => [['publisherIdentifierScheme' => 'https://example.org/ror.org'], false, null],
    'absent' => [[], true, null],
    'wrong URI type' => [['publisherIdentifierScheme' => 'ROR', 'schemeUri' => 1], true, null],
    'invalid ROR' => [['publisherIdentifierScheme' => 'ROR', 'publisherIdentifier' => '0000000000000028'], true, null],
    'another scheme' => [['publisherIdentifierScheme' => 'ISNI', 'publisherIdentifier' => '0000000000000028'], false, null],
    'ROR' => [['publisherIdentifierScheme' => 'ROR'], false, '000000195'],
]);

it('distinguishes a DataCite suffix slash from literal percent text in the DOI name', function (string $input, string $name, string $path) {
    $http = new FakeHttp(dataCiteRecord(['doi' => $name], ['id' => $name]));
    $result = (new DataCiteClient($http->transport()))->lookup(new Doi($input));
    expect($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->doi->value)->toBe($name)
        ->and((string) $http->requests[0]->getUri())->toBe('https://api.datacite.org/dois/10.1234/'.$path.'?publisher=true');
})->with([
    ['10.1234/a/b/c', '10.1234/a/b/c', 'a%2Fb%2Fc'],
    ['https://doi.org/10.1234/A%2Fb%2Fc', '10.1234/a/b/c', 'a%2Fb%2Fc'],
    ['10.1234/a%2Fb', '10.1234/a%2fb', 'a%252fb'],
    ['10.1234///example.invalid/?publisher=false#x', '10.1234///example.invalid/?publisher=false#x', '%2F%2Fexample.invalid%2F%3Fpublisher%3Dfalse%23x'],
]);

it('reports a DataCite transport failure without a provider response', function () {
    $http = new FakeHttp(new RuntimeException('PRIVATE'));
    $result = (new DataCiteClient($http->transport()))->lookup(new Doi('10.1234/example'));
    ServiceAssertions::assertTransportFailure($result, $http);
});

function lookupDataCiteRecord(array $fields): FindableRecord
{
    $http = new FakeHttp(dataCiteRecord($fields));

    return (new DataCiteClient($http->transport()))->lookup(new Doi('10.1234/example'))->value;
}

it('withholds a DataCite instant without the UTC mark', function (string $updated) {
    $record = lookupDataCiteRecord(['updated' => $updated]);
    expect($record->updated)->toBeNull()->and($record->partial)->toBeTrue();
})->with(['2024-02-29T22:15:31', '2024-02-29T22:15:31.123', '2024-02-29T22:15:31.123+01:00']);

// Each recognizable spelling of the ROR scheme is a lost link.
it('marks each misspelled ROR scheme', function (string $scheme) {
    $record = lookupDataCiteRecord(['publisher' => ['publisherIdentifier' => 'https://ror.org/000000195', 'publisherIdentifierScheme' => $scheme]]);
    expect($record->publisherRor)->toBeNull()->and($record->partial)->toBeTrue();
})->with(['ror', 'https://ror.org', 'https://ror.org/', 'http://ror.org', 'http://ror.org/']);

// Both spellings of the scheme address name ROR.
it('reads the publisher ROR with either spelling of the scheme address', function (string $uri) {
    $record = lookupDataCiteRecord(['publisher' => ['publisherIdentifier' => 'https://ror.org/000000195', 'publisherIdentifierScheme' => 'ROR', 'schemeUri' => $uri]]);
    expect($record->publisherRor?->value)->toBe('000000195')->and($record->partial)->toBeFalse();
})->with(['https://ror.org', 'https://ror.org/']);

it('distinguishes an unknown DOI relation count from a known zero', function () {
    $omitted = dataCiteRecord();
    unset($omitted['data']['attributes']['relatedIdentifiers']);
    $http = new FakeHttp($omitted, dataCiteRecord(['relatedIdentifiers' => null]), dataCiteRecord(['relatedIdentifiers' => '']), dataCiteRecord());
    $client = new DataCiteClient($http->transport());
    $doi = new Doi('10.1234/example');
    foreach (['omitted', 'null', 'wrong type'] as $case) {
        $record = $client->lookup($doi)->value;
        expect($record->otherDoiRelations)->toBeNull()->and($record->partial)->toBeTrue();
    }
    $empty = $client->lookup($doi)->value;
    expect($empty->otherDoiRelations)->toBe(0)->and($empty->partial)->toBeFalse();
});
