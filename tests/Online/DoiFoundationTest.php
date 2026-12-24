<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\Global\Doi;
use Stdnum\Online\DoiFoundation\DoiFoundationClient;
use Stdnum\Online\Outcome;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\Tests\Online\ServiceAssertions;

// Synthetic list based on DOI Handbook, September 2025, §6.6.
it('reads only the agency from an exact single DOI Foundation result', function (): void {
    $http = new FakeHttp([['DOI' => '10.1234/EXAMPLE/?#%2F', 'RA' => 'EIDR', 'extra' => 'OMIT']]);
    $client = new DoiFoundationClient($http->transport());
    expect($http->requests)->toBe([]);
    $doi = new Doi('10.1234/example/?#%2f');
    $result = $client->agency($doi);
    ServiceAssertions::assertRedacted($result->value, '10.1234/example');
    expect($http->requests)->toHaveCount(1)
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and((string) $http->requests[0]->getUri())->toBe('https://doi.org/doiRA/10.1234/example%2F%3F%23%252f')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($http->requests[0]->getHeader('User-Agent'))->toBe(['php-stdnum'])
        ->and($result->source)->toContain('DOI Foundation')
        ->and($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->doi)->toBe($doi)
        ->and($result->value->name)->toBe('EIDR')
        ->and(serialize($result))->not->toContain('OMIT');
});

it('does not turn a diagnostic or inconsistent agency response into a DOI verdict', function (): void {
    $row = ['DOI' => '10.1234/example', 'RA' => 'DataCite'];
    $http = new FakeHttp(
        [],
        $row,
        [$row, $row],
        [['DOI' => '10.1234/other'] + $row],
        [['DOI' => '10.1234/example']],
        [['RA' => 'Unknown'] + $row],
        [['status' => 'Unknown'] + $row],
        [['DOI' => '10.1234/example', 'status' => 'Unknown']],
        [['DOI' => '10.1234/example', 'status' => 'DOI does not exist']],
        [['DOI' => '10.1234/example', 'status' => 'Invalid DOI']],
        [['DOI' => '10.1234/other', 'status' => 'DOI does not exist']],
        new Response(404),
        new Response(302, ['Location' => 'https://other.invalid']),
        str_repeat(' ', 4097),
    );
    $client = new DoiFoundationClient($http->transport());
    $doi = new Doi('10.1234/example');
    $outcomes = [
        Outcome::Malformed, Outcome::Malformed, Outcome::Ambiguous, Outcome::Malformed,
        Outcome::Malformed, Outcome::Malformed, Outcome::Malformed, Outcome::Unknown,
        Outcome::NotFound, Outcome::ServiceError, Outcome::Malformed, Outcome::Unavailable,
        Outcome::Redirect, Outcome::TooLarge,
    ];
    foreach ($outcomes as $outcome) {
        $result = $client->agency($doi);
        expect($result->outcome)->toBe($outcome)->and($result->value)->toBeNull();
    }
    expect($http->requests)->toHaveCount(count($outcomes));
});

// DOI Handbook, section 4.7. A comma separates several names unless it is percent-encoded.
it('sends a DOI containing a comma as one encoded name and refuses path dot segments', function (): void {
    $http = new FakeHttp([['DOI' => '10.1234/a,b', 'RA' => 'EIDR']], [['DOI' => '10.1234/a', 'RA' => 'EIDR'], ['DOI' => 'b', 'RA' => 'EIDR']]);
    $client = new DoiFoundationClient($http->transport());
    $doi = new Doi('10.1234/a,b');
    expect($client->agency(new Doi('10.1234/../b'))->outcome)->toBe(Outcome::OutOfScope)
        ->and($http->requests)->toBe([])
        ->and($client->agency($doi)->value->name)->toBe('EIDR')
        ->and((string) $http->requests[0]->getUri())->toBe('https://doi.org/doiRA/10.1234/a%2Cb')
        ->and($client->agency($doi)->outcome)->toBe(Outcome::Ambiguous);
});

it('rejects links and diagnostic text in place of a registration agency label', function (): void {
    $http = new FakeHttp(
        [['DOI' => '10.1234/example', 'RA' => 'https://other.invalid/OMIT']],
        [['DOI' => '10.1234/example', 'RA' => 'UNKNOWN']],
    );
    $client = new DoiFoundationClient($http->transport());
    $doi = new Doi('10.1234/example');
    expect($client->agency($doi)->outcome)->toBe(Outcome::Malformed)
        ->and($client->agency($doi)->outcome)->toBe(Outcome::Malformed);
});

it('separates agency labels from service errors even at the exact body limit', function () {
    $doi = new Doi('10.1234/example');
    $label = str_repeat('X', 80);
    $row = ['DOI' => $doi->value, 'RA' => $label];
    $http = new FakeHttp(
        str_pad(json_encode([$row], JSON_THROW_ON_ERROR), 4096),
        [['RA' => $label.'X'] + $row],
        [['RA' => 'Invalid DOI'] + $row],
        [['RA' => 'DOI DOES NOT EXIST'] + $row],
        [['DOI' => 'bad'] + $row],
    );
    $client = new DoiFoundationClient($http->transport());
    $result = $client->agency($doi);
    expect($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->name)->toBe($label)
        ->and($http->requests[0]->getHeaderLine('User-Agent'))->toBe('php-stdnum');
    for ($i = 0; $i < 4; ++$i) {
        expect($client->agency($doi)->outcome)->toBe(Outcome::Malformed);
    }
});

it('decodes an input URI once and encodes the whole suffix for the DOI Foundation', function () {
    $http = new FakeHttp([['DOI' => '10.1234/a/b/c', 'RA' => 'Crossref']]);
    $client = new DoiFoundationClient($http->transport());
    expect($client->agency(new Doi('https://doi.org/10.1234/a%2F.%2Fb'))->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->agency(new Doi('https://doi.org/10.1234/A%2Fb%2Fc'))->value->name)->toBe('Crossref')
        ->and($http->requests)->toHaveCount(1)
        ->and((string) $http->requests[0]->getUri())->toBe('https://doi.org/doiRA/10.1234/a%2Fb%2Fc');
});

it('reports a DOI Foundation transport failure without a provider response', function () {
    $http = new FakeHttp(new RuntimeException('PRIVATE'));
    $result = (new DoiFoundationClient($http->transport()))->agency(new Doi('10.1234/example'));
    ServiceAssertions::assertTransportFailure($result, $http);
});
