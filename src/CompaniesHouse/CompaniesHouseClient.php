<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\CompaniesHouse;

use SensitiveParameter;
use stdClass;
use Stdnum\GB\CompanyNumber;
use Stdnum\Online\Internal\Fields;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Result;
use Stdnum\Online\Transport;

/** Anonymous Companies House URI service for known organizations. */
final readonly class CompaniesHouseClient
{
    use RedactsDebugInfo;

    private const SOURCE = 'Companies House URI';

    // URI Customer Guide pp. 7–8. The second list only supplies names and numbers.
    private const STATUS_PREFIXES = [
        null, 'AC', 'ZC', 'FC', 'GE', 'LP', 'OC', 'SE',
        'SA', 'SZ', 'SF', 'GS', 'SL', 'SO', 'SC', 'ES',
        'NA', 'NZ', 'NF', 'GN', 'NL', 'NC', 'R0', 'NI', 'EN',
    ];

    public function __construct(#[SensitiveParameter] private Transport $transport)
    {
    }

    /** @return Result<CompanyStatus> */
    public function status(#[SensitiveParameter] CompanyNumber $company): Result
    {
        if (! in_array($company->registerPrefix(), self::STATUS_PREFIXES, true)) {
            return $this->transport->reject(self::SOURCE, Outcome::OutOfScope);
        }

        return $this->transport->json(
            self::SOURCE,
            'https://data.companieshouse.gov.uk/doc/company/'.rawurlencode($company->compact()),
            static function (#[SensitiveParameter] stdClass $root) use ($company): CompanyStatus|Outcome {
                $topic = $root->primaryTopic ?? null;
                if (! $topic instanceof stdClass || ($topic->CompanyNumber ?? null) !== $company->compact()) {
                    return Outcome::Malformed;
                }

                $status = Fields::text($topic->CompanyStatus ?? null);
                if (isset($topic->CompanyStatus) && $status === null) {
                    return Outcome::Malformed;
                }

                return new CompanyStatus($company, $status);
            },
            65536,
            // The guide documents this status for an unknown number, but no body that identifies it.
            signal: static fn (int $status): ?Outcome => $status === 404 ? Outcome::Unknown : null,
        );
    }
}
