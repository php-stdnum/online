<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Ares;

use SensitiveParameter;
use Stdnum\CZ\Ico;
use Stdnum\CZ\Psc;
use Stdnum\CZ\Vat;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** Selected ARES fields. The register may omit the legal form or a domestic seat address. */
final readonly class Organization
{
    use RedactsDebugInfo;

    public function __construct(
        #[SensitiveParameter] public Ico $ico,
        #[SensitiveParameter] public ?string $legalForm,
        #[SensitiveParameter] public ?string $updated,
        #[SensitiveParameter] public ?string $formed,
        #[SensitiveParameter] public ?string $ended,
        public bool $partial,
        #[SensitiveParameter] public ?Psc $seatPostalCode = null,
        #[SensitiveParameter] public ?Vat $reportedDic = null,
    ) {
    }
}
