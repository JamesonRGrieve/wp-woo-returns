<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooReturns;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use JsonException;

/**
 * A return of items: which lines and how many, why, where it stands, and what the customer got (refunds on the
 * order, an exchange order, or store credit). A return mirrored from another system carries that system's ID,
 * so the importer finds it again.
 *
 * Most returns belong to one order. A return with no original order (a no-receipt return at a till) names
 * products instead of order lines, and records what was refunded itself, since a WooCommerce refund needs an
 * order: that money is not in WooCommerce's refund reports.
 */
final readonly class ReturnRequest
{
    private const DATE = 'Y-m-d\TH:i:s\Z';

    /** @var list<ReturnItem> */
    public array $items;
    /** @var list<int> */
    public array $refundIds;

    /**
     * @param ?int $orderId the order; null for a return with no original order
     * @param list<ReturnItem> $items one per order line, or per product on a return with no original order
     * @param list<int> $refundIds the order's refunds that settle it
     * @param ?int $customerId the customer, on a return with no original order (an order's return is its customer's)
     * @param ?string $refundTotal what was refunded, as a decimal string, on a return with no original order
     * @param ?string $currency the refund's currency (ISO 4217), on a return with no original order
     */
    public function __construct(
        public ?int $orderId,
        array $items,
        public ReturnStatus $status = ReturnStatus::Requested,
        public string $reason = '',
        public string $note = '',
        public Resolution $resolution = Resolution::None,
        array $refundIds = [],
        public ?int $exchangeOrderId = null,
        public ?string $externalId = null,
        public ?DateTimeImmutable $requestedAt = null,
        public ?int $customerId = null,
        public ?string $refundTotal = null,
        public ?string $currency = null,
    ) {
        if ($orderId !== null && $orderId < 1) {
            throw new InvalidArgumentException('A return belongs to an order, or to none.');
        }
        if ($items === []) {
            throw new InvalidArgumentException('A return needs at least one item.');
        }
        if ($externalId === '') {
            throw new InvalidArgumentException('An external ID is null or not empty.');
        }
        if ($orderId === null) {
            self::checkWithoutOrder($items, $refundIds, $customerId, $refundTotal, $currency);
        } else {
            self::checkOnOrder($items, $customerId, $refundTotal, $currency);
        }
        $this->items = $items;
        $refundIds = array_values(array_unique($refundIds));
        sort($refundIds);
        $this->refundIds = $refundIds;
    }

    /** Whether the return has an original order. */
    public function hasOrder(): bool
    {
        return $this->orderId !== null;
    }

    /** A copy in another status. */
    public function withStatus(ReturnStatus $status): self
    {
        return $this->decided($status, $this->resolution, $this->refundIds);
    }

    /**
     * A copy with the shop's decision: its status, what the customer gets and the order's refunds that settle it
     * (none on a return with no original order).
     *
     * @param list<int> $refundIds
     */
    public function decided(ReturnStatus $status, Resolution $resolution, array $refundIds): self
    {
        return new self($this->orderId, $this->items, $status, $this->reason, $this->note, $resolution, $this->orderId === null ? [] : $refundIds, $this->exchangeOrderId, $this->externalId, $this->requestedAt, $this->customerId, $this->refundTotal, $this->currency);
    }

    /**
     * Why these items can't be returned: lines the order doesn't have, or more units than are left once other
     * returns holding items are counted. Empty when they can, and always for a return with no original order.
     *
     * @param array<int, int> $ordered units on each order line, by line ID
     * @param array<int, int> $returned units other returns already hold, by line ID
     * @return list<int> the order line IDs at fault
     */
    public function overReturned(array $ordered, array $returned): array
    {
        $faults = [];
        foreach ($this->items as $item) {
            if ($item->orderItemId === null) {
                continue;
            }
            $left = ($ordered[$item->orderItemId] ?? 0) - ($returned[$item->orderItemId] ?? 0);
            if ($item->quantity > $left) {
                $faults[] = $item->orderItemId;
            }
        }

        return $faults;
    }

    /**
     * Units this return holds, by order line (none while rejected or cancelled, nor without an order).
     *
     * @return array<int, int>
     */
    public function held(): array
    {
        $held = [];
        if ($this->status->holdsItems()) {
            foreach ($this->items as $item) {
                if ($item->orderItemId !== null) {
                    $held[$item->orderItemId] = $item->quantity;
                }
            }
        }

        return $held;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            'order' => $this->orderId,
            'items' => array_map(static fn(ReturnItem $item): array => $item->toArray(), $this->items),
            'status' => $this->status->value,
            'reason' => $this->reason,
            'note' => $this->note,
            'resolution' => $this->resolution->value,
            'refunds' => $this->refundIds,
            'exchange_order' => $this->exchangeOrderId,
            'external_id' => $this->externalId,
            'requested_at' => $this->requestedAt?->setTimezone(new DateTimeZone('UTC'))->format(self::DATE),
        ];
        if ($this->orderId === null) {
            $data += ['customer' => $this->customerId, 'refund_total' => $this->refundTotal, 'currency' => $this->currency];
        }

        return $data;
    }

    public function equals(self $other): bool
    {
        return $this->toJson() === $other->toJson();
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** The return stored by toJson(), or null when the value isn't one. */
    public static function fromJson(mixed $json): ?self
    {
        try {
            $data = is_string($json) && $json !== '' ? json_decode($json, true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            return null;
        }
        if (!is_array($data) || !array_key_exists('order', $data) || !is_array($data['items'] ?? null)) {
            return null;
        }
        $order = $data['order'];
        if ($order !== null && !is_int($order)) {
            return null;
        }
        $items = [];
        foreach ($data['items'] as $raw) {
            $item = ReturnItem::fromArray($raw);
            if ($item === null) {
                return null;
            }
            $items[] = $item;
        }
        $refunds = is_array($data['refunds'] ?? null) ? array_values(array_filter($data['refunds'], is_int(...))) : [];
        $exchange = $data['exchange_order'] ?? null;
        $external = $data['external_id'] ?? null;
        $customer = $data['customer'] ?? null;
        $total = $data['refund_total'] ?? null;
        $currency = $data['currency'] ?? null;
        try {
            $requested = is_string($data['requested_at'] ?? null) ? new DateTimeImmutable($data['requested_at']) : null;

            return new self(
                $order,
                $items,
                ReturnStatus::tryFrom(is_string($data['status'] ?? null) ? $data['status'] : '') ?? ReturnStatus::Requested,
                is_string($data['reason'] ?? null) ? $data['reason'] : '',
                is_string($data['note'] ?? null) ? $data['note'] : '',
                Resolution::tryFrom(is_string($data['resolution'] ?? null) ? $data['resolution'] : '') ?? Resolution::None,
                $refunds,
                is_int($exchange) ? $exchange : null,
                is_string($external) && $external !== '' ? $external : null,
                $requested,
                is_int($customer) ? $customer : null,
                is_string($total) ? $total : null,
                is_string($currency) ? $currency : null,
            );
        } catch (Exception) {
            return null;
        }
    }

    /**
     * @param list<ReturnItem> $items
     */
    private static function checkOnOrder(array $items, ?int $customerId, ?string $refundTotal, ?string $currency): void
    {
        $lines = [];
        foreach ($items as $item) {
            if ($item->orderItemId === null) {
                throw new InvalidArgumentException('A return on an order names its order lines.');
            }
            $lines[] = $item->orderItemId;
        }
        if (count(array_unique($lines)) !== count($lines)) {
            throw new InvalidArgumentException('An order line appears twice in the return; give it one item with its quantity.');
        }
        if ($customerId !== null || $refundTotal !== null || $currency !== null) {
            throw new InvalidArgumentException('A return on an order takes its customer from the order and its money from the order\'s refunds.');
        }
    }

    /**
     * @param list<ReturnItem> $items
     * @param list<int> $refundIds
     */
    private static function checkWithoutOrder(array $items, array $refundIds, ?int $customerId, ?string $refundTotal, ?string $currency): void
    {
        foreach ($items as $item) {
            if ($item->orderItemId !== null) {
                throw new InvalidArgumentException('A return with no original order names products, not order lines.');
            }
        }
        if ($refundIds !== []) {
            throw new InvalidArgumentException('A WooCommerce refund belongs to an order; a return with no original order records its refund total instead.');
        }
        if ($customerId !== null && $customerId < 1) {
            throw new InvalidArgumentException("A customer is a user ID, got {$customerId}.");
        }
        if ($refundTotal !== null && preg_match('/^\d+(\.\d+)?$/', $refundTotal) !== 1) {
            throw new InvalidArgumentException("A refund total is a decimal of zero or more, got \"{$refundTotal}\".");
        }
        if ($currency !== null && preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException("A currency is an ISO 4217 code, got \"{$currency}\".");
        }
    }
}
