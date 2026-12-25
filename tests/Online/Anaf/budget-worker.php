<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Stdnum\Online\Anaf\AnafClient;
use Stdnum\Online\Anaf\FileGate;
use Stdnum\Online\Transport;
use Stdnum\RO\Vat;
use Stdnum\Tests\Online\FailingStream;
use Stdnum\Tests\Online\FakeHttp;

require dirname(__DIR__, 3).'/vendor/autoload.php';

[, $path, $method, $tick, $scenario, $header, $strict] = $argv;
$http = new FakeHttp(match ($scenario) {
    'success' => ['found' => [], 'notFound' => [19]],
    'exception' => new RuntimeException('PRIVATE'),
    'cut' => new Response(200, [], new FailingStream()),
    'repeated' => new Response(429, ['Retry-After' => ['3', $header]]),
    default => new Response(429, ['Retry-After' => $header], $scenario === 'broken' ? new FailingStream() : ''),
});
$reads = 0;
$clock = static function () use (&$reads, $scenario): DateTimeImmutable {
    ++$reads;
    if ($scenario === 'permanent' || ($scenario === 'once' && $reads === 1)) {
        throw new RuntimeException('PRIVATE', previous: new RuntimeException('OMIT'));
    }

    return new DateTimeImmutable('2026-06-15T12:00:00Z');
};
$factory = new Psr17Factory();
$gate = new FileGate($path, static fn () => (int) $tick);
if ($strict !== '') {
    $gate = (require __DIR__.'/strict-gate.php')($gate);
}
$client = new AnafClient(new Transport($http, $factory, $factory, $clock), $gate);
try {
    $id = new Vat('19');
    $result = $client->$method($method === 'lookup' ? $id : [$id], '2024-02-29', true);
    $answer = [$result->outcome->name, $result->retryAfterSeconds];
} catch (RuntimeException $exception) {
    $answer = [$exception->getMessage(), $exception->getPrevious()?->getMessage()];
}

echo json_encode([count($http->requests), $reads, ...$answer], JSON_THROW_ON_ERROR), "\n";
