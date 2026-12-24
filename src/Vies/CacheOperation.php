<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Vies;

enum CacheOperation: string
{
    case Read = 'read';
    case Write = 'write';
}
