# wp-woo-returns

Returns and RMA for WooCommerce, linked to orders, refunds and restocking.

A companion to [wp-woo-idempotent-importer](https://github.com/JamesonRGrieve/wp-woo-idempotent-importer):
the importer mirrors stores from Shopify, BigCommerce, Squarespace, Wix, Magento, Lightspeed, Ecwid, Etsy and
Square into WooCommerce, and must enforce everything the source store enforced. Where WooCommerce can't hold
a concern natively, a companion plugin like this one holds it, one plugin per concern.

## Scope

- Return requests with items, reason, status, and any refund or exchange.
- Linked to the original order, its refunds and restocking.
- A customer-facing return request flow.

## What it does

A **return** belongs to one order: which order lines come back and how many, the reason, where it stands, and
what the customer gets (a refund, an exchange or store credit). It moves Requested → Approved → Received →
Completed, or ends Rejected or Cancelled. A line can't be returned past what was ordered, counting the order's
other returns (rejected and cancelled ones give their units back).

A **return with no original order** (a no-receipt return at a till, such as Square's) names products instead of
order lines, or only what the till called an item, and keeps what was refunded and its currency on the return
itself. WooCommerce refunds belong to orders, so **that money is not in WooCommerce's refund reports**; the
return's screen says so. Its restocking note is kept on the return. Customers can't create one: they come from
the importer or the PHP API.

- **Customers** ask for a return in My Account: completed orders inside the return window (30 days by default,
  option `wcr_window_days`, 0 for no limit) get a "Return items" action, the form takes quantities per line and a
  reason, and the **Returns** tab lists their returns and where each stands.
- **The shop** handles them under WooCommerce → Returns: the items and reason, the next status, the
  resolution, and the order's refunds that settle it (refunds are made on the order as usual). Each order's
  screen lists its returns.
- **Restocking:** when a return reaches Received (or is completed), its restockable items go back into stock
  once, with an order note. What the order's line took from stock is counted down as WooCommerce does, so restocking a
  refund or cancelling the order doesn't add the same units again, and units the order never took aren't added.
- Every status change fires `wp_woo_returns_status` ($id, $return, $previousStatus) for emails or workflows.

## PHP API

```php
use WooReturns\Resolution;
use WooReturns\ReturnItem;
use WooReturns\ReturnRequest;
use WooReturns\ReturnStatus;
use WooReturns\Wp\Returns;

// A return mirrored from another system: found again by its external ID; unchanged, it writes nothing.
$id = Returns::upsert('shopify:gid://shopify/Return/7', new ReturnRequest(
    $orderId,
    [new ReturnItem($lineItemId, 1, restock: true)],
    ReturnStatus::Completed,
    reason: 'Too small',
    resolution: Resolution::Refund,
    refundIds: [$refundId],
    externalId: 'shopify:gid://shopify/Return/7',
));

// A no-receipt return: no order, so items name products (or only a name) and the return keeps its refund total.
$id = Returns::upsert('square:return-order:Q7', new ReturnRequest(
    null,
    [new ReturnItem(null, 1, productId: $productId, name: 'Mug', amount: '18.00')],
    ReturnStatus::Completed,
    resolution: Resolution::Refund,
    externalId: 'square:return-order:Q7',
    customerId: $customerId,   // or null
    refundTotal: '18.00',
    currency: 'CAD',
));

Returns::save($return, $id);        // create (no $id) or update
Returns::get($id);                  // the return, or null
Returns::forOrder($orderId);        // by return ID
Returns::forCustomer($customerId);
```

`save` refuses (InvalidArgumentException) a return whose order is gone or whose items aren't on the order or are
already returned, and a return that mixes order lines with products. Returns are private `wcr_return` posts with their data as JSON meta (`_wcr_data`) and the order,
customer, status and external ID beside it for lookups.

## Status

Returns, the admin screens, the customer request flow and restocking are built, with unit tests;
`tools/site-test.sh` checks them on a real WordPress and WooCommerce.

## Development

```
composer install   # also wires the pre-commit hook
bash tools/ci.sh <result dir>   # the whole gate, in podman: format, types, tests, coverage, ratchets, audit
```

## License

AGPL-3.0-or-later.
