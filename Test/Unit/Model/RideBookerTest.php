<?php
namespace GoEvaCom\Integration\Test\Unit\Model;

use GoEvaCom\Integration\Api\OriginResolverInterface;
use GoEvaCom\Integration\Helper\IntegrationManager;
use GoEvaCom\Integration\Model\ItemFulfillment;
use GoEvaCom\Integration\Model\RideBooker;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\Order\Shipment;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * RideBooker books one Eva ride per order ("order status" trigger) or per
 * shipment ("shipment" trigger). The critical invariants under test:
 *
 *  - a ride is never booked twice for the same entity (in-memory guard plus
 *    a locking re-read of the persisted reference);
 *  - after booking, the ride reference is persisted with a TARGETED column
 *    update, never a full entity re-save (a nested save failing after Eva
 *    accepted the booking would leave an orphan ride with a real driver);
 *  - in per-item mode only the flagged items are put on the ride.
 */
class RideBookerTest extends TestCase
{
    /** @var RideBooker */
    private $rideBooker;

    /** @var \PHPUnit\Framework\MockObject\MockObject|IntegrationManager */
    private $helper;

    /** @var \PHPUnit\Framework\MockObject\MockObject|ItemFulfillment */
    private $itemFulfillment;

    /** @var \PHPUnit\Framework\MockObject\MockObject|AdapterInterface */
    private $connection;

    /** @var \PHPUnit\Framework\MockObject\MockObject|OrderStatusHistoryRepositoryInterface */
    private $historyRepository;

    /** @var array Config values returned by the scopeConfig mock. */
    private $config = [];

    /** @var string|false What the locking re-read of eva_ride_id returns. */
    private $persistedRideId = false;

    /** @var array[] Every targeted column update performed, as [table, columns, where]. */
    private $columnUpdates = [];

    protected function setUp(): void
    {
        $this->helper = $this->createMock(IntegrationManager::class);
        $this->helper->method('convertWeightToKg')->willReturnArgument(0);

        $this->itemFulfillment = $this->createMock(ItemFulfillment::class);

        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('forUpdate')->willReturnSelf();

        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturn($select);
        $this->connection->method('fetchOne')->willReturnCallback(
            function () {
                return $this->persistedRideId;
            }
        );
        $this->connection->method('update')->willReturnCallback(
            function ($table, array $columns, $where) {
                $this->columnUpdates[] = [$table, $columns, $where];
                return 1;
            }
        );

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $originResolver = $this->createMock(OriginResolverInterface::class);
        $originResolver->method('getPickupAddress')->willReturn('4320 Route 132, Sainte-Catherine, QC, J5C 1V9');
        $originResolver->method('getPickupContactName')->willReturn('Succursale Sainte-Catherine');
        $originResolver->method('getPickupContactPhone')->willReturn('450-632-9760');

        $this->config = ['general/locale/code' => 'fr_CA'];
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            function ($path) {
                return $this->config[$path] ?? null;
            }
        );

        $this->historyRepository = $this->createMock(OrderStatusHistoryRepositoryInterface::class);

        $this->rideBooker = new RideBooker(
            $this->helper,
            $this->createMock(LoggerInterface::class),
            $this->createMock(CartRepositoryInterface::class),
            $this->historyRepository,
            $resource,
            $originResolver,
            $scopeConfig,
            $this->itemFulfillment
        );
    }

    /**
     * An order ready to book: one physical item, Brossard shipping address.
     */
    private function order(array $data = [])
    {
        // A delivery note on the order keeps getDeliveryInstructions() from
        // falling back to a quote load (out of scope for these tests).
        $data += ['eva_delivery_note' => 'Ring twice'];

        $address = $this->createMock(Address::class);
        $address->method('getStreetLine')->willReturn('2151 Boulevard Lapiniere');
        $address->method('getCity')->willReturn('Brossard');
        $address->method('getRegionCode')->willReturn('QC');
        $address->method('getPostcode')->willReturn('J4W 2T5');
        $address->method('getTelephone')->willReturn('438-555-0123');
        $address->method('getCountryId')->willReturn('CA');

        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(42);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getIncrementId')->willReturn('000000100');
        $order->method('getShippingAddress')->willReturn($address);
        $order->method('getCustomerFirstName')->willReturn('Jean');
        $order->method('getCustomerLastName')->willReturn('Tremblay');
        $order->method('getCustomerEmail')->willReturn('jean@example.com');
        $order->method('getShippingAmount')->willReturn(14.99);
        $order->method('getAllVisibleItems')->willReturn($data['items'] ?? [$this->orderItem()]);
        $order->method('getData')->willReturnCallback(
            function ($key) use ($data) {
                return $data[$key] ?? null;
            }
        );
        $order->method('addCommentToStatusHistory')->willReturn(
            $this->createMock(\Magento\Sales\Api\Data\OrderStatusHistoryInterface::class)
        );

        return $order;
    }

    private function orderItem(array $data = [])
    {
        $item = $this->createMock(Item::class);
        $item->method('getIsVirtual')->willReturn($data['is_virtual'] ?? false);
        $item->method('getQtyOrdered')->willReturn($data['qty'] ?? 1.0);
        $item->method('getName')->willReturn($data['name'] ?? 'Drill');
        $item->method('getWeight')->willReturn(2.5);
        $item->method('getProduct')->willReturn(new DataObject(['length' => 30, 'width' => 10, 'height' => 8]));
        $item->method('getParentItem')->willReturn(null);

        return $item;
    }

    // ---- bookOrder: guards --------------------------------------------------

    public function testOrderAlreadyCarryingARideIsNeverBookedAgain()
    {
        $this->helper->expects($this->never())->method('bookDelivery');

        $booked = $this->rideBooker->bookOrder($this->order(['eva_ride_id' => 'ride-already-there']));

        $this->assertFalse($booked);
    }

    public function testConcurrentSaveThatAlreadyPersistedARideIsDetectedAndSkipped()
    {
        // The in-memory entity was loaded before the other request booked:
        // its eva_ride_id is NULL, but the locking re-read sees the truth.
        $this->persistedRideId = 'ride-booked-by-the-other-request';
        $this->helper->expects($this->never())->method('bookDelivery');

        $this->assertFalse($this->rideBooker->bookOrder($this->order()));
    }

    public function testOrderWithoutAnyEvaItemBooksNothingSilently()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(true);
        $this->itemFulfillment->method('getFlag')->willReturn(false);
        $this->helper->expects($this->never())->method('bookDelivery');

        $this->assertFalse($this->rideBooker->bookOrder($this->order()));
    }

    public function testVirtualItemsAreNeverPutOnARide()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(false);
        $this->helper->expects($this->never())->method('bookDelivery');

        $order = $this->order(['items' => [$this->orderItem(['is_virtual' => true])]]);

        $this->assertFalse($this->rideBooker->bookOrder($order));
    }

    // ---- bookOrder: the happy path ------------------------------------------

    public function testBookingAnOrderSendsTheRideAndPersistsWithTargetedUpdatesOnly()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(false);

        $sent = null;
        $this->helper->method('bookDelivery')->willReturnCallback(
            function ($reference, array $deliveryData) use (&$sent) {
                $sent = ['reference' => $reference, 'data' => $deliveryData];
                return [
                    'rides' => [
                        ['order_number' => $reference, 'ride_id' => 'ride-abc', 'tracking_url' => 'https://eva.example/track/abc'],
                    ],
                ];
            }
        );
        $this->historyRepository->expects($this->once())->method('save');

        $booked = $this->rideBooker->bookOrder($this->order());

        $this->assertTrue($booked);

        // The reference shared with Eva is the ORDER increment id.
        $this->assertSame('000000100', $sent['reference']);
        $this->assertSame('2151 Boulevard Lapiniere, Brossard, QC, J4W 2T5', $sent['data']['delivery_address']);
        // Phone formatted to E164 by libphonenumber.
        $this->assertSame('+14385550123', $sent['data']['customer_phone_number']);
        // Customer language derived from the store locale.
        $this->assertSame('fr', $sent['data']['metadata']['customer_language']);
        $this->assertSame('000000100', $sent['data']['metadata']['magento_order_number']);
        // Shipping amount in cents.
        $this->assertSame(1499, $sent['data']['estimated_total_amount']);

        // Persistence: ONE targeted update on sales_order — never a full save.
        $this->assertCount(1, $this->columnUpdates);
        [$table, $columns, $where] = $this->columnUpdates[0];
        $this->assertSame('sales_order', $table);
        $this->assertSame('ride-abc', $columns['eva_ride_id']);
        $this->assertSame('https://eva.example/track/abc', $columns['eva_tracking_url']);
        $this->assertSame(['entity_id = ?' => 42], $where);
    }

    public function testPerItemModePutsOnlyTheFlaggedItemsOnTheRide()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(true);
        $drill = $this->orderItem(['name' => 'Drill']);
        $bbq = $this->orderItem(['name' => 'BBQ']);
        $this->itemFulfillment->method('getFlag')->willReturnCallback(
            function ($item) use ($drill) {
                return $item === $drill;
            }
        );

        $sentItems = null;
        $this->helper->method('bookDelivery')->willReturnCallback(
            function ($reference, array $deliveryData) use (&$sentItems) {
                $sentItems = $deliveryData['pickup_items'];
                return [
                    'rides' => [
                        ['order_number' => $reference, 'ride_id' => 'ride-abc', 'tracking_url' => 'https://eva.example/t'],
                    ],
                ];
            }
        );

        $this->rideBooker->bookOrder($this->order(['items' => [$drill, $bbq]]));

        $this->assertCount(1, $sentItems);
        $this->assertSame('Drill', $sentItems[0]['name']);
    }

    public function testNothingIsPersistedWhenEvaRefusesTheBooking()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(false);
        $this->helper->method('bookDelivery')->willThrowException(new \Exception('Eva API down'));
        $this->historyRepository->expects($this->never())->method('save');

        try {
            $this->rideBooker->bookOrder($this->order());
            $this->fail('The booking failure must propagate to the caller.');
        } catch (\Exception $e) {
            $this->assertSame('Eva API down', $e->getMessage());
        }

        $this->assertSame([], $this->columnUpdates);
    }

    public function testBookingResponseWithoutATrackingUrlIsRejected()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(false);
        $this->helper->method('bookDelivery')->willReturn([
            'rides' => [['order_number' => '000000100', 'ride_id' => 'ride-abc']],
        ]);

        $this->expectExceptionMessage('did not contain a ride with a tracking URL');

        $this->rideBooker->bookOrder($this->order());
    }

    // ---- bookShipment -------------------------------------------------------

    /**
     * A shipment of the order above, carrying the given shipment items.
     */
    private function shipment($order, array $items, $existingRideId = null)
    {
        $shipment = $this->createMock(Shipment::class);
        $shipment->method('getEntityId')->willReturn(77);
        $shipment->method('getIncrementId')->willReturn('000000200');
        $shipment->method('getOrder')->willReturn($order);
        $shipment->method('getAllItems')->willReturn($items);
        $shipment->method('getData')->willReturnCallback(
            function ($key) use ($existingRideId) {
                return $key === 'eva_ride_id' ? $existingRideId : null;
            }
        );

        return $shipment;
    }

    private function shipmentItem($orderItem, $qty = 1.0, $name = 'Drill')
    {
        return new DataObject([
            'order_item' => $orderItem,
            'name' => $name,
            'qty' => $qty,
            'weight' => 2.5,
        ]);
    }

    public function testShipmentAlreadyCarryingARideIsNeverBookedAgain()
    {
        $this->helper->expects($this->never())->method('bookDelivery');

        $shipment = $this->shipment($this->order(), [], 'ride-already-there');

        $this->assertFalse($this->rideBooker->bookShipment($shipment));
    }

    public function testBookingAShipmentUsesTheShipmentNumberAndMirrorsTheRideOnTheOrder()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(false);

        $sent = null;
        $this->helper->method('bookDelivery')->willReturnCallback(
            function ($reference, array $deliveryData) use (&$sent) {
                $sent = ['reference' => $reference, 'data' => $deliveryData];
                return [
                    'rides' => [
                        ['order_number' => $reference, 'ride_id' => 'ride-ship', 'tracking_url' => 'https://eva.example/t'],
                    ],
                ];
            }
        );

        $order = $this->order();
        $shipment = $this->shipment($order, [$this->shipmentItem($this->orderItem())]);

        $this->assertTrue($this->rideBooker->bookShipment($shipment));

        // Eva's reference is the SHIPMENT (expedition) increment id; the
        // Magento order number travels in the metadata.
        $this->assertSame('000000200', $sent['reference']);
        $this->assertSame('000000100', $sent['data']['metadata']['magento_order_number']);
        $this->assertSame('000000200', $sent['data']['metadata']['magento_shipment_number']);

        // Persisted on the shipment AND mirrored on the order — both targeted.
        $this->assertCount(2, $this->columnUpdates);
        $this->assertSame('sales_shipment', $this->columnUpdates[0][0]);
        $this->assertSame(['entity_id = ?' => 77], $this->columnUpdates[0][2]);
        $this->assertSame('sales_order', $this->columnUpdates[1][0]);
        $this->assertSame('ride-ship', $this->columnUpdates[1][1]['eva_ride_id']);
    }

    public function testOrderNumberReferenceModeSendsTheOrderNumberButKeepsTheShipmentInMetadata()
    {
        // "Eva Reference Number" = Magento order number: the customer-facing
        // reference is the order, yet the expedition stays identifiable.
        $this->config['carriers/evadelivery/reference_mode'] = 'order';
        $this->itemFulfillment->method('isPerItemMode')->willReturn(false);

        $sent = null;
        $this->helper->method('bookDelivery')->willReturnCallback(
            function ($reference, array $deliveryData) use (&$sent) {
                $sent = ['reference' => $reference, 'data' => $deliveryData];
                return [
                    'rides' => [
                        ['order_number' => $reference, 'ride_id' => 'ride-ship', 'tracking_url' => 'https://eva.example/t'],
                    ],
                ];
            }
        );

        $order = $this->order();
        $shipment = $this->shipment($order, [$this->shipmentItem($this->orderItem())]);

        $this->assertTrue($this->rideBooker->bookShipment($shipment));

        $this->assertSame('000000100', $sent['reference']);
        $this->assertSame('000000100', $sent['data']['metadata']['magento_order_number']);
        $this->assertSame('000000200', $sent['data']['metadata']['magento_shipment_number']);
    }

    public function testPickupOnlyShipmentOfAMixedOrderBooksNothing()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(true);
        $this->itemFulfillment->method('getFlag')->willReturn(false);
        $this->helper->expects($this->never())->method('bookDelivery');

        $order = $this->order();
        $shipment = $this->shipment($order, [$this->shipmentItem($this->orderItem())]);

        $this->assertFalse($this->rideBooker->bookShipment($shipment));
    }

    public function testBuildPickupItemStaysPublicForMerchantPlugins()
    {
        $this->assertTrue((new \ReflectionMethod(RideBooker::class, 'buildPickupItem'))->isPublic());
    }
}
