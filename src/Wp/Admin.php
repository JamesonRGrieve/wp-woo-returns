<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooReturns\Wp;

use InvalidArgumentException;
use WC_Order;
use WC_Order_Item_Product;
use WooReturns\Resolution;
use WooReturns\ReturnItem;
use WooReturns\ReturnStatus;
use WP_Post;

/**
 * Returns in the admin (WooCommerce → Returns): a list with the order, customer and status, and a return's
 * screen with its items, reason, the status it can move to, what the customer gets, the order's refunds to link,
 * and a link to the order (where refunds are made). Each order's screen lists its returns.
 */
final class Admin
{
    private const DOMAIN = 'wp-woo-returns';
    private const NONCE = 'wcr_return';

    public static function register(): void
    {
        add_filter('manage_' . Returns::POST_TYPE . '_posts_columns', self::columns(...));
        add_action('manage_' . Returns::POST_TYPE . '_posts_custom_column', self::column(...), 10, 2);
        add_action('add_meta_boxes_' . Returns::POST_TYPE, self::metaBoxes(...));
        add_action('save_post_' . Returns::POST_TYPE, self::save(...), 10, 2);
        add_action('add_meta_boxes', self::orderBox(...));
    }

    /**
     * @return array<string, string>
     */
    public static function columns(mixed $columns): array
    {
        return [
            'cb' => '<input type="checkbox">',
            'title' => __('Return', self::DOMAIN),
            'wcr_order' => __('Order', self::DOMAIN),
            'wcr_items' => __('Items', self::DOMAIN),
            'wcr_status' => __('Status', self::DOMAIN),
            'date' => __('Requested', self::DOMAIN),
        ];
    }

    public static function column(mixed $column, mixed $id): void
    {
        $return = is_int($id) ? Returns::get($id) : null;
        if ($return === null) {
            return;
        }
        match ($column) {
            'wcr_order' => self::orderLink($return->orderId),
            'wcr_items' => print(esc_html((string) array_sum(array_map(static fn(ReturnItem $item): int => $item->quantity, $return->items)))),
            'wcr_status' => print(esc_html(self::statusLabel($return->status))),
            default => null,
        };
    }

    public static function metaBoxes(): void
    {
        add_meta_box('wcr-return', __('Return', self::DOMAIN), self::box(...), Returns::POST_TYPE, 'normal', 'high');
        remove_meta_box('submitdiv', Returns::POST_TYPE, 'side');
    }

    public static function box(WP_Post $post): void
    {
        $return = Returns::get($post->ID);
        if ($return === null) {
            return;
        }
        $order = $return->orderId === null ? null : wc_get_order($return->orderId);
        if ($return->orderId !== null && !$order instanceof WC_Order) {
            echo '<p>' . esc_html__('This return\'s order no longer exists.', self::DOMAIN) . '</p>';

            return;
        }
        $order = $order instanceof WC_Order ? $order : null;
        wp_nonce_field(self::NONCE, '_wcr_nonce');
        echo '<p>' . esc_html__('Order', self::DOMAIN) . ': ';
        self::orderLink($return->orderId);
        if ($return->externalId !== null) {
            echo ' · ' . esc_html__('Mirrored from', self::DOMAIN) . ' <code>' . esc_html($return->externalId) . '</code>';
        }
        echo '</p><table class="widefat striped"><thead><tr><th>' . esc_html__('Item', self::DOMAIN) . '</th><th>' . esc_html__('Quantity', self::DOMAIN) . '</th><th>' . esc_html__('Restock', self::DOMAIN) . '</th></tr></thead><tbody>';
        foreach ($return->items as $item) {
            printf(
                '<tr><td>%s</td><td>%d</td><td>%s</td></tr>',
                esc_html(self::itemName($item, $order)),
                $item->quantity,
                $item->restock ? esc_html__('Yes', self::DOMAIN) : esc_html__('No', self::DOMAIN),
            );
        }
        echo '</tbody></table>';
        if ($return->reason !== '' || $return->note !== '') {
            echo '<p><strong>' . esc_html__('Reason', self::DOMAIN) . ':</strong> ' . esc_html(trim($return->reason . ' ' . $return->note)) . '</p>';
        }
        echo '<p><label>' . esc_html__('Status', self::DOMAIN) . ' <select name="wcr_status"><option value="' . esc_attr($return->status->value) . '">' . esc_html(self::statusLabel($return->status)) . '</option>';
        foreach ($return->status->next() as $status) {
            echo '<option value="' . esc_attr($status->value) . '">' . esc_html(self::statusLabel($status)) . '</option>';
        }
        echo '</select></label> <label>' . esc_html__('Resolution', self::DOMAIN) . ' <select name="wcr_resolution">';
        foreach (Resolution::cases() as $resolution) {
            printf('<option value="%s"%s>%s</option>', esc_attr($resolution->value), selected($resolution->value, $return->resolution->value, false), esc_html(self::resolutionLabel($resolution)));
        }
        echo '</select></label></p>';
        if ($order === null) {
            if ($return->refundTotal !== null) {
                echo '<p><strong>' . esc_html__('Refunded', self::DOMAIN) . ':</strong> ' . wp_kses_post(wc_price((float) $return->refundTotal, $return->currency === null ? [] : ['currency' => $return->currency])) . '</p>';
            }
            echo '<p class="description">' . esc_html__('A return with no original order has no WooCommerce refund, so its money is not in WooCommerce\'s refund reports.', self::DOMAIN) . '</p>';
            $note = get_post_meta($post->ID, Returns::RESTOCK_NOTE, true);
            if (is_string($note) && $note !== '') {
                echo '<p><strong>' . esc_html__('Restocked', self::DOMAIN) . ':</strong> ' . esc_html($note) . '</p>';
            }
            submit_button(__('Update return', self::DOMAIN));

            return;
        }
        $refunds = $order->get_refunds();
        if ($refunds !== []) {
            echo '<fieldset><legend>' . esc_html__('Refunds that settle it', self::DOMAIN) . '</legend>';
            foreach ($refunds as $refund) {
                printf(
                    '<label><input type="checkbox" name="wcr_refunds[]" value="%d"%s> %s</label><br>',
                    $refund->get_id(),
                    checked(in_array($refund->get_id(), $return->refundIds, true), true, false),
                    wp_kses_post(sprintf('#%d · %s · %s', $refund->get_id(), wc_price((float) $refund->get_amount(), ['currency' => $order->get_currency()]), $refund->get_reason())),
                );
            }
            echo '</fieldset>';
        }
        printf('<p><a class="button" href="%s">%s</a></p>', esc_url($order->get_edit_order_url()), esc_html__('Open the order to refund', self::DOMAIN));
        submit_button(__('Update return', self::DOMAIN));
    }

    public static function save(mixed $id, mixed $post): void
    {
        if (!is_int($id) || !isset($_POST['_wcr_nonce']) || !is_string($_POST['_wcr_nonce']) || wp_verify_nonce(sanitize_key($_POST['_wcr_nonce']), self::NONCE) === false || !current_user_can('edit_post', $id)) {
            return;
        }
        $return = Returns::get($id);
        if ($return === null) {
            return;
        }
        $status = ReturnStatus::tryFrom(is_string($_POST['wcr_status'] ?? null) ? sanitize_key($_POST['wcr_status']) : '') ?? $return->status;
        if ($status !== $return->status && !in_array($status, $return->status->next(), true)) {
            $status = $return->status;
        }
        $resolution = Resolution::tryFrom(is_string($_POST['wcr_resolution'] ?? null) ? sanitize_key($_POST['wcr_resolution']) : '') ?? $return->resolution;
        $posted = is_array($_POST['wcr_refunds'] ?? null) ? $_POST['wcr_refunds'] : [];
        $refunds = array_values(array_filter(array_map(static fn(mixed $refund): int => is_numeric($refund) ? (int) $refund : 0, $posted), static fn(int $refund): bool => $refund > 0));
        remove_action('save_post_' . Returns::POST_TYPE, self::save(...));
        try {
            Returns::save($return->decided($status, $resolution, $refunds), $id);
        } catch (InvalidArgumentException) {
            // The items were valid when the return was made; nothing about them changes here.
        }
    }

    /** On an order's screen: its returns. */
    public static function orderBox(): void
    {
        foreach (['shop_order', 'woocommerce_page_wc-orders'] as $screen) {
            add_meta_box('wcr-order-returns', __('Returns', self::DOMAIN), self::orderReturns(...), $screen, 'side');
        }
    }

    public static function orderReturns(mixed $postOrOrder): void
    {
        $order = $postOrOrder instanceof WP_Post ? wc_get_order($postOrOrder->ID) : $postOrOrder;
        if (!$order instanceof WC_Order) {
            return;
        }
        $returns = Returns::forOrder($order->get_id());
        if ($returns === []) {
            echo '<p>' . esc_html__('None.', self::DOMAIN) . '</p>';

            return;
        }
        echo '<ul>';
        foreach ($returns as $id => $return) {
            printf('<li><a href="%s">#%d</a> · %s</li>', esc_url((string) get_edit_post_link($id)), $id, esc_html(self::statusLabel($return->status)));
        }
        echo '</ul>';
    }

    public static function statusLabel(ReturnStatus $status): string
    {
        return match ($status) {
            ReturnStatus::Requested => __('Requested', self::DOMAIN),
            ReturnStatus::Approved => __('Approved', self::DOMAIN),
            ReturnStatus::Rejected => __('Rejected', self::DOMAIN),
            ReturnStatus::Received => __('Received', self::DOMAIN),
            ReturnStatus::Completed => __('Completed', self::DOMAIN),
            ReturnStatus::Cancelled => __('Cancelled', self::DOMAIN),
        };
    }

    private static function resolutionLabel(Resolution $resolution): string
    {
        return match ($resolution) {
            Resolution::None => __('Not decided', self::DOMAIN),
            Resolution::Refund => __('Refund', self::DOMAIN),
            Resolution::Exchange => __('Exchange', self::DOMAIN),
            Resolution::StoreCredit => __('Store credit', self::DOMAIN),
        };
    }

    /** What an item is called: its order line's name, else what the till called it, else its product's name. */
    private static function itemName(ReturnItem $item, ?WC_Order $order): string
    {
        if ($item->orderItemId !== null) {
            $line = $order?->get_item($item->orderItemId);

            return $line instanceof WC_Order_Item_Product ? $line->get_name() : '#' . $item->orderItemId;
        }

        return $item->name !== '' ? $item->name : (Returns::product($item, null)?->get_name() ?? '#' . (string) $item->productId);
    }

    private static function orderLink(?int $orderId): void
    {
        if ($orderId === null) {
            echo esc_html__('No original order', self::DOMAIN);

            return;
        }
        $order = wc_get_order($orderId);
        if ($order instanceof WC_Order) {
            printf('<a href="%s">#%s</a>', esc_url($order->get_edit_order_url()), esc_html($order->get_order_number()));
        } else {
            echo '#' . esc_html((string) $orderId);
        }
    }
}
