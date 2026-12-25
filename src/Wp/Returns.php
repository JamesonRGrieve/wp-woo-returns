<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooReturns\Wp;

use InvalidArgumentException;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WooReturns\ReturnItem;
use WooReturns\ReturnRequest;
use WooReturns\ReturnStatus;
use WP_Post;
use wpdb;

/**
 * The plugin's PHP API, and where returns are kept: a private `wcr_return` post per return, its data as JSON
 * meta with the order, customer, status and external ID alongside for lookups. Saving is idempotent: a return
 * saved as it already is writes nothing. When a return reaches Received, its restockable items go back into
 * stock, once.
 *
 * ```php
 * use WooReturns\Resolution;
 * use WooReturns\ReturnItem;
 * use WooReturns\ReturnRequest;
 * use WooReturns\ReturnStatus;
 * use WooReturns\Wp\Returns;
 *
 * $id = Returns::upsert('shopify:gid://shopify/Return/7', new ReturnRequest(
 *     $orderId,
 *     [new ReturnItem($lineItemId, 1)],
 *     ReturnStatus::Completed,
 *     reason: 'Too small',
 *     resolution: Resolution::Refund,
 *     refundIds: [$refundId],
 *     externalId: 'shopify:gid://shopify/Return/7',
 * ));
 *
 * // A no-receipt return at a till: no order, so items name products and the return keeps what was refunded.
 * $id = Returns::upsert('square:return-order:Q7', new ReturnRequest(
 *     null,
 *     [new ReturnItem(null, 1, productId: $productId, name: 'Mug', amount: '18.00')],
 *     ReturnStatus::Completed,
 *     resolution: Resolution::Refund,
 *     externalId: 'square:return-order:Q7',
 *     refundTotal: '18.00',
 *     currency: 'CAD',
 * ));
 * ```
 */
final class Returns
{
    public const POST_TYPE = 'wcr_return';
    public const DATA = '_wcr_data';
    public const ORDER = '_wcr_order';
    public const CUSTOMER = '_wcr_customer';
    public const STATUS = '_wcr_status';
    public const EXTERNAL = '_wcr_external';
    public const RESTOCKED = '_wcr_restocked';
    /** On a return with no original order: what restocking changed (an order's goes in an order note). */
    public const RESTOCK_NOTE = '_wcr_restock_note';

    private const DOMAIN = 'wp-woo-returns';

    public static function register(): void
    {
        register_post_type(self::POST_TYPE, [
            'labels' => [
                'name' => __('Returns', self::DOMAIN),
                'singular_name' => __('Return', self::DOMAIN),
                'edit_item' => __('Return', self::DOMAIN),
                'search_items' => __('Search returns', self::DOMAIN),
                'not_found' => __('No returns yet.', self::DOMAIN),
            ],
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => 'woocommerce',
            'supports' => [''],
            'capability_type' => 'shop_order',
            'map_meta_cap' => true,
            'capabilities' => ['create_posts' => 'do_not_allow'],
        ]);
    }

    public static function get(int $id): ?ReturnRequest
    {
        $post = get_post($id);

        return $post instanceof WP_Post && $post->post_type === self::POST_TYPE ? ReturnRequest::fromJson(get_post_meta($id, self::DATA, true)) : null;
    }

    /** The return mirrored with this external ID, if any. */
    public static function find(string $externalId): ?int
    {
        $ids = self::query([self::EXTERNAL => $externalId], 1);

        return $ids[0] ?? null;
    }

    /**
     * The order's returns, oldest first.
     *
     * @return array<int, ReturnRequest> by return ID
     */
    public static function forOrder(int $orderId): array
    {
        if ($orderId < 1) {
            return [];
        }

        return self::load(self::query([self::ORDER => (string) $orderId], -1));
    }

    /**
     * A customer's returns, newest first.
     *
     * @return array<int, ReturnRequest> by return ID
     */
    public static function forCustomer(int $customerId): array
    {
        return self::load(array_reverse(self::query([self::CUSTOMER => (string) $customerId], -1)));
    }

    /**
     * Creates the return, or with $id updates it; returns its ID. Writes nothing when it is already so.
     *
     * @throws InvalidArgumentException when the order is gone, or the items aren't on it or are already returned
     */
    public static function save(ReturnRequest $return, ?int $id = null): int
    {
        global $wpdb;
        if (!$wpdb instanceof wpdb) {
            throw new InvalidArgumentException('The return could not be stored.');
        }
        // One at a time for an order: what is left of it is counted and taken together.
        $lock = $wpdb->prefix . 'wcr_' . ($return->orderId === null ? 'return_' . ($id ?? 0) : 'order_' . $return->orderId);
        // MySQL answers 0 when somebody else still has it, and NULL for an error.
        if (in_array($wpdb->get_var((string) $wpdb->prepare('SELECT GET_LOCK(%s, 10)', $lock)), [null, '0'], true)) {
            throw new InvalidArgumentException('Another return of this order is being saved.');
        }
        try {
            return self::store($return, $id);
        } finally {
            $wpdb->query((string) $wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /** Saves a return nobody else is saving, from what the database holds now. */
    private static function store(ReturnRequest $return, ?int $id): int
    {
        if ($id !== null) {
            wp_cache_delete($id, 'post_meta');
        }
        $current = $id === null ? null : self::get($id);
        if ($id !== null && $current !== null && $current->equals($return)) {
            return $id;
        }
        $order = null;
        if ($return->orderId !== null) {
            $order = wc_get_order($return->orderId);
            if (!$order instanceof WC_Order) {
                throw new InvalidArgumentException("Order {$return->orderId} doesn't exist.");
            }
            $faults = $return->overReturned(self::ordered($order), self::returned($return->orderId, $id));
            if ($faults !== []) {
                throw new InvalidArgumentException(sprintf('More is returned than order %d has left on line(s) %s.', $return->orderId, implode(', ', $faults)));
            }
        }
        if ($id === null || $current === null) {
            $id = wp_insert_post([
                'post_type' => self::POST_TYPE,
                'post_status' => 'publish',
                'post_title' => $order instanceof WC_Order
                    /* translators: %s: order number */
                    ? sprintf(__('Return for order #%s', self::DOMAIN), $order->get_order_number())
                    : __('Return with no original order', self::DOMAIN),
                'post_date_gmt' => ($return->requestedAt ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ], true);
        }
        if (!is_int($id) || $id < 1) {
            throw new InvalidArgumentException('The return could not be stored.');
        }
        update_post_meta($id, self::DATA, wp_slash($return->toJson()));
        // No original order: the order meta stays empty, so forOrder() and returned() never count it for an order.
        update_post_meta($id, self::ORDER, $order instanceof WC_Order ? (string) $return->orderId : '');
        update_post_meta($id, self::CUSTOMER, (string) ($order instanceof WC_Order ? $order->get_customer_id() : ($return->customerId ?? 0)));
        update_post_meta($id, self::STATUS, $return->status->value);
        if ($return->externalId === null) {
            delete_post_meta($id, self::EXTERNAL);
        } else {
            update_post_meta($id, self::EXTERNAL, $return->externalId);
        }
        if ($return->status->received()) {
            self::restock($id, $return, $order);
        }
        if ($current === null || $current->status !== $return->status) {
            do_action('wp_woo_returns_status', $id, $return, $current?->status);
        }

        return $id;
    }

    /**
     * Creates or updates the return mirrored with this external ID; returns its ID. Writes nothing when it is already so.
     *
     * @api
     */
    public static function upsert(string $externalId, ReturnRequest $return): int
    {
        return self::save($return, self::find($externalId));
    }

    /**
     * Units on each of the order's product lines.
     *
     * @return array<int, int>
     */
    public static function ordered(WC_Order $order): array
    {
        $ordered = [];
        foreach ($order->get_items() as $item) {
            if ($item instanceof WC_Order_Item_Product) {
                $ordered[$item->get_id()] = $item->get_quantity();
            }
        }

        return $ordered;
    }

    /**
     * Units the order's other returns hold, by line.
     *
     * @return array<int, int>
     */
    public static function returned(int $orderId, ?int $except = null): array
    {
        $returned = [];
        foreach (self::query([self::ORDER => (string) $orderId], -1) as $id) {
            wp_cache_delete($id, 'post_meta');
            $return = $id === $except ? null : self::get($id);
            if ($return !== null) {
                foreach ($return->held() as $line => $units) {
                    $returned[$line] = ($returned[$line] ?? 0) + $units;
                }
            }
        }

        return $returned;
    }

    /**
     * Puts the restockable items back into stock, once per return, with an order note (on a return with no
     * original order, the note is kept on the return). An order's line gives back no more than it took from stock and
     * keeps count as WooCommerce does, so a refund or a cancellation doesn't put the same units back again.
     */
    private static function restock(int $id, ReturnRequest $return, ?WC_Order $order): void
    {
        if (get_post_meta($id, self::RESTOCKED, true) !== '') {
            return;
        }
        $notes = [];
        foreach ($return->items as $item) {
            $product = self::product($item, $order);
            if (!$item->restock || !$product instanceof WC_Product || !$product->managing_stock()) {
                continue;
            }
            $line = $item->orderItemId === null ? null : $order?->get_item($item->orderItemId);
            $units = $line instanceof WC_Order_Item_Product ? self::takeBack($line, $item->quantity) : $item->quantity;
            if ($units < 1) {
                continue;
            }
            $stock = wc_update_product_stock($product, $units, 'increase');
            $notes[] = sprintf('%s %d→%d', $product->get_formatted_name(), (int) $stock - $units, (int) $stock);
        }
        update_post_meta($id, self::RESTOCKED, gmdate('c'));
        if ($order === null) {
            update_post_meta($id, self::RESTOCK_NOTE, implode(', ', $notes));
        } elseif ($notes !== []) {
            /* translators: 1: return ID, 2: products and their stock changes */
            $order->add_order_note(sprintf(__('Return %1$d restocked: %2$s', self::DOMAIN), $id, implode(', ', $notes)));
        }
    }

    /** A number that WooCommerce keeps on an order line; 0 when it has none. */
    private static function counted(WC_Order_Item_Product $line, string $key): int
    {
        $count = $line->get_meta($key);

        return is_numeric($count) ? (int) $count : 0;
    }

    /** Takes up to `$quantity` units off what the line still holds of the stock; returns how many. */
    private static function takeBack(WC_Order_Item_Product $line, int $quantity): int
    {
        $line->read_meta_data(true);
        $held = self::counted($line, '_reduced_stock');
        $units = min($quantity, $held);
        if ($units > 0) {
            $line->update_meta_data('_reduced_stock', (string) ($held - $units));
            $line->update_meta_data('_restock_refunded_items', (string) (self::counted($line, '_restock_refunded_items') + $units));
            $line->save();
        }

        return $units;
    }

    /** A returned item's product: its order line's, or on a return with no original order the one it names. */
    public static function product(ReturnItem $item, ?WC_Order $order): ?WC_Product
    {
        if ($item->orderItemId !== null) {
            $line = $order?->get_item($item->orderItemId);
            $product = $line instanceof WC_Order_Item_Product ? $line->get_product() : null;
        } else {
            $product = $item->productId === null ? null : wc_get_product($item->productId);
        }

        return $product instanceof WC_Product ? $product : null;
    }

    /**
     * @param array<string, string> $meta
     * @return list<int>
     */
    private static function query(array $meta, int $limit): array
    {
        $clauses = [];
        foreach ($meta as $key => $value) {
            $clauses[] = ['key' => $key, 'value' => $value];
        }
        $ids = get_posts([
            'post_type' => self::POST_TYPE,
            'post_status' => 'any',
            'meta_query' => $clauses,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'ASC',
            'posts_per_page' => $limit,
            'no_found_rows' => true,
            'cache_results' => false,
        ]);

        return array_values(array_filter($ids, is_int(...)));
    }

    /**
     * @param list<int> $ids
     * @return array<int, ReturnRequest>
     */
    private static function load(array $ids): array
    {
        $returns = [];
        foreach ($ids as $id) {
            $return = self::get($id);
            if ($return !== null) {
                $returns[$id] = $return;
            }
        }

        return $returns;
    }
}
