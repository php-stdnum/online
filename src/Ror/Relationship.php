<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Ror;

use SensitiveParameter;
use Stdnum\Global\Ror;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** The target plays this role relative to the organization carrying the link. */
final readonly class Relationship
{
    use RedactsDebugInfo;

    public function __construct(#[SensitiveParameter] public Role $role, #[SensitiveParameter] public Ror $target)
    {
    }
}
