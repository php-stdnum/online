<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

use Composer\InstalledVersions;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Stdnum\Online\Anaf\AnafClient;
use Stdnum\Online\Anaf\FileGate;
use Stdnum\Online\Outcome;
use Stdnum\Online\Transport;
use Stdnum\RO\Vat;
use Stdnum\Tests\Online\Anaf\ChildProcess;
use Stdnum\Tests\Online\FailingStream;
use Stdnum\Tests\Online\FakeHttp;

beforeEach(function () {
    $this->file = realpath(sys_get_temp_dir()).'/anaf-'.bin2hex(random_bytes(12)).'/budget';
    mkdir(dirname($this->file), 0700);
    expect(FileGate::initialize($this->file))->toBeTrue();
});

afterEach(function () {
    @unlink($this->file);
    rmdir(dirname($this->file));
});

// Every observation comes from a new process. Only the monotonic ticks and HTTP are simulated.
// Each tuple starts with the actual number of sends and reads of the observation clock.
function anafAttempt(string $file, string $method, int $tick, string $scenario = 'success', string $header = '45', bool $strict = false): array
{
    $child = new ChildProcess(
        [PHP_BINARY, __DIR__.'/budget-worker.php', $file, $method, (string) $tick, $scenario, $header, $strict ? 'strict' : ''],
        hrtime(true) + 10_000_000_000,
    );
    try {
        $reply = $child->line();
        $child->finish();

        return json_decode($reply, true, flags: JSON_THROW_ON_ERROR);
    } finally {
        ChildProcess::stopAll([$child]);
    }
}

it('keeps an undated 429 pending across workers until explicit recovery', function (string $method, string $scenario) {
    $next = $method === 'lookup' ? 'batch' : 'lookup';
    $first = anafAttempt($this->file, $method, 0, $scenario);
    $marker = file_get_contents($this->file);
    $early = anafAttempt($this->file, $next, 1_000_000_000);
    expect($early)->toBe([0, 1, 'GateFailure', null])
        ->and($marker)->toBe('pending')
        ->and($first)->toBe([1, 1, 'Online observation clock failed.', null]);
    foreach ([44_999_999_999, 45_000_000_000, 3_600_000_000_000] as $tick) {
        expect(anafAttempt($this->file, $next, $tick))->toBe([0, 1, 'GateFailure', null]);
    }
    expect(file_get_contents($this->file))->toBe('pending');
    // Simulate operator recovery after every worker has exited and the delay has elapsed.
    unlink($this->file);
    expect(FileGate::initialize($this->file))->toBeTrue()
        ->and(anafAttempt($this->file, $next, $tick))->toBe([1, 1, $next === 'lookup' ? 'NotFound' : 'Found', null]);
})->with(['lookup', 'batch'])->with(['once', 'permanent']);

it('shares the entire delay across processes and methods', function (string $method, string $scenario, string $header) {
    $next = $method === 'lookup' ? 'batch' : 'lookup';
    $first = anafAttempt($this->file, $method, 0, $scenario, $header);
    if ($scenario === 'exception') {
        expect($first)->toBe([1, 1, 'TransportError', null]);
        $expiry = 1_000_000_000;
    } else {
        expect($first)->toBe([1, 1, 'Throttled', 45])
            ->and(anafAttempt($this->file, $next, 1_000_000_000))->toBe([0, 1, 'LocalThrottle', 44]);
        $expiry = 45_000_000_000;
    }
    expect(anafAttempt($this->file, $next, $expiry - 1))->toBe([0, 1, 'LocalThrottle', 1])
        ->and(anafAttempt($this->file, $next, $expiry))->toBe([1, 1, $next === 'lookup' ? 'NotFound' : 'Found', null]);
})->with(['lookup', 'batch'])->with([
    ['stable', '45'],
    ['repeated', '45'],
    ['stable', '3, Mon, 15 Jun 2026 12:00:45 GMT'],
    ['stable', '45 seconds'],
    ['broken', 'Mon, 15 Jun 2026 12:00:45 GMT'],
    ['exception', ''],
]);

it('uses UTC only when converting a date to a duration and measures the saved delay monotonically', function (string $header, string $time, int $seconds) {
    $http = new FakeHttp(new Response(429, ['Retry-After' => $header, 'Date' => 'Mon, 15 Jun 2026 12:00:00 GMT']), ['found' => [], 'notFound' => [19]]);
    $factory = new Psr17Factory();
    $tick = 0;
    $now = new DateTimeImmutable("2026-06-15T{$time}:00:00Z");
    $call = function () use ($http, $factory, &$tick, &$now) {
        $gate = new FileGate($this->file, static fn () => $tick);
        $client = new AnafClient(new Transport($http, $factory, $factory, static fn () => $now), $gate);

        return $client->lookup(new Vat('19'), '2024-02-29', true);
    };
    $expected = $header === '45' ? 45 : $seconds;
    expect($call()->retryAfterSeconds)->toBe($expected);
    $now = new DateTimeImmutable('2026-06-17T12:00:00Z');
    $tick = max(1, $expected) * 1_000_000_000 - 1;
    expect($call()->retryAfterSeconds)->toBe(1)->and($http->requests)->toHaveCount(1);
    $now = new DateTimeImmutable('2026-06-14T12:00:00Z');
    ++$tick;
    expect($call()->outcome)->toBe(Outcome::NotFound)->and($http->requests)->toHaveCount(2);
})->with(['45', 'Mon, 15 Jun 2026 12:00:45 GMT', 'Monday, 15-Jun-26 12:00:45 GMT', 'Mon Jun 15 12:00:45 2026'])
    ->with([['12', 45], ['11', 3645], ['13', 0]]);

it('retains the original observation when reading a response fails', function () {
    $factory = new Psr17Factory();
    $http = new FakeHttp(new Response(200, ['Retry-After' => '45'], new FailingStream()));
    $reads = 0;
    $transport = new Transport($http, $factory, $factory, static function () use (&$reads) {
        ++$reads;

        return new DateTimeImmutable('2026-06-15T12:00:00Z');
    });
    $client = new AnafClient($transport, new FileGate($this->file));
    $result = $client->lookup(new Vat('19'), '2024-02-29', true);
    expect($reads)->toBe(1)->and($result->outcome)->toBe(Outcome::TransportError)
        ->and($result->retryAfterSeconds)->toBe(45)->and($http->requests)->toHaveCount(1);
});

it('keeps an extreme wait across processes and monotonic clock resets', function () {
    expect(anafAttempt($this->file, 'batch', 8_000_000_000, 'repeated', '99999999999999999999'))
        ->toBe([1, 1, 'Throttled', PHP_INT_MAX])
        ->and(anafAttempt($this->file, 'lookup', 0))->toBe([0, 1, 'LocalThrottle', PHP_INT_MAX])
        ->and(anafAttempt($this->file, 'batch', 1_000_000_000))->toBe([0, 1, 'LocalThrottle', PHP_INT_MAX - 1]);
});

it('preserves the shared budget when a stream factory is missing', function () {
    $http = new FakeHttp(['found' => [], 'notFound' => [19]]);
    $gate = new FileGate($this->file);
    $client = new AnafClient(new Transport($http, new Psr17Factory()), $gate);
    $id = new Vat('19');
    $date = '2024-02-29';

    expect($client->lookup($id, $date, false)->outcome)->toBe(Outcome::OutOfScope)
        ->and($client->batch([$id, $id], $date, true)->outcome)->toBe(Outcome::OutOfScope);
    $single = $client->lookup($id, $date, true);
    $batch = $client->batch([$id], $date, true);
    expect(file_get_contents($this->file))->toBe('ready')
        ->and($http->requests)->toBe([])
        ->and($single->outcome)->toBe(Outcome::ConfigurationError)
        ->and($single->httpStatus)->toBeNull()
        ->and($batch->outcome)->toBe(Outcome::ConfigurationError)
        ->and($batch->httpStatus)->toBeNull()
        ->and((new AnafClient($http->transport(), $gate))->lookup($id, $date, true)->outcome)->toBe(Outcome::NotFound)
        ->and($http->requests)->toHaveCount(1);
});

it('redacts all ANAF arguments in exception traces', function (string $method, string $fault) {
    $factory = new Psr17Factory();
    $http = new FakeHttp('{}');
    $transport = new Transport($http, $factory, $factory, static fn () => throw new RuntimeException('PRIVATE'));
    $client = new AnafClient($transport, new FileGate($this->file));
    $id = new Vat('4916');
    $date = '2023-07-19';
    [$dateArgument, $confirmation] = match ($fault) {
        'date type' => [[$date], true],
        'swapped' => [true, $date],
        'failed clock' => [$date, true],
    };
    $previous = ini_set('zend.exception_ignore_args', '0');
    try {
        $client->$method($method === 'lookup' ? $id : [$id], $dateArgument, $confirmation);
    } catch (TypeError|RuntimeException $error) {
        expect($error)->toBeInstanceOf($fault === 'failed clock' ? RuntimeException::class : TypeError::class)
            ->and($error->getPrevious())->toBeNull()
            ->and($error->getMessage())->not->toContain('PRIVATE');
        $frames = array_filter($error->getTrace(), static fn ($frame) => ($frame['class'] ?? null) === AnafClient::class);
        expect($frames)->not->toBeEmpty();
        foreach ($frames as $frame) {
            [$subject, $day, $confirmed] = $frame['args'];
            expect($confirmed)->toBeInstanceOf(SensitiveParameterValue::class)
                ->and($confirmed->getValue())->toBe($confirmation)
                ->and($subject)->toBeInstanceOf(SensitiveParameterValue::class)
                ->and($subject->getValue())->toBe($frame['function'] === 'lookup' ? $id : [$id])
                ->and($day)->toBeInstanceOf(SensitiveParameterValue::class)
                ->and($day->getValue())->toBe($dateArgument);
        }

        return;
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }
    test()->fail('Expected an invalid argument type or a failed clock.');
})->with(['lookup', 'batch'])->with(['date type', 'failed clock', 'swapped']);

it('reports a failed completion with the provider delay and keeps later workers out', function (string $fault) {
    unlink($this->file);
    $child = new ChildProcess([PHP_BINARY, __DIR__.'/gate-fault.php', $this->file, $fault], hrtime(true) + 10_000_000_000);
    try {
        $reply = json_decode($child->line(), true, flags: JSON_THROW_ON_ERROR);
        $child->finish();
    } finally {
        ChildProcess::stopAll([$child]);
    }

    expect($reply)->toBe([1, 'GateFailure', 429, 60, '2026-06-15T12:00:00+00:00'])
        ->and(anafAttempt($this->file, 'batch', PHP_INT_MAX))->toBe([0, 1, 'GateFailure', null]);
})->with(['final write', 'final flush', 'final sync']);

it('refuses a budget outside the paths allowed to PHP without printing its path', function () {
    $package = dirname(__DIR__, 3);
    // Composer can install the core as a symbolic link, and PHP checks where it leads.
    $core = realpath((string) InstalledVersions::getInstallPath('php-stdnum/php-stdnum'));
    $allowed = implode(PATH_SEPARATOR, [$package.'/src', $package.'/tests', $package.'/vendor', $core]);
    $command = [
        PHP_BINARY, '-d', 'open_basedir='.$allowed, '-d', 'display_errors=1', '-d', 'error_reporting=-1',
        __DIR__.'/budget-worker.php', $this->file, 'lookup', (string) PHP_INT_MAX, 'success', '', '',
    ];
    exec(implode(' ', array_map(escapeshellarg(...), $command)).' 2>&1', $output, $exit);
    expect($output)->toBe(['[0,1,"GateFailure",null]'])->and($exit)->toBe(0);
});

// StrictGate comes from the guide. PSR-18 has no status or header for a call that ends in an exception.
it('stays closed for every process after a strict call with an unknown wait', function (string $scenario) {
    expect(anafAttempt($this->file, 'lookup', 0, $scenario, 'soon', strict: true))->toBe([1, 1, 'GateFailure', null])
        ->and(file_get_contents($this->file))->toBe('pending')
        ->and(anafAttempt($this->file, 'batch', PHP_INT_MAX, strict: true))->toBe([0, 1, 'GateFailure', null])
        ->and(anafAttempt($this->file, 'lookup', PHP_INT_MAX))->toBe([0, 1, 'GateFailure', null]);
    unlink($this->file);
    expect(FileGate::initialize($this->file))->toBeTrue()
        ->and(anafAttempt($this->file, 'lookup', 0, strict: true))->toBe([1, 1, 'NotFound', null]);
})->with(['no reply' => 'exception', 'no usable delay' => 'throttled']);

it('reopens after a strict call with a known wait', function (string $scenario, string $header, string $outcome, ?int $delay) {
    $wait = ($delay ?? 1) * 1_000_000_000;
    expect(anafAttempt($this->file, 'lookup', 0, $scenario, $header, strict: true))->toBe([1, 1, $outcome, $delay])
        ->and(anafAttempt($this->file, 'lookup', $wait - 1, strict: true))->toBe([0, 1, 'LocalThrottle', 1])
        ->and(anafAttempt($this->file, 'lookup', $wait, strict: true))->toBe([1, 1, 'NotFound', null]);
})->with([
    'reply' => ['success', '', 'NotFound', null],
    'throttled' => ['throttled', '45', 'Throttled', 45],
    'throttled with a broken body' => ['broken', '45', 'Throttled', 45],
    'accepted with a broken body' => ['cut', '', 'TransportError', null],
]);
