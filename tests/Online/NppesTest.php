<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\Online\Nppes\NppesClient;
use Stdnum\Online\Outcome;
use Stdnum\Online\VerificationVerdict;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\Tests\Online\ServiceAssertions;
use Stdnum\US\Npi;

// Synthetic NPPES Read API 2.1 replies.
it('confirms only an exact NPI-2 listing without exposing personnel or inferring deactivation', function () {
    $row = ['number' => '1232131239','enumeration_type' => 'NPI-2','basic' => ['authorized_official_last_name' => 'PRIVATE']];
    $http = new FakeHttp(
        ['result_count' => 1,'results' => [$row]],
        ['result_count' => 1,'results' => [['enumeration_type' => 'NPI-1'] + $row]],
        ['result_count' => 1,'results' => [['number' => '0000000000'] + $row]],
        ['result_count' => 0,'results' => []],
        ['result_count' => 2,'results' => [$row,$row]],
        ['Errors' => [['description' => 'PRIVATE']]],
        new Response(404),
    );
    $client = new NppesClient($http->transport());
    $id = new Npi('1232131239');
    expect($client->verifyOrganization($id, false)->reason)->toBe(Outcome::OutOfScope)->and($http->requests)->toBe([]);
    $call = fn () => $client->verifyOrganization($id, true);
    $r = $call();
    expect((string) $http->requests[0]->getUri())->toBe('https://npiregistry.cms.hhs.gov/api/?version=2.1&number=1232131239&enumeration_type=NPI-2')
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeaderLine('Accept-Encoding'))->toBe('identity')
        ->and($http->requests[0]->getHeaderLine('Accept'))->toBe('application/json')
        ->and($r->verdict)->toBe(VerificationVerdict::Positive)
        ->and(serialize($r))->not->toContain('1232131239')
        ->and(json_encode($r))->not->toContain('PRIVATE');
    foreach (['OutOfScope','Malformed','NotFound','Ambiguous','ServiceError','Unavailable'] as $outcome) {
        $response = $call();
        expect($response->verdict)->toBe($outcome === 'NotFound' ? VerificationVerdict::Negative : VerificationVerdict::Undetermined)
            ->and($response->reason?->name)->toBe($outcome === 'NotFound' ? null : $outcome);
    }
});

it('treats an empty error list as no error and an unreadable one as a failure', function (mixed $errors, Outcome $expected) {
    $row = ['number' => '1232131239', 'enumeration_type' => 'NPI-2'];
    $http = new FakeHttp(['Errors' => $errors, 'result_count' => 1, 'results' => [$row]]);
    $result = (new NppesClient($http->transport()))->verifyOrganization(new Npi('1232131239'), true);
    expect($result->verdict)->toBe($expected === Outcome::Found ? VerificationVerdict::Positive : VerificationVerdict::Undetermined)
        ->and($result->reason)->toBe($expected === Outcome::Found ? null : $expected);
})->with([
    [[], Outcome::Found], [null, Outcome::Found],
    [[['description' => 'PRIVATE']], Outcome::ServiceError], ['', Outcome::ServiceError], [false, Outcome::ServiceError],
]);

it('reports an NPPES transport failure without a provider response', function () {
    $http = new FakeHttp(new RuntimeException('PRIVATE'));
    $result = (new NppesClient($http->transport()))->verifyOrganization(new Npi('1232131239'), true);
    ServiceAssertions::assertTransportFailure($result, $http);
});

it('requires both the NPPES total and the result list', function (array $fields) {
    $http = new FakeHttp($fields);
    $result = (new NppesClient($http->transport()))->verifyOrganization(new Npi('1232131239'), true);
    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($result->reason)->toBe(Outcome::Malformed);
})->with([
    'missing total' => [['results' => []]],
    'missing list' => [['result_count' => 0]],
    'null total' => [['result_count' => null, 'results' => []]],
    'null list' => [['result_count' => 0, 'results' => null]],
]);

it('never confirms an NPI whose row has no documented type', function (array $type) {
    $http = new FakeHttp(['result_count' => 1, 'results' => [['number' => '1232131239'] + $type]]);
    $result = (new NppesClient($http->transport()))->verifyOrganization(new Npi('1232131239'), true);
    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)->and($result->reason)->toBe(Outcome::Malformed);
})->with(['missing' => [[]], 'null' => [['enumeration_type' => null]], 'unknown' => [['enumeration_type' => 'NPI-3']], 'numeric' => [['enumeration_type' => 2]]]);

// The directory documents the number as text.
it('refuses a numeric NPI echo', function () {
    $http = new FakeHttp(['result_count' => 1, 'results' => [['number' => 1232131239, 'enumeration_type' => 'NPI-2']]]);
    expect((new NppesClient($http->transport()))->verifyOrganization(new Npi('1232131239'), true)->reason)->toBe(Outcome::Malformed);
});

it('exposes an explicit organization verification', function () {
    expect(method_exists(NppesClient::class, 'verifyOrganization'))->toBeTrue();
});
