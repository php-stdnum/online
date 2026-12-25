<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\CZ\Ico;
use Stdnum\FI\Ytunnus;
use Stdnum\FR\Siren;
use Stdnum\FR\Siret;
use Stdnum\GB\CompanyNumber;
use Stdnum\Global\Doi;
use Stdnum\Global\Ror;
use Stdnum\IE\CroCompanyNumber;
use Stdnum\NO\Organisasjonsnummer;
use Stdnum\Online\Ares\AresClient;
use Stdnum\Online\Brreg\BrregClient;
use Stdnum\Online\CompaniesHouse\CompaniesHouseClient;
use Stdnum\Online\Cro\CroClient;
use Stdnum\Online\Crossref\CrossrefClient;
use Stdnum\Online\DataCite\DataCiteClient;
use Stdnum\Online\DoiFoundation\DoiFoundationClient;
use Stdnum\Online\France\RechercheClient;
use Stdnum\Online\Kas\KasClient;
use Stdnum\Online\Krs\KrsClient;
use Stdnum\Online\Krs\Register;
use Stdnum\Online\Nppes\NppesClient;
use Stdnum\Online\Outcome;
use Stdnum\Online\Prh\PrhClient;
use Stdnum\Online\Ror\RorClient;
use Stdnum\Online\VerificationResult;
use Stdnum\PL\Krs;
use Stdnum\PL\Vat;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\US\Npi;

// The reply is usable as it stands. Then one member at a time is removed or
// replaced, and the reply no longer shows that it answers the question.
it('takes no answer from a reply that does not name its subject', function (Closure $ask, array $reply, array $members) {
    $outcome = static function (array $body) use ($ask): ?Outcome {
        $result = $ask((new FakeHttp($body))->transport());

        return $result instanceof VerificationResult ? $result->reason : $result->outcome;
    };
    expect($outcome($reply))->toBeIn([null, Outcome::Found]);

    foreach ($members as $path => $other) {
        foreach (['absent', null, true, 1, $other] as $value) {
            $body = $reply;
            $parent = &$body;
            $keys = explode('.', $path);
            $name = array_pop($keys);
            foreach ($keys as $key) {
                $parent = &$parent[$key];
            }
            if ($parent[$name] === $value) {
                continue;
            }
            $parent[$name] = $value;
            if ($value === 'absent') {
                unset($parent[$name]);
            }
            unset($parent);
            expect($outcome($body))->toBe(Outcome::Malformed, $path.' '.json_encode($value));
        }
    }
})->with([
    'ARES' => [
        fn ($t) => (new AresClient($t))->lookup(new Ico('12345679'), true),
        ['ico' => '12345679', 'pravniForma' => '112', 'datumAktualizace' => '2024-02-29'],
        ['ico' => '00000019'],
    ],
    'Brønnøysund' => [
        fn ($t) => (new BrregClient($t))->lookup(new Organisasjonsnummer('987654309'), true),
        ['organisasjonsnummer' => '987654309', 'organisasjonsform' => ['kode' => 'AS'], 'registrertIMvaregisteret' => false],
        ['organisasjonsnummer' => '987654317'],
    ],
    'Companies House' => [
        fn ($t) => (new CompaniesHouseClient($t))->status(new CompanyNumber('00012345')),
        ['primaryTopic' => ['CompanyNumber' => '00012345', 'CompanyStatus' => 'Active']],
        ['primaryTopic.CompanyNumber' => '12345'],
    ],
    'CRO' => [
        fn ($t) => (new CroClient($t))->status(new CroCompanyNumber('765432')),
        ['success' => true, 'result' => ['total' => 1, 'records' => [['company_num' => 765432, 'company_status' => 'Normal']]]],
        ['success' => 'true', 'result.records.0.company_num' => 765431],
    ],
    'Crossref agency' => [
        fn ($t) => (new CrossrefClient($t))->agency(new Doi('10.1234/example')),
        ['status' => 'ok', 'message-type' => 'work-agency', 'message' => ['DOI' => '10.1234/example', 'agency' => ['id' => 'crossref']]],
        ['status' => 'OK', 'message-type' => 'work', 'message.DOI' => '10.1234/other'],
    ],
    'DataCite' => [
        fn ($t) => (new DataCiteClient($t))->lookup(new Doi('10.1234/example')),
        ['data' => ['type' => 'dois', 'id' => '10.1234/example', 'attributes' => ['state' => 'findable', 'doi' => '10.1234/example']]],
        ['data.type' => 'works', 'data.id' => '10.1234/other', 'data.attributes.doi' => '10.1234/other'],
    ],
    'DOI Foundation' => [
        fn ($t) => (new DoiFoundationClient($t))->agency(new Doi('10.1234/example')),
        [['DOI' => '10.1234/example', 'RA' => 'Crossref']],
        ['0.DOI' => '10.1234/other'],
    ],
    'Recherche d’entreprises, unit' => [
        fn ($t) => (new RechercheClient($t))->entity(new Siren('123456782'), true),
        ['total_results' => 1, 'results' => [['siren' => '123456782', 'statut_diffusion' => 'O', 'nature_juridique' => '5710', 'etat_administratif' => 'A']]],
        ['results.0.siren' => '002357911'],
    ],
    'Recherche d’entreprises, establishment' => [
        fn ($t) => (new RechercheClient($t))->establishment(new Siret('12345678200010'), true),
        ['total_results' => 1, 'results' => [['siren' => '123456782', 'statut_diffusion' => 'O', 'nature_juridique' => '5710', 'etat_administratif' => 'A',
            'matching_etablissements' => [['siret' => '12345678200010', 'etat_administratif' => 'A', 'statut_diffusion_etablissement' => 'O']]]]],
        ['results.0.siren' => '002357911', 'results.0.matching_etablissements.0.siret' => '12345678200028'],
    ],
    'KAS' => [
        fn ($t) => (new KasClient($t))->status(new Vat('1234563218'), '2024-02-29', true),
        ['result' => ['subject' => ['nip' => '1234563218', 'requestedDate' => '29-02-2024', 'statusCode' => 'C']]],
        ['result.subject.nip' => '1234567802', 'result.subject.requestedDate' => '2024-03-01'],
    ],
    'KRS' => [
        fn ($t) => (new KrsClient($t))->lookup(new Krs('0000001234'), Register::Associations),
        ['odpis' => ['naglowekA' => ['numerKRS' => '0000001234', 'stanZDnia' => '29.02.2024'], 'dane' => ['dzial1' => []]], 'trace' => 'EXAMPLE'],
        ['odpis' => '0000001234', 'odpis.naglowekA' => '0000001234', 'odpis.naglowekA.numerKRS' => '1234', 'odpis.dane' => []],
    ],
    'PRH' => [
        fn ($t) => (new PrhClient($t))->lookup(new Ytunnus('0123450-3')),
        ['totalResults' => 1, 'companies' => [['businessId' => ['value' => '0123450-3', 'source' => '3'], 'status' => '2']]],
        ['companies.0.businessId' => '0123450-3', 'companies.0.businessId.value' => '01234503'],
    ],
    'NPPES' => [
        fn ($t) => (new NppesClient($t))->verifyOrganization(new Npi('1232131239'), true),
        ['result_count' => 1, 'results' => [['number' => '1232131239', 'enumeration_type' => 'NPI-2']]],
        ['results.0.number' => 1232131239],
    ],
    'ROR' => [
        fn ($t) => (new RorClient($t))->lookup(new Ror('000000195')),
        ['id' => 'https://ror.org/000000195', 'status' => 'active'],
        ['id' => 'https://ror.org/000000292'],
    ],
]);

// The same body answers the question under one status or flag and contradicts itself under another.
it('takes no answer from a reply that contradicts itself', function (Closure $ask, array $clear, Outcome $answer, array $conflict, Outcome $expected) {
    foreach ([[$clear, $answer], [$conflict, $expected]] as [[$status, $body], $outcome]) {
        $http = new FakeHttp(new Response($status, [], json_encode($body, JSON_THROW_ON_ERROR)));
        expect($ask($http->transport())->outcome)->toBe($outcome);
    }
})->with(function () {
    $work = fn ($t) => (new CrossrefClient($t))->work(new Doi('10.1234/example'));
    $empty = ['message-type' => 'work-list', 'message' => ['total-results' => 0, 'items' => []]];
    yield 'Crossref miss with an error status' => [$work, [200, ['status' => 'ok'] + $empty], Outcome::NotFound, [200, ['status' => 'error'] + $empty], Outcome::Malformed];

    $agency = fn ($t) => (new CrossrefClient($t))->agency(new Doi('10.1234/example'));
    $named = fn (string $id): array => ['status' => 'ok', 'message-type' => 'work-agency', 'message' => ['DOI' => '10.1234/example', 'agency' => ['id' => $id]]];
    yield 'Crossref agency with a line break' => [$agency, [200, $named('crossref')], Outcome::Found, [200, $named("crossref\n")], Outcome::Malformed];

    $unit = fn ($t) => (new BrregClient($t))->lookup(new Organisasjonsnummer('987654309'), true);
    $removed = ['organisasjonsnummer' => '987654309'];
    yield 'Brønnøysund removal with status 400' => [$unit, [410, $removed], Outcome::Removed, [400, $removed], Outcome::ServiceError];

    $record = fn ($t) => (new DataCiteClient($t))->lookup(new Doi('10.1234/example'));
    $missing = ['errors' => [['status' => '404', 'title' => "The resource you are looking for doesn't exist."]]];
    yield 'DataCite miss with status 400' => [$record, [404, $missing], Outcome::NotFound, [400, $missing], Outcome::ServiceError];

    $organization = fn ($t) => (new RorClient($t))->lookup(new Ror('000000195'));
    $missing = ['errors' => ["ROR ID 'https://ror.org/000000195' does not exist"]];
    yield 'ROR miss with status 400' => [$organization, [404, $missing], Outcome::NotFound, [400, $missing], Outcome::ServiceError];

    $taxpayer = fn ($t) => (new KasClient($t))->status(new Vat('1234563218'), '2024-02-29', true);
    $unlisted = fn (array $extra): array => ['result' => ['subject' => ['nip' => '1234563218', 'requestedDate' => '29-02-2024', 'statusCode' => 'B'] + $extra]];
    yield 'KAS miss with the label of a listed taxpayer' => [$taxpayer, [200, $unlisted([])], Outcome::NotFound, [200, $unlisted(['statusVat' => 'Czynny'])], Outcome::Malformed];
    yield 'KAS miss with a label of another type' => [$taxpayer, [200, $unlisted([])], Outcome::NotFound, [200, $unlisted(['statusVat' => true])], Outcome::Malformed];

    $extract = fn ($t) => (new KrsClient($t))->lookup(new Krs('0000001234'), Register::Associations);
    $header = fn (array $extra): array => ['odpis' => ['naglowekA' => ['numerKRS' => '0000001234', 'stanZDnia' => '29.02.2024'] + $extra, 'dane' => ['dzial1' => []]]];
    yield 'KRS extract from the other register' => [$extract, [200, $header(['rejestr' => 'RejS'])], Outcome::Found, [200, $header(['rejestr' => 'RejP'])], Outcome::Malformed];
    yield 'KRS extract with a register of another type' => [$extract, [200, $header(['rejestr' => 'S'])], Outcome::Found, [200, $header(['rejestr' => true])], Outcome::Malformed];
});
