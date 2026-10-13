<?php
namespace GoEvaCom\Integration\Observer;

use GoEvaCom\Integration\Helper\IntegrationManager;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

/**
 * Cancels the booked Eva ride(s) when the order is cancelled in Magento
 * (admin Cancel button, REST, or any integration calling Order::cancel()).
 *
 * All rides attached to the order are cancelled: the order-level ride
 * ("order status" trigger) and/or the per-shipment rides ("shipment"
 * trigger). A ride Eva can no longer cancel (already picked up, already
 * cancelled) is reported in the order history without blocking the
 * cancellation.
 *
 * No loop with the Eva-side cancellation: when the cancellation originates
 * from Eva (webhook event 4), the webhook clears the eva_ride_id references
 * before cancelling the order, so this observer finds nothing to cancel.
 */
class CancelRideOnOrderCancel implements ObserverInterface
{
    protected $helper;
    protected $logger;

    public function __construct(
        IntegrationManager $helper,
        LoggerInterface $logger
    ) {
        $this->helper = $helper;
        $this->logger = $logger;
    }

    public function execute(Observer $observer)
    {
        /** @var \Magento\Sales\Model\Order $order */
        $order = $observer->getEvent()->getOrder();
        if (!$order || !$order->getId()) {
            return;
        }

        // ride id => where it was booked. The order-level ride mirrors the
        // latest shipment ride, so keying by ride id deduplicates.
        $rides = [];
        foreach ($order->getShipmentsCollection() as $shipment) {
            if ($rideId = $shipment->getData('eva_ride_id')) {
                $rides[$rideId] = 'shipment ' . $shipment->getIncrementId();
            }
        }
        if ($rideId = $order->getData('eva_ride_id')) {
            if (!isset($rides[$rideId])) {
                $rides[$rideId] = 'order ' . $order->getIncrementId();
            }
        }

        if (empty($rides)) {
            return;
        }

        foreach ($rides as $rideId => $bookedFor) {
            try {
                // The marker lets the webhook recognize the echo of this
                // cancellation (Eva sends the reason back in event 4).
                $this->helper->cancelDelivery(
                    $rideId,
                    'Order ' . $order->getIncrementId() . ' ' . IntegrationManager::MAGENTO_CANCEL_MARKER
                );
                $order->addCommentToStatusHistory(sprintf(
                    'Eva Delivery - ride %s (%s) cancelled with Eva',
                    $rideId,
                    $bookedFor
                ));
                $this->logger->info(sprintf(
                    'Eva Delivery: cancelled ride %s (%s) after order %s was cancelled',
                    $rideId,
                    $bookedFor,
                    $order->getIncrementId()
                ));
            } catch (\Exception $e) {
                // Do not block the Magento cancellation: report it so the
                // store contacts Eva dispatch (e.g. driver already en route).
                $order->addCommentToStatusHistory(sprintf(
                    'Eva Delivery - could not cancel ride %s (%s) with Eva: %s — contact Eva dispatch.',
                    $rideId,
                    $bookedFor,
                    $e->getMessage()
                ));
                $this->logger->error(sprintf(
                    'Eva Delivery: failed to cancel ride %s (%s) for cancelled order %s: %s',
                    $rideId,
                    $bookedFor,
                    $order->getIncrementId(),
                    $e->getMessage()
                ));
            }
        }
        // No save here: order_cancel_after fires inside Order::cancel(),
        // whose caller saves the order (persisting the comments above).
    }
}
