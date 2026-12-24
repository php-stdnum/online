<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\FR\CodePostal;
use Stdnum\FR\Siren;
use Stdnum\FR\Siret;
use Stdnum\Online\France\RechercheClient;
use Stdnum\Online\Outcome;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\Tests\Online\ServiceAssertions;

// Synthetic Luhn completions of 12345678 and 00235791. Numeric VAT keys
// use (100 * siren + 12) % 97. The wire shape follows DINUM /search.
function frenchOrganization(array $fields = []): array
{
    return ['total_results' => 1, 'results' => [$fields + [
        'siren' => '123456782',
        'etat_administratif' => 'A',
        'statut_diffusion' => 'O',
        'nature_juridique' => '5510',
        'date_mise_a_jour' => '2026-01-02T03:04:05',
        'date_mise_a_jour_insee' => '2025-11-13T21:04:09',
        'opposition_diffusion_commerciale' => false,
        'nombre_etablissements' => 18,
        'matching_etablissements' => [],
        'siege' => ['siret' => '12345678200028'],
        'tva' => ['FR11123456782'],
        'dirigeants' => [['nom' => 'discarded']],
    ]]];
}

it('keeps the recorded French headquarters when SIREN has no matching establishments', function (): void {
    $http = new FakeHttp(frenchOrganization(['etat_administratif' => 'C']));
    $result = (new RechercheClient($http->transport()))->entity(new Siren('123456782'), institutional: true);
    ServiceAssertions::assertRedacted($result->value, '123456782', '2025-11-13');

    expect($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->siren->value)->toBe('123456782')
        ->and($result->value->headquarters->value)->toBe('12345678200028')
        ->and($result->value->active)->toBeFalse()
        ->and($result->value->unitUpdatedAt)->toBe('2025-11-13T21:04:09')
        ->and($result->value->establishment)->toBeNull()
        ->and($result->value->vatNumbers)->toBeNull()
        ->and($result->value->partial)->toBeFalse()
        ->and(serialize($result))->not->toContain('discarded')
        ->and($http->requests)->toHaveCount(1)
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeaderLine('User-Agent'))->toBe('php-stdnum (institutional SIREN/SIRET lookup)')
        ->and((string) $http->requests[0]->getUri())->toBe('https://recherche-entreprises.api.gouv.fr/search?q=123456782&minimal=true&include=siege,matching_etablissements')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity']);
});

it('requires a registry match before linking an establishment to its legal unit', function (): void {
    $row = ['siret' => '12345678200010', 'etat_administratif' => 'F'];
    $http = new FakeHttp(
        frenchOrganization(['matching_etablissements' => [$row]]),
        frenchOrganization(['matching_etablissements' => [['siret' => '12345678200028']]]),
        frenchOrganization(['matching_etablissements' => [$row, $row]]),
        frenchOrganization(['matching_etablissements' => [$row], 'siren' => '002357911']),
        frenchOrganization(),
        frenchOrganization(['matching_etablissements' => null]),
    );
    $client = new RechercheClient($http->transport());
    $siret = new Siret('12345678200010');
    $result = $client->establishment($siret, institutional: true);
    expect($result->value->siren->value)->toBe('123456782')
        ->and($result->value->establishment->value)->toBe('12345678200010')
        ->and($result->value->active)->toBeTrue()
        ->and($result->value->establishmentActive)->toBeFalse()
        ->and($result->value->headquarters)->toBeNull()
        ->and($http->requests[0]->getUri()->getQuery())->toBe('q=12345678200010&minimal=true&include=siege,matching_etablissements')
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($http->requests[0]->getHeader('User-Agent'))->toBe(['php-stdnum (institutional SIREN/SIRET lookup)']);

    // An empty list beside a matched unit leaves the requested SIRET unsettled.
    foreach ([Outcome::Malformed, Outcome::Ambiguous, Outcome::Malformed, Outcome::Unknown, Outcome::Malformed] as $expected) {
        expect($client->establishment($siret, true)->outcome)->toBe($expected);
    }
    expect($http->requests)->toHaveCount(6);
});

it('preserves multiple DGFiP targets, differentiating missing, empty and partially invalid lists', function (): void {
    $omitted = frenchOrganization();
    unset($omitted['results'][0]['tva']);
    $http = new FakeHttp(
        frenchOrganization(['tva' => ['FR11123456782', 'FR11123456782', 'FRA1123456782', 'FR20002357911', 'FR12123456782', 0]]),
        frenchOrganization(['tva' => []]),
        frenchOrganization(['tva' => null]),
        frenchOrganization(['tva' => ['FR11123456782']]),
        array_replace_recursive(frenchOrganization(), ['results' => [['tva' => 'FR11123456782']]]),
        $omitted,
    );
    $client = new RechercheClient($http->transport());
    $siren = new Siren('123456782');
    $result = $client->vatNumbers($siren, institutional: true);
    expect($result->source)->toContain('DGFiP')
        ->and(array_column($result->value->vatNumbers, 'value'))->toBe(['11123456782', 'A1123456782'])
        ->and($result->value->partial)->toBeTrue()
        ->and($result->value->headquarters)->toBeNull()
        ->and($http->requests[0]->getUri()->getQuery())->toBe('q=123456782&minimal=true&include=tva')
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($http->requests[0]->getHeader('User-Agent'))->toBe(['php-stdnum (institutional SIREN/SIRET lookup)'])
        ->and($result->value->unitUpdatedAt)->toBe('2025-11-13T21:04:09');
    // The service sends null when it holds no list. An omitted or mistyped list is a gap in the reply.
    foreach ([[[], false], [[], false], [['11123456782'], false], [null, true], [null, true]] as [$expected, $partial]) {
        $unit = $client->vatNumbers($siren, true)->value;
        expect($unit->vatNumbers === null ? null : array_column($unit->vatNumbers, 'value'))->toBe($expected)
            ->and($unit->partial)->toBe($partial);
    }
    expect($http->requests)->toHaveCount(6);
});

it('keeps a French unit even when optional fields are contradictory', function (): void {
    $http = new FakeHttp(frenchOrganization([
        'siege' => ['siret' => '00235791100011'],
        'etat_administratif' => 'F',
        'date_mise_a_jour_insee' => '2025-02-29T21:04:09',
    ]));
    $result = (new RechercheClient($http->transport()))->entity(new Siren('123456782'), true);
    expect($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->headquarters)->toBeNull()
        ->and($result->value->active)->toBeNull()
        ->and($result->value->unitUpdatedAt)->toBeNull()
        ->and($result->value->partial)->toBeTrue();
});

it('rejects uncertain French inputs locally and respects returned dissemination limits', function (): void {
    $http = new FakeHttp(
        frenchOrganization(['statut_diffusion' => 'P']),
        frenchOrganization(['nature_juridique' => '1000']),
        frenchOrganization(['statut_diffusion' => null]),
        frenchOrganization(['statut_diffusion' => 'X']),
    );
    $client = new RechercheClient($http->transport());
    $siren = new Siren('123456782');
    expect($client->entity($siren, false)->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->vatNumbers($siren, false)->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->establishment(new Siret('12345678200010'), false)->outcome)->toBe(Outcome::OutOfScope)
        ->and($http->requests)->toBeEmpty()
        ->and($client->entity($siren, true)->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->vatNumbers($siren, true)->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->entity($siren, true)->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->entity($siren, true)->outcome)->toBe(Outcome::Malformed);
});

// INSEE legal categories, September 2022: every code under level I "1" is a sole trader, and
// 2110, 2210 and 2310 are groups "entre personnes physiques". DINUM sends null for a code it does not know.
it('withholds French data for restricted or malformed units on every access path', function (array $fields, Outcome $expected) {
    $secret = '12345678200028';
    $site = ['siret' => $secret, 'etat_administratif' => 'A', 'est_siege' => true, 'code_postal' => '01234'];
    $row = frenchOrganization($fields + ['matching_etablissements' => [$site], 'siren_conserve' => '002357911']);
    foreach (array_keys($fields, 'OMITTED', true) as $name) {
        unset($row['results'][0][$name]);
    }
    $http = new FakeHttp($row, $row, $row);
    $client = new RechercheClient($http->transport());
    $siren = new Siren('123456782');
    foreach ([$client->entity($siren, true), $client->establishment(new Siret($secret), true), $client->vatNumbers($siren, true)] as $result) {
        expect($result->outcome)->toBe($expected)
            ->and($result->value)->toBeNull();
        foreach ([$secret, '01234', '11123456782', '002357911', '2025-11-13'] as $witness) {
            expect(serialize($result))->not->toContain($witness)
                ->and(json_encode($result, JSON_THROW_ON_ERROR))->not->toContain($witness);
        }
    }
    expect($http->requests)->toHaveCount(3);
})->with([
    [['statut_diffusion' => 'N'], Outcome::OutOfScope],
    [['statut_diffusion' => 'P'], Outcome::OutOfScope],
    [['statut_diffusion' => 'OMITTED'], Outcome::OutOfScope],
    [['statut_diffusion' => true], Outcome::Malformed],
    [['nature_juridique' => '1000'], Outcome::OutOfScope],
    [['nature_juridique' => '1500'], Outcome::OutOfScope],
    [['nature_juridique' => '2110'], Outcome::OutOfScope],
    [['nature_juridique' => '2210'], Outcome::OutOfScope],
    [['nature_juridique' => '2310'], Outcome::OutOfScope],
    [['nature_juridique' => null], Outcome::OutOfScope],
    [['nature_juridique' => 'OMITTED'], Outcome::OutOfScope],
    [['nature_juridique' => 5510], Outcome::Malformed],
    [['nature_juridique' => ''], Outcome::Malformed],
    [['nature_juridique' => '551'], Outcome::Malformed],
    [['nature_juridique' => '55100'], Outcome::Malformed],
    [['nature_juridique' => "5510\n"], Outcome::Malformed],
]);

it('retains French data for other well-shaped legal categories', function (string $category) {
    $http = new FakeHttp(frenchOrganization(['nature_juridique' => $category]));
    $unit = (new RechercheClient($http->transport()))->entity(new Siren('123456782'), true)->value;
    expect($unit->headquarters->value)->toBe('12345678200028')->and($unit->partial)->toBeFalse();
})->with(['0000', '2120', '2220', '3120', '5710', '7210', '9220']);

it('accepts a synthetic unlisted category for an open unit while respecting site visibility', function (string $visibility, ?string $postcode) {
    $site = ['siret' => '12345678200028', 'statut_diffusion_etablissement' => $visibility,
        'est_siege' => true, 'code_postal' => '01234', 'commune' => '01235',
        'code_pays_etranger' => null, 'etat_administratif' => 'A'];
    $row = frenchOrganization(['statut_diffusion' => 'O', 'nature_juridique' => '9999', 'siege' => $site, 'matching_etablissements' => [$site]]);
    $http = new FakeHttp($row, $row, $row);
    $client = new RechercheClient($http->transport());
    $siren = new Siren('123456782');
    $entity = $client->entity($siren, true);
    $siteResult = $client->establishment(new Siret('12345678200028'), true);
    $tax = $client->vatNumbers($siren, true);
    expect($entity->value->headquarters->value)->toBe('12345678200028')
        ->and($siteResult->value->headquartersPostalCode?->value)->toBe($postcode)
        ->and($tax->value->vatNumbers[0]->value)->toBe('11123456782');
    foreach ([$entity, $siteResult, $tax] as $result) {
        expect($result->outcome)->toBe(Outcome::Found)->and($result->value->partial)->toBeFalse();
        $diagnostics = json_encode($result, JSON_THROW_ON_ERROR).print_r($result, true);
        foreach (['123456782', '01234', '11123456782', '2025-11-13', 'discarded'] as $witness) {
            expect($diagnostics)->not->toContain($witness);
        }
    }
})->with([['O', '01234'], ['N', null], ['P', null]]);

// OpenAPI: date_mise_a_jour_insee is nullable and opposition_diffusion_commerciale is null outside the RNE.
it('reads the INSEE date and the prospecting objection without turning a gap into permission', function (array $fields, ?string $updated, ?bool $opposed, bool $partial) {
    $row = frenchOrganization($fields);
    foreach (array_keys($fields, 'OMITTED', true) as $name) {
        unset($row['results'][0][$name]);
    }
    $unit = (new RechercheClient((new FakeHttp($row))->transport()))->entity(new Siren('123456782'), true)->value;
    expect($unit->unitUpdatedAt)->toBe($updated)->and($unit->prospectingOpposed)->toBe($opposed)->and($unit->partial)->toBe($partial);
})->with([
    [[], '2025-11-13T21:04:09', false, false],
    [['opposition_diffusion_commerciale' => true], '2025-11-13T21:04:09', true, false],
    [['opposition_diffusion_commerciale' => null], '2025-11-13T21:04:09', null, false],
    [['opposition_diffusion_commerciale' => 'OMITTED'], '2025-11-13T21:04:09', null, false],
    [['opposition_diffusion_commerciale' => 'non'], '2025-11-13T21:04:09', null, true],
    [['date_mise_a_jour_insee' => null], null, false, false],
    [['date_mise_a_jour_insee' => 'OMITTED'], null, false, true],
    [['date_mise_a_jour_insee' => '2025-11-13'], null, false, true],
]);

it('distinguishes empty French search, HTTP failure, wrong key and duplicate units', function (): void {
    $row = frenchOrganization()['results'][0];
    $http = new FakeHttp(
        ['total_results' => 0, 'results' => []],
        new Response(404),
        frenchOrganization(['siren' => '002357911']),
        ['total_results' => 2, 'results' => [$row, $row]],
        new Response(429, ['Retry-After' => '42']),
    );
    $client = new RechercheClient($http->transport());
    $siren = new Siren('123456782');
    foreach ([Outcome::NotFound, Outcome::Unavailable, Outcome::Malformed, Outcome::Ambiguous] as $expected) {
        expect($client->entity($siren, true)->outcome)->toBe($expected);
    }
    $limited = $client->entity($siren, true);
    expect($limited->outcome)->toBe(Outcome::Throttled)
        ->and($limited->retryAfterSeconds)->toBe(42)
        ->and($http->requests)->toHaveCount(5);
});

// DINUM /search, result.siren_conserve (INSEE, fichier des SIREN doublons).
it('retains the original SIREN and reports a distinct reference SIREN only for the entity request', function () {
    $row = frenchOrganization(['siren_conserve' => '002357911']);
    $http = new FakeHttp(
        $row,
        $row,
        frenchOrganization(),
        frenchOrganization(['siren_conserve' => '123456782']),
        frenchOrganization(['siren_conserve' => '002357910']),
        frenchOrganization(['siren_conserve' => 2357911]),
    );
    $client = new RechercheClient($http->transport());
    $key = new Siren('123456782');
    $entity = $client->entity($key, true)->value;
    expect($entity->retainedSiren->value ?? null)->toBe('002357911')
        ->and($entity->siren->value)->toBe('123456782')
        ->and($entity->partial)->toBeFalse()
        ->and($http->requests)->toHaveCount(1)
        ->and($client->vatNumbers($key, true)->value->retainedSiren)->toBeNull()
        ->and($client->entity($key, true)->value->retainedSiren)->toBeNull();
    foreach (range(1, 3) as $i) {
        $invalid = $client->entity($key, true)->value;
        expect($invalid->retainedSiren)->toBeNull()->and($invalid->partial)->toBeTrue();
    }
});

// DINUM /search, etablissement and siege. Both dissemination flags apply to a location.
it('projects a French headquarters postcode only for the exact public domestic establishment', function () {
    $office = ['siret' => '12345678200028', 'statut_diffusion_etablissement' => 'O',
        'est_siege' => true, 'code_postal' => '01234', 'commune' => '01235',
        'code_pays_etranger' => null, 'etat_administratif' => 'A', 'adresse' => 'OMIT'];
    $row = fn ($site = [], $hq = []) => frenchOrganization(['siege' => $hq + $office, 'matching_etablissements' => [$site + $office]]);
    $http = new FakeHttp(
        $row(),
        $row(['est_siege' => false]),
        $row(['statut_diffusion_etablissement' => 'P']),
        $row([], ['statut_diffusion_etablissement' => 'P']),
        $row([], ['code_pays_etranger' => '99123']),
        $row([], ['libelle_pays_etranger' => 'OMIT']),
        $row([], ['libelle_commune_etranger' => 'OMIT']),
        $row(['commune' => '01236']),
        $row([], ['siret' => '12345678200010']),
        $row(['code_postal' => '01236']),
        $row(['code_postal' => 1234]),
        $row([], ['statut_diffusion_etablissement' => null]),
        $row(['code_postal' => '0123X'], ['code_postal' => '0123X']),
        $row(['est_siege' => null]),
        $row(['est_siege' => 'true']),
        $row(),
    );
    $client = new RechercheClient($http->transport());
    $read = fn () => $client->establishment(new Siret('12345678200028'), true)->value;
    $unit = $read();
    expect($unit->headquartersPostalCode->value ?? null)->toBe('01234')
        ->and($unit->headquartersPostalCode)->toBeInstanceOf(CodePostal::class)
        ->and(serialize($unit))->not->toMatch('/OMIT|01235/')
        ->and($unit->partial)->toBeFalse();
    foreach ([false, false, false, false, false, false, true, true, true, true, true, true, true, true] as $partial) {
        $other = $read();
        expect($other->headquartersPostalCode)->toBeNull()->and($other->partial)->toBe($partial);
    }
    expect($client->entity(new Siren('123456782'), true)->value->headquartersPostalCode)->toBeNull()
        ->and($http->requests)->toHaveCount(16);
});

it('keeps an unknown French state apart from an open or closed one', function (mixed $state) {
    $site = ['siret' => '12345678200028', 'etat_administratif' => $state, 'est_siege' => false];
    $http = new FakeHttp(frenchOrganization(['etat_administratif' => $state]), frenchOrganization(['matching_etablissements' => [$site]]));
    $client = new RechercheClient($http->transport());
    $unit = $client->entity(new Siren('123456782'), true)->value;
    $establishment = $client->establishment(new Siret('12345678200028'), true)->value;
    expect($unit->active)->toBeNull()->and($unit->partial)->toBeTrue()
        ->and($establishment->active)->toBeTrue()
        ->and($establishment->establishmentActive)->toBeNull()->and($establishment->partial)->toBeTrue();
})->with([null, 'X', 'a', true]);

it('rejects a French search result that reports fewer matches than the supplied rows', function (int $total) {
    $reply = frenchOrganization();
    $reply['total_results'] = $total;
    $reply['results'][] = $reply['results'][0];
    $http = new FakeHttp($reply);
    $answer = (new RechercheClient($http->transport()))->entity(new Siren('123456782'), true);
    expect($answer->outcome)->toBe(Outcome::Malformed)->and($answer->value)->toBeNull();
})->with([0, 1]);

it('withholds a conflicting status for the same French establishment', function (string $match, string $seat, ?bool $expected) {
    $site = ['siret' => '12345678200028', 'est_siege' => true];
    $http = new FakeHttp(frenchOrganization([
        'matching_etablissements' => [['etat_administratif' => $match] + $site],
        'siege' => ['etat_administratif' => $seat] + $site,
    ]));
    $result = (new RechercheClient($http->transport()))->establishment(new Siret('12345678200028'), true);
    expect($result->outcome)->toBe(Outcome::Found)
        ->and($result->value->active)->toBeTrue()
        ->and($result->value->establishmentActive)->toBe($expected)
        ->and($result->value->partial)->toBe($expected === null);
})->with([
    ['F', 'A', null],
    ['A', 'F', null],
    ['A', 'A', true],
    ['F', 'F', false],
]);

it('reports a Recherche transport failure without a provider response', function () {
    $http = new FakeHttp(new RuntimeException('PRIVATE'));
    $result = (new RechercheClient($http->transport()))->entity(new Siren('123456782'), true);
    ServiceAssertions::assertTransportFailure($result, $http);
});

it('requires both the Recherche total and the result list', function (array $fields) {
    $http = new FakeHttp($fields);
    $result = (new RechercheClient($http->transport()))->entity(new Siren('123456782'), true);
    expect($result->outcome)->toBe(Outcome::Malformed)->and($result->value)->toBeNull();
})->with([
    'missing total' => [['results' => []]],
    'missing list' => [['total_results' => 0]],
    'null total' => [['total_results' => null, 'results' => []]],
    'null list' => [['total_results' => 0, 'results' => null]],
]);

it('withholds a French VAT number without its country prefix', function () {
    $http = new FakeHttp(['total_results' => 1, 'results' => [[
        'siren' => '123456782', 'etat_administratif' => 'A', 'statut_diffusion' => 'O', 'nature_juridique' => '5510', 'date_mise_a_jour_insee' => '2025-11-13T21:04:09', 'tva' => ['11123456782'],
    ]]]);
    $unit = (new RechercheClient($http->transport()))->vatNumbers(new Siren('123456782'), true)->value;
    expect($unit->vatNumbers)->toBe([])->and($unit->partial)->toBeTrue();
});

it('withholds the postcode when only one copy of the site is the headquarters', function () {
    $site = ['siret' => '12345678200028', 'statut_diffusion_etablissement' => 'O', 'est_siege' => true, 'code_postal' => '01234',
        'commune' => '01235', 'code_pays_etranger' => null, 'etat_administratif' => 'A'];
    $http = new FakeHttp(['total_results' => 1, 'results' => [[
        'siren' => '123456782', 'etat_administratif' => 'A', 'statut_diffusion' => 'O', 'nature_juridique' => '5510',
        'date_mise_a_jour_insee' => '2025-11-13T21:04:09', 'siege' => ['est_siege' => false] + $site, 'matching_etablissements' => [$site],
    ]]]);
    $unit = (new RechercheClient($http->transport()))->establishment(new Siret('12345678200028'), true)->value;
    expect($unit->headquartersPostalCode)->toBeNull()->and($unit->partial)->toBeTrue();
});
