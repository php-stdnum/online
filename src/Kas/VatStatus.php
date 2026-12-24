<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Kas;

/** WL2 statusCode, scoped to the Polish VAT register. */
enum VatStatus: string
{
    case Unregistered = 'N';
    case Active = 'C';
    case Exempt = 'Z';
}
