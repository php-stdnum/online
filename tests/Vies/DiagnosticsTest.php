<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Stdnum\EU\Vat;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\VerificationResult;
use Stdnum\Online\VerificationVerdict;
use Stdnum\Online\Vies\TraderInfo;
use Stdnum\Online\Vies\ViesClient;
use Stdnum\Tests\Online\FakeHttp;
use Stdnum\Tests\Vies\Support\InMemoryCache;

it('reports a cached verification without retaining the subject in the result', function () {
    $result = new VerificationResult(
        'Register',
        new DateTimeImmutable('2026-06-15T14:00:07+02:00'),
        VerificationVerdict::Positive,
        httpStatus: 200,
        retryAfterSeconds: 17,
        fromCache: true,
    );
    expect(array_keys(get_object_vars($result)))->toBe([
        'source', 'observedAt', 'verdict', 'reason', 'httpStatus', 'retryAfterSeconds', 'trader', 'fromCache',
    ])->and(json_decode(json_encode($result, JSON_THROW_ON_ERROR), true))->toBe([
        'source' => 'Register',
        'observedAt' => '2026-06-15T12:00:07Z',
        'verdict' => 'positive',
        'reason' => null,
        'httpStatus' => 200,
        'retryAfterSeconds' => 17,
        'fromCache' => true,
    ]);
});

it('refuses trader data without a positive verdict', function (VerificationVerdict $verdict, ?Outcome $reason) {
    expect(fn () => new VerificationResult(
        'Register',
        new DateTimeImmutable('@0'),
        $verdict,
        $reason,
        200,
        trader: new TraderInfo('PRIVATE', null),
    ))->toThrow(InvalidArgumentException::class, 'Inconsistent verification details.');
})->with([
    [VerificationVerdict::Negative, null],
    [VerificationVerdict::Undetermined, Outcome::Malformed],
]);

it('shows only operational details in native result dumps', function () {
    $now = new DateTimeImmutable('@0');
    $check = new VerificationResult('Register', $now, VerificationVerdict::Undetermined, Outcome::Throttled, 429, 17);
    $lookup = new Result('Register', $now, Outcome::Found, (object) ['name' => 'PRIVATE'], 200, 19);
    foreach ([$check, $lookup] as $result) {
        $dump = print_r($result, true);
        expect($dump)->toContain((string) $result->httpStatus, (string) $result->retryAfterSeconds)
            ->not->toContain('PRIVATE');
    }
    expect(print_r($check, true))->toContain('undetermined', 'throttled')
        ->and(print_r($lookup, true))->toContain('found');
});

it('keeps trader details, identifiers and secrets out of routine diagnostics', function () {
    $http = new FakeHttp(['countryCode' => 'IT', 'vatNumber' => '70000000011', 'valid' => true, 'name' => 'PRIVATE', 'address' => 'STREET']);
    $client = new ViesClient($http->transport(), new InMemoryCache(), 'example-secret', includeTraderInfo: true, cacheTraderInfo: true);
    $result = $client->verify(new Vat('IT70000000011'));
    expect($result->trader?->name)->toBe('PRIVATE')
        ->and($result->trader?->address)->toBe('STREET')
        ->and(var_export($client, true))->not->toContain('example-secret')
        ->and(print_r($client, true))->not->toContain('VerdictCache');

    ob_start();
    try {
        var_dump($client, $result, $result->trader);
        $dump = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    expect($dump)->toContain('positive');
    $printed = print_r([$client, $result, $result->trader], true);
    $json = json_encode([$client, $result], JSON_THROW_ON_ERROR);
    foreach (['PRIVATE', 'STREET', '70000000011', 'example-secret'] as $fragment) {
        expect($printed)->not->toContain($fragment)
            ->and($dump)->not->toContain($fragment)
            ->and($json)->not->toContain($fragment);
    }
});

it('redacts a cache secret passed in the wrong argument of a strict call', function (string $option) {
    $previous = ini_set('zend.exception_ignore_args', '0');
    try {
        $transport = (new FakeHttp())->transport();
        new ViesClient($transport, new InMemoryCache(), '60', ...[$option => 'example-secret']);
        test()->fail('The option accepted a string.');
    } catch (TypeError $error) {
        $args = $error->getTrace()[0]['args'];
        $position = array_key_last($args);
        expect($args[$position])->toBeInstanceOf(SensitiveParameterValue::class)
            ->and($args[$position]->getValue())->toBe('example-secret')
            ->and($error->getTraceAsString())->not->toContain('example-secret');
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }
})->with(['ttl', 'negativeTtl', 'includeTraderInfo', 'cacheTraderInfo']);
