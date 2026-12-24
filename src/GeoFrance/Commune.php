<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\GeoFrance;

use SensitiveParameter;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** Reported INSEE commune code and name. The code is metadata, including possible letters. */
final readonly class Commune
{
    use RedactsDebugInfo;

    public function __construct(#[SensitiveParameter] public string $code, #[SensitiveParameter] public ?string $name)
    {
    }
}
