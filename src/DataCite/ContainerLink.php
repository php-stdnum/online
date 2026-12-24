<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\DataCite;

use SensitiveParameter;
use Stdnum\Global\Isbn10;
use Stdnum\Global\Isbn13;
use Stdnum\Global\Issn;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** Directed from the registered DOI to its reported publication container. */
final readonly class ContainerLink
{
    use RedactsDebugInfo;

    public function __construct(#[SensitiveParameter] public ContainerRole $role, #[SensitiveParameter] public Isbn10|Isbn13|Issn $target)
    {
    }
}
