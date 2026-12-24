<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonSerializable;
use SensitiveParameter;
use Stdnum\Online\Vies\TraderInfo;

/** One direct check. Only a conclusive answer can come from cache. */
final readonly class VerificationResult implements JsonSerializable
{
    /**
     * @param string $source Public provider or operation label for display.
     * @throws InvalidArgumentException For contradictory verdicts, reasons or details.
     */
    public function __construct(
        public string $source,
        public DateTimeImmutable $observedAt,
        public VerificationVerdict $verdict,
        public ?Outcome $reason = null,
        public ?int $httpStatus = null,
        public ?int $retryAfterSeconds = null,
        #[SensitiveParameter] public ?TraderInfo $trader = null,
        public bool $fromCache = false,
    ) {
        $unknown = $verdict === VerificationVerdict::Undetermined;
        if ($unknown !== ($reason !== null) || in_array($reason, [Outcome::Found, Outcome::NotFound], true)
            || (! $unknown && $httpStatus !== 200) || ($retryAfterSeconds ?? 0) < 0
            || ($reason === Outcome::Discontinued && ($httpStatus !== null || $retryAfterSeconds !== null))) {
            throw new InvalidArgumentException('Inconsistent verification verdict or diagnostics.');
        }
        if (($unknown && $fromCache) || ($verdict !== VerificationVerdict::Positive && $trader !== null)) {
            throw new InvalidArgumentException('Inconsistent verification details.');
        }
    }

    /**
     * @internal Translate a parsed wire answer or a transport failure once.
     * @param Result<VerificationVerdict|TraderInfo> $reply
     */
    public static function fromResponse(#[SensitiveParameter] Result $reply): self
    {
        $answer = $reply->value;
        $verdict = $answer instanceof TraderInfo ? VerificationVerdict::Positive : ($answer ?? VerificationVerdict::Undetermined);
        return new self(
            $reply->source,
            $reply->observedAt,
            $verdict,
            $answer === null ? $reply->outcome : null,
            $reply->httpStatus,
            $reply->retryAfterSeconds,
            $answer instanceof TraderInfo ? $answer : null,
        );
    }

    /** @return array<string, string|int|bool|null> */
    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    /** @return array{source:string, observedAt:string, verdict:string, reason:?string, httpStatus:?int, retryAfterSeconds:?int, fromCache:bool} */
    public function jsonSerialize(): array
    {
        return [
            'source' => $this->source,
            'observedAt' => $this->observedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'verdict' => $this->verdict->value,
            'reason' => $this->reason?->value,
            'httpStatus' => $this->httpStatus,
            'retryAfterSeconds' => $this->retryAfterSeconds,
            'fromCache' => $this->fromCache,
        ];
    }
}
