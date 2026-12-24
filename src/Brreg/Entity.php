<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Brreg;

use SensitiveParameter;
use Stdnum\NO\Organisasjonsnummer;
use Stdnum\NO\Postnummer;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** A Norwegian main unit. A null VAT indicator gives no answer about registration. */
final readonly class Entity
{
    use RedactsDebugInfo;

    public function __construct(
        #[SensitiveParameter] public Organisasjonsnummer $number,
        public ?bool $vatRegistered,
        #[SensitiveParameter] public ?string $vatRegisteredOn,
        #[SensitiveParameter] public ?string $deletedOn,
        public bool $partial,
        #[SensitiveParameter] public ?Postnummer $businessPostalCode = null,
    ) {
    }
}
