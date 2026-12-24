<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Vies;

use JsonSerializable;
use SensitiveParameter;
use Stdnum\Online\Internal\RedactsDebugInfo;

/** Opt-in VIES fields. Encoding this object exports both fields, including nulls. */
final readonly class TraderInfo implements JsonSerializable
{
    use RedactsDebugInfo;

    public function __construct(
        #[SensitiveParameter] public ?string $name,
        #[SensitiveParameter] public ?string $address,
    ) {
    }

    /** @return array{name: ?string, address: ?string} */
    public function jsonSerialize(): array
    {
        return ['name' => $this->name, 'address' => $this->address];
    }
}
