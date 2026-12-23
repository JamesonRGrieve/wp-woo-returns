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

    public function testAReturnWithNoOriginalOrderRoundTripsThroughJson(): void
    {
        $return = new ReturnRequest(
            null,
            [new ReturnItem(null, 2, true, 81, 'Mug', '36.00'), new ReturnItem(null, 1, false, name: 'Custom amount', amount: '5')],
            ReturnStatus::Completed,
            resolution: Resolution::Refund,
            externalId: 'square:return-order:Q7',
            customerId: 9,
            refundTotal: '41.00',
            currency: 'CAD',
        );

        $copy = ReturnRequest::fromJson($return->toJson());

        self::assertNotNull($copy);
        self::assertTrue($return->equals($copy));
        self::assertFalse($copy->hasOrder());
        self::assertNull($copy->orderId);
        self::assertSame(81, $copy->items[0]->productId);
        self::assertNull($copy->items[1]->productId);
        self::assertSame('Custom amount', $copy->items[1]->name);
        self::assertSame(['41.00', 'CAD', 9], [$copy->refundTotal, $copy->currency, $copy->customerId]);
        self::assertSame([], $copy->held(), 'a return with no order holds no order lines');
        self::assertSame([], $copy->overReturned([], []));
        self::assertSame([], $copy->decided(ReturnStatus::Completed, Resolution::Refund, [5])->refundIds, 'no WooCommerce refund can settle it');
    }

    public function testAReturnOnAnOrderStoresAsItDidBefore(): void
    {
        // Returns saved before returns without an order existed must still compare equal, or a re-run would rewrite them.
        $stored = '{"order":12,"items":[{"item":5,"quantity":2,"restock":true}],"status":"requested","reason":"","note":"","resolution":"none","refunds":[],"exchange_order":null,"external_id":null,"requested_at":null}';
        $return = ReturnRequest::fromJson($stored);

        self::assertNotNull($return);
        self::assertSame($stored, $return->toJson());
    }

    public function testKeepsOrderLinesAndProductsApart(): void
    {
        foreach ([
            'an order line on a return without an order' => static fn() => new ReturnRequest(null, [new ReturnItem(5, 1)]),
            'a product on a return on an order' => static fn() => new ReturnRequest(1, [new ReturnItem(null, 1, productId: 3)]),
            'an item with neither line, product nor name' => static fn() => new ReturnItem(null, 1),
            'a line with its own amount' => static fn() => new ReturnItem(5, 1, amount: '2.00'),
            'a negative amount' => static fn() => new ReturnItem(null, 1, name: 'Mug', amount: '-2'),
            'a WooCommerce refund without an order' => static fn() => new ReturnRequest(null, [new ReturnItem(null, 1, name: 'Mug')], refundIds: [4]),
            'a refund total on an order' => static fn() => new ReturnRequest(1, [new ReturnItem(5, 1)], refundTotal: '3.00'),
            'a customer on an order' => static fn() => new ReturnRequest(1, [new ReturnItem(5, 1)], customerId: 2),
            'a bad currency' => static fn() => new ReturnRequest(null, [new ReturnItem(null, 1, name: 'Mug')], currency: 'cad'),
            'a bad refund total' => static fn() => new ReturnRequest(null, [new ReturnItem(null, 1, name: 'Mug')], refundTotal: '3,00'),
        ] as $case => $make) {
            try {
                $make();
                self::fail("accepted {$case}");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertNull(ReturnRequest::fromJson('{"order": "12", "items": [{"item": 5, "quantity": 1}]}'));
        self::assertNull(ReturnRequest::fromJson('{"items": [{"item": 5, "quantity": 1}]}'), 'the order key is required, even when null');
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
