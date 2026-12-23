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

- **Customers** ask for a return in My Account: completed orders inside the return window (30 days by default,
  option `wcr_window_days`, 0 for no limit) get a "Return items" action, the form takes quantities per line and a
  reason, and the **Returns** tab lists their returns and where each stands.
- **The shop** handles them under WooCommerce → Returns: the items and reason, the next status, the
  resolution, and the order's refunds that settle it (refunds are made on the order as usual). Each order's
  screen lists its returns.
- **Restocking:** when a return reaches Received (or is completed), its restockable items go back into stock
  once, with an order note.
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

Returns::save($return, $id);        // create (no $id) or update
Returns::get($id);                  // the return, or null
Returns::forOrder($orderId);        // by return ID
Returns::forCustomer($customerId);
```

`save` refuses (InvalidArgumentException) a return whose order is gone or whose items aren't on the order or are
already returned. Returns are private `wcr_return` posts with their data as JSON meta (`_wcr_data`) and the order,
customer, status and external ID beside it for lookups.

## Status

Returns, the admin screens, the customer request flow and restocking are built, with unit tests. Tracked on the
importer's Deck card (http://192.168.1.12/index.php/apps/deck/board/12/card/460).

## Development

```
composer install   # also wires the pre-commit hook
composer check     # lint, format, PHPStan max, unit tests, audit, validate
```

## License

AGPL-3.0-or-later.
