<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooReturns;

/** What the customer gets for a return. */
enum Resolution: string
{
    /** Not decided yet. */
    case None = 'none';
    case Refund = 'refund';
    case Exchange = 'exchange';
    case StoreCredit = 'store_credit';
}
