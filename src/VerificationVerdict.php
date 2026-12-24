<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online;

/** The answer to the specific question asked of a register. */
enum VerificationVerdict: string
{
    case Positive = 'positive';
    case Negative = 'negative';
    case Undetermined = 'undetermined';
}
