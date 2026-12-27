<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Stdnum\AT\Vat as AustrianVat;
use Stdnum\BE\Vat as BelgianVat;
use Stdnum\BG\Vat as BulgarianVat;
use Stdnum\CY\Vat as CypriotVat;
use Stdnum\CZ\Vat as CzechVat;
use Stdnum\DE\Vat as GermanVat;
use Stdnum\DK\Vat as DanishVat;
use Stdnum\EE\Vat as EstonianVat;
use Stdnum\ES\Vat as SpanishVat;
use Stdnum\EU\Vat as EuVat;
use Stdnum\FI\Vat as FinnishVat;
use Stdnum\FR\Vat as FrenchVat;
use Stdnum\GR\Vat as GreekVat;
use Stdnum\HR\Vat as CroatianVat;
use Stdnum\HU\Vat as HungarianVat;
use Stdnum\IE\Vat as IrishVat;
use Stdnum\IT\PartitaIva\PartitaIva;
use Stdnum\LT\Vat as LithuanianVat;
use Stdnum\LU\Vat as LuxembourgVat;
use Stdnum\LV\Vat as LatvianVat;
use Stdnum\MT\Vat as MalteseVat;
use Stdnum\NL\Vat as DutchVat;
use Stdnum\Online\Outcome;
use Stdnum\Online\Transport;
use Stdnum\Online\VerificationVerdict;
use Stdnum\Online\Vies\ViesClient;
use Stdnum\PL\Vat as PolishVat;
use Stdnum\PT\Vat as PortugueseVat;
use Stdnum\RO\Vat as RomanianVat;
use Stdnum\SE\Vat as SwedishVat;
use Stdnum\SI\Vat as SlovenianVat;
use Stdnum\SK\Vat as SlovakVat;
use Stdnum\Tests\Vies\Support\InMemoryCache;
use Stdnum\Tests\Vies\Support\QueueHttpClient;

function genResponse(int $status, string $body): ResponseInterface
{
    $factory = new Psr17Factory();

    return $factory->createResponse($status)->withBody($factory->createStream($body));
}

function genBody(string $country, string $number, bool $valid): string
{
    return json_encode(['countryCode' => $country, 'vatNumber' => $number, 'valid' => $valid], JSON_THROW_ON_ERROR);
}

function genVerifier(QueueHttpClient $client): ViesClient
{
    return new ViesClient(new Transport($client, new Psr17Factory(), new Psr17Factory()), new InMemoryCache(), 'test-cache-key-secret', 3600);
}

it('sends the exact national component of each eligible VAT type', function (callable $subject, string $country, string $number): void {
    $client = new QueueHttpClient(genResponse(200, genBody($country, $number, true)));

    expect(genVerifier($client)->verify($subject())->verdict)->toBe(VerificationVerdict::Positive)
        ->and((string) $client->requests[0]->getUri())->toBe('https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number')
        ->and(json_decode((string) $client->requests[0]->getBody(), true, flags: JSON_THROW_ON_ERROR))
        ->toBe(['countryCode' => $country, 'vatNumber' => $number]);
})->with([
    'German VAT, direct' => [fn (): GermanVat => new GermanVat('135792460'), 'DE', '135792460'],
    'Italian VAT, direct' => [fn (): PartitaIva => new PartitaIva('70000000011'), 'IT', '70000000011'],
    'Polish VAT, direct' => [fn (): PolishVat => new PolishVat('2234567895'), 'PL', '2234567895'],
    'Dutch VAT, direct' => [fn (): DutchVat => new DutchVat('000099998B57'), 'NL', '000099998B57'],
    'French VAT, direct' => [fn (): FrenchVat => new FrenchVat('73700000003'), 'FR', '73700000003'],
    'Spanish VAT, direct' => [fn (): SpanishVat => new SpanishVat('B60637865'), 'ES', 'B60637865'],
    'Romanian VAT, direct' => [fn (): RomanianVat => new RomanianVat('11111110'), 'RO', '11111110'],
    'Belgian VAT, direct' => [fn (): BelgianVat => new BelgianVat('0700000005'), 'BE', '0700000005'],
    'Swedish VAT, direct' => [fn (): SwedishVat => new SwedishVat('222222222201'), 'SE', '222222222201'],
    'Austrian VAT, direct' => [fn (): AustrianVat => new AustrianVat('U12345675'), 'AT', 'U12345675'],
    'Portuguese VAT, direct' => [fn (): PortugueseVat => new PortugueseVat('111111110'), 'PT', '111111110'],
    'Finnish VAT, direct' => [fn (): FinnishVat => new FinnishVat('30000001'), 'FI', '30000001'],
    'Danish VAT, direct' => [fn (): DanishVat => new DanishVat('31000009'), 'DK', '31000009'],
    'Greek VAT, direct (EL endpoint)' => [fn (): GreekVat => new GreekVat('060000009'), 'EL', '060000009'],
    'Irish VAT, direct' => [fn (): IrishVat => new IrishVat('1234567T'), 'IE', '1234567T'],
    'Czech VAT, direct' => [fn (): CzechVat => new CzechVat('81716753'), 'CZ', '81716753'],
    'Hungarian VAT, direct' => [fn (): HungarianVat => new HungarianVat('71000000'), 'HU', '71000000'],
    'Croatian VAT, direct' => [fn (): CroatianVat => new CroatianVat('70000000004'), 'HR', '70000000004'],
    'Slovak VAT, direct' => [fn (): SlovakVat => new SlovakVat('1122334455'), 'SK', '1122334455'],
    'Slovenian VAT, direct' => [fn (): SlovenianVat => new SlovenianVat('30000009'), 'SI', '30000009'],
    'Bulgarian VAT, direct' => [fn (): BulgarianVat => new BulgarianVat('700000007'), 'BG', '700000007'],
    'Estonian VAT, direct' => [fn (): EstonianVat => new EstonianVat('123456780'), 'EE', '123456780'],
    'Maltese VAT, direct' => [fn (): MalteseVat => new MalteseVat('12345671'), 'MT', '12345671'],
    'Cypriot VAT, direct' => [fn (): CypriotVat => new CypriotVat('00112233T'), 'CY', '00112233T'],
    'Latvian VAT, direct' => [fn (): LatvianVat => new LatvianVat('52000000000'), 'LV', '52000000000'],
    'Lithuanian VAT, direct' => [fn (): LithuanianVat => new LithuanianVat('210000011'), 'LT', '210000011'],
    'Luxembourg VAT, direct' => [fn (): LuxembourgVat => new LuxembourgVat('70000015'), 'LU', '70000015'],
    'German VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('DE135792460'), 'DE', '135792460'],
    'Italian VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('IT70000000011'), 'IT', '70000000011'],
    'Polish VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('PL2234567895'), 'PL', '2234567895'],
    'Dutch VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('NL000099998B57'), 'NL', '000099998B57'],
    'French VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('FR73700000003'), 'FR', '73700000003'],
    'Spanish VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('ESB60637865'), 'ES', 'B60637865'],
    'Romanian VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('RO11111110'), 'RO', '11111110'],
    'Belgian VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('BE0700000005'), 'BE', '0700000005'],
    'Swedish VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('SE222222222201'), 'SE', '222222222201'],
    'Austrian VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('ATU12345675'), 'AT', 'U12345675'],
    'Portuguese VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('PT111111110'), 'PT', '111111110'],
    'Finnish VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('FI30000001'), 'FI', '30000001'],
    'Danish VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('DK31000009'), 'DK', '31000009'],
    'Greek VAT via EU dispatcher (EL endpoint)' => [fn (): EuVat => EuVat::parse('EL060000009'), 'EL', '060000009'],
    'Irish VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('IE1234567T'), 'IE', '1234567T'],
    'Czech VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('CZ81716753'), 'CZ', '81716753'],
    'Hungarian VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('HU71000000'), 'HU', '71000000'],
    'Croatian VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('HR70000000004'), 'HR', '70000000004'],
    'Slovak VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('SK1122334455'), 'SK', '1122334455'],
    'Slovenian VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('SI30000009'), 'SI', '30000009'],
    'Bulgarian VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('BG700000007'), 'BG', '700000007'],
    'Estonian VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('EE123456780'), 'EE', '123456780'],
    'Maltese VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('MT12345671'), 'MT', '12345671'],
    'Cypriot VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('CY00112233T'), 'CY', '00112233T'],
    'Latvian VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('LV52000000000'), 'LV', '52000000000'],
    'Lithuanian VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('LT210000011'), 'LT', '210000011'],
    'Luxembourg VAT via EU dispatcher' => [fn (): EuVat => EuVat::parse('LU70000015'), 'LU', '70000015'],
]);

it('verifies a concrete national VAT across all three outcomes through the same client', function (callable $make): void {
    $subject = $make();
    $country = EuVat::fromNational($subject, new DateTimeImmutable('2026-06-15'))->prefix;
    $number = $subject->value();
    $exists = genVerifier(new QueueHttpClient(genResponse(200, genBody($country, $number, true))))->verify($subject);
    $absent = genVerifier(new QueueHttpClient(genResponse(200, genBody($country, $number, false))))->verify($subject);
    $error = '{"actionSucceed":false,"errorWrappers":[{"error":"MS_UNAVAILABLE"}]}';
    $unknown = genVerifier(new QueueHttpClient(genResponse(200, $error)))->verify($subject);

    expect($exists->verdict)->toBe(VerificationVerdict::Positive)
        ->and($absent->verdict)->toBe(VerificationVerdict::Negative)
        ->and($unknown->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($unknown->verdict)->not->toBe(VerificationVerdict::Negative)   // the crucial distinction, per country
        ->and($unknown->reason)->toBe(Outcome::Unavailable);
})->with([
    'German VAT' => [fn (): GermanVat => new GermanVat('135792460')],
    'Italian VAT' => [fn (): PartitaIva => new PartitaIva('70000000011')],
    'Polish VAT' => [fn (): PolishVat => new PolishVat('2234567895')],
    'Dutch VAT' => [fn (): DutchVat => new DutchVat('000099998B57')],
    'French VAT' => [fn (): FrenchVat => new FrenchVat('73700000003')],
    'Spanish VAT' => [fn (): SpanishVat => new SpanishVat('B60637865')],
    'Romanian VAT' => [fn (): RomanianVat => new RomanianVat('11111110')],
    'Belgian VAT' => [fn (): BelgianVat => new BelgianVat('0700000005')],
    'Swedish VAT' => [fn (): SwedishVat => new SwedishVat('222222222201')],
    'Austrian VAT' => [fn (): AustrianVat => new AustrianVat('U12345675')],
    'Portuguese VAT' => [fn (): PortugueseVat => new PortugueseVat('111111110')],
    'Finnish VAT' => [fn (): FinnishVat => new FinnishVat('30000001')],
    'Danish VAT' => [fn (): DanishVat => new DanishVat('31000009')],
    'Greek VAT' => [fn (): GreekVat => new GreekVat('060000009')],
    'Irish VAT' => [fn (): IrishVat => new IrishVat('1234567T')],
    'Czech VAT' => [fn (): CzechVat => new CzechVat('81716753')],
    'Hungarian VAT' => [fn (): HungarianVat => new HungarianVat('71000000')],
    'Croatian VAT' => [fn (): CroatianVat => new CroatianVat('70000000004')],
    'Slovak VAT' => [fn (): SlovakVat => new SlovakVat('1122334455')],
    'Slovenian VAT' => [fn (): SlovenianVat => new SlovenianVat('30000009')],
    'Bulgarian VAT' => [fn (): BulgarianVat => new BulgarianVat('700000007')],
    'Estonian VAT' => [fn (): EstonianVat => new EstonianVat('123456780')],
    'Maltese VAT' => [fn (): MalteseVat => new MalteseVat('12345671')],
    'Cypriot VAT' => [fn (): CypriotVat => new CypriotVat('00112233T')],
    'Latvian VAT' => [fn (): LatvianVat => new LatvianVat('52000000000')],
    'Lithuanian VAT' => [fn (): LithuanianVat => new LithuanianVat('210000011')],
    'Luxembourg VAT' => [fn (): LuxembourgVat => new LuxembourgVat('70000015')],
]);

it('the EU dispatcher subject carries the national country code, instead of its EU jurisdiction', function (): void {
    // EU\Vat is registered under Iso::EU, but for existence it presents the
    // member-state prefix (DE) so VIES keys the lookup correctly.
    $client = new QueueHttpClient(genResponse(200, genBody('DE', '135792460', true)));

    genVerifier($client)->verify(EuVat::parse('DE135792460'));

    expect((string) $client->requests[0]->getBody())
        ->toContain('"countryCode":"DE"')
        ->not->toContain('"countryCode":"EU"');
});
