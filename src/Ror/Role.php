<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Ror;

/** @see https://ror.readme.io/docs/relationships */
enum Role: string
{
    case ParentOrganization = 'parent';
    case Child = 'child';
    case Related = 'related';
    case Successor = 'successor';
    case Predecessor = 'predecessor';
}
