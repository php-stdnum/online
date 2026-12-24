<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Anaf;

use SensitiveParameter;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\RO\Vat;

/** The outcome for one requested organization in a batch. */
final readonly class Entry
{
    use RedactsDebugInfo;

    public function __construct(
        #[SensitiveParameter] public Vat $cui,
        public Outcome $outcome,
        #[SensitiveParameter] public ?Record $record = null,
    ) {
    }
}
