<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Crossref;

use SensitiveParameter;
use Stdnum\Global\Issn;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** A journal that explicitly reports the requested ISSN. */
final readonly class Journal
{
    use RedactsDebugInfo;

    /** @param list<Serial> $serials */
    public function __construct(
        #[SensitiveParameter] public Issn $issn,
        #[SensitiveParameter] public array $serials,
        public bool $partial,
    ) {
    }
}
