<?php
namespace GoEvaCom\Integration\Test\Unit\Observer;

use GoEvaCom\Integration\Model\ItemFulfillment;
use GoEvaCom\Integration\Model\RideBooker;
use GoEvaCom\Integration\Observer\BookOnShipment;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * "Shipment" booking trigger (the default): each shipment books its own ride,
 * and a booking failure aborts the shipment so the order is never marked
 * shipped without a delivery.
 */
class BookOnShipmentTest extends TestCase
{
    /** @var BookOnShipment */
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

        $this->observer = new BookOnShipment(
            $this->rideBooker,
            $this->itemFulfillment,
            $scopeConfig,
            $this->createMock(LoggerInterface::class)
        );

        $this->config = ['carriers/evadelivery/booking_trigger' => 'shipment'];
    }

    private function dispatch($shippingMethod = 'evadelivery_evadelivery')
    {
        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getIncrementId')->willReturn('000000100');
        $order->method('getShippingMethod')->willReturn($shippingMethod);

        $shipment = $this->createMock(Shipment::class);
        $shipment->method('getOrder')->willReturn($order);
        $shipment->method('getIncrementId')->willReturn('000000200');

        $this->observer->execute(new Observer(['event' => new Event(['shipment' => $shipment])]));
    }

    public function testShipmentCreationBooksARide()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(false);
        $this->rideBooker->expects($this->once())->method('bookShipment');

        $this->dispatch();
    }

    public function testNothingHappensWhenTheOrderStatusTriggerIsConfigured()
    {
        $this->config['carriers/evadelivery/booking_trigger'] = 'order_status';
        $this->rideBooker->expects($this->never())->method('bookShipment');

        $this->dispatch();
    }

    public function testWholeCartModeIgnoresOrdersShippedAnotherWay()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(false);
        $this->rideBooker->expects($this->never())->method('bookShipment');

        $this->dispatch('flatrate_flatrate');
    }

    public function testPerItemModeBooksRegardlessOfTheOrderLevelShippingMethod()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(true);
        $this->rideBooker->expects($this->once())->method('bookShipment');

        $this->dispatch('shipping_parcel');
    }

    public function testBookingFailureAbortsTheShipment()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(false);
        $this->rideBooker->method('bookShipment')->willThrowException(new \Exception('Eva API down'));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('the order was not marked as shipped');

        $this->dispatch();
    }
}
