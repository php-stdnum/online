<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Prh;

use SensitiveParameter;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** Reported dates. A missing end date does not prove a current registration. */
final readonly class VatEntry
{
    use RedactsDebugInfo;

    public function __construct(
        #[SensitiveParameter] public VatRole $role,
        #[SensitiveParameter] public ?string $start,
        #[SensitiveParameter] public ?string $end,
    ) {
    }
}
