<?php
namespace GoEvaCom\Integration\Test\Unit\Observer;

use GoEvaCom\Integration\Helper\IntegrationManager;
use GoEvaCom\Integration\Observer\CancelRideOnOrderCancel;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Cancelling the order in Magento cancels every booked Eva ride — each once,
 * even though the order mirrors the latest shipment ride — and an
 * uncancellable ride is reported without ever blocking the Magento
 * cancellation.
 */
class CancelRideOnOrderCancelTest extends TestCase
{
    /** @var CancelRideOnOrderCancel */
    private $observer;

    /** @var \PHPUnit\Framework\MockObject\MockObject|IntegrationManager */
    private $helper;

    /** @var string[] Comments added to the order history. */
    private $comments = [];

    protected function setUp(): void
    {
        $this->helper = $this->createMock(IntegrationManager::class);
        $this->observer = new CancelRideOnOrderCancel($this->helper, $this->createMock(LoggerInterface::class));
    }

    /**
     * @param string|null $orderRideId Ride mirrored on the order.
     * @param string[] $shipmentRideIds One entry per shipment carrying a ride.
     */
    private function cancelledOrder($orderRideId, array $shipmentRideIds = [])
    {
        $shipments = [];
        foreach ($shipmentRideIds as $i => $rideId) {
            $shipment = $this->createMock(Shipment::class);
            $shipment->method('getIncrementId')->willReturn('00000020' . $i);
            $shipment->method('getData')->willReturnMap([['eva_ride_id', null, $rideId]]);
            $shipments[] = $shipment;
        }

        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(42);
        $order->method('getIncrementId')->willReturn('000000100');
        $order->method('getShipmentsCollection')->willReturn($shipments);
        $order->method('getData')->willReturnMap([['eva_ride_id', null, $orderRideId]]);
        $order->method('addCommentToStatusHistory')->willReturnCallback(
            function ($comment) {
                $this->comments[] = (string)$comment;
                return $this->createMock(\Magento\Sales\Api\Data\OrderStatusHistoryInterface::class);
            }
        );

        return $order;
    }

    private function dispatch($order)
    {
        $this->observer->execute(new Observer(['event' => new Event(['order' => $order])]));
    }

    public function testOrderWithoutAnyRideCancelsNothing()
    {
        $this->helper->expects($this->never())->method('cancelDelivery');

        $this->dispatch($this->cancelledOrder(null));
    }

    public function testTheOrderLevelRideIsCancelledWithTheMagentoMarker()
    {
        // The marker lets the webhook recognize Eva's echo of this
        // cancellation and not treat it as an Eva-side one.
        $this->helper->expects($this->once())->method('cancelDelivery')
            ->with('ride-abc', 'Order 000000100 ' . IntegrationManager::MAGENTO_CANCEL_MARKER);

        $this->dispatch($this->cancelledOrder('ride-abc'));
    }

    public function testTheMirroredRideIsCancelledOnlyOnce()
    {
        // The order mirrors the latest shipment ride: one Eva cancellation.
        $this->helper->expects($this->once())->method('cancelDelivery');

        $this->dispatch($this->cancelledOrder('ride-abc', ['ride-abc']));
    }

    public function testEveryShipmentRideOfAMultiExpeditionOrderIsCancelled()
    {
        $cancelled = [];
        $this->helper->method('cancelDelivery')->willReturnCallback(
            function ($rideId) use (&$cancelled) {
                $cancelled[] = $rideId;
                return [];
            }
        );

        $this->dispatch($this->cancelledOrder('ride-2', ['ride-1', 'ride-2']));

        $this->assertSame(['ride-1', 'ride-2'], $cancelled);
    }

    public function testARideEvaCannotCancelIsReportedWithoutBlockingTheOrderCancellation()
    {
        $this->helper->method('cancelDelivery')
            ->willThrowException(new \Exception('ride already picked up'));

        // No exception must escape the observer.
        $this->dispatch($this->cancelledOrder('ride-abc'));

        $this->assertStringContainsString('could not cancel ride ride-abc', $this->comments[0]);
        $this->assertStringContainsString('contact Eva dispatch', $this->comments[0]);
    }
}
