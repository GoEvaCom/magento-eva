<?php
namespace GoEvaCom\Integration\Test\Unit\Controller\Webhook;

use GoEvaCom\Integration\Controller\Webhook\Index;
use GoEvaCom\Integration\Helper\IntegrationManager;
use GoEvaCom\Integration\Model\ItemFulfillment;
use Magento\Framework\Api\Search\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Sales\Api\Data\ShipmentCommentInterface;
use Magento\Sales\Api\Data\ShipmentCommentInterfaceFactory;
use Magento\Sales\Api\Data\ShipmentItemCreationInterfaceFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Api\ShipmentCommentRepositoryInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Sales\Api\ShipOrderInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The webhook endpoint Eva calls with delivery status events. Under test:
 * authentication, payload validation, event-to-order resolution, the comment
 * trail (order and per-shipment), the optional status changes, and the
 * cancellation handling (including the protection against stale rides).
 */
class IndexTest extends TestCase
{
    private const TOKEN = 'partner-api-token';

    /** @var Index */
    private $controller;

    /** @var \PHPUnit\Framework\MockObject\MockObject|HttpRequest */
    private $request;

    /** @var \PHPUnit\Framework\MockObject\MockObject|Json */
    private $jsonResult;

    /** @var \PHPUnit\Framework\MockObject\MockObject|OrderRepositoryInterface */
    private $orderRepository;

    /** @var \PHPUnit\Framework\MockObject\MockObject|ShipmentRepositoryInterface */
    private $shipmentRepository;

    /** @var \PHPUnit\Framework\MockObject\MockObject|OrderStatusHistoryRepositoryInterface */
    private $historyRepository;

    /** @var \PHPUnit\Framework\MockObject\MockObject|ShipmentCommentRepositoryInterface */
    private $shipmentCommentRepository;

    /** @var \PHPUnit\Framework\MockObject\MockObject|ShipOrderInterface */
    private $shipOrder;

    /** @var \PHPUnit\Framework\MockObject\MockObject|ItemFulfillment */
    private $itemFulfillment;

    /** @var \PHPUnit\Framework\MockObject\MockObject|LoggerInterface */
    private $logger;

    /** @var array Config values returned by the scopeConfig mock. */
    private $config = [];

    /** @var array[] Targeted sales-table updates performed, as [table, columns, where]. */
    private $columnUpdates = [];

    /** @var string[] Order history comments saved, with their status. */
    private $savedHistory = [];

    protected function setUp(): void
    {
        $this->request = $this->createMock(HttpRequest::class);
        $this->request->method('getHeader')->willReturnMap([['Authorization', self::TOKEN]]);

        $this->jsonResult = $this->createMock(Json::class);
        $this->jsonResult->method('setHttpResponseCode')->willReturnSelf();
        $this->jsonResult->method('setData')->willReturnSelf();
        $jsonFactory = $this->createMock(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($this->jsonResult);

        $helper = $this->createMock(IntegrationManager::class);
        $helper->method('getApiToken')->willReturn(self::TOKEN);

        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->shipmentRepository = $this->createMock(ShipmentRepositoryInterface::class);

        $searchCriteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);
        $searchCriteriaBuilder->method('addFilter')->willReturnSelf();
        $searchCriteriaBuilder->method('setPageSize')->willReturnSelf();
        $searchCriteriaBuilder->method('create')->willReturn($this->createMock(SearchCriteria::class));

        $this->historyRepository = $this->createMock(OrderStatusHistoryRepositoryInterface::class);
        $this->shipmentCommentRepository = $this->createMock(ShipmentCommentRepositoryInterface::class);

        $shipmentComment = $this->createMock(ShipmentCommentInterface::class);
        $shipmentCommentFactory = $this->createMock(ShipmentCommentInterfaceFactory::class);
        $shipmentCommentFactory->method('create')->willReturn($shipmentComment);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('update')->willReturnCallback(
            function ($table, array $columns, $where) {
                $this->columnUpdates[] = [$table, $columns, $where];
                return 1;
            }
        );
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $this->shipOrder = $this->createMock(ShipOrderInterface::class);
        $this->itemFulfillment = $this->createMock(ItemFulfillment::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            function ($path) {
                return $this->config[$path] ?? null;
            }
        );

        $this->controller = new Index(
            $this->request,
            $jsonFactory,
            $this->orderRepository,
            $this->shipmentRepository,
            $searchCriteriaBuilder,
            $helper,
            $this->itemFulfillment,
            $this->historyRepository,
            $resource,
            $this->shipOrder,
            $this->createMock(ShipmentItemCreationInterfaceFactory::class),
            $this->shipmentCommentRepository,
            $shipmentCommentFactory,
            $scopeConfig,
            $this->logger
        );
    }

    private function evaSends(array $payload)
    {
        $this->request->method('getContent')->willReturn(json_encode($payload));
    }

    /**
     * An order the webhook can resolve, recording every history comment saved.
     */
    private function order(array $data = [])
    {
        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(42);
        $order->method('getIncrementId')->willReturn('000000100');
        $order->method('getStoreId')->willReturn(1);
        $order->method('getStatus')->willReturn($data['status'] ?? 'processing');
        $order->method('getState')->willReturn($data['state'] ?? Order::STATE_PROCESSING);
        $order->method('getShippingMethod')->willReturn($data['shipping_method'] ?? 'evadelivery_evadelivery');
        $order->method('canCancel')->willReturn($data['can_cancel'] ?? true);
        $order->method('canShip')->willReturn($data['can_ship'] ?? false);
        $order->method('getAllVisibleItems')->willReturn($data['items'] ?? []);
        $order->method('getData')->willReturnCallback(
            function ($key) use ($data) {
                return $data[$key] ?? null;
            }
        );
        $order->method('addCommentToStatusHistory')->willReturnCallback(
            function ($comment, $status = false) {
                $this->savedHistory[] = ['comment' => (string)$comment, 'status' => $status];
                return $this->createMock(\Magento\Sales\Api\Data\OrderStatusHistoryInterface::class);
            }
        );

        return $order;
    }

    private function shipment(array $data = [])
    {
        $shipment = $this->createMock(Shipment::class);
        $shipment->method('getEntityId')->willReturn(77);
        $shipment->method('getOrderId')->willReturn(42);
        $shipment->method('getIncrementId')->willReturn('000000200');
        $shipment->method('getData')->willReturnCallback(
            function ($key) use ($data) {
                return $data[$key] ?? null;
            }
        );

        return $shipment;
    }

    private function webhookResolvesTo($order, $shipment = null)
    {
        $shipmentList = $this->createMock(\Magento\Sales\Api\Data\ShipmentSearchResultInterface::class);
        $shipmentList->method('getItems')->willReturn($shipment ? [$shipment] : []);
        $this->shipmentRepository->method('getList')->willReturn($shipmentList);

        if ($shipment) {
            $this->orderRepository->method('get')->with(42)->willReturn($order);
        }

        $orderList = $this->createMock(\Magento\Sales\Api\Data\OrderSearchResultInterface::class);
        $orderList->method('getItems')->willReturn($order ? [$order] : []);
        $this->orderRepository->method('getList')->willReturn($orderList);
    }

    // ---- Authentication and payload validation ------------------------------

    public function testCallWithoutTheRegisteredTokenIsRejectedWith401()
    {
        $request = $this->createMock(HttpRequest::class);
        $request->method('getHeader')->willReturnMap([['Authorization', 'wrong-token']]);
        $this->setControllerRequest($request);
        $this->jsonResult->expects($this->once())->method('setHttpResponseCode')->with(401);

        $this->controller->execute();
    }

    public function testBearerPrefixedTokenIsAccepted()
    {
        $request = $this->createMock(HttpRequest::class);
        $request->method('getHeader')->willReturnMap([['Authorization', 'Bearer ' . self::TOKEN]]);
        $request->method('getContent')->willReturn('not json');
        $this->setControllerRequest($request);

        // Authentication passed: the request fails later, on the payload (400).
        $this->jsonResult->expects($this->once())->method('setHttpResponseCode')->with(400);

        $this->controller->execute();
    }

    private function setControllerRequest(HttpRequest $request)
    {
        $property = new \ReflectionProperty($this->controller, 'request');
        $property->setAccessible(true);
        $property->setValue($this->controller, $request);
    }

    public function testPayloadWithoutAnEventIdIsRejectedWith400()
    {
        $this->evaSends(['hello' => 'world']);
        $this->jsonResult->expects($this->once())->method('setHttpResponseCode')->with(400);

        $this->controller->execute();
    }

    public function testUnresolvableOrderIsReportedWith404()
    {
        $this->evaSends(['event_id' => 8, 'order_number' => 'NOPE']);
        $this->webhookResolvesTo(null);
        $this->jsonResult->expects($this->once())->method('setHttpResponseCode')->with(404);

        $this->controller->execute();
    }

    // ---- Driver position updates are ignored entirely ------------------------

    public function testDriverPositionUpdatesAreOnlyAcknowledged()
    {
        $this->evaSends(['event_id' => 10, 'tracking_id' => 'ride-abc', 'data' => ['lat' => 45.5]]);

        // No lookup, no comment, no log — just a 200 so Eva doesn't retry.
        $this->orderRepository->expects($this->never())->method('getList');
        $this->shipmentRepository->expects($this->never())->method('getList');
        $this->historyRepository->expects($this->never())->method('save');
        $this->logger->expects($this->never())->method('info');
        $this->jsonResult->expects($this->once())->method('setData')->with(['received' => true]);

        $this->controller->execute();
    }

    // ---- The comment trail ----------------------------------------------------

    public function testEventsAreWrittenToTheOrderHistory()
    {
        $this->evaSends(['event_id' => 8, 'order_number' => '000000100']);
        $this->webhookResolvesTo($this->order());
        $this->historyRepository->expects($this->once())->method('save');

        $this->controller->execute();

        $this->assertStringContainsString('Order dispatching (event 8)', $this->savedHistory[0]['comment']);
    }

    public function testShipmentLevelEventsAlsoLandOnTheShipmentsOwnLog()
    {
        $this->evaSends(['event_id' => 2, 'tracking_id' => 'ride-abc', 'order_number' => '000000200']);
        $this->webhookResolvesTo($this->order(), $this->shipment(['eva_ride_id' => 'ride-abc']));

        $this->shipmentCommentRepository->expects($this->once())->method('save');

        $this->controller->execute();

        // The order-level line names the expedition, since the order can have several.
        $this->assertStringContainsString('Shipment: 000000200', $this->savedHistory[0]['comment']);
    }

    public function testEvasOwnDescriptionIsPreferredWhenProvided()
    {
        $this->evaSends([
            'event_id' => 8,
            'order_number' => '000000100',
            'event_description' => 'Recherche d\'un chauffeur en cours',
        ]);
        $this->webhookResolvesTo($this->order());

        $this->controller->execute();

        $this->assertStringContainsString('Recherche d\'un chauffeur en cours', $this->savedHistory[0]['comment']);
    }

    public function testDriverWithdrawalKeepsTheModulesUnambiguousLabel()
    {
        // Event 12's upstream description reads like an order cancellation;
        // the ride is in fact being re-dispatched to another driver.
        $this->evaSends([
            'event_id' => 12,
            'order_number' => '000000100',
            'event_description' => 'The driver has cancelled the order',
        ]);
        $this->webhookResolvesTo($this->order());

        $this->controller->execute();

        $this->assertStringContainsString('re-dispatching', $this->savedHistory[0]['comment']);
        $this->assertStringNotContainsString('has cancelled', $this->savedHistory[0]['comment']);
    }

    // ---- Optional merchant statuses -------------------------------------------

    public function testConfiguredPickupStatusIsAppliedWithATargetedUpdate()
    {
        $this->config['carriers/evadelivery/status_on_pickup'] = 'out_for_delivery';
        $this->evaSends(['event_id' => 2, 'order_number' => '000000100']);
        $this->webhookResolvesTo($this->order());

        $this->controller->execute();

        $this->assertSame('out_for_delivery', $this->savedHistory[0]['status']);
        $this->assertSame(
            ['sales_order', ['status' => 'out_for_delivery'], ['entity_id = ?' => 42]],
            $this->columnUpdates[0]
        );
    }

    public function testNoStatusChangeByDefault()
    {
        $this->evaSends(['event_id' => 2, 'order_number' => '000000100']);
        $this->webhookResolvesTo($this->order());

        $this->controller->execute();

        $this->assertFalse($this->savedHistory[0]['status']);
        $this->assertSame([], $this->columnUpdates);
    }

    public function testStatusIsNeverTouchedOnCancelledOrders()
    {
        $this->config['carriers/evadelivery/status_on_delivered'] = 'complete';
        $this->evaSends(['event_id' => 3, 'order_number' => '000000100']);
        $this->webhookResolvesTo($this->order(['state' => Order::STATE_CANCELED]));

        $this->controller->execute();

        $this->assertSame([], $this->columnUpdates);
    }

    // ---- Cancellations (event 4) ------------------------------------------------

    public function testCancellationOfAStaleRideChangesNothing()
    {
        // Eva reports the cancellation of a ride that is NOT the delivery on
        // file (e.g. an older ride already replaced by a newer booking).
        $this->evaSends([
            'event_id' => 4,
            'tracking_id' => 'ride-old',
            'order_number' => '000000100',
            'data' => ['cancel_reason' => 'dispatch cleanup'],
        ]);
        $this->webhookResolvesTo($this->order(['eva_ride_id' => 'ride-current']));

        $this->orderRepository->expects($this->never())->method('save');

        $this->controller->execute();

        $this->assertSame([], $this->columnUpdates, 'The live ride references must not be cleared.');
        $comments = implode(' | ', array_column($this->savedHistory, 'comment'));
        $this->assertStringContainsString('not the delivery currently on file', $comments);
    }

    public function testEchoOfAMagentoCancellationOnlyConfirms()
    {
        // CancelRideOnOrderCancel put the marker in the cancel reason; Eva
        // echoes it back. The order is already being cancelled: confirm, done.
        $this->evaSends([
            'event_id' => 4,
            'tracking_id' => 'ride-abc',
            'order_number' => '000000100',
            'data' => ['cancel_reason' => 'Order 000000100 cancelled in Magento'],
        ]);
        $order = $this->order(['eva_ride_id' => 'ride-abc']);
        $this->webhookResolvesTo($order);

        $order->expects($this->never())->method('cancel');
        $this->orderRepository->expects($this->never())->method('save');

        $this->controller->execute();

        // The stored reference IS cleared (the ride no longer exists at Eva).
        $this->assertSame('sales_order', $this->columnUpdates[0][0]);
        $this->assertNull($this->columnUpdates[0][1]['eva_ride_id']);

        $comments = implode(' | ', array_column($this->savedHistory, 'comment'));
        $this->assertStringContainsString('cancellation confirmed by Eva', $comments);
    }

    public function testEvaSideCancellationOfAWholeCartOrderCancelsTheOrder()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(false);
        $this->evaSends([
            'event_id' => 4,
            'tracking_id' => 'ride-abc',
            'order_number' => '000000100',
            'data' => ['cancel_reason' => 'no driver available'],
        ]);
        $order = $this->order(['eva_ride_id' => 'ride-abc']);
        $this->webhookResolvesTo($order);

        $order->expects($this->once())->method('cancel');
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $this->controller->execute();
    }

    public function testEvaSideCancellationInPerItemModeNeverCancelsTheOrder()
    {
        // The other fulfillment groups (pickup, parcel) are unaffected.
        $this->itemFulfillment->method('isPerItemMode')->willReturn(true);
        $this->evaSends([
            'event_id' => 4,
            'tracking_id' => 'ride-abc',
            'order_number' => '000000100',
            'data' => ['cancel_reason' => 'no driver available'],
        ]);
        $order = $this->order(['eva_ride_id' => 'ride-abc']);
        $this->webhookResolvesTo($order);

        $order->expects($this->never())->method('cancel');

        $this->controller->execute();

        $comments = implode(' | ', array_column($this->savedHistory, 'comment'));
        $this->assertStringContainsString('left as is', $comments);
    }

    public function testShipmentLevelCancellationClearsTheShipmentAndMirroredOrderReferences()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(true);
        $this->evaSends([
            'event_id' => 4,
            'tracking_id' => 'ride-abc',
            'order_number' => '000000200',
            'data' => ['cancel_reason' => 'no driver available'],
        ]);
        $this->webhookResolvesTo(
            $this->order(['eva_ride_id' => 'ride-abc']),
            $this->shipment(['eva_ride_id' => 'ride-abc'])
        );

        $this->controller->execute();

        $tables = array_column($this->columnUpdates, 0);
        $this->assertContains('sales_shipment', $tables);
        $this->assertContains('sales_order', $tables);
    }

    // ---- Automatic shipment on delivery (order-status trigger) ------------------

    public function testDeliveryCreatesTheShipmentWhenBookingWasPerOrderStatus()
    {
        $this->config['carriers/evadelivery/booking_trigger'] = 'order_status';
        $this->evaSends(['event_id' => 3, 'order_number' => '000000100']);

        $item = $this->createMock(Order\Item::class);
        $item->method('getIsVirtual')->willReturn(false);
        $item->method('getQtyToShip')->willReturn(1.0);
        $item->method('getItemId')->willReturn(7);

        $order = $this->order(['can_ship' => true, 'items' => [$item]]);
        $this->webhookResolvesTo($order);

        $creation = $this->createMock(\Magento\Sales\Api\Data\ShipmentItemCreationInterface::class);
        $itemFactory = $this->createMock(ShipmentItemCreationInterfaceFactory::class);
        $itemFactory->method('create')->willReturn($creation);
        $property = new \ReflectionProperty($this->controller, 'shipmentItemFactory');
        $property->setAccessible(true);
        $property->setValue($this->controller, $itemFactory);

        $this->shipOrder->expects($this->once())->method('execute')->with(42, [$creation])->willReturn(99);

        $this->controller->execute();

        $comments = implode(' | ', array_column($this->savedHistory, 'comment'));
        $this->assertStringContainsString('shipment created automatically', $comments);
    }

    public function testDeliveryWithShipmentTriggerCreatesNoExtraShipment()
    {
        // "shipment" trigger: the shipment already exists, it booked the ride.
        $this->config['carriers/evadelivery/booking_trigger'] = 'shipment';
        $this->evaSends(['event_id' => 3, 'tracking_id' => 'ride-abc', 'order_number' => '000000200']);
        $this->webhookResolvesTo(
            $this->order(['eva_ride_id' => 'ride-abc']),
            $this->shipment(['eva_ride_id' => 'ride-abc'])
        );

        $this->shipOrder->expects($this->never())->method('execute');

        $this->controller->execute();
    }
}
