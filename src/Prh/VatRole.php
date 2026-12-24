<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\Prh;

/**
 * Register 6 roles. A notification alone does not establish VAT liability.
 *
 * @see https://avoindata.prh.fi/opendata-ytj-api/v3/description?code=REK_KDI&lang=en
 */
enum VatRole: string
{
    case Business = '80';
    case ImmovableProperty = '82';
    case AgricultureAndForestry = '83';
    case ReindeerHusbandry = '84';
    case ForeignCompanyNotification = '85';
    case BuyerOrSelfSupply = '86';
    case EuServicesNotification = '87';
    case Art = '88';
    case GrazingAssociationCoOwner = 'P84';
    case GroupMember = 'V80';
}
