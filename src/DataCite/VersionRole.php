<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\DataCite;

/** DataCite Metadata Schema 4.7, property 12.b. */
enum VersionRole: string
{
    case IsVersionOf = 'IsVersionOf';
    case IsNewVersionOf = 'IsNewVersionOf';
}
