<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Stdnum\Online\Kas\KasClient;
use Stdnum\Online\Kas\VatStatus;
use Stdnum\Online\Outcome;
use Stdnum\Online\Transport;
use Stdnum\PL\Vat;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\Tests\Online\ServiceAssertions;

// Synthetic KAS Api2StatusSubjectDto replies.
it('limits WL2 to a dated NIP and checks both echoes and contradictory status', function () {
    $row = ['nip' => '1234563218','requestedDate' => '29-02-2024','statusCode' => 'C','statusVat' => 'Czynny','requestId' => 'PRIVATE'];
    $cases = [[],['nip' => '2234567895'],['requestedDate' => '2024-02-28'],['statusVat' => 'Zwolniony'],['statusCode' => 'Y'],['statusCode' => 'X'],['statusCode' => 'I'],['statusCode' => 'D']];
    $http = new FakeHttp(...array_map(fn ($change) => ['result' => ['subject' => $change + $row]], $cases));
    $client = new KasClient($http->transport());
    $nip = new Vat('1234563218');
    $call = fn () => $client->status($nip, '2024-02-29', true);
    expect($client->status($nip, '2023-02-29', true)->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->status($nip, '2024-02-29', false)->outcome)->toBe(Outcome::OutOfScope)
        ->and($http->requests)->toBe([]);
    $ok = $call();
    ServiceAssertions::assertRedacted($ok->value, '1234563218');
    expect((string) $http->requests[0]->getUri())->toBe('https://wykazpodatnikowvat.mf.gov.pl/api2/status/nip/1234563218?date=2024-02-29')
        ->and($http->requests[0]->getMethod())->toBe('GET')
        ->and($http->requests[0]->getHeader('Accept'))->toBe(['application/json'])
        ->and($http->requests[0]->getHeader('Accept-Encoding'))->toBe(['identity'])
        ->and($ok->value->status)->toBe(VatStatus::Active)->and(serialize($ok))->not->toContain('PRIVATE');
    foreach (['Malformed','Malformed','Malformed','Malformed','Unavailable','ServiceError','ServiceError'] as $outcome) {
        expect($call()->outcome->name)->toBe($outcome);
    }
});

it('keeps absent, unregistered and exempt WL2 codes distinct', function ($code, $meaning) {
    $http = new FakeHttp(['result' => ['subject' => ['nip' => '1234563218','requestedDate' => '2024-01-31','statusCode' => $code]]]);
    $result = (new KasClient($http->transport()))->status(new Vat('1234563218'), '2024-01-31', true);
    expect($result->outcome)->toBe($meaning === null ? Outcome::NotFound : Outcome::Found)
        ->and($result->value?->status)->toBe($meaning)
        ->and($result->value?->date)->toBe($meaning === null ? null : '2024-01-31')
        ->and($result->jsonSerialize()['outcome'])->toBe($meaning === null ? 'not_found' : 'found');
})->with([['B', null], ['N', VatStatus::Unregistered], ['Z', VatStatus::Exempt], ['C', VatStatus::Active]]);

// The WL2 schema leaves statusVat optional and never says which label accompanies B.
// Only a label that asserts another registration contradicts the code.
it('accepts any code without a label and refuses only a contradictory one', function (string $code, ?string $label, Outcome $expected) {
    $http = new FakeHttp(['result' => ['subject' => ['nip' => '1234563218', 'requestedDate' => '2024-01-31', 'statusCode' => $code, 'statusVat' => $label]]]);
    $result = (new KasClient($http->transport()))->status(new Vat('1234563218'), '2024-01-31', true);
    expect($result->outcome)->toBe($expected)
        ->and($result->value?->status)->toBe($expected === Outcome::Found ? VatStatus::from($code) : null);
})->with([
    ['B', null, Outcome::NotFound], ['B', '', Outcome::NotFound], ['B', 'Niezarejestrowany', Outcome::NotFound],
    ['B', 'Czynny', Outcome::Malformed], ['B', 'Zwolniony', Outcome::Malformed],
    ['N', '', Outcome::Found], ['N', 'Niezarejestrowany', Outcome::Found], ['N', 'Czynny', Outcome::Malformed],
    ['C', '', Outcome::Found], ['C', 'Niezarejestrowany', Outcome::Malformed],
    ['Z', 'Zwolniony', Outcome::Found], ['Z', 'Unfamiliar', Outcome::Malformed],
]);

// KAS error table 1.6.2. WL-195 and WL-196 announce a database update with status 400.
it('treats the update codes as temporary and any other rejection as a service error', function (int $status, string $body, Outcome $expected) {
    $http = new FakeHttp(new Response($status, [], $body));
    $result = (new KasClient($http->transport()))->status(new Vat('1234563218'), '2024-01-31', true);
    expect($result->outcome)->toBe($expected)->and($result->httpStatus)->toBe($status);
})->with([
    [400, '{"code":"WL-195","message":"PRIVATE"}', Outcome::Unavailable],
    [400, '{"code":"WL-196","message":"PRIVATE"}', Outcome::Unavailable],
    [400, '{"code":"WL-115","message":"PRIVATE"}', Outcome::ServiceError],
    [400, 'WL-195', Outcome::ServiceError],
    [404, '{"code":"WL-195"}', Outcome::Unavailable],
    [429, '{"code":"WL-191"}', Outcome::Throttled],
    [500, '{"code":"WL-100"}', Outcome::Unavailable],
]);

it('redacts all KAS arguments in exception traces', function (string $fault) {
    $factory = new Psr17Factory();
    $http = new FakeHttp('{}');
    $transport = new Transport($http, $factory, clock: static fn () => throw new RuntimeException('PRIVATE'));
    $nip = new Vat('1234563218');
    $date = '2023-07-19';
    [$dateArgument, $confirmation] = match ($fault) {
        'date type' => [[$date], true],
        'swapped' => [true, $date],
        'failed clock' => [$date, true],
    };
    $previous = ini_set('zend.exception_ignore_args', '0');
    try {
        (new KasClient($transport))->status($nip, $dateArgument, $confirmation);
    } catch (TypeError|RuntimeException $error) {
        expect($error)->toBeInstanceOf($fault === 'failed clock' ? RuntimeException::class : TypeError::class)
            ->and($error->getPrevious())->toBeNull()
            ->and($error->getMessage())->not->toContain('PRIVATE');
        $frames = array_filter($error->getTrace(), static fn ($frame) => ($frame['class'] ?? null) === KasClient::class);
        expect($frames)->toHaveCount(1);
        [$subject, $day, $confirmed] = reset($frames)['args'];
        expect($confirmed)->toBeInstanceOf(SensitiveParameterValue::class)
            ->and($confirmed->getValue())->toBe($confirmation)
            ->and($subject)->toBeInstanceOf(SensitiveParameterValue::class)
            ->and($subject->getValue())->toBe($nip)
            ->and($day)->toBeInstanceOf(SensitiveParameterValue::class)
            ->and($day->getValue())->toBe($dateArgument);

        return;
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }
    test()->fail('Expected an invalid argument type or a failed clock.');
})->with(['date type', 'failed clock', 'swapped']);

it('reports a KAS transport failure without a provider response', function () {
    $http = new FakeHttp(new RuntimeException('PRIVATE'));
    $result = (new KasClient($http->transport()))->status(new Vat('1234563218'), '2024-01-31', true);
    ServiceAssertions::assertTransportFailure($result, $http);
});

it('refuses a KAS status without a date echo', function () {
    $http = new FakeHttp(['result' => ['subject' => ['nip' => '1234563218', 'statusCode' => 'C', 'statusVat' => 'Czynny']]]);
    expect((new KasClient($http->transport()))->status(new Vat('1234563218'), '2024-01-31', true)->outcome)->toBe(Outcome::Malformed);
});

it('requires matching echoes before reporting absence from the WL2 list', function (array $fields) {
    $subject = $fields + ['nip' => '1234563218', 'requestedDate' => '29-02-2024', 'statusCode' => 'B'];
    $http = new FakeHttp(['result' => ['subject' => $subject]]);
    $result = (new KasClient($http->transport()))->status(new Vat('1234563218'), '2024-02-29', true);
    expect($result->outcome)->toBe(Outcome::Malformed)->and($result->value)->toBeNull();
})->with([
    [['nip' => '2234567895']],
    [['nip' => 1234563218]],
    [['requestedDate' => '28-02-2024']],
    [['requestedDate' => null]],
    [['statusCode' => null]],
    [['statusCode' => 'unknown']],
    [['statusVat' => 'unknown']],
]);

it('declines a WL2 error envelope even when it also carries a matching subject', function (string $code) {
    $http = new FakeHttp([
        'code' => 'WL-115',
        'message' => 'PRIVATE',
        'result' => ['subject' => ['nip' => '1234563218', 'requestedDate' => '2024-01-31', 'statusCode' => $code]],
    ]);
    $result = (new KasClient($http->transport()))->status(new Vat('1234563218'), '2024-01-31', true);
    expect($result->outcome)->toBe(Outcome::Malformed)->and($result->value)->toBeNull();
})->with(['B', 'N', 'C', 'Z']);
