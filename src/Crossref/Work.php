<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Crossref;

use SensitiveParameter;
use Stdnum\Global\Doi;
use Stdnum\Global\Isbn10;
use Stdnum\Global\Isbn13;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** The selected publication fields for one DOI, with any reported serial and book identifiers. */
final readonly class Work
{
    use RedactsDebugInfo;

    /**
     * Every query requests both lists. Null means that the work reports none, or an unusable one if partial.
     *
     * @param list<Serial>|null $serials
     * @param list<Isbn10|Isbn13>|null $isbns Reported metadata only.
     */
    public function __construct(
        #[SensitiveParameter] public Doi $doi,
        #[SensitiveParameter] public ?string $type,
        #[SensitiveParameter] public ?array $serials,
        public bool $partial,
        #[SensitiveParameter] public ?array $isbns = null,
    ) {
    }
}
