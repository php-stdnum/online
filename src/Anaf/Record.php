<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Anaf;

use SensitiveParameter;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\RO\Onrc;
use Stdnum\RO\Vat;

/** One organization as reported by ANAF. Only the four indicators describe the requested day. */
final readonly class Record
{
    use RedactsDebugInfo;

    /** @param list<string> $issues Names of missing indicators and malformed fields. */
    public function __construct(
        #[SensitiveParameter] public Vat $cui,
        #[SensitiveParameter] public string $date,
        public ?bool $vat,
        public ?bool $cashAccounting,
        public ?bool $inactive,
        public ?bool $eInvoice,
        #[SensitiveParameter] public ?Onrc $tradeRegister,
        #[SensitiveParameter] public ?string $reportedCaen,
        #[SensitiveParameter] public array $issues,
    ) {
    }
}
