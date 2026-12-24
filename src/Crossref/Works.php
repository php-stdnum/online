<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Crossref;

use SensitiveParameter;
use Stdnum\Global\Issn;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** One ISSN page. The total counts source candidates before exact matching. */
final readonly class Works
{
    use RedactsDebugInfo;

    /** @param list<Work> $works */
    public function __construct(
        #[SensitiveParameter] public Issn $issn,
        #[SensitiveParameter] public array $works,
        public int $totalCandidates,
        #[SensitiveParameter] public ?string $nextCursor,
        public bool $partial,
    ) {
    }
}
