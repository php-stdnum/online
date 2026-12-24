<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\DataCite;

use SensitiveParameter;
use Stdnum\Global\Doi;
use Stdnum\Global\Ror;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** DataCite Public API, state "findable" only. */
final readonly class FindableRecord
{
    use RedactsDebugInfo;

    /**
     * @param list<VersionLink>|null $versions Null when relatedIdentifiers could not be read.
     * @param int|null $otherDoiRelations Other readable DOI links, null if relatedIdentifiers is unavailable.
     * @param list<ContainerLink>|null $containers Directed publication links, null if unavailable.
     */
    public function __construct(
        #[SensitiveParameter] public Doi $doi,
        #[SensitiveParameter] public ?string $resourceTypeGeneral,
        #[SensitiveParameter] public ?string $updated,
        #[SensitiveParameter] public ?array $versions,
        public ?int $otherDoiRelations,
        public bool $partial,
        #[SensitiveParameter] public ?Ror $publisherRor = null,
        #[SensitiveParameter] public ?array $containers = null,
    ) {
    }
}
