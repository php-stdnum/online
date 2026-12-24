<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\DoiFoundation;

use SensitiveParameter;
use stdClass;
use Stdnum\Global\Doi;
use Stdnum\Online\Internal\DoiPath;
use Stdnum\Online\Internal\Fields;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\Transport;

/** @see https://www.doi.org/doi-handbook/DOIHandbook_2025.pdf#page=63 */
final readonly class DoiFoundationClient
{
    use RedactsDebugInfo;

    private const SOURCE = 'DOI Foundation — Which RA?';

    public function __construct(#[SensitiveParameter] private Transport $transport)
    {
    }

    /** @return Result<Agency> */
    public function agency(#[SensitiveParameter] Doi $doi): Result
    {
        $path = DoiPath::encode($doi);
        if ($path === null) {
            return $this->transport->reject(self::SOURCE, Outcome::OutOfScope);
        }

        return $this->transport->jsonList(
            self::SOURCE,
            'https://doi.org/doiRA/'.$path,
            static fn (#[SensitiveParameter] array $rows): Agency|Outcome => self::read($rows, $doi),
            4096,
            ['User-Agent' => 'php-stdnum'],
        );
    }

    /** @param list<mixed> $rows */
    private static function read(#[SensitiveParameter] array $rows, #[SensitiveParameter] Doi $doi): Agency|Outcome
    {
        if (count($rows) > 1) {
            return Outcome::Ambiguous;
        }
        $row = $rows[0] ?? null;
        if (! $row instanceof stdClass || ! is_string($row->DOI ?? null) || Doi::tryParse($row->DOI)?->value !== $doi->value) {
            return Outcome::Malformed;
        }
        if (property_exists($row, 'status')) {
            if (property_exists($row, 'RA') || ! is_string($row->status)) {
                return Outcome::Malformed;
            }

            return match ($row->status) {
                'DOI does not exist' => Outcome::NotFound,
                'Unknown' => Outcome::Unknown,
                default => Outcome::ServiceError,
            };
        }
        $name = Fields::text($row->RA ?? null, 80);
        if ($name === null || ! preg_match('/^\p{L}[\p{L}\p{N} ._()&-]*$/uD', $name)
            || in_array(strtolower($name), ['invalid doi', 'doi does not exist', 'unknown'], true)) {
            return Outcome::Malformed;
        }

        return new Agency($doi, $name);
    }
}
