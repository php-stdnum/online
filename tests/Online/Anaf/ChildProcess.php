<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Tests\Online\Anaf;

use RuntimeException;

/** Short line messages over nonblocking pipes. One deadline covers the whole group. */
final class ChildProcess
{
    private $process;
    private array $pipes;

    public function __construct(array $command, private int $deadline)
    {
        $this->process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        if (! is_resource($this->process)) {
            throw new RuntimeException('Cannot start worker.');
        }
        $this->pipes = $pipes;
        foreach ($pipes as $pipe) {
            if (! stream_set_blocking($pipe, false)) {
                self::stopAll([$this]);
                throw new RuntimeException('Cannot configure worker pipe.');
            }
        }
    }

    /** Start a shorter timeout once the worker has signalled readiness. */
    public function shortenDeadline(int $deadline): void
    {
        $this->deadline = min($this->deadline, $deadline);
    }

    public function send(string $line): void
    {
        if (fwrite($this->pipes[0], $line."\n") !== strlen($line) + 1) {
            throw new RuntimeException('Cannot signal worker.');
        }
    }

    public function line(): string
    {
        $line = '';
        while (! str_ends_with($line, "\n")) {
            $read = [$this->pipes[1]];
            $write = $except = null;
            $left = $this->deadline - hrtime(true);
            if ($left <= 0 || stream_select($read, $write, $except, intdiv($left, 1_000_000_000), intdiv($left % 1_000_000_000, 1000)) === 0) {
                throw new RuntimeException('Worker response timed out.');
            }
            $part = fgets($this->pipes[1], 1024);
            if ($part === false || strlen($line) + strlen($part) > 1024) {
                throw new RuntimeException('Invalid worker response.');
            }
            $line .= $part;
        }

        return trim($line);
    }

    public function finish(): void
    {
        while ($this->running()) {
            if (hrtime(true) >= $this->deadline) {
                throw new RuntimeException('Worker exit timed out.');
            }
            usleep(1000);
        }
        $diagnostics = stream_get_contents($this->pipes[2], 4096);
        $exit = proc_close($this->process);
        if ($exit !== 0 || $diagnostics !== '') {
            throw new RuntimeException("Worker exited with code $exit. ".$diagnostics);
        }
    }

    private function running(): bool
    {
        return is_resource($this->process) && proc_get_status($this->process)['running'];
    }

    /** @param list<self> $workers */
    public static function stopAll(array $workers): void
    {
        foreach ($workers as $worker) {
            if ($worker->running()) {
                proc_terminate($worker->process, 9);
            }
        }
        // Never block in proc_close waiting for a worker, even during cleanup.
        $deadline = hrtime(true) + 2_000_000_000;
        do {
            foreach ($workers as $key => $worker) {
                if (! $worker->running()) {
                    if (is_resource($worker->process)) {
                        proc_close($worker->process);
                    }
                    unset($workers[$key]);
                }
            }
            if ($workers === []) {
                return;
            }
            usleep(1000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException('Worker cleanup timed out.');
    }
}
