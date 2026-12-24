<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\DataCite;

use SensitiveParameter;
use Stdnum\Global\Doi;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** Directed from the containing record's DOI to the reported target. */
final readonly class VersionLink
{
    use RedactsDebugInfo;

    public function __construct(#[SensitiveParameter] public VersionRole $role, #[SensitiveParameter] public Doi $target)
    {
    }
}
