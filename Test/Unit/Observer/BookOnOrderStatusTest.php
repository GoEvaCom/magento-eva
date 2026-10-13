<?php
namespace GoEvaCom\Integration\Test\Unit\Observer;

use GoEvaCom\Integration\Model\ItemFulfillment;
use GoEvaCom\Integration\Model\RideBooker;
use GoEvaCom\Integration\Observer\BookOnOrderStatus;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * "Order status" booking trigger: books exactly once, on the TRANSITION of
 * the order into the configured status, and aborts the save when booking
 * fails so the order never sits in the trigger status without a delivery.
 */
class BookOnOrderStatusTest extends TestCase
{
    /** @var BookOnOrderStatus */
    private $observer;

    /** @var \PHPUnit\Framework\MockObject\MockObject|RideBooker */
    private $rideBooker;

    /** @var \PHPUnit\Framework\MockObject\MockObject|ItemFulfillment */
    private $itemFulfillment;

    /** @var array Config values returned by the scopeConfig mock. */
    private $config = [];

    protected function setUp(): void
    {
        $this->rideBooker = $this->createMock(RideBooker::class);
        $this->itemFulfillment = $this->createMock(ItemFulfillment::class);

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            function ($path) {
                return $this->config[$path] ?? null;
            }
        );

        $this->observer = new BookOnOrderStatus(
            $this->rideBooker,
            $this->itemFulfillment,
            $scopeConfig,
            $this->createMock(LoggerInterface::class)
        );

        $this->config = [
            'carriers/evadelivery/booking_trigger' => 'order_status',
            'carriers/evadelivery/booking_trigger_status' => 'ready_for_pickup',
        ];
    }

    /**
     * An order being saved INTO the trigger status (the booking case).
     */
    private function orderEnteringTriggerStatus(array $overrides = [])
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(42);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getIncrementId')->willReturn('000000100');
        $order->method('getStatus')->willReturn($overrides['status'] ?? 'ready_for_pickup');
        $order->method('getOrigData')->willReturn($overrides['previous_status'] ?? 'pending');
        $order->method('getState')->willReturn($overrides['state'] ?? Order::STATE_NEW);
        $order->method('getShippingMethod')->willReturn($overrides['shipping_method'] ?? 'evadelivery_evadelivery');
        $order->method('getData')->willReturnMap([
            ['eva_ride_id', null, $overrides['eva_ride_id'] ?? null],
        ]);

        return $order;
    }

    private function dispatch($order)
    {
        $this->observer->execute(new Observer(['event' => new Event(['order' => $order])]));
    }

    public function testOrderEnteringTheTriggerStatusBooksTheRide()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(false);
        $this->rideBooker->expects($this->once())->method('bookOrder');

        $this->dispatch($this->orderEnteringTriggerStatus());
    }

    public function testNothingHappensWhenTheShipmentTriggerIsConfigured()
    {
        $this->config['carriers/evadelivery/booking_trigger'] = 'shipment';
        $this->rideBooker->expects($this->never())->method('bookOrder');

        $this->dispatch($this->orderEnteringTriggerStatus());
    }

    public function testASaveInAnotherStatusBooksNothing()
    {
        $this->rideBooker->expects($this->never())->method('bookOrder');

        $this->dispatch($this->orderEnteringTriggerStatus(['status' => 'processing']));
    }

    public function testASaveAlreadyInTheTriggerStatusBooksNothing()
    {
        // Booking happens on the TRANSITION only: adding a comment to an
        // order sitting in the trigger status must not re-book.
        $this->rideBooker->expects($this->never())->method('bookOrder');

        $this->dispatch($this->orderEnteringTriggerStatus(['previous_status' => 'ready_for_pickup']));
    }

    public function testAnOrderAlreadyCarryingARideBooksNothing()
    {
        $this->rideBooker->expects($this->never())->method('bookOrder');

        $this->dispatch($this->orderEnteringTriggerStatus(['eva_ride_id' => 'ride-abc']));
    }

    public function testCancelledOrdersNeverBook()
    {
        $this->rideBooker->expects($this->never())->method('bookOrder');

        $this->dispatch($this->orderEnteringTriggerStatus(['state' => Order::STATE_CANCELED]));
    }

    public function testWholeCartModeIgnoresOrdersShippedAnotherWay()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(false);
        $this->rideBooker->expects($this->never())->method('bookOrder');

        $this->dispatch($this->orderEnteringTriggerStatus(['shipping_method' => 'flatrate_flatrate']));
    }

    public function testPerItemModeBooksRegardlessOfTheOrderLevelShippingMethod()
    {
        // In a mixed order the single native method belongs to another
        // fulfillment group; the per-item flags decide inside RideBooker.
        $this->itemFulfillment->method('isPerItemMode')->willReturn(true);
        $this->rideBooker->expects($this->once())->method('bookOrder');

        $this->dispatch($this->orderEnteringTriggerStatus(['shipping_method' => 'shipping_parcel']));
    }

    public function testBookingFailureAbortsTheStatusChange()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(false);
        $this->rideBooker->method('bookOrder')->willThrowException(new \Exception('Eva API down'));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('the order status was not changed');

        $this->dispatch($this->orderEnteringTriggerStatus());
    }
}
