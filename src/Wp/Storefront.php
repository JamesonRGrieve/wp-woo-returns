<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooReturns\Wp;

use DateTimeImmutable;
use InvalidArgumentException;
use WC_Order;
use WC_Order_Item_Product;
use WooReturns\ReturnItem;
use WooReturns\ReturnRequest;
use WooReturns\ReturnStatus;

/**
 * The customer's side, in My Account: a Returns tab listing their returns, a "Return items" action on each
 * completed order inside the return window, and the request form (which items, how many, why). A request
 * starts as Requested for the shop to approve; the shop is told by the `wp_woo_returns_status` action.
 */
final class Storefront
{
    public const ENDPOINT = 'returns';
    /** Days after an order is completed that its items may be returned; 0 means no limit. */
    public const WINDOW_OPTION = 'wcr_window_days';
    public const DEFAULT_WINDOW = 30;

    private const DOMAIN = 'wp-woo-returns';
    private const NONCE = 'wcr_request';

    public static function register(): void
    {
        add_action('init', static fn() => add_rewrite_endpoint(self::ENDPOINT, EP_ROOT | EP_PAGES));
        add_filter('woocommerce_get_query_vars', self::queryVars(...));
        add_filter('woocommerce_account_menu_items', self::menu(...));
        add_action('woocommerce_account_' . self::ENDPOINT . '_endpoint', self::page(...));
        add_filter('woocommerce_my_account_my_orders_actions', self::orderAction(...), 10, 2);
        add_action('template_redirect', self::submit(...));
    }

    /**
     * @return array<string, string>
     */
    public static function queryVars(mixed $vars): array
    {
        $out = [];
        foreach (is_array($vars) ? $vars : [] as $key => $var) {
            if (is_string($var)) {
                $out[(string) $key] = $var;
            }
        }
        $out[self::ENDPOINT] = self::ENDPOINT;

        return $out;
    }

    /**
     * @return array<string, string>
     */
    public static function menu(mixed $items): array
    {
        $items = is_array($items) ? array_filter($items, is_string(...)) : [];
        $menu = [];
        foreach ($items as $key => $label) {
            if ($key === 'customer-logout') {
                $menu[self::ENDPOINT] = __('Returns', self::DOMAIN);
            }
            $menu[(string) $key] = $label;
        }
        $menu[self::ENDPOINT] ??= __('Returns', self::DOMAIN);

        return $menu;
    }

    /**
     * @return array<string, array{url: string, name: string}>
     */
    public static function orderAction(mixed $actions, mixed $order): array
    {
        $actions = is_array($actions) ? $actions : [];
        if ($order instanceof WC_Order && self::returnable($order) !== []) {
            $actions['wcr-return'] = [
                'url' => add_query_arg('order', $order->get_id(), wc_get_account_endpoint_url(self::ENDPOINT)),
                'name' => __('Return items', self::DOMAIN),
            ];
        }

        /** @var array<string, array{url: string, name: string}> $actions */
        return $actions;
    }

    /** The Returns tab: the request form for ?order=, otherwise the customer's returns. */
    public static function page(): void
    {
        $customer = get_current_user_id();
        $orderId = isset($_GET['order']) && is_string($_GET['order']) ? absint($_GET['order']) : 0;
        $order = $orderId > 0 ? wc_get_order($orderId) : null;
        if ($order instanceof WC_Order && $order->get_customer_id() === $customer) {
            self::form($order);

            return;
        }
        if (isset($_GET['wcr-sent'])) {
            wc_print_notice(__('Your return request was sent. We\'ll let you know when it is approved.', self::DOMAIN));
        }
        $returns = Returns::forCustomer($customer);
        if ($returns === []) {
            echo '<p>' . esc_html__('You have no returns. To return items, choose "Return items" on an order.', self::DOMAIN) . '</p>';

            return;
        }
        echo '<table class="woocommerce-orders-table shop_table shop_table_responsive"><thead><tr><th>' . esc_html__('Return', self::DOMAIN) . '</th><th>' . esc_html__('Order', self::DOMAIN) . '</th><th>' . esc_html__('Items', self::DOMAIN) . '</th><th>' . esc_html__('Status', self::DOMAIN) . '</th></tr></thead><tbody>';
        foreach ($returns as $id => $return) {
            $returnOrder = $return->orderId === null ? null : wc_get_order($return->orderId);
            printf(
                '<tr><td data-title="%s">#%d</td><td data-title="%s">%s</td><td data-title="%s">%d</td><td data-title="%s">%s</td></tr>',
                esc_attr__('Return', self::DOMAIN),
                $id,
                esc_attr__('Order', self::DOMAIN),
                $returnOrder instanceof WC_Order ? '<a href="' . esc_url($returnOrder->get_view_order_url()) . '">#' . esc_html($returnOrder->get_order_number()) . '</a>' : '',
                esc_attr__('Items', self::DOMAIN),
                array_sum(array_map(static fn(ReturnItem $item): int => $item->quantity, $return->items)),
                esc_attr__('Status', self::DOMAIN),
                esc_html(Admin::statusLabel($return->status)),
            );
        }
        echo '</tbody></table>';
    }

    /** Handles a posted request, then sends the customer back to their returns. */
    public static function submit(): void
    {
        if (!isset($_POST['_wcr_request']) || !is_string($_POST['_wcr_request']) || wp_verify_nonce(sanitize_key($_POST['_wcr_request']), self::NONCE) === false) {
            return;
        }
        $order = wc_get_order(isset($_POST['wcr_order']) && is_string($_POST['wcr_order']) ? absint($_POST['wcr_order']) : 0);
        if (!$order instanceof WC_Order || $order->get_customer_id() !== get_current_user_id() || get_current_user_id() === 0) {
            return;
        }
        $left = self::returnable($order);
        $posted = is_array($_POST['wcr_qty'] ?? null) ? $_POST['wcr_qty'] : [];
        $items = [];
        foreach ($left as $line => $units) {
            $quantity = isset($posted[$line]) && is_string($posted[$line]) ? min($units, absint($posted[$line])) : 0;
            if ($quantity > 0) {
                $items[] = new ReturnItem($line, $quantity);
            }
        }
        $reason = isset($_POST['wcr_reason']) && is_string($_POST['wcr_reason']) ? sanitize_textarea_field(wp_unslash($_POST['wcr_reason'])) : '';
        if ($items === []) {
            wc_add_notice(__('Choose at least one item to return.', self::DOMAIN), 'error');

            return;
        }
        if ($reason === '') {
            wc_add_notice(__('Tell us why you are returning the items.', self::DOMAIN), 'error');

            return;
        }
        try {
            Returns::save(new ReturnRequest($order->get_id(), $items, ReturnStatus::Requested, $reason, requestedAt: new DateTimeImmutable()));
        } catch (InvalidArgumentException) {
            wc_add_notice(__('Those items can no longer be returned.', self::DOMAIN), 'error');

            return;
        }
        wp_safe_redirect(add_query_arg('wcr-sent', '1', wc_get_account_endpoint_url(self::ENDPOINT)));
        exit;
    }

    /**
     * Units the customer may still return, by order line: none unless the order is completed and inside the window.
     *
     * @return array<int, int>
     */
    public static function returnable(WC_Order $order): array
    {
        $completed = $order->get_date_completed();
        if (!$order->has_status('completed') || $completed === null) {
            return [];
        }
        $option = get_option(self::WINDOW_OPTION, self::DEFAULT_WINDOW);
        $window = is_numeric($option) ? (int) $option : self::DEFAULT_WINDOW;
        if ($window > 0 && $completed->getTimestamp() + $window * DAY_IN_SECONDS < time()) {
            return [];
        }
        $returned = Returns::returned($order->get_id());
        $left = [];
        foreach (Returns::ordered($order) as $line => $units) {
            $units -= $returned[$line] ?? 0;
            if ($units > 0) {
                $left[$line] = $units;
            }
        }

        return $left;
    }

    private static function form(WC_Order $order): void
    {
        $left = self::returnable($order);
        if ($left === []) {
            echo '<p>' . esc_html__('Nothing on this order can be returned now.', self::DOMAIN) . '</p>';

            return;
        }
        /* translators: %s: order number */
        echo '<h2>' . esc_html(sprintf(__('Return items from order #%s', self::DOMAIN), $order->get_order_number())) . '</h2>';
        echo '<form method="post" class="wcr-request">';
        wp_nonce_field(self::NONCE, '_wcr_request');
        printf('<input type="hidden" name="wcr_order" value="%d">', $order->get_id());
        echo '<table class="shop_table shop_table_responsive"><thead><tr><th>' . esc_html__('Item', self::DOMAIN) . '</th><th>' . esc_html__('Quantity to return', self::DOMAIN) . '</th></tr></thead><tbody>';
        foreach ($left as $line => $units) {
            $item = $order->get_item($line);
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }
            printf(
                '<tr><td data-title="%1$s"><label for="wcr-qty-%3$d">%2$s</label></td><td data-title="%4$s"><input type="number" id="wcr-qty-%3$d" name="wcr_qty[%3$d]" min="0" max="%5$d" value="0" inputmode="numeric"></td></tr>',
                esc_attr__('Item', self::DOMAIN),
                esc_html($item->get_name()),
                $line,
                esc_attr__('Quantity to return', self::DOMAIN),
                $units,
            );
        }
        echo '</tbody></table>';
        echo '<p class="form-row form-row-wide"><label for="wcr-reason">' . esc_html__('Why are you returning them?', self::DOMAIN) . ' <span class="required">*</span></label><textarea id="wcr-reason" name="wcr_reason" rows="3" required></textarea></p>';
        echo '<p><button type="submit" class="button">' . esc_html__('Request return', self::DOMAIN) . '</button></p></form>';
    }
}
