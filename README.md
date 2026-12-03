# Eva for Magento 2 (`GoEvaCom_Integration`)

Eva last-mile delivery integration for Magento 2 / Adobe Commerce. The module adds Eva as a
shipping carrier: it quotes live delivery prices at checkout, books the delivery with Eva when
the order is shipped (marked ready for delivery), and receives real-time delivery status
updates through webhooks.

- Composer package: `goevacom/magento-integration`
- Module name: `GoEvaCom_Integration`
- Tested on Magento **2.4.8** (Community), PHP 8.2–8.4

## How it works

| Step | What happens |
| --- | --- |
| Cart / checkout | If every item in the cart is marked *Eva deliverable* and a destination **postal code** is known (a cart "estimate shipping" block is enough — street and city are optional), the module requests a quote (`POST /api/v3/rides/quotes`) and shows Eva as a shipping method with the live price. Out-of-zone or temporarily unavailable destinations can optionally show the method greyed out with a message (see *Show Method if Not Applicable*). |
| Delivery instructions | When Eva is selected, an optional "Delivery Instructions" textarea appears. The note is saved on the quote and forwarded to the driver. |
| Order placed | The order is recorded with the Eva method and the quoted price. No ride is booked yet — the store prepares the order first. |
| Order ready (booking) | Controlled by **Booking Trigger**. Default — *When a shipment is created* (Ship in the admin, or `POST /V1/order/:id/ship`): one ride per **shipment** carrying that shipment's items, referenced by the shipment increment id (partial fulfillment and multi-source inventory each book their own ride). Opt-in — *When the order reaches a status*: the ride is booked the moment the order enters the **Booking Trigger Status** (the merchant selects one of their **existing** statuses, e.g. their "ready for pickup" status — the module creates no statuses), whether set by an admin comment, the POS synchronization or any integration saving the order; one ride per **order**, referenced by the order increment id. In both cases: weights converted to kg, phones in E.164, delivery note forwarded, ride id + tracking URL persisted, status-history comment with the tracking link. If booking fails, the shipment (or status change) is aborted with an admin-facing error. |
| Delivery updates | Eva calls `https://<your-site>/evadelivery/webhook` for each delivery event (driver accepted, picked up, delivered, cancelled, returned, photo proof…). Each event is recorded as an order status-history comment, with the shipment reference on multi-shipment orders. When the ride was booked per shipment, the event is also written on that shipment's own comment log, so every expedition of a multi-shipper order carries its full delivery trail (dispatched, departed, delivered…) independently. |
| Cancellation (both ways) | **Magento → Eva**: cancelling the order cancels every booked ride with Eva (with a reason); a ride Eva can no longer cancel is reported in the order history without blocking the cancellation. **Eva → Magento**: when Eva cancels the ride (webhook event 4), the stored ride references are cleared so the order can be re-booked (set it back to the trigger status); if the entire order was Eva's (whole-cart mode) and Magento still allows it, the order is cancelled to mirror Eva — mixed per-item orders are never auto-cancelled. |

## Installation

```bash
bin/composer require goevacom/magento-integration
bin/magento module:enable GoEvaCom_Integration
bin/magento setup:upgrade
bin/magento cache:flush
```

To install a version not yet published on Packagist (e.g. a release branch), point Composer
at the GitHub repository first:

```bash
bin/composer config repositories.goevacom vcs https://github.com/GoEvaCom/magento-eva
bin/composer require goevacom/magento-integration:"dev-<branch-name>"
```

then run the same `module:enable` / `setup:upgrade` / `cache:flush` commands.

The `is_eva_deliverable` product attribute ("Livraison Express") is created automatically by a
data patch during `setup:upgrade`. If it is ever missing, you can manage it manually:

```bash
bin/magento evadelivery:attribute:create   # create the attribute
bin/magento evadelivery:attribute:remove   # remove it
```

## Configuration

**Stores → Configuration → Sales → Delivery Methods → Eva**

| Field | Scope | Description |
| --- | --- | --- |
| Enabled | website/store view | Turns the carrier on/off at checkout. |
| Title / Method Name | website/store view | Labels shown at checkout. |
| Run in Production | global | `No` = staging (test orders, no real drivers or charges). `Yes` = production. |
| Production Token / Staging Token | global | API token issued by Eva, one per environment, shared by all stores. Validated on save, stored encrypted. |
| Validate Token | global | Validates the token without saving; shows the webhook URL to give to the Eva team. |
| Price Mode / Fixed Price | store view | **Live Eva quote** (default) or a price you set (`0` = free delivery; Eva still bills the real ride cost). |
| Booking Trigger | website/store view | When the ride is booked: **When a shipment is created** (default — one ride per expedition) or **When the order reaches a status** (one ride per order). |
| Booking Trigger Status | website/store view | *Status trigger only, required.* Your existing status that books the delivery. The module never creates or modifies statuses. |
| Eva Reference Number | website/store view | The number Eva uses in customer SMS/emails and in store: **shipment number** (default) or **order number**. Rides booked on an order status always use the order number; both numbers always travel in the ride metadata. |
| Status When Driver Picks Up / Delivered | store view | Optional statuses (yours) applied on pickup and delivery. Default: no status change. |
| Fulfillment Mode | website/store view | **Whole cart** (default) or **Per item** for mixed carts — see [Per-item fulfillment](#per-item-fulfillment-mixed-carts). |
| Per-Item Method Field / Per-Item Eva Values | website/store view | *Per item only.* The item field carrying the customer's choice (`shipping_method`) and the value(s) meaning Eva (`ShipByEva`). |
| Branch Resolution Mode | website/store view | Pickup branch source: **Per store view** (default) or **Store-locator cookie** — see [Branch selection](#branch-selection-via-store-locator-cookie-single-website-no-custom-code). |
| Branch Cookie Name / Branch Definitions / Default Branch | website/store view | *Cookie mode only.* The cookie name, the JSON branch map, and the fallback branch. |
| Allowed Delivery Zones | website/store view | *Store-view mode only.* FSA prefixes (`H3B`) or full postal codes limiting where Eva shows. Empty = no restriction. |
| Show Method if Not Applicable | website/store view | `Yes` = show Eva greyed out with a message when unavailable, instead of hiding it. |
| Out-of-Zone Message / Service Unavailable Message | website/store view | The two messages shown when the above is enabled. |

API endpoints (defaults in `etc/config.xml`):

- Staging: `https://api.athena.staging.goeva.com`
- Production: `https://api.goeva.com`

### Required store settings

Eva will not appear at checkout unless the pickup information is complete:

- **Shipping origin** — Stores → Configuration → Sales → Shipping Settings → Origin
  (street, city, province, postal code). Used as the pickup address.
- **Store information** — Stores → Configuration → General → Store Information
  (store name and phone). Used as pickup contact for the driver.

### Multi-store setup (one token, many pickup origins)

Retailers with several stores (websites/store views) share a **single Eva token**, while each
store ships from its own address:

1. Set the token once at **Default Config** scope.
2. For each website/store view, switch the configuration scope and set its own
   **Shipping Settings → Origin** (the Eva pickup address) and **Store Information**
   name/phone (the pickup contact given to the driver).
3. Toggle **Enabled** per store: stores that don't offer express delivery simply leave Eva off.
4. Optionally set **Allowed Delivery Zones** per store to limit where Eva shows while rolling
   out gradually.

Quotes and bookings always use the origin of the store the customer is shopping on, so prices
reflect the distance from that store.

### Branch selection via store-locator cookie (single website, no custom code)

Some retailers run a **single website** where the customer's branch is chosen by a store
locator and persisted in a cookie (e.g. `store_number`), with per-branch
inventory and prices. The module supports this natively — set **Branch Resolution Mode**
to *Store-locator cookie* and configure, with no code on the merchant side:

| Field | Example | Meaning |
| --- | --- | --- |
| Branch Cookie Name | `store_number` | Cookie carrying the customer's branch id. |
| Branch Definitions | JSON below | Branch id → pickup address/contact, delivery zones, active flag. |
| Default Branch | `102` | Used when the cookie is absent or unknown (empty = Eva hidden until a branch is chosen). |

```json
{
  "102": {
    "name": "Succursale Sainte-Catherine",
    "address": "1000, Route 132, Sainte-Catherine, QC, J5C 1V9",
    "phone": "450-555-0132",
    "zones": ["J5A", "J5B", "J5C", "J4W"],
    "active": true
  },
  "107": {
    "name": "Succursale Saint-Amable",
    "address": "900, rue Principale, Saint-Amable, QC, J0L 1N0",
    "phone": "450-555-0177",
    "zones": [],
    "active": false
  }
}
```

How it behaves:

- **Quote time** (cart estimate, checkout): the branch is read from the cookie of the
  current request; its `zones` gate availability and its `address` is the pickup origin.
- **Order placement**: the branch id is frozen onto the order
  (`sales_order.eva_pickup_branch`).
- **Booking time** (shipment created in the admin, where no customer cookie exists): the
  branch is read back from the order, so the ride picks up from the branch the customer
  was shopping at. Branch name/phone are sent to the driver as pickup contact.
- A branch with `"active": false` (or an unknown cookie with no default) shows the
  out-of-zone message instead of quoting (with *Show Method if Not Applicable*).

Merchants with a bespoke store-selection mechanism that a cookie lookup cannot express can
still replace the resolver entirely via a single `di.xml` preference on
`GoEvaCom\Integration\Api\OriginResolverInterface` (each method receives the `RateRequest`
at quote time and the `Order` at booking time as `$context`).

**How to edit a per-store value in the admin:** on the configuration page, use the scope
switcher at the **top-left** (it says "Default Config" by default) and pick the store view.
Then uncheck **Use Default / Use Website** next to the field, enter the value, **Save Config**
and flush the cache. Note that **Default Config shows the global fallback** — it is normal for
Allowed Delivery Zones to look empty there while each store view has its own list; switch the
scope to see a store's actual values. Token and environment fields only appear at Default
Config because they are global.

### Per-item fulfillment (mixed carts)

Some merchants let the customer pick a delivery method **per cart line** (e.g. each item
has Pickup in store / Ship by parcel / Ship by truck radios in the cart, stored in a
custom `shipping_method` column on `quote_item`). On such sites a single order routinely
mixes pickup items with delivered items, and the order-level shipping method cannot tell
which items are Eva's. Set **Fulfillment Mode = Per item** to plug into that architecture
without custom code:

- **Quoting** — Eva rates only the Eva-deliverable items that are assigned to it. An item
  is assigned to Eva when its *Per-Item Method Field* (default `shipping_method`) equals
  one of the *Per-Item Eva Values* (default `ShipByEva`), or, as a fallback, when its
  `additional_data` JSON contains `{"eva_delivery": true}`. Items with no explicit choice
  default to participating if they are Eva-deliverable. If every item opted out, Eva is
  not offered.
- **Order placement** — every order item is stamped with an explicit
  `{"eva_delivery": true|false}` flag in `additional_data`, so the decision survives
  independently of the merchant's custom columns.
- **Booking** — only the flagged items go on the ride. With the status trigger the order
  books one ride carrying its Eva items; with the shipment trigger a shipment books only
  if it contains flagged items (pickup/parcel expeditions are skipped silently, info
  log). The order-level shipping method is ignored in this mode.

In the default **Whole cart** mode the historical behavior is unchanged: Eva appears only
when all items in the cart are Eva-deliverable, and a shipment books the entire ride.

### Marking products

Set **Livraison Express** (`is_eva_deliverable`) to *Yes* on each product eligible for Eva
delivery (Catalog → Products → edit product). In **Whole cart** mode Eva only shows at
checkout when **all** items in the cart are eligible; in **Per item** mode ineligible items
simply cannot be assigned to Eva while the rest of the cart still quotes.

## Webhooks

The module exposes `POST https://<your-site>/evadelivery/webhook`. This URL is fixed — provide
it to the Eva team, who registers it on their side with your API token as the webhook key (the
Validate Token button displays the exact URL). Authentication: Eva sends that key verbatim in
the `Authorization` header; the module compares it in constant time and answers `401` on
mismatch. Successful calls return `200 {"received": true}`.

Payload contract:

```json
{
  "event_id": 3,
  "event_description": "Order delivered",
  "tracking_id": "<eva ride id>",
  "business_tracking_id": "...",
  "order_number": "<magento increment id>",
  "utc_timestamp": "2026-09-24T16:14:19Z",
  "data": {}
}
```

Incoming webhooks are matched by **ride id first** (`tracking_id` against
`sales_shipment.eva_ride_id`, then `sales_order.eva_ride_id`), falling back to
increment-id lookups on `order_number` (the shipment number with the shipment trigger,
the order number with the status trigger).

Event 4 (ride cancelled on Eva's side) additionally clears the stored
`eva_ride_id`/`eva_tracking_url` so the order can be re-booked, and cancels the Magento
order when the entire order was Eva's (whole-cart mode) and it is still cancellable;
mixed per-item orders are left untouched apart from the history comment. The echo of a
cancellation initiated in Magento is recognized by its cancel reason and recorded as a
confirmation only.

Event 3 (delivered), with the "order status" trigger, also creates the shipment for the
delivered Eva items so the order follows the standard lifecycle (per-item mode ships
only the flagged items; the other fulfillment groups are left for the merchant).

Event 12 (driver give-back) is informational only: the ride stays alive and is
re-dispatched by Eva to another driver — the module never treats it as a cancellation.

| event_id | Meaning |
| --- | --- |
| 1 | Driver arrived at pickup location |
| 2 | Driver picked up the order |
| 3 | Order delivered |
| 4 | Order cancelled (`data.cancel_reason`) |
| 5 | Customer validation failed – driver returning to store |
| 6 | Order returned to store (`data.return_reason`) |
| 7 | Driver accepted the order |
| 8 | Order dispatching |
| 9 | Delivery photo uploaded (`data.photo_proof_url`) |
| 10 | Driver position update — **ignored** (acknowledged only; the tracking URL is the live position) |
| 11 | Driver arrived at pickup – arrival details |
| 12 | Driver give-back — ride re-dispatched to another driver (not a cancellation) |

## Database schema

The module adds (declarative schema, `etc/db_schema.xml`):

- `quote.eva_delivery_note` — delivery instructions captured at checkout
- `sales_order.eva_ride_id` (indexed), `sales_order.eva_tracking_url`, `sales_order.eva_delivery_note` — latest ride, for admin visibility and legacy webhook matching
- `sales_shipment.eva_ride_id` (indexed), `sales_shipment.eva_tracking_url` — one ride per shipment

## Development

### Local Magento with docker-magento

```bash
mkdir magento && cd magento
curl -s https://raw.githubusercontent.com/markshust/docker-magento/master/lib/onelinesetup | bash -s -- magento.test community 2.4.8
```

Authenticate with your Magento Marketplace keys (public key = username, private key = password).
Default admin credentials: `john.smith` / `password123` at `https://magento.test/admin`.

### Installing the module from a local checkout

Copy or mount the module inside the Magento source (e.g. `src/pkg/magento-eva`), then register
it as a Composer path repository:

```bash
bin/composer config repositories.goevacom path pkg/magento-eva
bin/composer require goevacom/magento-integration:^1.1
bin/magento module:enable GoEvaCom_Integration
bin/magento setup:upgrade
```

### Running the unit tests

The module ships a full unit test suite (`Test/Unit`) covering quoting and gating,
booking (both triggers, double-booking and orphan-ride protections), the webhook
controller, cancellations, origin resolution and configuration validation. Run it from
the Magento root with Magento's unit test configuration:

```bash
vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist vendor/goevacom/magento-integration/Test/Unit
```

### Testing webhooks locally

Send a signed webhook by hand:

```bash
curl -k -X POST https://magento.test/evadelivery/webhook \
  -H 'Authorization: <your staging token>' \
  -H 'Content-Type: application/json' \
  -d '{"event_id": 3, "event_description": "Order delivered", "tracking_id": "<ride id>", "order_number": "<increment id>", "utc_timestamp": "2026-01-01T00:00:00Z", "data": {}}'
```

The event appears in the order's status history (Sales → Orders → View → Comments History).

## Support

Eva provides free assistance throughout the integration.

- Raphaël Gaudreault — General Manager — raphael.gaudreault@goeva.com
- Viktor Kuts — Developer — viktor.kuts@goeva.com
- goeva.com — +1-514-543-3667 — contact.quebec@goeva.com
