<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\GeoFrance;

use SensitiveParameter;
use Stdnum\FR\CodePostal;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** Partial indicates omitted rows or names. Coverage of the underlying register is not guaranteed. */
final readonly class Communes
{
    use RedactsDebugInfo;

    /** @param list<Commune> $communes */
    public function __construct(
        #[SensitiveParameter] public CodePostal $postalCode,
        #[SensitiveParameter] public array $communes,
        public bool $partial,
    ) {
    }
}
