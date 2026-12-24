<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\FR\CodePostal;
use Stdnum\Online\GeoFrance\GeoFranceClient;
use Stdnum\Online\Outcome;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\Tests\Online\ServiceAssertions;

// Synthetic commune rows following DINUM API Géo's GET /communes and Commune schema.
it('resolves all distinct French communes with the exact five-digit postal key', function () {
    $one = ['code' => '01002', 'nom' => 'Example-sur-Mer', 'codesPostaux' => ['01234', '01235'], 'other' => 'OMITTED'];
    $two = ['code' => '01003', 'nom' => 'Example-les-Bains', 'codesPostaux' => ['05432', '01234']];
    $http = new FakeHttp([$one, $two, $one]);
    $client = new GeoFranceClient($http->transport());
    expect($http->requests)->toBe([]);
    $result = $client->communes(new CodePostal('01234'));
    ServiceAssertions::assertRedacted($result->value, '01234', 'Example-les-Bains');

    expect($http->requests)->toHaveCount(1)
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and((string) $http->requests[0]->getUri())->toBe('https://geo.api.gouv.fr/communes?codePostal=01234&fields=code%2Cnom%2CcodesPostaux')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($result->outcome)->toBe(Outcome::Found)
        ->and($result->source)->toContain('DINUM', 'INSEE', 'La Poste')
        ->and($result->value->postalCode->compact())->toBe('01234')
        ->and($result->value->partial)->toBeFalse()
        ->and(array_column($result->value->communes, 'code'))->toBe(['01002', '01003'])
        ->and(array_column($result->value->communes, 'name'))->toBe(['Example-sur-Mer', 'Example-les-Bains'])
        ->and(serialize($result))->not->toContain('OMITTED');
});

it('flags partial commune results without attributing another postcode or inventing a name', function () {
    $http = new FakeHttp([
        ['code' => '2A999', 'codesPostaux' => ['20999']],
        ['code' => '2B123', 'nom' => 'Other', 'codesPostaux' => ['20998']],
        ['nom' => 'Missing code', 'codesPostaux' => ['20999']],
        ['code' => '2B127', 'nom' => 'Missing echo'],
    ]);
    $result = (new GeoFranceClient($http->transport()))->communes(new CodePostal('20999'));

    expect($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->partial)->toBeTrue()
        ->and($result->value->communes)->toHaveCount(1)
        ->and($result->value->communes[0]->code)->toBe('2A999')
        ->and($result->value->communes[0]->name)->toBeNull();
});

it('requires a JSON list and preserves distinct French municipal outcomes', function ($reply, string $expected) {
    $http = new FakeHttp($reply);
    $result = (new GeoFranceClient($http->transport()))->communes(new CodePostal('01234'));

    expect($result->outcome->name)->toBe($expected)->and($result->value)->toBeNull()
        ->and($http->requests)->toHaveCount(1);
})->with([
    [[], 'NotFound'],
    ['{}', 'Malformed'],
    ['{', 'Malformed'],
    [[['code' => '01002', 'codesPostaux' => [1234]]], 'Malformed'],
    [[['code' => '01002', 'codesPostaux' => ['12345']]], 'Malformed'],
    [[['code' => '01002', 'codesPostaux' => '01234']], 'Malformed'],
    [[['code' => 1002, 'codesPostaux' => ['01234']]], 'Malformed'],
    [[['code' => '01002', 'nom' => 'A', 'codesPostaux' => ['01234']], ['code' => '01002', 'nom' => 'B', 'codesPostaux' => ['01234']]], 'Ambiguous'],
    [new Response(404), 'Unavailable'],
    [new Response(429), 'Throttled'],
    [str_repeat('x', 262145), 'TooLarge'],
]);

it('retains a later commune when the first row is unusable', function () {
    $row = ['code' => '01002', 'codesPostaux' => ['01234']];
    $http = new FakeHttp([null, $row], [$row], [['nom' => str_repeat('a', 801)] + $row], [[$row]]);
    $client = new GeoFranceClient($http->transport());
    $postcode = new CodePostal('01234');
    for ($i = 0; $i < 3; ++$i) {
        $result = $client->communes($postcode);
        expect($result->outcome)->toBe(Outcome::Found)
            ->and($result->value->partial)->toBeTrue()
            ->and(array_is_list($result->value->communes))->toBeTrue()
            ->and($result->value->communes[0]->name)->toBeNull();
    }
    expect($client->communes($postcode)->outcome)->toBe(Outcome::Malformed);
});

it('accepts a commune response exactly at its byte limits', function () {
    $name = str_repeat('a', 800);
    $row = ['code' => '01002', 'codesPostaux' => ['01234'], 'nom' => $name];
    $http = new FakeHttp(str_pad(json_encode([$row], JSON_THROW_ON_ERROR), 262144));
    $result = (new GeoFranceClient($http->transport()))->communes(new CodePostal('01234'));
    expect($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->partial)->toBeFalse()
        ->and($result->value->communes[0]->name)->toBe($name);
});

it('reports an API Géo transport failure without a provider response', function () {
    $http = new FakeHttp(new RuntimeException('PRIVATE'));
    $result = (new GeoFranceClient($http->transport()))->communes(new CodePostal('01234'));
    ServiceAssertions::assertTransportFailure($result, $http);
});

it('drops a commune whose code is too short', function () {
    $http = new FakeHttp([['code' => '1002', 'nom' => 'EXAMPLE', 'codesPostaux' => ['01234']]]);
    expect((new GeoFranceClient($http->transport()))->communes(new CodePostal('01234'))->outcome)->toBe(Outcome::Malformed);
});

// A repeated row without a name does not contradict the named one.
it('keeps the known name of a commune when a repeated row has none', function () {
    $row = ['code' => '01002', 'nom' => 'EXAMPLE', 'codesPostaux' => ['01234']];
    $http = new FakeHttp([$row, ['nom' => null] + $row]);
    $communes = (new GeoFranceClient($http->transport()))->communes(new CodePostal('01234'))->value;
    expect($communes->communes[0]->name)->toBe('EXAMPLE')->and($communes->partial)->toBeTrue();
});
