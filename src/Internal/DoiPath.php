<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Internal;

use SensitiveParameter;
use Stdnum\Global\Doi;

/** @internal Used only when a DOI forms part of the URL path. */
final class DoiPath
{
    public static function encode(#[SensitiveParameter] Doi $doi): ?string
    {
        $suffix = $doi->getSuffix();
        // Reject dot segments even if a server decodes the path before routing.
        if (preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $suffix)) {
            return null;
        }

        return $doi->getPrefix().'/'.rawurlencode($suffix);
    }
}
