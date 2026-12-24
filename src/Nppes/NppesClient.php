<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Nppes;

use SensitiveParameter;
use stdClass;
use Stdnum\Online\Internal\Fields;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Transport;
use Stdnum\Online\VerificationResult;
use Stdnum\Online\VerificationVerdict;
use Stdnum\US\Npi;

/** @see https://npiregistry.cms.hhs.gov/api-page */
final readonly class NppesClient
{
    use RedactsDebugInfo;

    private const SOURCE = 'CMS NPPES Read API 2.1 • NPI-2';

    public function __construct(#[SensitiveParameter] private Transport $transport)
    {
    }

    /**
     * Check whether the directory lists this number as an organization (NPI-2).
     * A negative answer covers this query only. The number can be deactivated,
     * unassigned or held by an individual.
     *
     * @param bool $institutional Pass true only for a known organization. False returns OutOfScope without sending a request.
     */
    public function verifyOrganization(#[SensitiveParameter] Npi $npi, #[SensitiveParameter] bool $institutional): VerificationResult
    {
        if (! $institutional) {
            return VerificationResult::fromResponse($this->transport->reject(self::SOURCE, Outcome::OutOfScope));
        }

        $reply = $this->transport->json(
            self::SOURCE,
            'https://npiregistry.cms.hhs.gov/api/?version=2.1&number='.$npi->compact().'&enumeration_type=NPI-2',
            static function (#[SensitiveParameter] stdClass $root) use ($npi): VerificationVerdict|Outcome {
                if (($root->Errors ?? []) !== []) {
                    return Outcome::ServiceError;
                }
                $row = Fields::single($root->result_count ?? null, $root->results ?? null);
                if ($row instanceof Outcome) {
                    return $row === Outcome::NotFound ? VerificationVerdict::Negative : $row;
                }
                if (($row->number ?? null) !== $npi->compact()) {
                    return Outcome::Malformed;
                }

                return match ($row->enumeration_type ?? null) {
                    'NPI-2' => VerificationVerdict::Positive,
                    'NPI-1' => Outcome::OutOfScope,
                    default => Outcome::Malformed,
                };
            },
            262144,
        );

        return VerificationResult::fromResponse($reply);
    }
}
