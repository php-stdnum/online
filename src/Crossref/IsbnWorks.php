<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Crossref;

use SensitiveParameter;
use Stdnum\Global\Isbn10;
use Stdnum\Global\Isbn13;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** One ISBN page. The total counts source candidates before exact matching. */
final readonly class IsbnWorks
{
    use RedactsDebugInfo;

    /** @param list<Work> $works */
    public function __construct(
        #[SensitiveParameter] public Isbn10|Isbn13 $isbn,
        #[SensitiveParameter] public array $works,
        public int $totalCandidates,
        #[SensitiveParameter] public ?string $nextCursor,
        public bool $partial,
    ) {
    }
}
