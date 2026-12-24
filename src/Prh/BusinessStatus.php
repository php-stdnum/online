<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Prh;

/** @see https://avoindata.prh.fi/opendata-ytj-api/v3/description?code=STATUS3&lang=en */
enum BusinessStatus: string
{
    case Pending = '1';
    case Valid = '2';
    case Invalidated = '5';
}
