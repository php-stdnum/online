<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Kas;

use SensitiveParameter;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\PL\Vat;

/** Status reported for this NIP on the requested calendar day. */
final readonly class Registration
{
    use RedactsDebugInfo;

    public function __construct(#[SensitiveParameter] public Vat $nip, #[SensitiveParameter] public string $date, #[SensitiveParameter] public VatStatus $status)
    {
    }
}
