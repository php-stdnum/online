<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\GeoFrance;

use SensitiveParameter;
use stdClass;
use Stdnum\FR\CodePostal;
use Stdnum\Online\Internal\Fields;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\Transport;

/** DINUM API Géo. Coordinate at most 50 requests per second per IP. */
final readonly class GeoFranceClient
{
    use RedactsDebugInfo;

    private const SOURCE = 'DINUM API Géo (INSEE, La Poste) — https://github.com/datagouv/decoupage-administratif#sources';

    public function __construct(#[SensitiveParameter] private Transport $transport)
    {
    }

    /** @return Result<Communes> */
    public function communes(#[SensitiveParameter] CodePostal $postalCode): Result
    {
        $query = http_build_query([
            'codePostal' => $postalCode->compact(),
            'fields' => 'code,nom,codesPostaux',
        ], '', '&', PHP_QUERY_RFC3986);

        return $this->transport->jsonList(
            self::SOURCE,
            'https://geo.api.gouv.fr/communes?'.$query,
            static fn (#[SensitiveParameter] array $rows): Communes|Outcome => self::parse($rows, $postalCode),
            262144,
        );
    }

    /** @param list<mixed> $rows */
    private static function parse(#[SensitiveParameter] array $rows, #[SensitiveParameter] CodePostal $postalCode): Communes|Outcome
    {
        if ($rows === []) {
            return Outcome::NotFound;
        }

        $communes = [];
        $partial = false;
        foreach ($rows as $row) {
            if (! $row instanceof stdClass || ! is_array($row->codesPostaux ?? null)
                || ! in_array($postalCode->compact(), $row->codesPostaux, true)
                || ! is_string($row->code ?? null) || ! preg_match('/\A[A-Za-z0-9]{5}\z/', $row->code)) {
                $partial = true;
                continue;
            }

            $name = Fields::text($row->nom ?? null, 800);
            $previous = $communes[$row->code]->name ?? null;
            if ($previous !== null && $name !== null && $previous !== $name) {
                return Outcome::Ambiguous;
            }
            $partial = $partial || $name === null;
            $communes[$row->code] = new Commune($row->code, $name ?? $previous);
        }

        return $communes === [] ? Outcome::Malformed : new Communes($postalCode, array_values($communes), $partial);
    }
}
