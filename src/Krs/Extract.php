<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Krs;

use SensitiveParameter;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\PL\Krs;
use Stdnum\PL\Vat;

/** National NIP only for register P. The extract makes no VAT assertion. */
final readonly class Extract
{
    use RedactsDebugInfo;

    public function __construct(
        #[SensitiveParameter] public Krs $krs,
        #[SensitiveParameter] public Register $register,
        #[SensitiveParameter] public ?string $asOf,
        #[SensitiveParameter] public ?string $generatedAt,
        #[SensitiveParameter] public ?Vat $nip,
        public bool $partial,
    ) {
    }
}
