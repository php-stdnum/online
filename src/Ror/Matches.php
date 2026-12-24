<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Ror;

use SensitiveParameter;
use Stdnum\Global\Isni;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** One search page. The total counts candidates before exact matching. */
final readonly class Matches
{
    use RedactsDebugInfo;

    /** @param list<Organization> $matches */
    public function __construct(
        #[SensitiveParameter] public Isni $isni,
        #[SensitiveParameter] public array $matches,
        public int $totalCandidates,
        public ?int $nextPage,
        public bool $partial,
    ) {
    }
}
