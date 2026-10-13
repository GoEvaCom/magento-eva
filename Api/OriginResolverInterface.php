<?php
namespace GoEvaCom\Integration\Api;

/**
 * Resolves the Eva pickup origin (branch) for a quote or order.
 *
 * The default implementation reads the per-store-view configuration
 * (Shipping Settings > Origin, Store Information, Allowed Delivery Zones),
 * which fits merchants running one Magento store view per physical branch.
 *
 * Merchants with a single website where the branch is chosen by the customer
 * (e.g. a store-locator cookie with per-branch inventory and prices) replace
 * this with their own resolver via a di.xml preference. The $context argument
 * carries what the caller knows:
 *
 *  - rate collection (carrier): the \Magento\Quote\Model\Quote\Address\RateRequest —
 *    resolvers typically read the branch cookie/session of the current request;
 *  - booking (shipment observer): the \Magento\Sales\Model\Order — resolvers must
 *    use the branch persisted on the order, since booking happens in the admin
 *    where no customer cookie exists.
 */
interface OriginResolverInterface
{
    /**
     * Pickup address as a single geocodable string (street, city, region, postal code).
     *
     * @param int|null $storeId
     * @param mixed $context RateRequest at quote time, Order at booking time, or null.
     * @return string|null Null when the origin is not configured.
     */
    public function getPickupAddress($storeId = null, $context = null);

    /**
     * Branch name given to the driver as pickup contact.
     *
     * @param int|null $storeId
     * @param mixed $context
     * @return string|null
     */
    public function getPickupContactName($storeId = null, $context = null);

    /**
     * Branch phone number given to the driver as pickup contact.
     *
     * @param int|null $storeId
     * @param mixed $context
     * @return string|null
     */
    public function getPickupContactPhone($storeId = null, $context = null);

    /**
     * Allowed delivery zones for the branch: normalized FSA prefixes (e.g. "H3B")
     * and/or full postal codes (e.g. "H3B4W5"). Empty array = no restriction.
     *
     * @param int|null $storeId
     * @param mixed $context
     * @return string[]
     */
    public function getAllowedZones($storeId = null, $context = null);
}
