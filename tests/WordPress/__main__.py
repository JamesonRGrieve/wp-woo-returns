# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 Jameson Grieve
"""A return from the customer's request to the shelf, on a real WordPress and WooCommerce.

python3 -I tests/WordPress <site url>, with WP set to the wp command.
"""

import json
import re
import secrets
import sys

from shop import Shop, Visitor, together

SETUP = r"""
$product = new WC_Product_Simple();
$product->set_name('Mug');
$product->set_regular_price('18');
$product->set_manage_stock(true);
$product->set_stock_quantity(10);
$mug = $product->save();
$buyer = wc_create_new_customer('sam@example.com', 'sam', wp_generate_password());
$sell = static function (int $units) use ($mug, $buyer): array {
    $order = wc_create_order(['customer_id' => $buyer]);
    $line = $order->add_product(wc_get_product($mug), $units);
    $order->calculate_totals();
    $order->update_status('completed');
    return [$order->get_id(), $line];
};
[$first, $line] = $sell(3);
[$second, $other] = $sell(2);
flush_rewrite_rules();
echo wp_json_encode(['mug' => $mug, 'buyer' => $buyer, 'first' => $first, 'line' => $line, 'second' => $second,
    'other' => $other]);
"""
USE = r"""
use WooReturns\ReturnItem;
use WooReturns\ReturnRequest;
use WooReturns\ReturnStatus;
use WooReturns\Wp\Returns;
$decide = static function (int $id, ReturnStatus $status): void {
    $return = Returns::get($id);
    Returns::save($return->decided($status, $return->resolution, []), $id);
};
"""


def signed_in(shop: Shop) -> Visitor:
    """Let the customer in."""
    who = shop.visitor()
    password = secrets.token_urlsafe()
    shop.php(f"wp_set_password('{password}', {shop.id['buyer']});")
    page = who.ask("/?pagename=my-account")[1]
    token = re.search(r'name="woocommerce-login-nonce" value="([^"]+)"', page)
    fields = {"username": "sam", "password": password, "login": "Log in"}
    who.post("/?pagename=my-account", fields | {"woocommerce-login-nonce": token[1] if token else ""})
    return who


def stock(shop: Shop) -> str:
    """Count the mugs on the shelf."""
    return shop.php(f"echo (int) wc_get_product({shop.id['mug']})->get_stock_quantity();")


def returns(shop: Shop, order: str) -> dict[str, int]:
    """Read an order's returns: how many units each holds."""
    found: dict[str, int] | list[int] = json.loads(
        shop.php(
            f"{USE} echo wp_json_encode(array_map(static fn($r) => array_sum($r->held()),"
            f"Returns::forOrder({shop.id[order]})));"
        )
    )
    return found if isinstance(found, dict) else {}


def ask(shop: Shop) -> str:
    """Ask for more at once than was bought, as a customer with several windows does."""
    who = signed_in(shop)
    orders = who.ask("/?pagename=my-account&orders")[1]
    shop.check("the order offers a return", passed="Return items" in orders)
    address = f"/?pagename=my-account&returns&order={shop.id['first']}"
    page = who.ask(address)[1]
    token = re.search(r'name="_wcr_request" value="([^"]+)"', page)
    shop.check("its form is there", passed=token is not None and 'max="3"' in page)
    fields = {
        "_wcr_request": token[1] if token else "",
        "wcr_order": str(shop.id["first"]),
        f"wcr_qty[{shop.id['line']}]": "2",
        "wcr_reason": "Too small",
    }
    together([lambda: who.post(address, fields) for _ in range(6)])
    held = returns(shop, "first")
    shop.check("asked six times at once, no more is held than bought", passed=sum(held.values()) == 3, found=held)
    stranger = shop.visitor()
    stranger.post(address, fields)
    shop.check("a stranger can't ask", passed=returns(shop, "first") == held, found=returns(shop, "first"))
    shop.check("nothing is on the shelf yet", passed=stock(shop) == "5", found=stock(shop))
    return next((number for number, units in held.items() if units == 2), "0")


def receive(shop: Shop, number: str) -> None:
    """Take the parcel in, twice at once."""
    shop.php(f"{USE} $decide({number}, ReturnStatus::Approved);")
    code = f"{USE} $decide({number}, ReturnStatus::Received);"
    together([lambda: shop.php(code) for _ in range(3)])
    shop.check("received, its two units are back once", passed=stock(shop) == "7", found=stock(shop))


def refund(shop: Shop, order: str, line: str) -> None:
    """Refund two units on the order's screen, restocking them there."""
    shop.php(
        f"wc_create_refund(['order_id' => {shop.id[order]}, 'amount' => 36, 'restock_items' => true,"
        f"'line_items' => [{shop.id[line]} => ['qty' => 2, 'refund_total' => 36]]]);"
    )


def settle(shop: Shop) -> None:
    """Restock with WooCommerce's own refund and cancellation, before and after a return."""
    shop.php(f"wc_get_order({shop.id['first']})->update_status('cancelled');")
    shop.check("cancelling adds only the third unit", passed=stock(shop) == "8", found=stock(shop))
    refund(shop, "second", "other")
    shop.check("a refund restocks its two", passed=stock(shop) == "10", found=stock(shop))
    items = f"[new ReturnItem({shop.id['other']}, 2)]"
    shop.php(f"{USE} Returns::save(new ReturnRequest({shop.id['second']}, {items}, ReturnStatus::Completed));")
    shop.check("the return after it doesn't again", passed=stock(shop) == "10", found=stock(shop))
    items = f"[new ReturnItem(null, 1, productId: {shop.id['mug']}, name: 'Mug', amount: '18.00')]"
    more = "refundTotal: '18.00', currency: 'CAD'"
    shop.php(f"{USE} Returns::save(new ReturnRequest(null, {items}, ReturnStatus::Completed, {more}));")
    shop.check("one with no order adds its unit", passed=stock(shop) == "11", found=stock(shop))


def main() -> int:
    """Run every check; 1 when one failed."""
    shop = Shop(sys.argv[1], SETUP)
    number = ask(shop)
    receive(shop, number)
    settle(shop)
    return shop.finish("WooReturns", "wp-woo-returns")


if __name__ == "__main__":
    sys.exit(main())
