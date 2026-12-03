# Changelog

## 1.2.0 — 2026-10

Compatibility work for large multi-branch retailers (driven by the analysis of a production
Adobe Commerce storefront where the branch is chosen by a store-locator cookie on a single
website, fulfillment is selected per cart item, and carts estimate shipping with a postal
code only).

### Added

- **Per-shipment booking (multi-shipment orders)**: one Eva ride is booked per *shipment*
  instead of per order. Orders fulfilled in several shipments (partial fulfillment,
  multi-source inventory) each book a ride carrying exactly that shipment's items. New
  `sales_shipment` columns `eva_ride_id` (indexed) and `eva_tracking_url`; the order keeps
  mirror columns (latest ride) for admin visibility.
- **Shipment number as the shared reference**: the shipment increment id is sent to Eva as
  `order_number` — it is the number used in Eva's customer communications (SMS/email
  tracking) and for in-store package identification, clearly separated from the Magento
  order number. Both numbers travel in the ride `metadata`
  (`magento_order_number`, `magento_shipment_number`).
- **Customer language**: the store view locale (e.g. `fr_CA` → `fr`) is sent in the ride
  `metadata` as `customer_language`, so Eva communications can match the storefront
  language.
- **Postal-code-only quoting**: Eva now quotes as soon as a postal code is known — cart
  "estimate shipping" blocks (which send only country/region/postal code)
  get a live Eva price before the full address is typed. The country is appended to the
  geocoded destination for unambiguous FSA-level geocoding.
- **Show Method if Not Applicable** (new config, per website/store view): when enabled, an
  out-of-zone destination or a temporarily unavailable service shows Eva greyed out with a
  configurable message (**Out-of-Zone Message**, **Service Unavailable Message**) instead
  of hiding the method — the same UX as core carriers and zone-based truck carriers.
- **Pluggable origin resolution** (`Api/OriginResolverInterface`): pickup address, pickup
  contact and allowed zones are resolved through an interface. Every resolver method
  receives a `$context`: the `RateRequest` at quote time and the `Order` at booking time.
  Merchants with a bespoke store-selection mechanism can replace the preference with
  their own implementation, without touching the carrier or booking flow.
- **Store-locator cookie branch mode, configuration-only** (new **Branch Resolution
  Mode** setting): single-website merchants where the customer's branch lives in a
  cookie (cookie value = the site's store-locator id) configure
  everything from the admin — cookie name, **Branch Definitions** JSON (branch id →
  pickup address/contact, delivery zones, active flag, validated on save) and a default
  branch. At quote time the branch comes from the cookie of the request; at order
  placement it is frozen onto the order (new `sales_order.eva_pickup_branch` column);
  at booking time it is read back from the order (no customer cookie exists in the
  admin). Cookie values are validated (short alphanumeric ids, must match a configured
  branch). Inactive/unknown branches surface the out-of-zone message instead of
  quoting. **No custom code is required on the merchant side.**
- **Per-item fulfillment mode** (new **Fulfillment Mode** setting, default *Whole cart* =
  historical behavior): merchants whose customers choose a delivery method per cart line
  (e.g. `PickupInStore`/`ShipByParcel`/`ShipByTruck` radios persisted in a
  custom `quote_item.shipping_method` column) can plug Eva in as one more per-item value.
  In *Per item* mode the carrier reads each item's configured field (**Per-Item Method
  Field**, default `shipping_method`; **Per-Item Eva Values**, default `ShipByEva`) with
  an `additional_data` `{"eva_delivery": bool}` JSON fallback, quotes only the Eva subset
  of the cart (a pickup item no longer hides Eva), stamps every order item with an
  explicit flag at placement, and books a ride only for shipments containing Eva items —
  the ride carries exactly those items; pickup/parcel shipments are skipped with an info
  log. The order-level shipping method is ignored in this mode (mixed quotes keep a
  single native method, so it cannot identify Eva items).
- **Configurable booking trigger** (new **Booking Trigger** setting): the default stays
  the historical behavior — *When a shipment is created* (one ride per shipment). Opt-in:
  *When the order reaches a status* books one ride per *order* the moment the order
  enters the configured **Booking Trigger Status** — set by an admin, the POS
  synchronization or any integration saving the order; the order increment id is the
  reference shared with Eva. The trigger status is selected among the merchant's
  **existing** order statuses (e.g. their "ready for pickup" status): the module creates
  and modifies **no** order statuses, and status mode stays inert (required field,
  nothing is booked) until one is selected. Booking fires on the status *transition* only
  and at most once per order (`eva_ride_id` guard); a failed booking aborts the status
  change with an explicit admin message. Booking logic is shared by both triggers in the
  new `Model/RideBooker` service.
- **Two-way cancellation**:
  - *Magento → Eva*: cancelling the order (admin **Cancel**, REST, any `Order::cancel()`
    caller) cancels every booked Eva ride (`DELETE /api/v3/rides/{id}` with a reason),
    order-level and per-shipment. A ride Eva can no longer cancel is reported in the
    order history without blocking the Magento cancellation.
  - *Eva → Magento*: webhook event 4 (ride cancelled by Eva dispatch) clears the
    `eva_ride_id`/`eva_tracking_url` references so the order can be re-booked (set it
    back to the trigger status), and — when the entire order was Eva's (whole-cart mode)
    and Magento still allows it — cancels the Magento order to mirror Eva. Mixed
    per-item orders are never auto-cancelled (the pickup/parcel groups are unaffected).
  - No loops: the webhook clears the ride references before cancelling (the
    Magento-side observer then finds nothing to cancel with Eva), and the echo webhook
    of a Magento-initiated cancellation is recognized by the cancel reason it carries
    and recorded as a confirmation comment.
- **Price Mode**: checkout price is either the live Eva quote (default, historical
  behavior) or a merchant-set fixed price ("Fixed Price" field, 0 = free delivery) —
  useful for flat-rate or subsidized delivery; Eva still bills the real ride cost.
- **Optional delivery-progress statuses**: two new settings, "Status When Driver Picks Up"
  and "Status When Delivered", apply a merchant-chosen EXISTING status on webhook events
  2 and 3 (status only — the order state is never touched; empty by default, i.e. no
  change). The event's history line carries the new status.
- **Per-expedition delivery trail**: when the ride was booked per shipment, every webhook
  event is also written on that shipment's own comment log — each expedition of a
  multi-shipper order carries its full trail (dispatched, departed, delivered, cancelled)
  independently of the order-level history.
- **Automatic fulfillment on delivery ("order status" trigger)**: webhook event 3
  creates the shipment for the delivered Eva items (per-item mode ships only the
  flagged items), so the order follows the standard Magento lifecycle instead of
  sitting in the trigger status after the goods were delivered. Failures are reported
  in the order history without rejecting the webhook.
- **Driver give-back label (event 12)**: labelled explicitly as a re-dispatch
  ("the assigned driver withdrew; Eva is re-dispatching… no action needed") — the
  upstream description reads like an order cancellation, but the ride stays alive
  and the order is never touched.

### Changed

- **API tokens are stored encrypted**: the Production/Staging Token fields are obscured in
  the admin and encrypted in `core_config_data` with Magento's encryptor (still validated
  against the Eva API on save). A data patch encrypts tokens saved as plain text by earlier
  versions on `setup:upgrade`. The Validate Token button checks the saved token while the
  field is left untouched.
- **Plugin points**: `RideBooker::buildPickupItem()`, `EvaDelivery::buildPickupItems()` and
  `EvaDelivery::getDeliverableItems()` are public, so merchants can attach Magento plugins
  to adjust the items sent to Eva or to gate the method (e.g. on total weight or volume).
- **The module no longer registers its webhook with Eva**: token validation (save or the
  Validate Token button) is now a read-only API call, and the button displays the site's
  fixed webhook endpoint (`https://<site>/evadelivery/webhook`) to provide to the Eva
  team, who registers it on their side with the API token as the key. The module never
  creates or modifies the webhook subscription.
- **Webhook order resolution**: incoming webhooks resolve the shipment first
  (`order_number` = shipment increment id, `tracking_id` = per-shipment ride id), then fall
  back to order-level lookups for bookings made by older module versions. Webhook history
  comments mention the shipment reference on multi-shipment orders.
- `bookDelivery()` accepts pickup contact overrides and a metadata array;
  `getDeliveryQuote()` accepts a pickup address override (both fed by the origin resolver).
- **Webhook resolution is ride-id first**: incoming webhooks match `tracking_id` against
  the stored `eva_ride_id` (shipment, then order) before falling back to increment-id
  lookups — increment ids are per-entity sequences whose values can collide between
  orders and shipments.
- **Composer dist slimmed**: `demo/` and `docs/` are excluded from the installable package
  (`.gitattributes` export-ignore) — merchants receive only the module.
- **`additional_data` stamping is non-destructive**: if another extension stored non-JSON
  content in an item's native `additional_data` column, the module now leaves it untouched
  instead of overwriting it (the per-item decision then relies on the merchant's method
  field and product eligibility, which gate anyway).
- **Webhooks never save the full order**: incoming events persist only the status
  history comment (and clear ride references with targeted column updates). A full
  save of the order object loaded by the webhook request could overwrite a concurrent
  admin action with stale data — e.g. the event 4 echo arriving while the Magento
  cancellation that triggered it was still being saved could silently un-cancel the
  order.
- **Booking persistence never re-saves the booked entities**: after a successful booking,
  the ride references are written with targeted column updates instead of full
  shipment/order repository saves. The booking observers run inside the entity's own save;
  a nested full save could fail *after* the ride was booked, leaving an orphan ride at Eva
  that Magento doesn't reference (a driver would be dispatched for a delivery the store
  can't see).
- **Cancellation webhooks are matched against the ride on file**: an event 4 naming a ride
  that is not the one currently referenced by the matched shipment/order (e.g. a ride that
  was already replaced by a newer booking) is recorded as a comment only — it no longer
  clears the live ride references and can never cancel the order.

### Hardened for large-scale production

- **Checkout can't be stalled by a degraded Eva API**: all API calls set a 5 s connect
  timeout; price quotes (which run during the shopper's shipping step) are capped at 10 s
  total and fall back to the configured "unavailable" behavior, while bookings and
  cancellations (admin/backend) keep 30 s.
- **One quote per checkout**: Magento collects shipping rates several times per checkout
  step; identical quotes are now memoized for the request (a failed quote is not retried
  within the same request either).
- **Double-booking race eliminated**: two near-simultaneous saves of the same order or
  shipment (POS sync + admin, double submit) could each book a ride. Booking now re-reads
  the persisted ride reference with a locking read, so the second save sees the first
  one's ride and skips.
- **Driver position webhooks (event 10) are ignored entirely** (acknowledged only, no
  lookups/comments/logs): they are high-frequency telemetry and previously each wrote an
  order history comment — a single delivery could flood the history with hundreds of
  entries. The tracking URL is the customer-facing live position.

- **Configurable Eva reference number** (new **Eva Reference Number** setting, per
  website/store view): the number sent to Eva as `order_number` — the shipment
  (expedition) increment id by default, or the Magento order number for merchants whose
  staff and customers only ever see the order number. Independent of the booking
  trigger; both numbers always travel in the ride `metadata`.

### Code audit and unit tests

- **Footprint audit**: the module adds exactly ONE product attribute
  (`is_eva_deliverable`), `eva_`-prefixed columns on existing tables
  (`quote`, `sales_order`, `sales_shipment`), and its `carriers/evadelivery/*`
  configuration. No order statuses, no custom tables, no customer attributes.
- **`is_eva_deliverable` is now a plain optional flag**: previously created as
  *required*, *searchable*, *filterable* and *system*. A required attribute breaks
  product imports/API saves that omit it, and a filterable one leaks into layered
  navigation. It is now optional, invisible to search/navigation, and removable
  (affects fresh installs; existing installs keep their attribute as created).
- **Allowed-zone parsing fixed**: a full postal code entered with its space
  ("J5C 1V9") was split on the space into the whole "J5C" FSA plus a junk token,
  silently widening the restriction. Zones now split on commas/semicolons/newlines
  only (same fix in the Branch Definitions zones).
- **Unit test suite** (`Test/Unit`, 147 tests): quoting and gating (both fulfillment
  modes, zones, price modes, memoization), booking (both triggers, double-booking
  guards, orphan-ride protection, per-item filtering), the webhook controller (auth,
  every event family, stale-ride cancellation guard, echo detection, auto-shipment),
  cancellation from Magento, origin resolvers, config backends and sources, delivery
  notes. Run with Magento's unit config:
  `vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist <module>/Test/Unit`.
- **Cleanup**: removed an unused carrier dependency and the unused
  `magento/module-sales-rule` composer requirement (added the actually-used
  `module-eav`/`module-checkout`); delivery-note saves no longer log the customer's
  instructions; `Magento_Catalog` added to the module sequence.

## 1.1.0 — 2026-09

Full modernization of the module, verified end-to-end against the Eva API v3 contract on a
Magento 2.4.8 demo store (live quote at checkout, real booking, real webhook lifecycle).

### Fixed (bugs in 1.0 against the Eva API)

- **Wrong ride type**: bookings were sent with `ride_type_id: 3` (cannabis delivery). Now uses
  `ride_type_id: 2` (general delivery).
- **Hardcoded vehicle type removed**: Eva now auto-selects the vehicle from the pickup items
  (weights/dimensions), as the API intends.
- **Price handling**: quote prices are in cents and exclude tax (`total_price` + `total_tax`).
  1.0 mixed these up; the carrier now charges `total_price / 100` and lets Magento handle tax.
- **Webhook contract rewritten**: 1.0 expected a REST webapi route with a custom payload that
  Eva never sent. The new frontend endpoint (`POST /evadelivery/webhook`) implements the real
  contract: numeric `event_id` (1–11), `order_number` / `tracking_id` matching,
  `Authorization` header compared to the registration key in constant time, and a
  `200 {"received": true}` response.
- **Webhook registration payload**: now sends `{url, key}` to
  `POST /api/v3/partners/application/webhooks` as the API expects.
- **Weight units**: item weights are converted from the store's configured unit (lbs) to
  kilograms before being sent (Eva expects metric).
- **Phone numbers**: customer phone numbers are formatted to E.164 with libphonenumber before
  booking.
- **Booking result matching**: the ride is matched in the response by `order_number` instead
  of blindly taking the first array entry.
- **Booking safety**: if the Eva booking fails, the operation is blocked with a clear message
  instead of silently continuing with no delivery.
- **Debug leak removed**: `console.log(window)` removed from the checkout JS component.

### Added

- **Multi-store support (one token, many pickup origins)**: a single Eva API token (global
  scope) serves all Magento websites/store views. Each store uses its own shipping origin
  (Stores → Configuration → Sales → Shipping Settings → Origin) as the Eva pickup address and
  its own Store Information name/phone as the pickup contact. `Enabled` can be toggled per
  website/store view so only the stores offering express delivery expose Eva at checkout.
- **Allowed Delivery Zones** (new config field, per website/store view): restrict where Eva is
  offered using FSA prefixes (e.g. `H3B`) and/or full postal codes. Empty = no restriction.
  Enables gradual rollout per store and per zone.
- **Order persistence**: new `sales_order` columns `eva_ride_id` (indexed),
  `eva_tracking_url`, `eva_delivery_note`; the booking comment with the tracking link is added
  to the order status history.
- **Webhook events in order history**: every Eva delivery event (dispatching, driver accepted,
  arrived, picked up, delivered, cancelled, returned, photo proof…) is recorded as an order
  status-history comment, including cancel/return reasons and photo proof URLs.
- **Declarative schema**: `etc/db_schema.xml` + `db_schema_whitelist.json` replace the legacy
  `InstallData` setup script; the `is_eva_deliverable` attribute is created by a data patch
  (`Setup/Patch/Data/AddEvaDeliverableAttribute`, revertable).
- **Delivery note sanitization**: notes are stripped of tags and capped at 1024 characters.

### Changed

- **Booking trigger moved from checkout to shipment**: the Eva ride is now booked when the
  order is marked ready for delivery — i.e. when a shipment is created (Ship in the admin or
  `POST /V1/order/:id/ship`) — instead of at order placement. The store prepares the order
  first, then ships it, which dispatches the Eva driver. If booking fails, the shipment is
  aborted so the order is never marked shipped without a booked delivery; booking happens at
  most once per order (observer `BookOnShipment` on `sales_order_shipment_save_after`,
  replaces `CallAfterOrder` on `sales_order_place_after`).
- `Helper/IntegrationManager` rewritten as the single Eva API client (quotes, bookings,
  webhook registration) with 30s timeouts and explicit error messages.
- Token validation (on config save and via the **Validate Token** button) now actually calls
  Eva and registers the webhook endpoint; validation only triggers when the value changed.
- Environment split clarified: `Run in Production` toggles between staging
  (`https://api.athena.staging.goeva.com`) and production (`https://api.goeva.com`), each with
  its own token. Token/environment settings are global (shared by all stores).
- Admin config labels and help texts rewritten; production/staging token fields shown
  according to the selected environment.
- Delivery Instructions field at checkout only appears when the Eva method is selected.
- `composer.json` modernized: PHP 8.2–8.4, Magento 2.4.x framework constraints, version 1.1.0.

### Removed

- `Model/Webhook.php`, `Api/WebhookInterface.php` and the webapi REST route (replaced by the
  frontend webhook controller).
- `Setup/InstallData.php` (replaced by the data patch).
- Unused carrier dependencies (checkout session, quote factory, raw curl factory).

## 1.0.0

Initial release.
