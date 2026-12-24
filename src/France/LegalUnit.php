<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\France;

use SensitiveParameter;
use Stdnum\FR\CodePostal;
use Stdnum\FR\Siren;
use Stdnum\FR\Siret;
use Stdnum\FR\Vat;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** One projected legal unit. Fields outside the requested projection are null. */
final readonly class LegalUnit
{
    use RedactsDebugInfo;

    /**
     * @param string|null $unitUpdatedAt Last INSEE update of the unit, without an offset. Null when the unit is not in Sirene.
     * @param list<Vat>|null $vatNumbers Null outside the VAT projection or for an unreadable list. An empty list says nothing about registration.
     * @param bool|null $prospectingOpposed Objection to commercial prospecting. Null is unknown, never permission.
     */
    public function __construct(
        #[SensitiveParameter] public Siren $siren,
        public ?bool $active,
        #[SensitiveParameter] public ?string $unitUpdatedAt,
        #[SensitiveParameter] public ?Siret $headquarters,
        #[SensitiveParameter] public ?Siret $establishment,
        public ?bool $establishmentActive,
        #[SensitiveParameter] public ?array $vatNumbers,
        public bool $partial,
        #[SensitiveParameter] public ?Siren $retainedSiren = null,
        #[SensitiveParameter] public ?CodePostal $headquartersPostalCode = null,
        public ?bool $prospectingOpposed = null,
    ) {
    }
}
