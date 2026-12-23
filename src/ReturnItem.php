<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooReturns;

use InvalidArgumentException;

/** Units of one order line coming back, and whether they go back into stock once received. */
final readonly class ReturnItem
{
    public function __construct(
        public int $orderItemId,
        public int $quantity,
        public bool $restock = true,
    ) {
        if ($orderItemId < 1) {
            throw new InvalidArgumentException("A returned item names its order line, got {$orderItemId}.");
        }
        if ($quantity < 1) {
            throw new InvalidArgumentException("A returned item's quantity must be at least 1, got {$quantity}.");
        }
    }

    /** @return array{item: int, quantity: int, restock: bool} */
    public function toArray(): array
    {
        return ['item' => $this->orderItemId, 'quantity' => $this->quantity, 'restock' => $this->restock];
    }

    public static function fromArray(mixed $value): ?self
    {
        if (!is_array($value)) {
            return null;
        }
        $item = $value['item'] ?? null;
        $quantity = $value['quantity'] ?? null;
        if (!is_int($item) || !is_int($quantity) || $item < 1 || $quantity < 1) {
            return null;
        }

        return new self($item, $quantity, ($value['restock'] ?? true) !== false);
    }
}
