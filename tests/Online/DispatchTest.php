<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Stdnum\Tests\Online\Anaf\ChildProcess;

function dispatchObservation(string ...$arguments): array
{
    $child = new ChildProcess([PHP_BINARY, ...$arguments], hrtime(true) + 10_000_000_000);
    try {
        $line = $child->line();
        $child->finish();

        return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    } finally {
        ChildProcess::stopAll([$child]);
    }
}

it('requires a complete ANAF state and a synchronized reservation before sending', function (string $scenario) {
    $directory = realpath(sys_get_temp_dir()).'/anaf-'.bin2hex(random_bytes(12));
    mkdir($directory, 0700);
    $path = $directory.'/budget';
    try {
        [$sends, $outcome] = dispatchObservation(__DIR__.'/Anaf/gate-fault.php', $path, $scenario);
        expect($sends)->toBe($scenario === 'healthy' ? 1 : 0)
            ->and($outcome)->toBe($scenario === 'healthy' ? 'NotFound' : 'GateFailure');
        if ($scenario === 'short read' || $scenario === 'corrupt') {
            expect(file_get_contents($path))->toBe('readyX');
        }
    } finally {
        @unlink($path);
        rmdir($directory);
    }
})->with(['healthy', 'sync failure', 'short read', 'corrupt']);

it('checks for DOM before sending either Swiss request', function (string $method) {
    $call = fn (string $scenario) => dispatchObservation(__DIR__.'/swiss-worker.php', $scenario, $method);
    expect($call('healthy'))->toBe([1, 'Unavailable'])
        ->and($call('no DOM'))->toBe([0, 'ConfigurationError']);
})->with(['verifyAssignment', 'verifyVat']);
