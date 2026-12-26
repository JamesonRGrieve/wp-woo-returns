<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooReturns\Tests\Unit\Wp;

use InvalidArgumentException;
use WooReturns\ReturnItem;
use WooReturns\ReturnRequest;
use WooReturns\ReturnStatus;
use WooReturns\Wp\Returns;
use WooReturns\Wp\Storefront;

final class ReturnsTest extends ShopTestCase
{
    private int $mug = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mug = self::product('Mug', '18', 10);
    }

    /** @return array{\WC_Order, int} a completed order, and its line */
    private function sold(int $units): array
    {
        self::cart()->empty_cart();
        self::add($this->mug, $units);
        $order = self::placed();
        $order->update_status('completed');

        return [self::reread($order->get_id()), (int) array_key_first($order->get_items())];
    }

    /** @phpstan-impure */
    private function stock(): int
    {
        return (int) self::read($this->mug)->get_stock_quantity();
    }

    private static function refund(\WC_Order $order, int $line, int $units): void
    {
        wc_create_refund(['order_id' => $order->get_id(), 'amount' => 18 * $units, 'restock_items' => true, 'line_items' => [$line => ['qty' => $units, 'refund_total' => 18 * $units]]]);
    }

    public function testUnitsComeBackOnce(): void
    {
        [$order, $line] = $this->sold(3);
        self::assertSame(7, $this->stock());
        self::assertSame([$line => 3], Storefront::returnable($order));
        $asked = new ReturnRequest($order->get_id(), [new ReturnItem($line, 2)], reason: 'Too small');
        $id = Returns::save($asked);
        self::assertSame([$line => 1], Storefront::returnable($order));
        self::assertSame(7, $this->stock(), 'nothing has arrived yet');

        $arrived = $asked->decided(ReturnStatus::Received, $asked->resolution, []);
        self::assertSame($id, Returns::save($arrived, $id));
        Returns::save($arrived->decided(ReturnStatus::Completed, $asked->resolution, []), $id);
        self::assertSame(9, $this->stock());
        self::reread($order->get_id())->update_status('cancelled');
        self::assertSame(10, $this->stock(), 'cancelling adds only the third');
    }

    public function testMoreThanWasBought(): void
    {
        [$order, $line] = $this->sold(2);
        Returns::save(new ReturnRequest($order->get_id(), [new ReturnItem($line, 2)]));

        $this->expectException(InvalidArgumentException::class);
        Returns::save(new ReturnRequest($order->get_id(), [new ReturnItem($line, 1)]));
    }

    public function testARefundThatRestockedAlready(): void
    {
        [$order, $line] = $this->sold(2);
        self::refund($order, $line, 2);
        self::assertSame(10, $this->stock());
        Returns::save(new ReturnRequest($order->get_id(), [new ReturnItem($line, 2)], ReturnStatus::Completed));

        self::assertSame(10, $this->stock());
    }

    public function testAReturnWithNoOrder(): void
    {
        $id = Returns::upsert('till:7', new ReturnRequest(null, [new ReturnItem(null, 1, productId: $this->mug, name: 'Mug', amount: '18.00')], ReturnStatus::Completed, externalId: 'till:7', refundTotal: '18.00', currency: 'CAD'));

        self::assertSame(11, $this->stock());
        self::assertSame($id, Returns::find('till:7'));
    }

    public static function ask(int $order, int $line): int
    {
        return Returns::save(new ReturnRequest($order, [new ReturnItem($line, 1)]));
    }

    public function testAtTheSameMomentNoMoreIsReturnedThanWasBought(): void
    {
        [$order, $line] = $this->sold(2);
        $answers = Together::run(6, [self::class, 'ask'], [$order->get_id(), $line]);

        self::assertCount(2, array_filter($answers, is_int(...)));
        self::assertSame([], Storefront::returnable(self::reread($order->get_id())));
    }
}
