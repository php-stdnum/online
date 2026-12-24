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

/**
 * Outcome of one explicit operation. A record can contain false or unknown indicators.
 *
 * JSON carries the diagnostics only. Select and encode fields of the value deliberately.
 *
 * @template-covariant T of object = never
 */
final readonly class Result implements JsonSerializable
{
    /**
     * Created by the clients. A value accompanies Found and no other outcome.
     *
     * @param string $source Provider or operation label for display. Applications should supply their own stable keys.
     * @param T|null $value
     * @throws InvalidArgumentException For a contradictory combination.
     */
    public function __construct(
        public string $source,
        public DateTimeImmutable $observedAt,
        public Outcome $outcome,
        #[SensitiveParameter] public ?object $value = null,
        public ?int $httpStatus = null,
        public ?int $retryAfterSeconds = null,
    ) {
        if ($outcome === Outcome::Discontinued && ($httpStatus !== null || $retryAfterSeconds !== null)) {
            throw new InvalidArgumentException('A discontinued service has no HTTP response or retry interval.');
        }
        if (($value !== null) !== ($outcome === Outcome::Found) || ($retryAfterSeconds ?? 0) < 0) {
            throw new InvalidArgumentException('An online result has a value exactly when its outcome is Found, and no negative delay.');
        }
    }

    /** @return array<string, string|int|null> */
    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    /**
     * The value is omitted because it can identify the subject.
     *
     * @return array{source: string, observedAt: string, outcome: string, httpStatus: int|null, retryAfterSeconds: int|null}
     */
    public function jsonSerialize(): array
    {
        return [
            'source' => $this->source,
            'observedAt' => $this->observedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'outcome' => $this->outcome->value,
            'httpStatus' => $this->httpStatus,
            'retryAfterSeconds' => $this->retryAfterSeconds,
        ];
    }
}
