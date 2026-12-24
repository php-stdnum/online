<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\DoiFoundation;

use SensitiveParameter;
use Stdnum\Global\Doi;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** The registration agency label as supplied by the DOI Foundation. */
final readonly class Agency
{
    use RedactsDebugInfo;

    public function __construct(#[SensitiveParameter] public Doi $doi, #[SensitiveParameter] public string $name)
    {
    }
}
