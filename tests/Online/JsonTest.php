<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Response;
use Stdnum\NO\Organisasjonsnummer;
use Stdnum\Online\Brreg\BrregClient;
use Stdnum\Online\Outcome;
use Stdnum\Tests\Online\FakeHttp;

// Preserve the literal member order and escape sequences on the wire.
it('never accepts a removal from an object with repeated names', function (string $body) {
    $http = new FakeHttp(new Response(410, ['Retry-After' => '42'], $body));
    $result = (new BrregClient($http->transport()))->lookup(new Organisasjonsnummer('987654309'), true);
    expect($result->outcome)->toBe(Outcome::ServiceError)
        ->and($result->value)->toBeNull()
        ->and($result->httpStatus)->toBe(410)
        ->and($result->retryAfterSeconds)->toBe(42);
})->with([
    '{"organisasjonsnummer":"987654317","organisasjonsnummer":"987654309"}',
    '{"organisasjonsnummer":"987654309","organisasjonsnummer":"987654317"}',
    '{"organisasjonsnummer":"987654317","organisasjonsnumm\u0065r":"987654309"}',
]);

it('checks member names within each JSON object before passing a list to its parser', function (string $body, Outcome $expected) {
    $http = new FakeHttp($body);
    $called = false;
    $result = $http->transport()->jsonList('example', 'https://example.invalid/', function (array $rows) use (&$called) {
        $called = true;

        return $rows[0];
    }, 4096);
    expect($result->outcome)->toBe($expected)->and($called)->toBe($expected === Outcome::Found);
})->with([
    'nested duplicate' => ['[{"meta":{"a":1,"a":2}}]', Outcome::Malformed],
    'escaped pair' => ['[{"😀":1,"\uD83D\uDE00":2}]', Outcome::Malformed],
    'escaped quote' => ['[{"a\"":1,"a\u0022":2}]', Outcome::Malformed],
    'empty names' => ['[{"":null,"":null}]', Outcome::Malformed],
    'separate objects' => ['[{"n":{"n":1}},{"n":2}]', Outcome::Found],
    'different names' => ['[{"0":1,"00":2,"A":3,"a":4}]', Outcome::Found],
    'quoted punctuation' => ['[{"a":"} \"a\": [ {","b":"\\\\"}]', Outcome::Found],
    'depth limit' => [str_repeat('[', 64).str_repeat(']', 64), Outcome::Malformed],
]);

it('bounds named members across JSON objects before decoding', function (int $pairs, Outcome $expected) {
    // Colons inside strings do not name members.
    $bytes = '['.str_repeat('{"a":"b:c","d":1},', $pairs).'{}]';
    $http = new FakeHttp($bytes);
    $result = $http->transport()->jsonList('example', 'https://example.invalid/', fn ($items) => $items[0], 1048576);
    expect($result->outcome)->toBe($expected);
})->with([
    [40_000, Outcome::Found],
    [40_001, Outcome::TooLarge],
]);
