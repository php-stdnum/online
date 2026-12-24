<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Internal;

/** @internal Keep keys, collaborators and provider data out of native PHP debug dumps. */
trait RedactsDebugInfo
{
    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }
}
