<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\Contract\NationalVatNumber;
use Stdnum\EU\Vat;
use Stdnum\Online\Outcome;
use Stdnum\Online\VerificationVerdict;
use Stdnum\Online\Vies\ViesClient;
use Stdnum\Tests\Online\FakeHttp;

it('refuses an unregistered national type without inspecting its number', function () {
    $number = $this->createMock(NationalVatNumber::class);
    $number->expects($this->never())->method('value');
    $http = new FakeHttp();
    $client = new ViesClient($http->transport());
    $result = $client->verify($number);
    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($result->reason)->toBe(Outcome::OutOfScope)->and($http->requests)->toBe([])
        ->and(fn () => $client->verify(new Stdnum\CH\Vat('CHE123456788IVA')))->toThrow(TypeError::class)
        ->and($http->requests)->toBe([]);
});

it('preserves Irish punctuation and leading zeros in the JSON string', function (string $number) {
    $http = new FakeHttp(['countryCode' => 'IE', 'vatNumber' => $number, 'valid' => true]);
    $result = (new ViesClient($http->transport()))->verify(new Vat('IE'.$number));
    expect($result->verdict)->toBe(VerificationVerdict::Positive)
        ->and(json_decode((string) $http->requests[0]->getBody())->vatNumber)->toBe($number)
        ->and($http->requests[0]->getHeaderLine('Accept-Encoding'))->toBe('identity');
})->with(['0+12345S', '0*12345S']);

it('keeps transport uncertainty and conflicting replies out of VAT verdicts', function (int $status, array $headers, string $body, Outcome $reason) {
    $http = new FakeHttp(new Response($status, ['Retry-After' => '31'] + $headers, $body));
    $result = (new ViesClient($http->transport()))->verify(new Vat('GR060000009'));
    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)->and($result->reason)->toBe($reason)
        ->and($result->httpStatus)->toBe($status)->and($result->retryAfterSeconds)->toBe(31)
        ->and($result->trader)->toBeNull()->and($http->requests)->toHaveCount(1)
        ->and((string) $http->requests[0]->getBody())->toBe('{"countryCode":"EL","vatNumber":"060000009"}');
})->with([
    [200, [], '{"valid":false,"valid":true}',Outcome::Malformed],
    [200, [], '{"valid":false,"vatNumber":"OTHER"}',Outcome::Malformed],
    [200, [], '{"valid":true,"countryCode":"EL","vatNumber":"060000009","originalVatNumber":"OTHER"}',Outcome::Malformed],
    [200, [], '{"valid":true,"countryCode":"FR"}',Outcome::Malformed],
    [200, [], '{"actionSucceed":false,"valid":false}',Outcome::Unavailable],
    [200, [], '{"actionSucceed":false,"valid":true}',Outcome::Unavailable],
    [200, [], '{"valid":true,"errorWrappers":[{"error":"MS_UNAVAILABLE"}]}',Outcome::Unavailable],
    [200, [], '{"actionSucceed":"yes","valid":true}',Outcome::Malformed],
    [200, [], '{"valid":false}',Outcome::Malformed],
    [200, [], '{"valid":true,"errorWrappers":[{"error":"TIMEOUT"}]}',Outcome::Timeout],
    [200, [], '{"valid":false,"errorWrappers":[{"error":"SERVER_BUSY"}]}',Outcome::Throttled],
    [200, [], '{"valid":false,"errorWrappers":[{"error":"MS_UNAVAILABLE"}]}',Outcome::Unavailable],
    [200, ['Content-Length' => '42'], '{"valid":true}',Outcome::Unavailable],
    [200, ['Content-Encoding' => 'gzip'], '{"valid":true}',Outcome::Unavailable],
    [301, [], '{"valid":true}',Outcome::Redirect],
    [403, [], '{"valid":true}',Outcome::AccessDenied],
    [404, [], '{"valid":false}',Outcome::Unavailable],
    [429, [], '{"valid":true}',Outcome::Throttled],
    [500, [], '{"valid":true}',Outcome::Unavailable],
]);

// Synthetic future-date specimens from the core national VAT test vectors.
// The reference day used by the caller must survive the move to the HTTP boundary.
it('uses the existing temporal subject without a second parse', function (string $iso, string $digits, string $class) {
    $day = new DateTimeImmutable('2100-01-01');
    expect($class::isValid($digits, now: new DateTimeImmutable('2026-01-01')))->toBeFalse();
    $national = new $class($digits, now: $day);
    $eu = new Vat($iso.$digits, now: $day);
    $reply = ['countryCode' => $iso, 'vatNumber' => $digits, 'valid' => true];
    $http = new FakeHttp($reply, $reply);
    $client = new ViesClient($http->transport());
    foreach ([$national, $eu] as $i => $subject) {
        expect($client->verify($subject)->verdict)->toBe(VerificationVerdict::Positive)
            ->and($http->requests[$i]->getMethod())->toBe('POST')
            ->and($http->requests[$i]->getHeaderLine('Accept'))->toBe('application/json')
            ->and((string) $http->requests[$i]->getUri())->toBe('https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number')
            ->and(json_decode((string) $http->requests[$i]->getBody(), true))->toBe(['countryCode' => $iso, 'vatNumber' => $digits]);
    }
})->with([
    ['BG', '7542015571', Stdnum\BG\Vat::class],
    ['CZ', '3001011233', Stdnum\CZ\Vat::class],
    ['LV', '01019920005', Stdnum\LV\Vat::class],
]);

it('rejects duplicate verdict keys even when the colon follows whitespace', function (string $space) {
    $body = '{"countryCode":"IT","vatNumber":"70000000011","valid":false,"\u0076alid"'.$space.':true}';
    $result = (new ViesClient((new FakeHttp($body))->transport()))->verify(new Vat('IT70000000011'));

    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($result->reason)->toBe(Outcome::Malformed);
})->with([' ', "\t", "\r", "\n"]);

it('requires a JSON boolean for the VIES verdict', function (mixed $flag) {
    $http = new FakeHttp(['countryCode' => 'IT', 'vatNumber' => '70000000011', 'valid' => $flag]);
    $result = (new ViesClient($http->transport()))->verify(new Vat('IT70000000011'));

    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($result->reason)->toBe(Outcome::Malformed);
})->with([['false'], ['true'], [1], [[true]]]);

it('keeps VIES errors separate from registration verdicts', function (string $code, Outcome $reason) {
    $vat = new Vat('IT70000000011');

    foreach ([false, true] as $flag) {
        $http = new FakeHttp(['countryCode' => 'IT', 'vatNumber' => '70000000011', 'valid' => $flag, 'errorWrappers' => [['error' => $code]]]);
        $result = (new ViesClient($http->transport()))->verify($vat);
        expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
            ->and($result->reason)->toBe($reason);
    }
})->with([
    ['MS_MAX_CONCURRENT_REQ', Outcome::Throttled],
    ['MS_MAX_CONCURRENT_REQ_TIME', Outcome::Throttled],
    ['GLOBAL_MAX_CONCURRENT_REQ', Outcome::Throttled],
    ['GLOBAL_MAX_CONCURRENT_REQ_TIME', Outcome::Throttled],
    ['SERVER_BUSY', Outcome::Throttled],
    ['MS_UNAVAILABLE', Outcome::Unavailable],
    ['SERVICE_UNAVAILABLE', Outcome::Unavailable],
    ['FUTURE_CODE', Outcome::Unavailable],
    ['IP_BLOCKED', Outcome::AccessDenied],
    ['VAT_BLOCKED', Outcome::AccessDenied],
    ['INVALID_INPUT', Outcome::ServiceError],
    ['INVALID_REQUESTER_INFO', Outcome::ServiceError],
    ['INVALID_REQUESTER_MS', Outcome::ServiceError],
    ['INVALID_REQUESTER_VAT_NUMBER', Outcome::ServiceError],
]);
