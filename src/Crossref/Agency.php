<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Crossref;

use SensitiveParameter;
use Stdnum\Global\Doi;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** The agency identifier reported by Crossref for the queried DOI. */
final readonly class Agency
{
    use RedactsDebugInfo;

    public function __construct(#[SensitiveParameter] public Doi $doi, #[SensitiveParameter] public string $id)
    {
    }
}
