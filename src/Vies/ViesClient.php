<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Vies;

use Closure;
use InvalidArgumentException;
use Psr\SimpleCache\CacheInterface;
use SensitiveParameter;
use stdClass;
use Stdnum\Contract\NationalVatNumber;
use Stdnum\EU\Vat;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Transport;
use Stdnum\Online\VerificationResult;
use Stdnum\Online\VerificationVerdict;
use Stdnum\Registry\Registry;

/** Checks registration for intra-EU transactions through the Commission's public REST API. */
final readonly class ViesClient
{
    use RedactsDebugInfo;

    private const SOURCE = 'European Commission VIES';
    private const ENDPOINT = 'https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number';

    // Service coverage is explicit. A new national validator does not grant permission to send its data.
    private const PREFIXES = [
        'at.vat' => 'AT', 'be.vat' => 'BE', 'bg.vat' => 'BG', 'cy.vat' => 'CY', 'cz.vat' => 'CZ',
        'de.vat' => 'DE', 'dk.vat' => 'DK', 'ee.vat' => 'EE', 'es.vat' => 'ES', 'fi.vat' => 'FI',
        'fr.vat' => 'FR', 'gr.vat' => 'EL', 'hr.vat' => 'HR', 'hu.vat' => 'HU', 'ie.vat' => 'IE',
        'it.partita_iva' => 'IT', 'lt.vat' => 'LT', 'lu.vat' => 'LU', 'lv.vat' => 'LV', 'mt.vat' => 'MT',
        'nl.vat' => 'NL', 'pl.vat' => 'PL', 'pt.vat' => 'PT', 'ro.vat' => 'RO', 'se.vat' => 'SE',
        'si.vat' => 'SI', 'sk.vat' => 'SK',
    ];

    private ?VerdictCache $cache;

    /**
     * @param int $ttl Lifetime in seconds for a positive verdict. Zero disables storage.
     * @param bool $includeTraderInfo Return any trader fields supplied with a positive verdict.
     * @param int $negativeTtl Lifetime in seconds for a negative verdict. Zero disables storage.
     * @param bool $cacheTraderInfo Allow storage of the requested trader fields.
     * @param (Closure(CacheOperation): void)|null $onCacheFailure Receives only the failed operation.
     * @throws InvalidArgumentException For conflicting options, a missing cache secret or negative lifetimes.
     */
    public function __construct(
        #[SensitiveParameter] private Transport $transport,
        #[SensitiveParameter] ?CacheInterface $cache = null,
        #[SensitiveParameter] ?string $cacheKeySecret = null,
        #[SensitiveParameter] int $ttl = 86400,
        #[SensitiveParameter] private bool $includeTraderInfo = false,
        #[SensitiveParameter] int $negativeTtl = 0,
        #[SensitiveParameter] bool $cacheTraderInfo = false,
        #[SensitiveParameter] ?Closure $onCacheFailure = null,
    ) {
        if ($ttl < 0 || $negativeTtl < 0 || ($cache === null && ($cacheKeySecret !== null || $onCacheFailure !== null))) {
            throw new InvalidArgumentException('Use non-negative lifetimes and provide a cache for cache options.');
        }
        if ($cache !== null && ($cacheKeySecret === null || $cacheKeySecret === '')) {
            throw new InvalidArgumentException('VIES caching requires a non-empty cache key secret.');
        }
        if ($cacheTraderInfo && (! $includeTraderInfo || $cache === null || $ttl === 0)) {
            throw new InvalidArgumentException('Storing trader details requires disclosure and a positive cache lifetime.');
        }

        // A verdict-only cache hit would silently lose requested details.
        $this->cache = $cache === null || ($includeTraderInfo && ! $cacheTraderInfo)
            ? null : new VerdictCache($cache, $cacheKeySecret, $ttl, $negativeTtl, $cacheTraderInfo, $onCacheFailure);
    }

    public function verify(#[SensitiveParameter] Vat|NationalVatNumber $subject): VerificationResult
    {
        $national = $subject instanceof Vat ? $subject->toNational() : $subject;
        try {
            $id = Registry::resolve($national::class)['id'];
        } catch (InvalidArgumentException) {
            $id = '';
        }
        $prefix = self::PREFIXES[$id] ?? null;
        if ($prefix === null || ($subject instanceof Vat && $subject->prefix !== $prefix)) {
            return VerificationResult::fromResponse($this->transport->reject(self::SOURCE, Outcome::OutOfScope));
        }

        $number = $national->value();
        $key = $this->cache?->key($prefix, $number);
        if ($key !== null) {
            $cached = $this->cache->read($key, self::SOURCE, $this->transport->now());
            if ($cached !== null) {
                return $cached;
            }
        }

        $reply = $this->transport->json(
            self::SOURCE,
            self::ENDPOINT,
            fn (#[SensitiveParameter] stdClass $body) => $this->interpret($body, $prefix, $number),
            65536,
            body: json_encode(['countryCode' => $prefix, 'vatNumber' => $number], JSON_THROW_ON_ERROR),
        );
        $result = VerificationResult::fromResponse($reply);
        if ($key !== null) {
            $this->cache->write($key, $result);
        }

        return $result;
    }

    public function cacheReadFailures(): int
    {
        return $this->cache->readFailures ?? 0;
    }

    public function cacheWriteFailures(): int
    {
        return $this->cache->writeFailures ?? 0;
    }

    public function cacheFailures(): int
    {
        return $this->cacheReadFailures() + $this->cacheWriteFailures();
    }

    private function interpret(
        #[SensitiveParameter] stdClass $body,
        #[SensitiveParameter] string $prefix,
        #[SensitiveParameter] string $number,
    ): VerificationVerdict|TraderInfo|Outcome {
        // A technically successful HTTP 200 can still carry a rejection.
        // See SDEV-VoW-EIS v1.21, table 8, and swagger_publicVAT.yaml.
        if (property_exists($body, 'errorWrappers') && $body->errorWrappers !== []) {
            if (! is_array($body->errorWrappers)) {
                return Outcome::Malformed;
            }
            $errors = $body->errorWrappers;
            return count($errors) === 1 && $errors[0] instanceof stdClass
                ? self::failure($errors[0]->error ?? null) : Outcome::Unavailable;
        }
        if (($body->actionSucceed ?? null) === false) {
            return Outcome::Unavailable;
        }
        if (! is_bool($body->valid ?? null)
            || ($body->countryCode ?? null) !== $prefix
            || ($body->vatNumber ?? null) !== $number
            || (property_exists($body, 'actionSucceed') && $body->actionSucceed !== true)
            || (property_exists($body, 'originalVatNumber') && $body->originalVatNumber !== $number)
            || property_exists($body, 'isValid') || property_exists($body, 'userError')
            || property_exists($body, 'error') || property_exists($body, 'errors')) {
            return Outcome::Malformed;
        }

        return $body->valid ? $this->positive($body) : VerificationVerdict::Negative;
    }

    private static function failure(#[SensitiveParameter] mixed $code): Outcome
    {
        return match ($code) {
            'TIMEOUT' => Outcome::Timeout,
            'VAT_BLOCKED', 'IP_BLOCKED' => Outcome::AccessDenied,
            'INVALID_INPUT', 'INVALID_REQUESTER_INFO', 'INVALID_REQUESTER_MS',
            'INVALID_REQUESTER_VAT_NUMBER' => Outcome::ServiceError,
            'MS_MAX_CONCURRENT_REQ', 'MS_MAX_CONCURRENT_REQ_TIME',
            'GLOBAL_MAX_CONCURRENT_REQ', 'GLOBAL_MAX_CONCURRENT_REQ_TIME', 'SERVER_BUSY' => Outcome::Throttled,
            default => Outcome::Unavailable,
        };
    }

    private function positive(#[SensitiveParameter] stdClass $body): VerificationVerdict|TraderInfo
    {
        if ($this->includeTraderInfo) {
            $name = self::field($body->name ?? null);
            $address = self::field($body->address ?? null);
            if ($name !== null || $address !== null) {
                return new TraderInfo($name, $address);
            }
        }

        return VerificationVerdict::Positive;
    }

    private static function field(#[SensitiveParameter] mixed $field): ?string
    {
        $text = is_string($field) ? trim($field) : '';
        return $text === '' || $text === '---' ? null : $text;
    }
}
