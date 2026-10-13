<?php
namespace GoEvaCom\Integration\Controller\Webhook;

use GoEvaCom\Integration\Helper\IntegrationManager;
use GoEvaCom\Integration\Model\Carrier\EvaDelivery;
use GoEvaCom\Integration\Model\Config\Source\BookingTrigger;
use GoEvaCom\Integration\Model\ItemFulfillment;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\ShipmentCommentInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentItemCreationInterfaceFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Api\ShipmentCommentRepositoryInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Sales\Api\ShipOrderInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * Receives delivery status webhooks from Eva.
 *
 * Payload (see Eva Webhook Documentation):
 * {"event_id": int, "event_description": string, "tracking_id": string,
 *  "business_tracking_id": string, "order_number": string, "utc_timestamp": string, "data": {}}
 *
 * Authentication: Eva sends the key provided at webhook registration verbatim in the
 * Authorization header. The Eva team registers this endpoint with the merchant's API
 * token as that key (the module itself never registers or modifies the webhook).
 */
class Index implements HttpPostActionInterface, CsrfAwareActionInterface
{
    private const EVENT_LABELS = [
        1 => 'Driver arrived at pickup location',
        2 => 'Driver picked up the order',
        3 => 'Order delivered',
        4 => 'Order cancelled',
        5 => 'Customer validation failed - driver returning to store',
        6 => 'Order returned to store',
        7 => 'Driver accepted the order',
        8 => 'Order dispatching',
        9 => 'Delivery photo uploaded',
        11 => 'Driver arrived at pickup - arrival details',
        12 => 'The assigned driver withdrew; Eva is re-dispatching the delivery to another driver. No action needed',
    ];

    private const EVENT_PICKED_UP = 2;
    private const EVENT_DELIVERED = 3;
    private const EVENT_CANCELLED = 4;
    private const EVENT_POSITION_UPDATE = 10;
    private const EVENT_DRIVER_CANCELLED = 12;

    /**
     * Optional order statuses (merchant's existing ones) applied when the
     * driver picks up (event 2) and when the delivery is confirmed (event 3).
     * Empty = the status is left untouched.
     */
    private const XML_PATH_STATUS_ON_PICKUP = 'carriers/evadelivery/status_on_pickup';
    private const XML_PATH_STATUS_ON_DELIVERED = 'carriers/evadelivery/status_on_delivered';

    private $request;
    private $jsonFactory;
    private $orderRepository;
    private $shipmentRepository;
    private $searchCriteriaBuilder;
    private $helper;
    private $itemFulfillment;
    private $historyRepository;
    private $resource;
    private $shipOrder;
    private $shipmentItemFactory;
    private $shipmentCommentRepository;
    private $shipmentCommentFactory;
    private $scopeConfig;
    private $logger;

    public function __construct(
        RequestInterface $request,
        JsonFactory $jsonFactory,
        OrderRepositoryInterface $orderRepository,
        ShipmentRepositoryInterface $shipmentRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        IntegrationManager $helper,
        ItemFulfillment $itemFulfillment,
        OrderStatusHistoryRepositoryInterface $historyRepository,
        ResourceConnection $resource,
        ShipOrderInterface $shipOrder,
        ShipmentItemCreationInterfaceFactory $shipmentItemFactory,
        ShipmentCommentRepositoryInterface $shipmentCommentRepository,
        ShipmentCommentInterfaceFactory $shipmentCommentFactory,
        ScopeConfigInterface $scopeConfig,
        LoggerInterface $logger
    ) {
        $this->request = $request;
        $this->jsonFactory = $jsonFactory;
        $this->orderRepository = $orderRepository;
        $this->shipmentRepository = $shipmentRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->helper = $helper;
        $this->itemFulfillment = $itemFulfillment;
        $this->historyRepository = $historyRepository;
        $this->resource = $resource;
        $this->shipOrder = $shipOrder;
        $this->shipmentItemFactory = $shipmentItemFactory;
        $this->shipmentCommentRepository = $shipmentCommentRepository;
        $this->shipmentCommentFactory = $shipmentCommentFactory;
        $this->scopeConfig = $scopeConfig;
        $this->logger = $logger;
    }

    public function execute()
    {
        $result = $this->jsonFactory->create();

        if (!$this->isAuthorized()) {
            $this->logger->warning('Eva Webhook: rejected call with invalid or missing Authorization header');
            return $result->setHttpResponseCode(401)->setData(['received' => false, 'message' => 'Unauthorized']);
        }

        $payload = json_decode((string)$this->request->getContent(), true);
        if (!is_array($payload) || !isset($payload['event_id'])) {
            return $result->setHttpResponseCode(400)->setData(['received' => false, 'message' => 'Invalid payload']);
        }

        // Driver position updates (event 10) are IGNORED entirely: no lookup,
        // no comment, no log — only acknowledged so Eva doesn't retry. The
        // tracking URL is the customer-facing live position.
        if ((int)$payload['event_id'] === self::EVENT_POSITION_UPDATE) {
            return $result->setData(['received' => true]);
        }

        $this->logger->info('Eva Webhook received: ' . json_encode($payload));

        list($order, $shipment) = $this->resolveTarget($payload);
        if (!$order) {
            $this->logger->warning(sprintf(
                'Eva Webhook: no order found for order_number "%s" / tracking_id "%s"',
                $payload['order_number'] ?? '',
                $payload['tracking_id'] ?? ''
            ));
            return $result->setHttpResponseCode(404)->setData(['received' => false, 'message' => 'Order not found']);
        }

        $this->applyEvent($order, $shipment, $payload);

        return $result->setData(['received' => true]);
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    /**
     * The Authorization header must match the module's API token (sent as the webhook
     * key at registration). Eva sends it as-is, without a Bearer prefix.
     */
    private function isAuthorized()
    {
        $received = trim((string)$this->request->getHeader('Authorization'));
        if ($received === '') {
            return false;
        }

        if (strpos($received, 'Bearer ') === 0) {
            $received = substr($received, 7);
        }

        $expected = $this->helper->getApiToken();

        return $expected !== '' && hash_equals($expected, $received);
    }

    /**
     * Resolve the order (and the shipment, when the ride was booked per
     * shipment) targeted by the webhook.
     *
     * The ride id (tracking_id) is checked first: it is stored at booking
     * time and is unambiguous, while increment ids are per-entity sequences
     * whose values can collide between orders and shipments. order_number is
     * the booking reference: the shipment increment id ("shipment" trigger)
     * or the order increment id ("order status" trigger).
     *
     * @param array $payload
     * @return array [OrderInterface|null, ShipmentInterface|null]
     */
    private function resolveTarget(array $payload)
    {
        if (!empty($payload['tracking_id'])) {
            $shipment = $this->findShipmentBy('eva_ride_id', $payload['tracking_id']);
            if ($shipment) {
                return [$this->orderRepository->get($shipment->getOrderId()), $shipment];
            }

            $order = $this->findOrderBy('eva_ride_id', $payload['tracking_id']);
            if ($order) {
                return [$order, null];
            }
        }

        if (!empty($payload['order_number'])) {
            $shipment = $this->findShipmentBy('increment_id', $payload['order_number']);
            if ($shipment) {
                return [$this->orderRepository->get($shipment->getOrderId()), $shipment];
            }

            $order = $this->findOrderBy('increment_id', $payload['order_number']);
            if ($order) {
                return [$order, null];
            }
        }

        return [null, null];
    }

    /**
     * @param string $field
     * @param string $value
     * @return \Magento\Sales\Api\Data\ShipmentInterface|null
     */
    private function findShipmentBy($field, $value)
    {
        $searchCriteria = $this->searchCriteriaBuilder
            ->addFilter($field, $value)
            ->setPageSize(1)
            ->create();

        $shipments = $this->shipmentRepository->getList($searchCriteria)->getItems();

        return !empty($shipments) ? reset($shipments) : null;
    }

    /**
     * @param string $field
     * @param string $value
     * @return OrderInterface|null
     */
    private function findOrderBy($field, $value)
    {
        $searchCriteria = $this->searchCriteriaBuilder
            ->addFilter($field, $value)
            ->setPageSize(1)
            ->create();

        $orders = $this->orderRepository->getList($searchCriteria)->getItems();

        return !empty($orders) ? reset($orders) : null;
    }

    /**
     * @param OrderInterface $order
     * @param \Magento\Sales\Api\Data\ShipmentInterface|null $shipment
     * @param array $payload
     * @return void
     */
    private function applyEvent(OrderInterface $order, $shipment, array $payload)
    {
        $eventId = (int)$payload['event_id'];
        $description = (string)($payload['event_description'] ?? '');
        if ($description === '' || $description === 'Unknown event'
            || $eventId === self::EVENT_DRIVER_CANCELLED
        ) {
            // Event 12's upstream description ("The driver has cancelled the
            // order") reads like an order cancellation; the ride is in fact
            // being re-dispatched. Use the module's unambiguous label.
            $description = self::EVENT_LABELS[$eventId] ?? ($description ?: 'Unknown event');
        }
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        $comment = sprintf('Eva Delivery - %s (event %d)', $description, $eventId);

        // order_number is the shipment reference; show it when the order has several shipments.
        if (!empty($payload['order_number']) && $payload['order_number'] !== $order->getIncrementId()) {
            $comment .= ' | Shipment: ' . $payload['order_number'];
        }

        if (!empty($data['cancel_reason'])) {
            $comment .= ' | Reason: ' . $data['cancel_reason'];
        }
        if (!empty($data['return_reason'])) {
            $comment .= ' | Reason: ' . $data['return_reason'];
        }
        if (!empty($data['photo_proof_url'])) {
            $comment .= ' | Photo proof: ' . $data['photo_proof_url'];
        }

        // Optional merchant-chosen status for pickup/delivered events. Applied
        // to the history line and (below, after any automatic shipment) to the
        // order itself.
        $newStatus = $this->getConfiguredStatus($eventId, (int)$order->getStoreId());
        $applyStatus = $newStatus !== ''
            && $newStatus !== $order->getStatus()
            && !in_array($order->getState(), [
                \Magento\Sales\Model\Order::STATE_CANCELED,
                \Magento\Sales\Model\Order::STATE_CLOSED,
                \Magento\Sales\Model\Order::STATE_HOLDED,
            ], true);

        // Persist ONLY the history row, never the full order object loaded by
        // this request: webhooks can arrive while an admin action (e.g. a
        // cancellation, whose ride-cancel echo comes back within a second) is
        // still saving the same order, and a full save here would overwrite it
        // with this request's stale copy.
        $history = $order->addCommentToStatusHistory($comment, $applyStatus ? $newStatus : false);
        $this->historyRepository->save($history);

        // Ride booked per shipment ("shipment" trigger): also write the event
        // on the expedition's own comment log, so each expedition of a
        // multi-shipper order carries its full delivery trail (departed,
        // delivered, cancelled...) independently of the order headline.
        if ($shipment !== null) {
            $this->addShipmentComment((int)$shipment->getEntityId(), $comment);
        }

        if ($eventId === self::EVENT_CANCELLED) {
            $this->handleRideCancelled($order, $shipment, $payload);
        } elseif ($eventId === self::EVENT_DELIVERED) {
            $this->handleDelivered($order, $shipment);
        }

        if ($applyStatus) {
            // Status only (never the state), with a targeted UPDATE — same
            // stale-save reasoning as above. Runs after the automatic
            // shipment so the merchant's chosen status wins over the
            // default one the shipment sets.
            $connection = $this->resource->getConnection('sales');
            $connection->update(
                $this->resource->getTableName('sales_order'),
                ['status' => $newStatus],
                ['entity_id = ?' => (int)$order->getEntityId()]
            );
            $this->logger->info(sprintf(
                'Eva Webhook: order %s status set to "%s" (event %d)',
                $order->getIncrementId(),
                $newStatus,
                $eventId
            ));
        }

        $this->logger->info(sprintf(
            'Eva Webhook: event %d applied to order %s',
            $eventId,
            $order->getIncrementId()
        ));
    }

    /**
     * The merchant's optional status for this event ('' = leave untouched).
     *
     * @param int $eventId
     * @param int $storeId
     * @return string
     */
    private function getConfiguredStatus($eventId, $storeId)
    {
        if ($eventId === self::EVENT_PICKED_UP) {
            $path = self::XML_PATH_STATUS_ON_PICKUP;
        } elseif ($eventId === self::EVENT_DELIVERED) {
            $path = self::XML_PATH_STATUS_ON_DELIVERED;
        } else {
            return '';
        }

        return trim((string)$this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId));
    }

    /**
     * Persist a status history comment without saving the order itself.
     *
     * @param OrderInterface $order
     * @param string $comment
     * @return void
     */
    private function addComment(OrderInterface $order, $comment)
    {
        $this->historyRepository->save($order->addCommentToStatusHistory($comment));
    }

    /**
     * Persist a comment on the shipment's own log without saving the
     * shipment itself (same stale-save reasoning as applyEvent).
     *
     * @param int $shipmentId
     * @param string $comment
     * @return void
     */
    private function addShipmentComment($shipmentId, $comment)
    {
        try {
            $shipmentComment = $this->shipmentCommentFactory->create();
            $shipmentComment->setParentId($shipmentId);
            $shipmentComment->setComment($comment);
            $shipmentComment->setIsCustomerNotified(0);
            $shipmentComment->setIsVisibleOnFront(0);
            $this->shipmentCommentRepository->save($shipmentComment);
        } catch (\Exception $e) {
            // The order-level history already has the event; never reject the webhook.
            $this->logger->warning(sprintf(
                'Eva Webhook: could not add comment to shipment %d: %s',
                $shipmentId,
                $e->getMessage()
            ));
        }
    }

    /**
     * Clear the Eva ride references with a targeted UPDATE (the loaded
     * entity may be stale; see applyEvent).
     *
     * @param string $table 'sales_order' or 'sales_shipment'
     * @param int $entityId
     * @return void
     */
    private function clearRideColumns($table, $entityId)
    {
        $connection = $this->resource->getConnection('sales');
        $connection->update(
            $this->resource->getTableName($table),
            ['eva_ride_id' => null, 'eva_tracking_url' => null],
            ['entity_id = ?' => $entityId]
        );
    }

    /**
     * The ride was cancelled on Eva's side (dispatch, driver issue, or the
     * echo of a cancellation this module requested).
     *
     * The eva_ride_id references are cleared so the order can be re-booked:
     * setting the order back to the trigger status (or re-creating the
     * shipment) books a fresh ride. When the ENTIRE order was Eva's
     * (whole-cart mode, Eva shipping method) and Magento still allows it,
     * the order itself is cancelled to mirror Eva. In per-item mode the
     * order is never auto-cancelled: the other fulfillment groups (in-store
     * pickup, parcel) are unaffected by the Eva cancellation.
     *
     * Clearing the references BEFORE cancelling also prevents a loop:
     * CancelRideOnOrderCancel (order_cancel_after) finds no ride left to
     * cancel with Eva.
     *
     * @param OrderInterface $order
     * @param \Magento\Sales\Api\Data\ShipmentInterface|null $shipment
     * @param array $payload
     * @return void
     */
    private function handleRideCancelled(OrderInterface $order, $shipment, array $payload)
    {
        $rideId = (string)($payload['tracking_id'] ?? '');
        $reason = (string)($payload['data']['cancel_reason'] ?? '');
        $shipmentRideId = $shipment ? (string)$shipment->getData('eva_ride_id') : '';
        $orderRideId = (string)$order->getData('eva_ride_id');

        // The cancelled ride must be one Magento has on file. A cancellation
        // that only matched by order_number but names a DIFFERENT ride (e.g. a
        // ride replaced by a newer booking) must not clear the live references
        // nor cancel the order.
        if ($rideId !== '' && $rideId !== $shipmentRideId && $rideId !== $orderRideId) {
            $this->addComment($order, sprintf(
                'Eva Delivery - Eva reported the cancellation of ride %s, which is not the'
                . ' delivery currently on file; nothing was changed.',
                $rideId
            ));
            return;
        }

        // Targeted updates only: no full save of the possibly stale entities.
        if ($shipmentRideId !== '' && ($rideId === '' || $shipmentRideId === $rideId)) {
            $this->clearRideColumns('sales_shipment', (int)$shipment->getEntityId());
        }

        if ($orderRideId !== '' && ($rideId === '' || $orderRideId === $rideId)) {
            $this->clearRideColumns('sales_order', (int)$order->getEntityId());
            $order->setData('eva_ride_id', null);
            $order->setData('eva_tracking_url', null);
        }

        // Echo of a cancellation initiated in Magento (CancelRideOnOrderCancel
        // sets the marker as cancel_reason): the order is already cancelled or
        // being cancelled in a concurrent request; don't touch it.
        if (stripos($reason, IntegrationManager::MAGENTO_CANCEL_MARKER) !== false
            || $order->getState() === \Magento\Sales\Model\Order::STATE_CANCELED
        ) {
            $this->addComment($order, 'Eva Delivery - ride cancellation confirmed by Eva.');
            return;
        }

        $storeId = (int)$order->getStoreId();
        $wholeOrderEva = !$this->itemFulfillment->isPerItemMode($storeId)
            && strpos((string)$order->getShippingMethod(), EvaDelivery::CARRIER_CODE) === 0;

        if ($wholeOrderEva
            && $order instanceof \Magento\Sales\Model\Order
            && $order->canCancel()
        ) {
            // The eva refs were cleared (object + columns) BEFORE this cancel,
            // so CancelRideOnOrderCancel finds no ride left to cancel: no loop.
            $order->cancel();
            $order->addCommentToStatusHistory(
                'Eva Delivery - order cancelled in Magento following the Eva ride cancellation'
            );
            $this->orderRepository->save($order);
            $this->logger->info(sprintf(
                'Eva Webhook: order %s cancelled following cancellation of ride %s',
                $order->getIncrementId(),
                $rideId
            ));
        } else {
            $this->addComment(
                $order,
                'Eva Delivery - ride cancelled on Eva\'s side; the order was left as is.'
                . ' To book a new delivery: set the order back to the booking trigger status'
                . ' ("order status" trigger), or save the shipment again / contact Eva'
                . ' ("shipment" trigger).'
            );
        }
    }

    /**
     * The delivery succeeded (event 3). With the "order status" trigger
     * nothing else records fulfillment in Magento — without this the order
     * sits in the trigger status forever after the goods were delivered.
     * Create the shipment for the delivered (Eva) items so the standard
     * order lifecycle can complete.
     *
     * No double booking: BookOnShipment only acts in "shipment" trigger
     * mode, and the order still carries its eva_ride_id. A failure here is
     * reported in the history but never rejects the webhook.
     *
     * @param OrderInterface $order
     * @param \Magento\Sales\Api\Data\ShipmentInterface|null $shipment
     * @return void
     */
    private function handleDelivered(OrderInterface $order, $shipment)
    {
        if ($shipment !== null) {
            return; // "shipment" trigger: the shipment already exists.
        }

        $storeId = (int)$order->getStoreId();
        $trigger = $this->scopeConfig->getValue(
            BookingTrigger::XML_PATH_TRIGGER,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        if ($trigger !== BookingTrigger::TRIGGER_ORDER_STATUS) {
            return;
        }

        if (!($order instanceof \Magento\Sales\Model\Order) || !$order->canShip()) {
            return;
        }

        $perItemMode = $this->itemFulfillment->isPerItemMode($storeId);

        $items = [];
        foreach ($order->getAllVisibleItems() as $item) {
            if ($item->getIsVirtual()) {
                continue;
            }
            if ($perItemMode && $this->itemFulfillment->getFlag($item, $storeId) !== true) {
                continue;
            }
            $qty = (float)$item->getQtyToShip();
            if ($qty <= 0) {
                continue;
            }
            $creation = $this->shipmentItemFactory->create();
            $creation->setOrderItemId((int)$item->getItemId());
            $creation->setQty($qty);
            $items[] = $creation;
        }

        if (empty($items)) {
            return;
        }

        try {
            $shipmentId = $this->shipOrder->execute($order->getEntityId(), $items);
            $this->addComment($order, sprintf(
                'Eva Delivery - shipment created automatically for the delivered items (shipment id %s).',
                $shipmentId
            ));
            $this->logger->info(sprintf(
                'Eva Webhook: created shipment %s on order %s after successful delivery',
                $shipmentId,
                $order->getIncrementId()
            ));
        } catch (\Exception $e) {
            $this->addComment($order, sprintf(
                'Eva Delivery - the delivery succeeded but the shipment could not be created automatically: %s',
                $e->getMessage()
            ));
            $this->logger->error(sprintf(
                'Eva Webhook: failed to create shipment on order %s after delivery: %s',
                $order->getIncrementId(),
                $e->getMessage()
            ));
        }
    }
}
