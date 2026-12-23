<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooReturns;

use InvalidArgumentException;

/**
 * Units coming back, and whether they go back into stock once received. On a return with an order, an item is
 * one of the order's lines. On a return with no original order (a no-receipt return at a till), it names the
 * product, or only what the till called it, and what was refunded for it.
 */
final readonly class ReturnItem
{
    /**
     * @param ?int $orderItemId the order line; null only on a return with no original order
     * @param ?int $productId the product, on a return with no original order (null when the till sold no product)
     * @param string $name what the till called it, on a return with no original order
     * @param ?string $amount what was refunded for it, as a decimal string, on a return with no original order
     */
    public function __construct(
        public ?int $orderItemId,
        public int $quantity,
        public bool $restock = true,
        public ?int $productId = null,
        public string $name = '',
        public ?string $amount = null,
    ) {
        if ($orderItemId !== null && $orderItemId < 1) {
            throw new InvalidArgumentException("A returned item names its order line, got {$orderItemId}.");
        }
        if ($quantity < 1) {
            throw new InvalidArgumentException("A returned item's quantity must be at least 1, got {$quantity}.");
        }
        if ($productId !== null && $productId < 1) {
            throw new InvalidArgumentException("A returned item's product is a product ID, got {$productId}.");
        }
        if ($orderItemId === null && $productId === null && trim($name) === '') {
            throw new InvalidArgumentException('A returned item with no order line needs its product or a name.');
        }
        if ($orderItemId !== null && ($productId !== null || $name !== '' || $amount !== null)) {
            throw new InvalidArgumentException('An item on an order line takes its product, name and amount from the line.');
        }
        if ($amount !== null && preg_match('/^\d+(\.\d+)?$/', $amount) !== 1) {
            throw new InvalidArgumentException("A returned item's amount is a decimal of zero or more, got \"{$amount}\".");
        }
    }

    /** @return array<string, int|bool|string|null> */
    public function toArray(): array
    {
        $data = ['item' => $this->orderItemId, 'quantity' => $this->quantity, 'restock' => $this->restock];
        if ($this->orderItemId === null) {
            $data += ['product' => $this->productId, 'name' => $this->name, 'amount' => $this->amount];
        }

        return $data;
    }

    public static function fromArray(mixed $value): ?self
    {
        if (!is_array($value)) {
            return null;
        }
        $item = $value['item'] ?? null;
        $quantity = $value['quantity'] ?? null;
        $product = $value['product'] ?? null;
        $name = $value['name'] ?? '';
        $amount = $value['amount'] ?? null;
        if (($item !== null && !is_int($item)) || !is_int($quantity) || ($product !== null && !is_int($product)) || !is_string($name) || ($amount !== null && !is_string($amount))) {
            return null;
        }
        try {
            return new self($item, $quantity, ($value['restock'] ?? true) !== false, $product, $name, $amount);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
