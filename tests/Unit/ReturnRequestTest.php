<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooReturns\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WooReturns\Resolution;
use WooReturns\ReturnItem;
use WooReturns\ReturnRequest;
use WooReturns\ReturnStatus;

final class ReturnRequestTest extends TestCase
{
    public function testRoundTripsThroughJson(): void
    {
        $return = new ReturnRequest(
            12,
            [new ReturnItem(5, 2), new ReturnItem(6, 1, false)],
            ReturnStatus::Completed,
            'Too small',
            'Customer kept the box',
            Resolution::Refund,
            [40, 31, 40],
            null,
            'shopify:gid://shopify/Return/7',
            new DateTimeImmutable('2026-12-01T10:00:00-06:00'),
        );

        $copy = ReturnRequest::fromJson($return->toJson());

        self::assertNotNull($copy);
        self::assertTrue($return->equals($copy));
        self::assertSame([31, 40], $copy->refundIds, 'refunds are kept once each, in order');
        self::assertSame('2026-12-01T16:00:00Z', $copy->toArray()['requested_at']);
        self::assertFalse($copy->items[1]->restock);
    }

    public function testRejectsStoredValuesThatArentAReturn(): void
    {
        self::assertNull(ReturnRequest::fromJson(''));
        self::assertNull(ReturnRequest::fromJson('{'));
        self::assertNull(ReturnRequest::fromJson('{"order": 1, "items": []}'));
        self::assertNull(ReturnRequest::fromJson('{"order": 1, "items": [{"item": 3, "quantity": 0}]}'));
        self::assertNull(ReturnRequest::fromJson(['order' => 1]));
    }

    public function testNeedsItemsEachLineOnceAndAnOrder(): void
    {
        foreach ([
            static fn() => new ReturnRequest(1, []),
            static fn() => new ReturnRequest(0, [new ReturnItem(1, 1)]),
            static fn() => new ReturnRequest(1, [new ReturnItem(1, 1), new ReturnItem(1, 2)]),
            static fn() => new ReturnRequest(1, [new ReturnItem(1, 1)], externalId: ''),
            static fn() => new ReturnItem(1, 0),
        ] as $make) {
            try {
                $make();
                self::fail('accepted an invalid return');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testCannotReturnMoreThanIsLeftOnALine(): void
    {
        $return = new ReturnRequest(1, [new ReturnItem(5, 2), new ReturnItem(6, 1), new ReturnItem(9, 1)]);

        // line 5: 3 ordered, 1 already returned → 2 left; line 6: 1 ordered, 1 returned → 0 left; line 9 isn't on the order
        self::assertSame([6, 9], $return->overReturned([5 => 3, 6 => 1], [5 => 1, 6 => 1]));
        self::assertSame([], $return->overReturned([5 => 2, 6 => 1, 9 => 1], []));
    }

    public function testOnlyLiveReturnsHoldTheirItems(): void
    {
        $return = new ReturnRequest(1, [new ReturnItem(5, 2)]);

        self::assertSame([5 => 2], $return->held());
        self::assertSame([5 => 2], $return->withStatus(ReturnStatus::Completed)->held());
        self::assertSame([], $return->withStatus(ReturnStatus::Rejected)->held());
        self::assertSame([], $return->withStatus(ReturnStatus::Cancelled)->held());
    }

    public function testStatusesMoveForwardOnly(): void
    {
        self::assertSame([ReturnStatus::Approved, ReturnStatus::Rejected, ReturnStatus::Cancelled], ReturnStatus::Requested->next());
        self::assertSame([], ReturnStatus::Completed->next());
        self::assertTrue(ReturnStatus::Received->received());
        self::assertFalse(ReturnStatus::Approved->received());
        self::assertTrue(ReturnStatus::Approved->open());
        self::assertFalse(ReturnStatus::Rejected->open());
    }
}
