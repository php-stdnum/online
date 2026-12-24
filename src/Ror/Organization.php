<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Ror;

use SensitiveParameter;
use Stdnum\Global\Isni;
use Stdnum\Global\Ror;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** Last modification of this ROR record, independent of the observation time. */
final readonly class Organization
{
    use RedactsDebugInfo;

    /**
     * @param list<Isni> $isnis
     * @param list<Relationship>|null $relationships Null when the collection is unavailable.
     */
    public function __construct(
        #[SensitiveParameter] public Ror $ror,
        #[SensitiveParameter] public ?Status $status,
        #[SensitiveParameter] public ?string $lastModified,
        #[SensitiveParameter] public array $isnis,
        #[SensitiveParameter] public ?Isni $preferredIsni,
        public bool $partial,
        #[SensitiveParameter] public ?array $relationships = null,
    ) {
    }
}
