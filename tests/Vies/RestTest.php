<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Stdnum\EU\Vat;
use Stdnum\Online\Outcome;
use Stdnum\Online\Transport;
use Stdnum\Online\VerificationVerdict;
use Stdnum\Online\Vies\ViesClient;
use Stdnum\Tests\Online\FakeHttp;

// European Commission, SDEV-VoW-EIS v1.21, sections 3 and 4, and
// https://ec.europa.eu/assets/taxud/vow-information/swagger_publicVAT.yaml
it('posts only the national VAT and country to the public VIES service', function (bool $valid) {
    $http = new FakeHttp([
        'countryCode' => 'EL', 'vatNumber' => '060000009', 'valid' => $valid,
        'requestDate' => '2026-03-29T04:05:06.123+03:00', 'name' => 'Δοκιμή',
    ]);
    $result = (new ViesClient($http->transport(), includeTraderInfo: true))->verify(new Vat('GR060000009'));
    expect($http->requests)->toHaveCount(1);
    $request = $http->requests[0];
    expect($request->getMethod())->toBe('POST')
        ->and((string) $request->getUri())->toBe('https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number')
        ->and($request->getHeaderLine('Content-Type'))->toBe('application/json')
        ->and(json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR))
        ->toBe(['countryCode' => 'EL', 'vatNumber' => '060000009'])
        ->and($result->verdict)->toBe($valid ? VerificationVerdict::Positive : VerificationVerdict::Negative)
        ->and($result->trader?->name)->toBe($valid ? 'Δοκιμή' : null)
        ->and($result->observedAt->format('c'))->toBe('2026-06-15T12:00:00+00:00');
})->with([true, false]);

it('requires a stream factory and a locally valid VAT before dispatch', function () {
    $http = new FakeHttp();
    $vies = new ViesClient(new Transport($http, new Psr17Factory()));
    expect(Vat::tryParse('DEbad'))->toBeNull()
        ->and($vies->verify(new Vat('DE135792460'))->reason)->toBe(Outcome::ConfigurationError)
        ->and($http->requests)->toBe([]);
});

it('declines ambiguous replies even with a matching registration flag', function (array $changes) {
    foreach ([true, false] as $valid) {
        $http = new FakeHttp($changes + ['countryCode' => 'DE', 'vatNumber' => '135792460', 'valid' => $valid]);
        $result = (new ViesClient($http->transport()))->verify(new Vat('DE135792460'));
        expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
            ->and($result->trader)->toBeNull();
    }
})->with([
    [['countryCode' => 'FR']], [['vatNumber' => '246813573']], [['vatNumber' => 135792460]],
    [['actionSucceed' => false]], [['actionSucceed' => null]], [['errorWrappers' => null]],
    [['error' => 'TIMEOUT']], [['isValid' => true]], [['userError' => 'INVALID']],
    [['errorWrappers' => [['error' => 'MS_UNAVAILABLE'], ['error' => 'TIMEOUT']]]],
]);

it('recognizes error wrappers even when VIES returns HTTP 200', function (string $code, Outcome $reason) {
    $body = json_encode(['actionSucceed' => false, 'errorWrappers' => [['error' => $code]]], JSON_THROW_ON_ERROR);
    $http = new FakeHttp(new Response(200, ['Retry-After' => '18'], $body));
    $result = (new ViesClient($http->transport()))->verify(new Vat('DE135792460'));
    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($result->reason)->toBe($reason)->and($result->retryAfterSeconds)->toBe(18)
        ->and($http->requests)->toHaveCount(1);
})->with([
    ['INVALID_INPUT', Outcome::ServiceError], ['VAT_BLOCKED', Outcome::AccessDenied],
    ['IP_BLOCKED', Outcome::AccessDenied], ['MS_MAX_CONCURRENT_REQ', Outcome::Throttled],
    ['GLOBAL_MAX_CONCURRENT_REQ', Outcome::Throttled], ['MS_UNAVAILABLE', Outcome::Unavailable],
    ['TIMEOUT', Outcome::Timeout], ['NEW_CODE', Outcome::Unavailable],
]);

it('rejects undocumented verdict shapes and unusable bodies', function (string $reply, Outcome $reason) {
    $http = new FakeHttp($reply);
    $answer = (new ViesClient($http->transport()))->verify(new Vat('DE135792460'));
    expect($answer->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($answer->reason)->toBe($reason)->and($answer->trader)->toBeNull();
})->with([
    ['', Outcome::Malformed], ['[]', Outcome::Malformed], ['{"countryCode":"DE",', Outcome::Malformed],
    ['{"actionSucceed":false,"errorWrappers":[]}', Outcome::Unavailable],
    ['{"errorWrappers":[{}]}', Outcome::Unavailable],
    ['{"countryCode":"DE","vatNumber":"135792460","valid":true,"errors":[]}', Outcome::Malformed],
    ['{"countryCode":"DE","vatNumber":"135792460","valid":false,"actionSucceed":"yes"}', Outcome::Malformed],
]);

it('keeps documented HTTP errors separate from registration', function (int $status, string $code, Outcome $reason) {
    $error = json_encode(['actionSucceed' => false, 'errorWrappers' => [['error' => $code]]], JSON_THROW_ON_ERROR);
    $http = new FakeHttp(new Response($status, [], $error));
    $answer = (new ViesClient($http->transport()))->verify(new Vat('DE135792460'));
    expect($answer->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($answer->reason)->toBe($reason)->and($answer->httpStatus)->toBe($status);
})->with([
    [400, 'VOW-ERR-11', Outcome::ServiceError], [400, 'VOW-ERR-2500', Outcome::ServiceError],
    [400, 'VOW-ERR-2600', Outcome::ServiceError], [400, 'VOW-ERR-2700', Outcome::ServiceError],
    [500, 'IO_ERROR', Outcome::Unavailable], [500, 'TECHNICAL_ERROR', Outcome::Unavailable],
]);
