<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooReturns;

/** Where a return stands. */
enum ReturnStatus: string
{
    /** Asked for by the customer (or the source), not yet decided. */
    case Requested = 'requested';
    /** Accepted: the customer may send the items back. */
    case Approved = 'approved';
    /** Refused. */
    case Rejected = 'rejected';
    /** The items arrived back (restockable items are restocked). */
    case Received = 'received';
    /** Settled: refunded, exchanged or credited. */
    case Completed = 'completed';
    /** Withdrawn. */
    case Cancelled = 'cancelled';

    /** Whether the return is still being handled (it holds its items against further returns either way). */
    public function open(): bool
    {
        return in_array($this, [self::Requested, self::Approved, self::Received], true);
    }

    /** Whether its items count as returned (so they can't be returned again). */
    public function holdsItems(): bool
    {
        return $this !== self::Rejected && $this !== self::Cancelled;
    }

    /** Whether the items are back in hand. */
    public function received(): bool
    {
        return $this === self::Received || $this === self::Completed;
    }

    /** @return list<self> where an admin may move a return from here */
    public function next(): array
    {
        return match ($this) {
            self::Requested => [self::Approved, self::Rejected, self::Cancelled],
            self::Approved => [self::Received, self::Completed, self::Cancelled],
            self::Received => [self::Completed],
            self::Rejected, self::Completed, self::Cancelled => [],
        };
    }
}
