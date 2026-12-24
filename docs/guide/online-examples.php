<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Stdnum\CH\Uid;
use Stdnum\CZ\Ico;
use Stdnum\FI\Ytunnus;
use Stdnum\FR\CodePostal;
use Stdnum\FR\Siren;
use Stdnum\FR\Siret;
use Stdnum\GB\CompanyNumber;
use Stdnum\Global\Doi;
use Stdnum\Global\Isbn10;
use Stdnum\Global\Isbn13;
use Stdnum\Global\Isni;
use Stdnum\Global\Issn;
use Stdnum\Global\Ror;
use Stdnum\IE\CroCompanyNumber;
use Stdnum\NO\Organisasjonsnummer;
use Stdnum\Online;
use Stdnum\Online\Anaf\FileGate;
use Stdnum\Online\Outcome;
use Stdnum\Online\Transport;
use Stdnum\Online\VerificationVerdict;
use Stdnum\PL\Krs;
use Stdnum\RO\Vat;
use Stdnum\US\Npi;

// Every reply below is simulated and every key is synthetic. Nothing here reaches a network.
$autoload = __DIR__.'/vendor/autoload.php';
if (! is_file($autoload) && basename(__DIR__) === 'guide' && basename(dirname(__DIR__)) === 'docs') {
    $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
}
if (is_file($autoload)) {
    require_once $autoload;
}
if (! class_exists(Transport::class) || ! interface_exists(ClientInterface::class) || ! class_exists(Psr17Factory::class)) {
    throw new RuntimeException('Run this example from a project with php-stdnum/online and nyholm/psr7 installed.');
}
if (! extension_loaded('dom')) {
    throw new RuntimeException('Enable ext-dom to run the Swiss UID examples.');
}

$offline = static function (array|string|Response ...$responses): Transport {
    $http = new class ($responses) implements ClientInterface {
        public function __construct(private array $responses)
        {
        }

        public function sendRequest(#[SensitiveParameter] RequestInterface $request): ResponseInterface
        {
            $next = array_shift($this->responses);

            return match (true) {
                is_array($next) => new Response(200, [], json_encode($next, JSON_THROW_ON_ERROR)),
                is_string($next) => new Response(200, [], $next),
                $next instanceof Response => $next,
                default => throw new LogicException('No more simulated replies.'),
            };
        }
    };
    $factory = new Psr17Factory();

    return new Transport($http, $factory, $factory);
};
$checks = [];
$check = static function (string $lesson, array $expected, array $reported) use (&$checks): void {
    if ($reported !== $expected) {
        throw new RuntimeException($lesson);
    }
    $checks[] = $lesson;
};

// Romania. The test clock advances by a second. Use the default clock in production.
$day = '2024-02-29';
$entry = [
    'date_generale' => ['cui' => 19, 'data' => $day, 'nrRegCom' => 'J2025511587000', 'cod_CAEN' => '0123', 'statusRO_e_Factura' => true],
    'inregistrare_scop_Tva' => ['scpTVA' => false],
    'inregistrare_RTVAI' => ['statusTvaIncasare' => true],
];
$transport = $offline(['found' => [$entry], 'notFound' => []], ['found' => [$entry], 'notFound' => [4916]]);
// FileGate refuses symbolic links, and the temporary directory can be one.
$dir = realpath(sys_get_temp_dir()).'/example-'.bin2hex(random_bytes(12));
$file = $dir.'/budget';
if (! mkdir($dir, 0700) || ! FileGate::initialize($file)) {
    throw new RuntimeException('Cannot initialize the temporary example budget.');
}
try {
    $time = 0;
    $gate = new FileGate($file, static function () use (&$time): int {
        return $time;
    });
    $anaf = new Online\Anaf\AnafClient($transport, $gate);
    $record = $anaf->lookup(new Vat('19'), $day, institutional: true)->value;
    $check('ANAF reports the trade register number.', ['J2025511587000'], [$record?->tradeRegister?->compact()]);
    $check(
        'An omitted inactivity flag stays unknown.',
        [$day, false, true, null, ['statusInactivi']],
        [$record?->date, $record?->vat, $record?->cashAccounting, $record?->inactive, $record?->issues],
    );
    $check('An e-invoice listing can coexist with a negative VAT indicator.', [true, '0123'], [$record?->eInvoice, $record?->reportedCaen]);
    $keys = [new Vat('4916'), new Vat('19')];
    $wait = $anaf->batch($keys, $day, true);
    $check('A second call within a second is blocked locally.', [Outcome::LocalThrottle, 1], [$wait->outcome, $wait->retryAfterSeconds]);
    $time += 1_000_000_000;
    $batch = $anaf->batch($keys, $day, true)->value;
    $check(
        'Batch entries follow input order.',
        [['4916', Outcome::NotFound, null, null, null], ['19', Outcome::Found, false, true, 'J2025511587000']],
        array_map(static fn (Online\Anaf\Entry $entry) => [
            $entry->cui->compact(), $entry->outcome, $entry->record?->vat, $entry->record?->eInvoice, $entry->record?->tradeRegister?->compact(),
        ], $batch?->items ?? []),
    );
} finally {
    // Only this disposable example owns the file. Never delete a live budget between calls.
    unlink($file);
    rmdir($dir);
}

// Independent observations from the French business directory.
$unit = ['siren' => '123456782', 'statut_diffusion' => 'O', 'nature_juridique' => '5510'];
$reply = static fn (array $fields) => ['total_results' => 1, 'results' => [$fields + $unit]];
$office = [
    'siret' => '12345678200028', 'statut_diffusion_etablissement' => 'O', 'est_siege' => true,
    'code_postal' => '01234', 'commune' => '01235', 'code_pays_etranger' => null, 'etat_administratif' => 'A',
];
$france = new Online\France\RechercheClient($offline(
    $reply(['siege' => ['siret' => '12345678200028'], 'siren_conserve' => '002357911', 'etat_administratif' => 'A', 'date_mise_a_jour_insee' => '2024-02-29T01:02:03']),
    $reply(['matching_etablissements' => [['siret' => '12345678200010', 'etat_administratif' => 'F']]]),
    $reply(['siege' => $office, 'matching_etablissements' => [$office]]),
    $reply(['tva' => ['FR11123456782']]),
    $reply(['nature_juridique' => '1000', 'tva' => ['FR11123456782']]),
));
$siren = new Siren('123456782');
$legal = $france->entity($siren, true)->value;
$check('The legal unit has its own state and update time.', [true, '2024-02-29T01:02:03'], [$legal?->active, $legal?->unitUpdatedAt]);
$check('The headquarters is one establishment of the unit.', ['12345678200028'], [$legal?->headquarters?->value]);
$check('The reference SIREN is a separate field.', ['002357911'], [$legal?->retainedSiren?->value]);
$site = $france->establishment(new Siret('12345678200010'), true)->value;
$check('An establishment can be closed.', ['12345678200010', false], [$site?->establishment?->value, $site?->establishmentActive]);
$check('A closed establishment keeps its legal unit.', ['123456782'], [$site?->siren->value]);
$hq = $france->establishment(new Siret('12345678200028'), true)->value;
$check('The establishment reply reports the headquarters postcode.', ['01234'], [$hq?->headquartersPostalCode?->value]);
$tax = $france->vatNumbers($siren, true)->value;
$check('The French list contains one VAT number.', ['11123456782'], array_map(static fn ($vat) => $vat->compact(), $tax?->vatNumbers ?? []));
$private = $france->vatNumbers($siren, true);
$check('A sole trader stays outside the institutional scope.', [Outcome::OutOfScope, null], [$private->outcome, $private->value]);

$geo = new Online\GeoFrance\GeoFranceClient($offline([['code' => '01235', 'codesPostaux' => ['01234'], 'nom' => 'Example']]));
$commune = $geo->communes(new CodePostal('01234'))->value?->communes[0];
$check('Postal and commune codes can differ.', ['01235', 'Example'], [$commune?->code, $commune?->name]);
$norway = new Online\Brreg\BrregClient($offline(
    [
        'organisasjonsnummer' => '987654309', 'registrertIMvaregisteret' => false, 'organisasjonsform' => ['kode' => 'AS'],
        'forretningsadresse' => ['landkode' => 'NO', 'postnummer' => '0123'],
    ],
    ['organisasjonsnummer' => '987654309', 'organisasjonsform' => ['kode' => 'AS'], 'slettedato' => '2024-02-29'],
));
$number = new Organisasjonsnummer('987654309');
$unit = $norway->lookup($number, true)->value;
$check('The MVA flag is explicitly false.', [false], [$unit?->vatRegistered]);
$check('The Norwegian business postcode retains its zero.', ['0123'], [$unit?->businessPostalCode?->value]);
$deleted = $norway->lookup($number, true)->value;
$check('A deleted Norwegian unit no longer reports an MVA flag.', ['987654309', '2024-02-29', null], [$deleted?->number->value, $deleted?->deletedOn, $deleted?->vatRegistered]);
$offices = [['city' => 'Example', 'languageCode' => '1', 'municipalityCode' => '091']];
$finland = new Online\Prh\PrhClient($offline(['totalResults' => 1, 'companies' => [[
    'businessId' => ['value' => '0123450-3'], 'status' => '2', 'tradeRegisterStatus' => '1', 'lastModified' => '2024-02-29T01:02:03',
    'addresses' => [['type' => 1, 'postCode' => '00123', 'postOffices' => $offices], ['type' => 2, 'postCode' => '00124', 'postOffices' => $offices]],
    'registeredEntries' => [['register' => '6', 'type' => '80', 'registrationDate' => '2021-08-03']],
]]]));
$company = $finland->lookup(new Ytunnus('0123450-3'))->value;
$check(
    'The Business ID and the Trade Register have separate states.',
    ['01234503', Online\Prh\BusinessStatus::Valid, '1', '2024-02-29T01:02:03'],
    [$company?->businessId->value, $company?->businessStatus, $company?->tradeRegisterStatus, $company?->lastModified],
);
$check(
    'The Finnish VAT register supplies a role and its dates.',
    [[Online\Prh\VatRole::Business, '2021-08-03', null]],
    array_map(static fn ($entry) => [$entry->role, $entry->start, $entry->end], $company?->vatEntries ?? []),
);
$check('Finnish street and mailing postcodes can differ.', ['00123', '00124'], [$company?->streetPostalCode?->value, $company?->mailingPostalCode?->value]);

$extract = static fn (string $number, string $register) => ['odpis' => [
    'naglowekA' => ['numerKRS' => $number, 'rejestr' => $register, 'dataCzasOdpisu' => '01.03.2024 04:05:06', 'stanZDnia' => '29.02.2024'],
    'dane' => ['dzial1' => ['danePodmiotu' => ['identyfikatory' => ['nip' => '1234567802']]]],
]];
$krs = new Online\Krs\KrsClient($offline($extract('0000001234', 'RejP'), $extract('0000001235', 'RejS')));
$entrepreneur = $krs->lookup(new Krs('0000001234'), Online\Krs\Register::Entrepreneurs)->value;
$association = $krs->lookup(new Krs('0000001235'), Online\Krs\Register::Associations)->value;
$check('The state of a KRS extract and its generation time differ.', [Online\Krs\Register::Entrepreneurs, '2024-02-29', '2024-03-01T04:05:06'], [$entrepreneur?->register, $entrepreneur?->asOf, $entrepreneur?->generatedAt]);
$check('Only register P projects a national NIP.', ['1234567802', '0000001235', null], [$entrepreneur?->nip?->value, $association?->krs->value, $association?->nip]);
$nip = new Stdnum\PL\Vat('1234563218');
$kas = new Online\Kas\KasClient($offline(
    ['result' => ['subject' => ['nip' => $nip->value, 'requestedDate' => $day, 'statusCode' => 'Z']]],
    ['result' => ['subject' => ['nip' => $nip->value, 'requestedDate' => '2024-01-31', 'statusCode' => 'B']]],
));
$check(
    'The VAT list can report exemption on one date and no entry on another.',
    [Online\Kas\VatStatus::Exempt, Outcome::NotFound],
    [$kas->status($nip, $day, true)->value?->status, $kas->status($nip, '2024-01-31', true)->outcome],
);

$ares = new Online\Ares\AresClient($offline([
    'ico' => '12345679', 'pravniForma' => '112', 'dic' => 'CZ12345679', 'datumAktualizace' => '2024-02-29', 'datumVzniku' => '2001-02-03',
    'sidlo' => ['kodStatu' => 'CZ', 'standardizaceAdresy' => true, 'psc' => 12345],
]));
$czech = $ares->lookup(new Ico('12345679'), true)->value;
$check('ARES gives a formation date and no end date.', ['112', '2024-02-29', '2001-02-03', null], [$czech?->legalForm, $czech?->updated, $czech?->formed, $czech?->ended]);
$check('ARES explicitly reports this national tax key.', ['12345679'], [$czech?->reportedDic?->value]);
$check('The standardized Czech seat has a postal code.', ['12345'], [$czech?->seatPostalCode?->value]);
$uk = new Online\CompaniesHouse\CompaniesHouseClient($offline(['primaryTopic' => ['CompanyNumber' => 'SC012345', 'CompanyStatus' => 'Active']]));
$check('Companies House supplies the status text.', ['Active'], [$uk->status(new CompanyNumber('sc012345'))->value?->status]);
$cro = new Online\Cro\CroClient($offline(['success' => true, 'result' => ['total' => 1, 'records' => [['company_num' => 765432, 'company_status' => 'Normal  ']]]]));
$irish = $cro->status(new CroCompanyNumber('765432'))->value;
$check('CRO status padding is removed without a field issue.', ['Normal', []], [$irish?->status, $irish?->issues]);
$soap = static fn (string $method, string $answer) => '<Envelope xmlns="http://schemas.xmlsoap.org/soap/envelope/"><Body>'
    .'<'.$method.'Response xmlns="http://www.uid.admin.ch/xmlns/uid-wse"><'.$method.'Result>'.$answer
    .'</'.$method.'Result></'.$method.'Response></Body></Envelope>';
$swiss = new Online\SwissUid\SwissUidClient($offline($soap('ValidateUID', 'true'), $soap('ValidateVatNumber', 'false')));
$check('UID assignment is confirmed.', [VerificationVerdict::Positive], [$swiss->verifyAssignment(new Uid('CHE123456788'), true)->verdict]);
$check('The separate Swiss VAT answer is negative.', [VerificationVerdict::Negative], [$swiss->verifyVat(new Stdnum\CH\Vat('CHE-100.000.070 TVA'), true)->verdict]);
$cms = new Online\Nppes\NppesClient($offline(
    ['result_count' => 1, 'results' => [['number' => '1232131239', 'enumeration_type' => 'NPI-2']]],
    new Response(503),
));
$npi = new Npi('1232131239');
$listed = $cms->verifyOrganization($npi, institutional: true);
$unavailable = $cms->verifyOrganization($npi, institutional: true);
$check(
    'A directory outage leaves the listing undetermined.',
    [VerificationVerdict::Positive, VerificationVerdict::Undetermined, Outcome::Unavailable],
    [$listed->verdict, $unavailable->verdict, $unavailable->reason],
);

// Directed organizational and publication links.
$row = [
    'id' => 'https://ror.org/000000195', 'status' => 'inactive', 'admin' => ['last_modified' => ['date' => '2024-02-29']],
    'external_ids' => [['type' => 'isni', 'all' => ['0000000000000028']]],
    'relationships' => [['type' => 'parent', 'id' => 'https://ror.org/000000292']],
];
$ror = new Online\Ror\RorClient($offline($row, ['items' => [$row], 'number_of_results' => 1]));
$organization = $ror->lookup(new Ror('000000195'))->value;
$check('Inactive records remain available.', [Online\Ror\Status::Inactive, '2024-02-29'], [$organization?->status, $organization?->lastModified]);
$check('An organization can report its ISNI.', ['0000000000000028'], array_map(static fn ($isni) => $isni->value, $organization?->isnis ?? []));
$check(
    'A relationship names its direction.',
    [[Online\Ror\Role::ParentOrganization, '000000292']],
    array_map(static fn ($link) => [$link->role, $link->target->value], $organization?->relationships ?? []),
);
$matches = $ror->byIsni(new Isni('0000000000000028'), true)->value?->matches ?? [];
$check('The institutional ISNI matches one candidate.', ['000000195'], array_map(static fn ($match) => $match->ror->value, $matches));
$doi = new Doi('10.1234/example');
$issn = new Issn('0000-0027');
$message = static fn ($kind, $data) => ['status' => 'ok', 'message-type' => $kind, 'message' => $data];
$work = [
    'DOI' => $doi->value, 'type' => 'book-chapter', 'ISBN' => ['000000006X', '9780000000064'],
    'ISSN' => ['0000-0027'], 'issn-type' => [['value' => '0000-0027', 'type' => 'electronic']],
];
$list = $message('work-list', ['items' => [$work], 'total-results' => 1]);
$crossref = new Online\Crossref\CrossrefClient($offline(
    $message('work-agency', ['DOI' => $doi->value, 'agency' => ['id' => 'crossref']]),
    $list,
    $message('journal', ['ISSN' => $work['ISSN'], 'issn-type' => $work['issn-type']]),
    $list,
    $list,
    $list,
));
$serials = static fn (?array $links) => array_map(static fn ($link) => [$link->issn->value, $link->medium], $links ?? []);
$check('The agency is named by Crossref.', ['crossref'], [$crossref->agency($doi)->value?->id]);
$metadata = $crossref->work($doi)->value;
$check('Crossref returns the requested work and its type.', [$doi->value, 'book-chapter'], [$metadata?->doi->value, $metadata?->type]);
$check('A work can report an ISSN with its medium.', [['00000027', 'electronic']], $serials($metadata?->serials));
$check('A work can report both ISBN lengths.', [Isbn10::class, '000000006X', Isbn13::class, '9780000000064'], [
    get_debug_type($metadata?->isbns[0] ?? null), $metadata?->isbns[0]->value ?? null, get_debug_type($metadata?->isbns[1] ?? null), $metadata?->isbns[1]->value ?? null,
]);
$journal = $crossref->journal($issn)->value;
$check('The journal repeats the ISSN.', ['00000027', [['00000027', 'electronic']]], [$journal?->issn->value, $serials($journal?->serials)]);
$check('The ISSN query retains the exact work.', [$doi->value], [$crossref->works($issn)->value?->works[0]->doi->value ?? null]);
foreach ([new Isbn10('000000006X'), new Isbn13('9780000000064')] as $isbn) {
    $match = $crossref->worksByIsbn($isbn)->value?->works[0] ?? null;
    $check('ISBN-'.strlen($isbn->value).' matches can include chapters.', [$doi->value, 'book-chapter'], [$match?->doi->value, $match?->type]);
}
$datacite = new Online\DataCite\DataCiteClient($offline(['data' => [
    'id' => $doi->value, 'type' => 'dois', 'attributes' => [
        'doi' => $doi->value, 'state' => 'findable', 'updated' => '2024-02-29T01:02:03.000Z', 'types' => ['resourceTypeGeneral' => 'BookChapter'],
        'publisher' => ['publisherIdentifierScheme' => 'ROR', 'publisherIdentifier' => 'https://ror.org/000000195'],
        'relatedIdentifiers' => [
            ['relatedIdentifierType' => 'DOI', 'relationType' => 'IsVersionOf', 'relatedIdentifier' => '10.1234/parent'],
            ['relatedIdentifierType' => 'ISBN', 'relationType' => 'IsPartOf', 'relatedIdentifier' => '000000006X'],
            ['relatedIdentifierType' => 'ISBN', 'relationType' => 'IsPartOf', 'relatedIdentifier' => '9780000000064'],
            ['relatedIdentifierType' => 'ISSN', 'relationType' => 'IsPublishedIn', 'relatedIdentifier' => '0000-0027'],
        ],
        'relatedItems' => [],
    ],
]]));
$record = $datacite->lookup($doi)->value;
$check('A Findable record has a resource type and an update time.', [$doi->value, 'BookChapter', '2024-02-29T01:02:03.000Z'], [$record?->doi->value, $record?->resourceTypeGeneral, $record?->updated]);
$check('DataCite links a version to its original.', [[Online\DataCite\VersionRole::IsVersionOf, '10.1234/parent']], array_map(static fn ($link) => [$link->role, $link->target->value], $record?->versions ?? []));
$check('DataCite can name the publisher by ROR.', ['000000195'], [$record?->publisherRor?->value]);
$check('Containers keep their own identifier type and role.', [
    [Online\DataCite\ContainerRole::IsPartOf, Isbn10::class, '000000006X'],
    [Online\DataCite\ContainerRole::IsPartOf, Isbn13::class, '9780000000064'],
    [Online\DataCite\ContainerRole::IsPublishedIn, Issn::class, '00000027'],
], array_map(static fn ($link) => [$link->role, $link->target::class, $link->target->value], $record?->containers ?? []));
$foundation = new Online\DoiFoundation\DoiFoundationClient($offline([['DOI' => $doi->value, 'RA' => 'Crossref']], new Response(503)));
$check('The Foundation supplies its own label.', ['Crossref'], [$foundation->agency($doi)->value?->name]);
$outage = $foundation->agency($doi);
$check('A service outage leaves the agency unknown.', [Outcome::Unavailable, null], [$outage->outcome, $outage->value]);
$check('JSON keeps the outcome and omits the subject.', ['source', 'observedAt', 'outcome', 'httpStatus', 'retryAfterSeconds'], array_keys(json_decode(json_encode($outage, JSON_THROW_ON_ERROR), true)));

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    echo implode(PHP_EOL, $checks), PHP_EOL;
}

return $checks;
