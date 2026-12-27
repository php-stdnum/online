<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Vies;

use Closure;
use DateTimeImmutable;
use Psr\SimpleCache\CacheInterface;
use SensitiveParameter;
use SensitiveParameterValue;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\VerificationResult;
use Stdnum\Online\VerificationVerdict;
use Throwable;

/** @internal A versioned, authenticated data record. No native object deserialization. */
final class VerdictCache
{
    use RedactsDebugInfo;

    private readonly SensitiveParameterValue $secret;
    public int $readFailures = 0;
    public int $writeFailures = 0;

    /** @param (Closure(CacheOperation): void)|null $observer */
    public function __construct(
        #[SensitiveParameter] private readonly CacheInterface $backend,
        #[SensitiveParameter] string $secret,
        private readonly int $ttl,
        private readonly int $negativeTtl,
        private readonly bool $trader,
        #[SensitiveParameter] private readonly ?Closure $observer,
    ) {
        $this->secret = new SensitiveParameterValue($secret);
    }

    public function key(#[SensitiveParameter] string $prefix, #[SensitiveParameter] string $number): string
    {
        $policy = $this->ttl.'.'.$this->negativeTtl.'.'.(int) $this->trader;
        return 'online.vies.v2.'.substr($this->mac('key.'.$policy.'.'.$prefix.'.'.$number), 0, 48);
    }

    private function mac(#[SensitiveParameter] string $message): string
    {
        /** @var string $secret */
        $secret = $this->secret->getValue();
        return hash_hmac('sha256', $message, $secret);
    }

    public function read(#[SensitiveParameter] string $key, string $source, DateTimeImmutable $now): ?VerificationResult
    {
        try {
            $entry = $this->backend->get($key);
        } catch (Throwable) {
            $this->failed(CacheOperation::Read);
            return null;
        }

        $data = $this->authenticate($key, $entry);
        return $data === null ? null : $this->restore($data, $source, $now);
    }

    /** @return list<mixed>|null */
    private function authenticate(#[SensitiveParameter] string $key, #[SensitiveParameter] mixed $entry): ?array
    {
        // The entire reply was at most 64 KiB. Bound escape expansion before parsing.
        if (! is_string($entry) || strlen($entry) > 400000 || ($entry[64] ?? '') !== '.') {
            return null;
        }
        $json = substr($entry, 65);
        if (! hash_equals($this->mac($key.'.'.$json), substr($entry, 0, 64))) {
            return null;
        }
        $data = json_decode($json, false, 3);
        return is_array($data) && array_is_list($data) && count($data) === 7 ? $data : null;
    }

    /** @param list<mixed> $data */
    private function restore(#[SensitiveParameter] array $data, string $source, DateTimeImmutable $now): ?VerificationResult
    {
        [$version,$text,$stamp,$status,$delay,$name,$address] = $data;
        if ($version !== 1 || ! is_string($text) || ! is_string($stamp) || $status !== 200
            || ($delay !== null && (! is_int($delay) || $delay < 0))) {
            return null;
        }
        $verdict = VerificationVerdict::tryFrom($text);
        $seen = $this->observation($stamp, $now, $verdict);
        if ($verdict === null || $seen === null) {
            return null;
        }
        $trader = null;
        if ($name !== null || $address !== null) {
            if (! $this->trader || $verdict !== VerificationVerdict::Positive
                || ($name !== null && ! is_string($name)) || ($address !== null && ! is_string($address))) {
                return null;
            }
            $trader = new TraderInfo($name, $address);
        }

        return new VerificationResult($source, $seen, $verdict, httpStatus: $status, retryAfterSeconds: $delay, trader: $trader, fromCache: true);
    }

    private function observation(#[SensitiveParameter] string $stamp, DateTimeImmutable $now, ?VerificationVerdict $verdict): ?DateTimeImmutable
    {
        if ($verdict === null || ! preg_match('/^-?[0-9]{1,19}\.[0-9]{6}$/D', $stamp)) {
            return null;
        }
        $seen = DateTimeImmutable::createFromFormat('U.u', $stamp);
        if (! $seen || $seen->format('U.u') !== $stamp || $seen > $now) {
            return null;
        }

        // The last second is only complete after the original fractional part.
        $age = $now->getTimestamp() - $seen->getTimestamp();
        if ($now->format('u') < $seen->format('u')) {
            $age--;
        }
        return $age < $this->lifetime($verdict) ? $seen : null;
    }

    public function write(#[SensitiveParameter] string $key, #[SensitiveParameter] VerificationResult $result): void
    {
        $ttl = $this->lifetime($result->verdict);
        if ($ttl === 0) {
            return;
        }
        try {
            $json = json_encode([
                1, $result->verdict->value, $result->observedAt->format('U.u'), $result->httpStatus,
                $result->retryAfterSeconds, $result->trader?->name, $result->trader?->address,
            ], JSON_THROW_ON_ERROR);
            $entry = $this->mac($key.'.'.$json).'.'.$json;
            if ($this->backend->set($key, $entry, $ttl)) {
                return;
            }
        } catch (Throwable) {
            // A backend exception can include a key, a value or a connection string.
        }
        $this->failed(CacheOperation::Write);
    }

    private function lifetime(VerificationVerdict $verdict): int
    {
        return match ($verdict) {
            VerificationVerdict::Positive => $this->ttl,
            VerificationVerdict::Negative => $this->negativeTtl,
            VerificationVerdict::Undetermined => 0,
        };
    }

    private function failed(CacheOperation $operation): void
    {
        if ($operation === CacheOperation::Read) {
            $this->readFailures++;
        } else {
            $this->writeFailures++;
        }
        if ($this->observer !== null) {
            try {
                ($this->observer)($operation);
            } catch (Throwable) {
                // Observability must not change the answer.
            }
        }
    }
}
