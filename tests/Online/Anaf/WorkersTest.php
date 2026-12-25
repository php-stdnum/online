<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Stdnum\Online\Anaf\AnafClient;
use Stdnum\Online\Anaf\FileGate;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\RO\Vat;
use Stdnum\Tests\Online\Anaf\ChildProcess;
use Stdnum\Tests\Online\FakeHttp;

/**
 * Release all workers at once. The admitted worker stays in flight until every
 * other worker has answered. Returns its send interval, or null when it does not finish.
 *
 * @return array{int, int}|null
 */
function anafWave(string $file, int $count, string $end = 'finish', bool $strict = false): ?array
{
    $workers = [];
    $deadline = hrtime(true) + 30_000_000_000;
    try {
        for ($i = 0; $i < $count; $i++) {
            $workers[] = new ChildProcess([PHP_BINARY, __DIR__.'/worker.php', $file, $i % 2 ? 'batch' : 'single', $strict ? 'strict' : ''], $deadline);
        }
        foreach ($workers as $worker) {
            expect($worker->line())->toBe('ready');
        }
        foreach ($workers as $worker) {
            $worker->send('go');
        }
        $admitted = [];
        foreach ($workers as $worker) {
            $reply = $worker->line();
            if ($reply === 'sending') {
                $admitted[] = $worker;
            } else {
                expect($reply)->toBe('["local_throttle",null]');
            }
        }
        expect($admitted)->toHaveCount(1);
        if ($end === 'kill') {
            return null;
        }
        $admitted[0]->send($end);
        [$outcome, $interval] = json_decode($admitted[0]->line(), true, flags: JSON_THROW_ON_ERROR);
        expect($outcome)->toBeIn($end === 'break' ? ['gate_failure'] : ['found', 'not_found']);
        foreach ($workers as $worker) {
            $worker->finish();
        }

        return $interval;
    } finally {
        ChildProcess::stopAll($workers);
    }
}

beforeEach(function () {
    $this->directory = realpath(sys_get_temp_dir()).'/anaf-'.bin2hex(random_bytes(12));
    mkdir($this->directory, 0700);
    $this->file = $this->directory.'/quota';
    expect(FileGate::initialize($this->file))->toBeTrue();
});

afterEach(function () {
    @unlink($this->file);
    rmdir($this->directory);
});

it('bounds worker replies and termination and reaps the whole group on failure', function (string $code, bool $waitForExit) {
    $workers = [];
    $deadline = hrtime(true) + 30_000_000_000;
    try {
        $workers[] = new ChildProcess([PHP_BINARY, '-r', 'echo "ready\n"; '.$code], $deadline);
        $workers[] = new ChildProcess([PHP_BINARY, '-r', 'echo "ready\n"; sleep(60);'], $deadline);
        foreach ($workers as $worker) {
            expect($worker->line())->toBe('ready');
        }

        // The short timeout measures a blocked read or exit, excluding PHP startup.
        $start = hrtime(true);
        $workers[0]->shortenDeadline($start + 500_000_000);
        expect(function () use ($workers, $waitForExit) {
            if (! $waitForExit) {
                $workers[0]->line();
            }
            $workers[0]->finish();
        })->toThrow(RuntimeException::class, $waitForExit ? 'Worker exit timed out.' : 'Worker response timed out.');
    } finally {
        ChildProcess::stopAll($workers);
    }
    expect(hrtime(true) - $start)->toBeLessThan(5_000_000_000);
})->with([
    'silent' => ['sleep(60);', false],
    'partial line' => ['echo "rea"; sleep(60); echo "dy\n";', false],
    'delayed exit' => ['sleep(60);', true],
]);

it('admits only one of four concurrent workers and enforces the cooldown after they exit', function () {
    $first = anafWave($this->file, 4);
    // Attempts inside the cooldown are refused by new processes too.
    $client = new AnafClient((new FakeHttp())->transport(), new FileGate($this->file));
    if (hrtime(true) - $first[1] < 900_000_000) {
        expect($client->lookup(new Vat('19'), '2024-02-29', true)->outcome)->toBe(Outcome::LocalThrottle);
    }
    usleep(1_010_000);
    $next = anafWave($this->file, 4);
    expect($next[0] - $first[1])->toBeGreaterThanOrEqual(1_000_000_000);
});

it('stays closed after a worker dies while its request is in flight', function () {
    expect(anafWave($this->file, 2, 'kill'))->toBeNull()
        ->and(file_get_contents($this->file))->toBe('pending');
    usleep(1_010_000);
    $http = new FakeHttp();
    $client = new AnafClient($http->transport(), new FileGate($this->file));
    expect($client->lookup(new Vat('19'), '2024-02-29', true)->outcome)->toBe(Outcome::GateFailure)
        ->and($http->requests)->toBe([]);
});

it('stops the other processes when a strict call breaks off', function () {
    expect(anafWave($this->file, 3, 'break', strict: true))->toBeNull()
        ->and(file_get_contents($this->file))->toBe('pending');
    $http = new FakeHttp();
    $client = new AnafClient($http->transport(), new FileGate($this->file));
    expect($client->lookup(new Vat('19'), '2024-02-29', true)->outcome)->toBe(Outcome::GateFailure)
        ->and($http->requests)->toBe([]);
});

it('closes the budget descriptor when a child starts another program during dispatch', function () {
    $workers = [];
    $tick = 0;
    $gate = new FileGate($this->file, static function () use (&$tick) {
        return $tick;
    });
    $reply = new Result('Example', new DateTimeImmutable(), Outcome::NotFound);
    try {
        $first = $gate->dispatch(static function () use (&$workers, $reply) {
            $worker = new ChildProcess([PHP_BINARY, '-r', 'echo "ready\n"; fgets(STDIN);'], hrtime(true) + 10_000_000_000);
            $workers[] = $worker;
            expect($worker->line())->toBe('ready');

            return $reply;
        });
        expect($first)->toBe($reply)
            ->and($gate->dispatch(fn () => $reply))->toBe(1);
        $tick = 1_000_000_000;
        expect($gate->dispatch(fn () => $reply))->toBe($reply);
        $workers[0]->send('finish');
        $workers[0]->finish();
    } finally {
        ChildProcess::stopAll($workers);
    }
});
