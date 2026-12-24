<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Crossref;

use SensitiveParameter;
use Stdnum\Global\Issn;
use Stdnum\Online\Internal\RedactsDebugInfo;

final readonly class Serial
{
    use RedactsDebugInfo;

    public function __construct(#[SensitiveParameter] public Issn $issn, #[SensitiveParameter] public ?string $medium)
    {
    }
}
