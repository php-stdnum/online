<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\CompaniesHouse;

use SensitiveParameter;
use Stdnum\GB\CompanyNumber;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** The URI record can omit status. The provider does not supply a guaranteed effective date. */
final readonly class CompanyStatus
{
    use RedactsDebugInfo;

    public function __construct(
        #[SensitiveParameter] public CompanyNumber $company,
        #[SensitiveParameter] public ?string $status,
    ) {
    }
}
