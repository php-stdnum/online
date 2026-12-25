<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Anaf;

use Nyholm\Psr7\Response;
use Stdnum\RO\Vat;
use Stdnum\Tests\Online\FakeHttp;

require dirname(__DIR__, 3).'/vendor/autoload.php';

// These function doubles are visible only inside this child process.
function fwrite($stream, string $bytes): int|false
{
    static $calls = 0;
    if (++$calls === 3 && $GLOBALS['scenario'] === 'final write') {
        return false;
    }

    return \fwrite($stream, $bytes);
}

// A full disk can surface only when buffered bytes reach the kernel.
function fflush($stream): bool
{
    static $calls = 0;

    return ++$calls === 3 && $GLOBALS['scenario'] === 'final flush' ? false : \fflush($stream);
}

function fsync($stream): bool
{
    static $calls = 0;
    ++$calls;
    // The first synchronization provisions the budget. The second reserves the send.
    if (($calls === 2 && $GLOBALS['scenario'] === 'sync failure') ||
        ($calls === 3 && $GLOBALS['scenario'] === 'final sync')) {
        return false;
    }

    return \fsync($stream);
}

function stream_get_contents($stream, int $length): string|false
{
    // Simulate a short read at a valid prefix of an invalid state.
    return \stream_get_contents($stream, $GLOBALS['scenario'] === 'short read' ? 5 : $length);
}

[, $path, $scenario] = $argv;
if (! FileGate::initialize($path)) {
    exit(2);
}
if ($scenario === 'short read' || $scenario === 'corrupt') {
    file_put_contents($path, 'readyX');
}
$final = str_starts_with($scenario, 'final ');
$http = new FakeHttp($final ? new Response(429, ['Retry-After' => '60']) : ['found' => [], 'notFound' => [19]]);
$client = new AnafClient($http->transport(), new FileGate($path));
$result = $client->lookup(new Vat('19'), '2024-02-29', true);
$observation = [count($http->requests), $result->outcome->name];
if ($final) {
    array_push($observation, $result->httpStatus, $result->retryAfterSeconds, $result->observedAt->format(DATE_ATOM));
}
echo json_encode($observation, JSON_THROW_ON_ERROR), "\n";
