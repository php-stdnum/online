<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Stdnum\Online\Outcome;
use Stdnum\Online\VerificationResult;
use Stdnum\Online\VerificationVerdict;

it('refuses contradictory verification metadata', function (VerificationVerdict $verdict, ?Outcome $reason, ?int $status, ?int $retry, bool $hit) {
    expect(fn () => new VerificationResult('Register', new DateTimeImmutable(), $verdict, $reason, $status, $retry, fromCache: $hit))
        ->toThrow(InvalidArgumentException::class);
})->with([
    [VerificationVerdict::Positive, Outcome::Throttled, 200, null, false],
    [VerificationVerdict::Negative, Outcome::Unavailable, 200, null, false],
    [VerificationVerdict::Negative, null, 404, null, false],
    [VerificationVerdict::Positive, null, null, null, false],
    [VerificationVerdict::Undetermined, null, 200, null, false],
    [VerificationVerdict::Undetermined, Outcome::Found, 200, null, false],
    [VerificationVerdict::Undetermined, Outcome::NotFound, 200, null, false],
    [VerificationVerdict::Undetermined, Outcome::Malformed, 200, -1, false],
    [VerificationVerdict::Undetermined, Outcome::Timeout, null, null, true],
    [VerificationVerdict::Undetermined, Outcome::Discontinued, null, 10, false],
    [VerificationVerdict::Undetermined, Outcome::Discontinued, 503, null, false],
]);

it('reports a discontinued service without implying a new observation from the provider', function () {
    $result = new VerificationResult('Register', new DateTimeImmutable('2026-04-04T10:00:00+02:00'), VerificationVerdict::Undetermined, Outcome::Discontinued);
    expect(json_decode(json_encode($result, JSON_THROW_ON_ERROR), true))->toBe([
        'source' => 'Register','observedAt' => '2026-04-04T08:00:00Z','verdict' => 'undetermined','reason' => 'discontinued',
        'httpStatus' => null,'retryAfterSeconds' => null,'fromCache' => false,
    ]);
});
