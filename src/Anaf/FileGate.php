<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Anaf;

use Closure;
use SensitiveParameter;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Result;
use Throwable;

/**
 * One local, private, persistent file per operational ANAF client. All workers
 * must share the same reliable flock and monotonic clock domain. Provision once.
 * An interrupted dispatch leaves an unusable marker until operator recovery.
 *
 * The file holds "ready", "pending" or "completion:cooldown:crc32b", with the
 * monotonic completion in nanoseconds and the cooldown in seconds.
 */
final readonly class FileGate implements Gate
{
    use RedactsDebugInfo;

    private const SECOND = 1_000_000_000;

    /**
     * @param (Closure(): int)|null $monotonicNanoseconds Internal test clock. Omit in applications.
     */
    public function __construct(#[SensitiveParameter] private string $path, #[SensitiveParameter] private ?Closure $monotonicNanoseconds = null)
    {
    }

    /** Exclusively provision the file in an existing private directory. Never reset a budget. */
    public static function initialize(#[SensitiveParameter] string $path): bool
    {
        if (! self::privateDirectory($path) || @is_link($path)) {
            return false;
        }
        $file = @fopen($path, 'x+be');
        if (! $file) {
            return false;
        }
        try {
            return @chmod($path, 0600) && @flock($file, LOCK_EX | LOCK_NB) && self::persist($file, 'ready');
        } finally {
            fclose($file);
        }
    }

    private static function privateDirectory(#[SensitiveParameter] string $path): bool
    {
        if (! str_starts_with($path, '/') || str_contains($path, "\0")) {
            return false;
        }
        $directory = dirname($path);
        clearstatcache(true, $directory);
        $mode = @fileperms($directory);

        return @realpath($directory) === $directory && $mode !== false && ($mode & 0077) === 0;
    }

    public function dispatch(#[SensitiveParameter] Closure $send): Result|int|null
    {
        if (! self::privateDirectory($this->path)) {
            return null;
        }
        clearstatcache(true, $this->path);
        if (! @is_file($this->path) || @is_link($this->path)) {
            return null;
        }
        $file = @fopen($this->path, 'r+be');
        if (! $file) {
            return null;
        }
        try {
            if (! @flock($file, LOCK_EX | LOCK_NB, $busy)) {
                return $busy ? 1 : null;
            }
            $info = fstat($file);
            if (! $info || ($info['mode'] & 0170077) !== 0100000 || $info['nlink'] !== 1 || $info['size'] > 64) {
                return null;
            }
            $state = @stream_get_contents($file, 65);
            $now = $this->tick();
            if ($now === null || $state === false || strlen($state) !== $info['size']) {
                return null;
            }
            if ($state !== 'ready') {
                $cooldown = self::cooldown($state);
                if ($cooldown === null) {
                    return null;
                }
                [$completed, $seconds] = $cooldown;
                if ($now < $completed) {
                    // The host restarted its clock. The send had ended before now, so
                    // the full cooldown measured from now is enough and is recorded once.
                    return self::persist($file, self::state($now, $seconds)) ? $seconds : null;
                }
                $remaining = $seconds - intdiv($now - $completed, self::SECOND);
                if ($remaining > 0) {
                    return $remaining;
                }
            }

            // Fail closed after process death or a torn write, even if the request left the host.
            if (! self::persist($file, 'pending')) {
                return null;
            }
            $result = $send();
            $end = $this->tick();
            if ($end === null || $end < $now) {
                return null;
            }

            $saved = false;
            try {
                $saved = self::persist($file, self::state($end, max(1, $result->retryAfterSeconds ?? 0)));

                return $saved ? $result : null;
            } finally {
                // A failed fsync can leave a readable cooldown. While still
                // holding the lock, try to mark the reservation unresolved.
                if (! $saved) {
                    self::persist($file, 'pending');
                }
            }
        } catch (Throwable) {
            return null;
        } finally {
            fclose($file);
        }
    }

    private static function state(int $completed, int $seconds): string
    {
        $state = $completed.':'.$seconds;

        return $state.':'.hash('crc32b', $state);
    }

    /** @return array{int, positive-int}|null */
    private static function cooldown(string $state): ?array
    {
        if (! preg_match('/^([0-9]{1,19}):([0-9]{1,19}):[a-f0-9]{8}$/D', $state, $parts)) {
            return null;
        }
        $completed = (int) $parts[1];
        $seconds = (int) $parts[2];

        // Rebuilding the text also rejects padding, overflow and a wrong checksum.
        return $seconds > 0 && self::state($completed, $seconds) === $state ? [$completed, $seconds] : null;
    }

    private function tick(): ?int
    {
        $now = $this->monotonicNanoseconds === null ? hrtime(true) : ($this->monotonicNanoseconds)();
        return is_int($now) && $now >= 0 ? $now : null;
    }

    /** @param resource $file */
    private static function persist($file, string $state): bool
    {
        return @rewind($file) && @ftruncate($file, 0) && @fwrite($file, $state) === strlen($state)
            && @fflush($file) && @fsync($file);
    }
}
