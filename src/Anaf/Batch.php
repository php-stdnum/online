<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Anaf;

use SensitiveParameter;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** A dated batch in request order. Inspect each entry for its own outcome. */
final readonly class Batch
{
    use RedactsDebugInfo;

    /** @param non-empty-list<Entry> $items In request order, including unresolved entries. */
    public function __construct(#[SensitiveParameter] public string $date, #[SensitiveParameter] public array $items, public bool $partial)
    {
    }
}
