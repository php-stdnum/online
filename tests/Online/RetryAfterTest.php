<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\Online\Internal\RetryAfter;
use Stdnum\Online\Outcome;
use Stdnum\Tests\Online\FakeHttp;

// RFC 9110 §§5.6.7 and 10.2.3. The fake clock is 2026-06-15 12:00:00 UTC.
// Intervals independently calculated by subtracting UTC calendar instants.
it('reads Retry-After seconds and all three HTTP dates without retrying', function (string $header, ?int $seconds): void {
    $http = new FakeHttp(new Response(429, ['Retry-After' => $header]));
    $result = $http->transport()->json('Example', 'https://example.invalid/', fn ($root) => $root, 32);

    expect($result->outcome)->toBe(Outcome::Throttled)
        ->and($result->retryAfterSeconds)->toBe($seconds)
        ->and($http->requests)->toHaveCount(1);
})->with([
    ['00012', 12],
    ['0', 0],
    ['Mon, 15 Jun 2026 12:00:12 GMT', 12],
    ['Monday, 15-Jun-26 12:00:12 GMT', 12],
    ['Mon Jun 15 12:00:12 2026', 12],
    ['Tue Jul  7 01:02:03 2026', 1861323],
    ['Tue Jul 07 01:02:03 2026', 1861323],
    ['Sunday, 06-Nov-94 08:49:37 GMT', 0],
    ['Sunday, 15-Jun-70 12:00:00 GMT', 1388534400],
    ['Monday, 15-Jun-76 12:00:00 GMT', 1577923200],
    // More than fifty years ahead. Interpret 76 as 1976 before checking the weekday.
    ['Tuesday, 15-Jun-76 12:00:01 GMT', 0],
    ['Monday, 15-Jun-76 12:00:01 GMT', null],
    ['Mon, 15 Jun 2026 12:00:12 UTC', null],
    ['Monday, 15-Jun-26 24:00:00 GMT', null],
    ['Tue Jun 15 12:00:12 2026', null],
    ['Tue Jul 7 01:02:03 2026', null],
    ['Sun, 31 Feb 2026 12:01:00 GMT', null],
    ['Monday, 15-Xxx-26 12:00:12 GMT', null],
    ['-1', null],
    ['1.5', null],
]);

it('never counts a delay backwards from a past date', function () {
    $now = new DateTimeImmutable('2026-06-15T12:00:12Z');
    expect(RetryAfter::seconds('Mon, 15 Jun 2026 12:00:00 GMT', $now))->toBe(0)
        ->and(RetryAfter::seconds('Mon, 15 Jun 2026 12:00:13 GMT', $now))->toBe(1);
});

// A proxy may append a second field or combine both into one. Keep the
// longest usable interval even when another field cannot be interpreted.
it('takes the longest delay from separate or combined Retry-After fields', function (array $headers, ?int $seconds): void {
    $http = new FakeHttp(new Response(429, $headers === [] ? [] : ['Retry-After' => $headers]));
    $result = $http->transport()->json('Example', 'https://example.invalid/', fn ($root) => $root, 32);

    expect($result->outcome)->toBe(Outcome::Throttled)
        ->and($result->retryAfterSeconds)->toBe($seconds)
        ->and($http->requests)->toHaveCount(1);
})->with([
    'absent' => [[], null],
    'empty' => [[''], null],
    'unusable' => [['never', 'later'], null],
    'zero' => [['bad', '0'], 0],
    'repeated' => [['3', '3'], 3],
    'later field wins' => [['1', '3'], 3],
    'earlier field wins' => [['45', '2'], 45],
    'malformed first' => [['unknown', '7'], 7],
    'malformed last' => [['7', 'unknown'], 7],
    'no space' => [['2,4'], 4],
    'optional whitespace' => [["\t1 ,\t 4\t, , 2 "], 4],
    'mixed' => [['3, 10', '5, 6'], 10],
    'date after seconds' => [['2, Mon, 15 Jun 2026 12:00:12 GMT'], 12],
    'date before seconds' => [['Monday, 15-Jun-26 12:00:03 GMT, 9'], 9],
    'two dates' => [['Mon, 15 Jun 2026 12:00:12 GMT, Monday, 15-Jun-26 12:00:18 GMT'], 18],
    'three formats' => [['Mon, 15 Jun 2026 12:00:05 GMT, Mon Jun 15 12:00:17 2026', 'Monday, 15-Jun-26 12:00:12 GMT'], 17],
    'bad weekday' => [['Tue, 15 Jun 2026 12:00:12 GMT, 2'], 2],
    'invalid date' => [['Mon, 31 Feb 2026 12:00:12 GMT'], null],
    'bad token before seconds' => [['Bad, 7'], 7],
    'unusable date and explicit seconds' => [['Bad, 12 Seconds'], 12],
    'invalid duration' => [['3 minutes', '4.3 seconds'], null],
    'explicit seconds' => [['3 seconds'], 3],
    'explicit second' => [['1 second'], 1],
    'just below maximum' => [['9223372036854775806'], PHP_INT_MAX - 1],
    'maximum' => [['9223372036854775807'], PHP_INT_MAX],
    'just above maximum' => [['9223372036854775808'], PHP_INT_MAX],
    '309 digits' => [[str_repeat('9', 309)], PHP_INT_MAX],
    'combined with a date' => [['Mon, 15 Jun 2026 12:00:12 GMT, '.str_repeat('9', 309)], PHP_INT_MAX],
    'multiple fields' => [['30', str_repeat('9', 4096).' seconds', '5'], PHP_INT_MAX],
    'many leading zeroes' => [[str_repeat('0', 4096).'8'], 8],
    'zeroes only' => [[str_repeat('0', 4096)], 0],
    'overflow' => [['3', '99999999999999999999'], PHP_INT_MAX],
    'padding' => [[str_repeat('0', 32).'12', '0'], 12],
]);
