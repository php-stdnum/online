<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Prh;

use SensitiveParameter;
use Stdnum\FI\Postinumero;
use Stdnum\FI\Ytunnus;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** The Business ID and the Trade Register have separate statuses. VAT entries preserve their own periods. */
final readonly class Company
{
    use RedactsDebugInfo;

    /** @param list<VatEntry>|null $vatEntries */
    public function __construct(
        #[SensitiveParameter] public Ytunnus $businessId,
        #[SensitiveParameter] public ?BusinessStatus $businessStatus,
        #[SensitiveParameter] public ?string $tradeRegisterStatus,
        #[SensitiveParameter] public ?string $lastModified,
        #[SensitiveParameter] public ?array $vatEntries,
        public bool $partial,
        #[SensitiveParameter] public ?Postinumero $streetPostalCode = null,
        #[SensitiveParameter] public ?Postinumero $mailingPostalCode = null,
    ) {
    }
}
