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

it('encodes the national component as one path segment', function (string $number, string $escaped) {
    $http = new FakeHttp(['isValid' => true]);
    $result = (new ViesClient($http->transport()))->verify(new Vat('IE'.$number));
    expect($result->verdict)->toBe(VerificationVerdict::Positive)
        ->and($http->requests[0]->getUri()->getPath())->toEndWith('/IE/vat/'.$escaped)
        ->and($http->requests[0]->getHeaderLine('Accept-Encoding'))->toBe('identity');
})->with([['0+12345S','0%2B12345S'],['0*12345S','0%2A12345S']]);

it('keeps transport uncertainty and conflicting replies out of VAT verdicts', function (int $status, array $headers, string $body, Outcome $reason) {
    $http = new FakeHttp(new Response($status, ['Retry-After' => '31'] + $headers, $body));
    $result = (new ViesClient($http->transport()))->verify(new Vat('GR060000009'));
    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)->and($result->reason)->toBe($reason)
        ->and($result->httpStatus)->toBe($status)->and($result->retryAfterSeconds)->toBe(31)
        ->and($result->trader)->toBeNull()->and($http->requests)->toHaveCount(1)
        ->and($http->requests[0]->getUri()->getPath())->toEndWith('/EL/vat/060000009');
})->with([
    [200, [], '{"isValid":false,"isValid":true}',Outcome::Malformed],
    [200, [], '{"isValid":false,"userError":"INVALID","vatNumber":"OTHER"}',Outcome::Malformed],
    [200, [], '{"isValid":true,"originalVatNumber":"OTHER"}',Outcome::Malformed],
    [200, [], '{"isValid":true,"countryCode":"FR"}',Outcome::Malformed],
    [200, [], '{"actionSucceed":false,"isValid":false,"userError":"INVALID"}',Outcome::Unavailable],
    [200, [], '{"actionSucceed":false,"isValid":true}',Outcome::Unavailable],
    [200, [], '{"isValid":true,"errorWrappers":[{"error":"MS_UNAVAILABLE"}]}',Outcome::Unavailable],
    [200, [], '{"actionSucceed":"yes","isValid":true}',Outcome::Malformed],
    [200, [], '{"isValid":false}',Outcome::Malformed],
    [200, [], '{"isValid":true,"userError":"TIMEOUT"}',Outcome::Timeout],
    [200, [], '{"isValid":false,"userError":"SERVER_BUSY"}',Outcome::Throttled],
    [200, [], '{"isValid":false,"userError":"MS_UNAVAILABLE"}',Outcome::Unavailable],
    [200, ['Content-Length' => '42'], '{"isValid":true}',Outcome::Unavailable],
    [200, ['Content-Encoding' => 'gzip'], '{"isValid":true}',Outcome::Unavailable],
    [301, [], '{"isValid":true}',Outcome::Redirect],
    [403, [], '{"isValid":true}',Outcome::AccessDenied],
    [404, [], '{"isValid":false,"userError":"INVALID"}',Outcome::Unavailable],
    [429, [], '{"isValid":true}',Outcome::Throttled],
    [500, [], '{"isValid":true}',Outcome::Unavailable],
]);

// Synthetic future-date specimens from the core national VAT test vectors.
// The reference day used by the caller must survive the move to the HTTP boundary.
it('uses the existing temporal subject without a second parse', function (string $iso, string $digits, string $class) {
    $day = new DateTimeImmutable('2100-01-01');
    expect($class::isValid($digits, now: new DateTimeImmutable('2026-01-01')))->toBeFalse();
    $national = new $class($digits, now: $day);
    $eu = new Vat($iso.$digits, now: $day);
    $http = new FakeHttp(['isValid' => true], ['isValid' => true]);
    $client = new ViesClient($http->transport());
    foreach ([$national, $eu] as $i => $subject) {
        expect($client->verify($subject)->verdict)->toBe(VerificationVerdict::Positive)
            ->and($http->requests[$i]->getMethod())->toBe('GET')
            ->and($http->requests[$i]->getHeaderLine('Accept'))->toBe('application/json')
            ->and((string) $http->requests[$i]->getUri())->toBe('https://ec.europa.eu/taxation_customs/vies/rest-api/ms/'.$iso.'/vat/'.$digits);
    }
})->with([
    ['BG', '7542015571', Stdnum\BG\Vat::class],
    ['CZ', '3001011233', Stdnum\CZ\Vat::class],
    ['LV', '01019920005', Stdnum\LV\Vat::class],
]);

it('rejects duplicate verdict keys even when the colon follows whitespace', function (string $space) {
    $body = '{"isValid":false,"\u0069sValid"'.$space.':true}';
    $result = (new ViesClient((new FakeHttp($body))->transport()))->verify(new Vat('IT70000000011'));

    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($result->reason)->toBe(Outcome::Malformed);
})->with([' ', "\t", "\r", "\n"]);

it('requires a JSON boolean for the VIES verdict', function (mixed $flag) {
    $http = new FakeHttp(['isValid' => $flag]);
    $result = (new ViesClient($http->transport()))->verify(new Vat('IT70000000011'));

    expect($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($result->reason)->toBe(Outcome::Malformed);
})->with([['false'], ['true'], [1], [[true]]]);

it('keeps VIES errors separate from registration verdicts', function (string $code, Outcome $reason) {
    $vat = new Vat('IT70000000011');

    foreach ([false, true] as $flag) {
        $http = new FakeHttp(['isValid' => $flag, 'userError' => $code]);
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
