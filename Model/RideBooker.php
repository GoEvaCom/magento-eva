<?php
namespace GoEvaCom\Integration\Model;

use GoEvaCom\Integration\Api\OriginResolverInterface;
use GoEvaCom\Integration\Helper\IntegrationManager;
use GoEvaCom\Integration\Model\Config\Source\ReferenceMode;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * Books Eva deliveries. Shared by both booking triggers:
 *
 * - bookOrder(): "order status" trigger (default). One ride per ORDER,
 *   booked when the order reaches the configured status (e.g. "Ready for
 *   Pickup at Store"). The order increment id is the reference shared with
 *   Eva (order_number) and the ride is persisted on the order.
 *
 * - bookShipment(): "shipment" trigger. One ride per SHIPMENT (multi-source
 *   inventory, partial fulfillment), each carrying only that shipment's
 *   items. The reference is the shipment increment id by default, or the
 *   order increment id when configured so (ReferenceMode); the ride is
 *   persisted on the shipment and mirrored on the order.
 *
 * In per-item fulfillment mode (mixed orders) only the
 * items flagged for Eva (ItemFulfillment, stamped at placement) are put on
 * the ride; with no Eva items there is nothing to book and the method
 * returns false silently.
 */
class RideBooker
{
    protected $helper;
    protected $logger;
    protected $cartRepository;
    protected $historyRepository;
    protected $resource;
    protected $originResolver;
    protected $scopeConfig;
    protected $itemFulfillment;
    protected $phoneNumberUtil;

    public function __construct(
        IntegrationManager $helper,
        LoggerInterface $logger,
        CartRepositoryInterface $cartRepository,
        OrderStatusHistoryRepositoryInterface $historyRepository,
        ResourceConnection $resource,
        OriginResolverInterface $originResolver,
        ScopeConfigInterface $scopeConfig,
        ItemFulfillment $itemFulfillment
    ) {
        $this->helper = $helper;
        $this->logger = $logger;
        $this->cartRepository = $cartRepository;
        $this->historyRepository = $historyRepository;
        $this->resource = $resource;
        $this->originResolver = $originResolver;
        $this->scopeConfig = $scopeConfig;
        $this->itemFulfillment = $itemFulfillment;
        $this->phoneNumberUtil = PhoneNumberUtil::getInstance();
    }

    /**
     * Book one ride for the order's Eva items ("order status" trigger).
     *
     * @param \Magento\Sales\Model\Order $order
     * @return bool True when a ride was booked, false when there was nothing to book.
     * @throws \Exception On booking failure (caller decides how to surface it).
     */
    public function bookOrder($order)
    {
        if ($order->getData('eva_ride_id')) {
            return false;
        }

        // Concurrency guard: two near-simultaneous saves of the same order
        // (POS sync + admin, double submit) both load eva_ride_id as NULL.
        // The saves serialize on the row lock; a locking re-read makes the
        // second one see the ride the first just booked, and skip.
        if ($this->fetchPersistedRideId('sales_order', (int)$order->getEntityId())) {
            return false;
        }

        $storeId = (int)$order->getStoreId();
        $perItemMode = $this->itemFulfillment->isPerItemMode($storeId);
        $reference = $order->getIncrementId();

        $pickupItems = [];
        foreach ($order->getAllVisibleItems() as $item) {
            if ($item->getIsVirtual() || !(float)$item->getQtyOrdered()) {
                continue;
            }
            if ($perItemMode && $this->itemFulfillment->getFlag($item, $storeId) !== true) {
                continue;
            }
            $pickupItems[] = $this->buildPickupItem(
                $item->getName(),
                (float)$item->getWeight(),
                (int)$item->getQtyOrdered(),
                $item->getProduct(),
                $storeId
            );
        }

        if (empty($pickupItems)) {
            $this->logger->info(sprintf(
                'Eva Delivery: order %s contains no Eva items, nothing to book',
                $reference
            ));
            return false;
        }

        $ride = $this->book($order, $reference, $pickupItems, $storeId);

        $comment = $this->buildComment($order, sprintf(
            'Eva delivery ordered for order %s with tracking url: %s',
            $reference,
            $ride['tracking_url']
        ));

        // Persist the ride on the order (re-entry stopped by the eva_ride_id
        // guard). Targeted updates, never a full re-save of entities that are
        // possibly mid-save (this runs inside save_after observers): a full
        // save can fail AFTER the ride was booked, leaving an orphan ride at
        // Eva that Magento doesn't reference.
        $order->setData('eva_ride_id', $ride['ride_id'] ?? null);
        $order->setData('eva_tracking_url', $ride['tracking_url']);
        $order->setData(DeliveryNotes::COLUMN_NAME, $this->getDeliveryInstructions($order));
        $this->updateColumns('sales_order', (int)$order->getEntityId(), [
            'eva_ride_id' => $ride['ride_id'] ?? null,
            'eva_tracking_url' => $ride['tracking_url'],
            DeliveryNotes::COLUMN_NAME => $this->getDeliveryInstructions($order),
        ]);
        $this->historyRepository->save($order->addCommentToStatusHistory($comment));

        $this->logger->info(sprintf(
            'Eva Delivery: booked ride %s for order %s',
            $ride['ride_id'] ?? 'unknown',
            $reference
        ));

        return true;
    }

    /**
     * Book one ride for the shipment's Eva items ("shipment" trigger).
     *
     * @param \Magento\Sales\Model\Order\Shipment $shipment
     * @return bool True when a ride was booked, false when there was nothing to book.
     * @throws \Exception On booking failure (caller decides how to surface it).
     */
    public function bookShipment($shipment)
    {
        // Shipment saves can fire more than once (adding tracking, our own save below);
        // book at most one ride per shipment.
        if ($shipment->getData('eva_ride_id')) {
            return false;
        }

        // Concurrency guard — same reasoning as bookOrder().
        if ($this->fetchPersistedRideId('sales_shipment', (int)$shipment->getEntityId())) {
            return false;
        }

        $order = $shipment->getOrder();
        $storeId = (int)$order->getStoreId();
        $perItemMode = $this->itemFulfillment->isPerItemMode($storeId);
        $shipmentNumber = $shipment->getIncrementId();

        // The reference shared with Eva (its order_number): the expedition
        // number by default, or the Magento order number when the merchant
        // configured it so ("Eva Reference Number").
        $reference = $this->getReferenceMode($storeId) === ReferenceMode::MODE_ORDER
            ? $order->getIncrementId()
            : $shipmentNumber;

        $pickupItems = [];
        foreach ($shipment->getAllItems() as $item) {
            $orderItem = $item->getOrderItem();
            if (!$orderItem || $orderItem->getParentItem() || !$item->getName() || !(float)$item->getQty()) {
                continue;
            }
            if ($perItemMode && $this->itemFulfillment->getFlag($orderItem, $storeId) !== true) {
                continue;
            }
            $pickupItems[] = $this->buildPickupItem(
                $item->getName(),
                (float)$item->getWeight(),
                (int)$item->getQty(),
                $orderItem->getProduct(),
                $storeId
            );
        }

        if (empty($pickupItems)) {
            if ($perItemMode) {
                // The pickup/parcel/truck expedition of a mixed order: not Eva's.
                $this->logger->info(sprintf(
                    'Eva Delivery: shipment %s (order %s) contains no Eva items, nothing to book',
                    $shipmentNumber,
                    $order->getIncrementId()
                ));
                return false;
            }

            $this->logger->error(sprintf(
                'Eva Delivery: no valid pickup items found in shipment %s (order %s)',
                $shipmentNumber,
                $order->getIncrementId()
            ));
            return false;
        }

        $ride = $this->book($order, $reference, $pickupItems, $storeId, $shipmentNumber);

        $comment = $this->buildComment($order, sprintf(
            'Eva delivery ordered for shipment %s with tracking url: %s',
            $shipmentNumber,
            $ride['tracking_url']
        ));

        // Persist the ride on the shipment (re-entry stopped by the eva_ride_id
        // guard). Targeted updates, never a full re-save: this runs inside the
        // shipment's own save (save_after observer), where a nested repository
        // save of the same entity can fail AFTER the ride was booked — leaving
        // an orphan ride at Eva that Magento doesn't reference.
        $shipment->setData('eva_ride_id', $ride['ride_id'] ?? null);
        $shipment->setData('eva_tracking_url', $ride['tracking_url']);
        $this->updateColumns('sales_shipment', (int)$shipment->getEntityId(), [
            'eva_ride_id' => $ride['ride_id'] ?? null,
            'eva_tracking_url' => $ride['tracking_url'],
        ]);

        // Mirror the latest ride on the order for admin visibility and webhook fallback.
        $order->setData('eva_tracking_url', $ride['tracking_url']);
        $order->setData('eva_ride_id', $ride['ride_id'] ?? null);
        $order->setData(DeliveryNotes::COLUMN_NAME, $this->getDeliveryInstructions($order));
        $this->updateColumns('sales_order', (int)$order->getEntityId(), [
            'eva_ride_id' => $ride['ride_id'] ?? null,
            'eva_tracking_url' => $ride['tracking_url'],
            DeliveryNotes::COLUMN_NAME => $this->getDeliveryInstructions($order),
        ]);
        $this->historyRepository->save($order->addCommentToStatusHistory($comment));

        $this->logger->info(sprintf(
            'Eva Delivery: booked ride %s for shipment %s (order %s)',
            $ride['ride_id'] ?? 'unknown',
            $shipmentNumber,
            $order->getIncrementId()
        ));

        return true;
    }

    /**
     * Book with Eva and return the ride matching the reference.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $reference Sent to Eva as order_number (see ReferenceMode).
     * @param array $pickupItems
     * @param int $storeId
     * @param string|null $shipmentNumber The expedition number, when booking a
     *                                    shipment — always sent in the metadata,
     *                                    whatever the reference mode.
     * @return array The booked ride.
     * @throws \Exception
     */
    private function book($order, $reference, array $pickupItems, $storeId, $shipmentNumber = null)
    {
        $shippingAddress = $order->getShippingAddress();
        $toAddress = implode(', ', array_filter([
            $shippingAddress->getStreetLine(1),
            $shippingAddress->getCity(),
            $shippingAddress->getRegionCode(),
            $shippingAddress->getPostcode(),
        ]));

        $fromAddress = $this->originResolver->getPickupAddress($storeId, $order);
        if (!$fromAddress) {
            throw new \Exception('Shipping origin address is not configured');
        }

        $phoneNumber = $this->formatPhoneNumber(
            $shippingAddress->getTelephone(),
            $shippingAddress->getCountryId()
        );

        $deliveryInstructions = $this->getDeliveryInstructions($order);

        $metadata = [
            'magento_order_number' => $order->getIncrementId(),
            'customer_language' => $this->getCustomerLanguage($storeId),
        ];
        if ($shipmentNumber !== null) {
            $metadata['magento_shipment_number'] = $shipmentNumber;
        }

        $booking = $this->helper->bookDelivery($reference, [
            'pickup_address' => $fromAddress,
            'delivery_address' => $toAddress,
            'pickup_items' => $pickupItems,
            'customer_first_name' => $order->getCustomerFirstName() ?: $shippingAddress->getFirstname(),
            'customer_last_name' => $order->getCustomerLastName() ?: $shippingAddress->getLastname(),
            'customer_phone_number' => $phoneNumber,
            'customer_email' => $order->getCustomerEmail(),
            'order_note' => $deliveryInstructions ?: '',
            'estimated_total_amount' => (int)round($order->getShippingAmount() * 100),
            'pickup_company_name' => $this->originResolver->getPickupContactName($storeId, $order),
            'pickup_phone_number' => $this->originResolver->getPickupContactPhone($storeId, $order),
            'metadata' => $metadata,
        ], $storeId);

        $ride = $this->findRide($booking, $reference);
        if (!$ride || empty($ride['tracking_url'])) {
            throw new \Exception('Eva booking response did not contain a ride with a tracking URL');
        }

        return $ride;
    }

    /**
     * Persist columns with a targeted UPDATE on the sales connection (joins
     * the surrounding save's transaction; see the callers for why a full
     * entity re-save is never used here).
     *
     * @param string $table 'sales_order' or 'sales_shipment'
     * @param int $entityId
     * @param array $columns
     * @return void
     */
    private function updateColumns($table, $entityId, array $columns)
    {
        $this->resource->getConnection('sales')->update(
            $this->resource->getTableName($table),
            $columns,
            ['entity_id = ?' => $entityId]
        );
    }

    /**
     * Locking read of the persisted ride reference. Inside the surrounding
     * save transaction FOR UPDATE blocks until a concurrent save of the same
     * row commits, then returns the ride it booked (the in-memory entity,
     * loaded before the lock, would still read NULL).
     *
     * @param string $table 'sales_order' or 'sales_shipment'
     * @param int $entityId
     * @return string|null
     */
    private function fetchPersistedRideId($table, $entityId)
    {
        $connection = $this->resource->getConnection('sales');
        $select = $connection->select()
            ->from($this->resource->getTableName($table), 'eva_ride_id')
            ->where('entity_id = ?', $entityId)
            ->forUpdate(true);

        $value = $connection->fetchOne($select);

        return $value !== false && $value !== null && $value !== '' ? (string)$value : null;
    }

    /**
     * @param \Magento\Sales\Model\Order $order
     * @param string $comment
     * @return string
     */
    private function buildComment($order, $comment)
    {
        $deliveryInstructions = $this->getDeliveryInstructions($order);
        if ($deliveryInstructions) {
            $comment .= ' | Delivery Instructions: ' . $deliveryInstructions;
        }

        return $comment;
    }

    /**
     * @param string $name
     * @param float $weight
     * @param int $qty
     * @param \Magento\Catalog\Model\Product|null $product
     * @param int $storeId
     * @return array
     */
    private function buildPickupItem($name, $weight, $qty, $product, $storeId)
    {
        return [
            'name' => $name,
            'category' => 'General',
            'weight' => $this->helper->convertWeightToKg($weight, $storeId),
            'length' => (float)($product ? $product->getLength() : 0) ?: 0,
            'width' => (float)($product ? $product->getWidth() : 0) ?: 0,
            'height' => (float)($product ? $product->getHeight() : 0) ?: 0,
            'quantity' => $qty,
        ];
    }

    /**
     * The configured Eva reference mode (see Config\Source\ReferenceMode).
     *
     * @param int|null $storeId
     * @return string
     */
    private function getReferenceMode($storeId)
    {
        return (string)$this->scopeConfig->getValue(
            ReferenceMode::XML_PATH_REFERENCE_MODE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Customer language for Eva communications (SMS/email tracking), from the
     * store view locale (e.g. fr_CA -> "fr").
     *
     * @param int|null $storeId
     * @return string
     */
    private function getCustomerLanguage($storeId)
    {
        $locale = (string)$this->scopeConfig->getValue(
            'general/locale/code',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $locale ? strtolower(substr($locale, 0, 2)) : 'en';
    }

    /**
     * @param \Magento\Sales\Model\Order $order
     * @return string|null
     */
    private function getDeliveryInstructions($order)
    {
        // Note may already be on the order (set at checkout by DeliveryNotes).
        $note = $order->getData(DeliveryNotes::COLUMN_NAME);
        if ($note) {
            return $note;
        }

        try {
            $quote = $this->cartRepository->get($order->getQuoteId());

            return $quote->getData(DeliveryNotes::COLUMN_NAME);
        } catch (\Exception $e) {
            $this->logger->warning('Eva Delivery: could not load quote for delivery instructions: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * @param array $booking Eva order creation response.
     * @param string $referenceNumber Reference sent as order_number.
     * @return array|null
     */
    private function findRide(array $booking, $referenceNumber)
    {
        $rides = $booking['rides'] ?? [];

        foreach ($rides as $ride) {
            if (($ride['order_number'] ?? null) == $referenceNumber) {
                return $ride;
            }
        }

        // Bookings normally contain a single ride; fall back to it.
        return !empty($rides) ? reset($rides) : null;
    }

    /**
     * Format a phone number to E164 using libphonenumber.
     *
     * @param string $phoneNumber
     * @param string $countryCode ISO 2-letter country code (e.g. 'CA')
     * @return string
     */
    private function formatPhoneNumber($phoneNumber, $countryCode = 'CA')
    {
        if (empty($phoneNumber)) {
            return '';
        }

        try {
            $parsed = $this->phoneNumberUtil->parse($phoneNumber, $countryCode ?: 'CA');

            if ($this->phoneNumberUtil->isValidNumber($parsed)) {
                return $this->phoneNumberUtil->format($parsed, PhoneNumberFormat::E164);
            }

            $this->logger->warning('Eva Delivery: invalid phone number: ' . $phoneNumber . ' for country: ' . $countryCode);
        } catch (NumberParseException $e) {
            $this->logger->error('Eva Delivery: failed to parse phone number ' . $phoneNumber . ': ' . $e->getMessage());
        }

        return $phoneNumber;
    }
}
