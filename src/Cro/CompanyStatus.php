<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Cro;

use SensitiveParameter;
use Stdnum\IE\CroCompanyNumber;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** Dates retain the calendar day in the reporting register. See CroClient::ATTRIBUTION for display. */
final readonly class CompanyStatus
{
    use RedactsDebugInfo;

    /** @param list<string> $issues Non-null source fields that could not be interpreted. */
    public function __construct(
        #[SensitiveParameter] public CroCompanyNumber $company,
        #[SensitiveParameter] public string $resourceId,
        #[SensitiveParameter] public ?string $status,
        #[SensitiveParameter] public ?string $statusDate,
        #[SensitiveParameter] public ?string $dissolutionDate,
        #[SensitiveParameter] public array $issues,
    ) {
    }
}
