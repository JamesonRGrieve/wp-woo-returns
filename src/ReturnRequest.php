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
 * A return of items from one order: which lines and how many, why, where it stands, and what the customer got
 * (refunds on the order, an exchange order, or store credit). A return mirrored from another system carries
 * that system's ID, so the importer finds it again.
 */
final readonly class ReturnRequest
{
    private const DATE = 'Y-m-d\TH:i:s\Z';

    /** @var list<ReturnItem> */
    public array $items;
    /** @var list<int> */
    public array $refundIds;

    /**
     * @param list<ReturnItem> $items one per order line
     * @param list<int> $refundIds the order's refunds that settle it
     */
    public function __construct(
        public int $orderId,
        array $items,
        public ReturnStatus $status = ReturnStatus::Requested,
        public string $reason = '',
        public string $note = '',
        public Resolution $resolution = Resolution::None,
        array $refundIds = [],
        public ?int $exchangeOrderId = null,
        public ?string $externalId = null,
        public ?DateTimeImmutable $requestedAt = null,
    ) {
        if ($orderId < 1) {
            throw new InvalidArgumentException('A return belongs to an order.');
        }
        if ($items === []) {
            throw new InvalidArgumentException('A return needs at least one item.');
        }
        $lines = array_map(static fn(ReturnItem $item): int => $item->orderItemId, $items);
        if (count(array_unique($lines)) !== count($lines)) {
            throw new InvalidArgumentException('An order line appears twice in the return; give it one item with its quantity.');
        }
        if ($externalId === '') {
            throw new InvalidArgumentException('An external ID is null or not empty.');
        }
        $this->items = $items;
        $refundIds = array_values(array_unique($refundIds));
        sort($refundIds);
        $this->refundIds = $refundIds;
    }

    /** A copy in another status. */
    public function withStatus(ReturnStatus $status): self
    {
        return new self($this->orderId, $this->items, $status, $this->reason, $this->note, $this->resolution, $this->refundIds, $this->exchangeOrderId, $this->externalId, $this->requestedAt);
    }

    /**
     * Why these items can't be returned: lines the order doesn't have, or more units than are left once other
     * returns holding items are counted. Empty when they can.
     *
     * @param array<int, int> $ordered units on each order line, by line ID
     * @param array<int, int> $returned units other returns already hold, by line ID
     * @return list<int> the order line IDs at fault
     */
    public function overReturned(array $ordered, array $returned): array
    {
        $faults = [];
        foreach ($this->items as $item) {
            $left = ($ordered[$item->orderItemId] ?? 0) - ($returned[$item->orderItemId] ?? 0);
            if ($item->quantity > $left) {
                $faults[] = $item->orderItemId;
            }
        }

        return $faults;
    }

    /**
     * Units this return holds, by order line (none while rejected or cancelled).
     *
     * @return array<int, int>
     */
    public function held(): array
    {
        $held = [];
        if ($this->status->holdsItems()) {
            foreach ($this->items as $item) {
                $held[$item->orderItemId] = $item->quantity;
            }
        }

        return $held;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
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
        if (!is_array($data) || !is_int($data['order'] ?? null) || !is_array($data['items'] ?? null)) {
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
        try {
            $requested = is_string($data['requested_at'] ?? null) ? new DateTimeImmutable($data['requested_at']) : null;

            return new self(
                $data['order'],
                $items,
                ReturnStatus::tryFrom(is_string($data['status'] ?? null) ? $data['status'] : '') ?? ReturnStatus::Requested,
                is_string($data['reason'] ?? null) ? $data['reason'] : '',
                is_string($data['note'] ?? null) ? $data['note'] : '',
                Resolution::tryFrom(is_string($data['resolution'] ?? null) ? $data['resolution'] : '') ?? Resolution::None,
                $refunds,
                is_int($exchange) ? $exchange : null,
                is_string($external) && $external !== '' ? $external : null,
                $requested,
            );
        } catch (Exception) {
            return null;
        }
    }
}
