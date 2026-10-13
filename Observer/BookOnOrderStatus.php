<?php
namespace GoEvaCom\Integration\Observer;

use GoEvaCom\Integration\Model\Carrier\EvaDelivery;
use GoEvaCom\Integration\Model\Config\Source\BookingTrigger;
use GoEvaCom\Integration\Model\ItemFulfillment;
use GoEvaCom\Integration\Model\RideBooker;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * "When the order reaches a status" booking trigger (the default).
 *
 * Books the Eva delivery the moment the order is saved in the configured
 * Booking Trigger Status (default "Ready for Pickup at Store") — whether the
 * status was set by an admin (order comment), the POS synchronization, or
 * any other integration saving the order. Booking is per ORDER: one ride
 * carrying the order's Eva items, referenced by the order increment id.
 *
 * The order's eva_ride_id guards against double booking: subsequent saves in
 * the trigger status (including this module's own persistence save) are
 * no-ops. If Eva later cancels the ride (webhook event 4) the guard is
 * cleared, so moving the order back into the trigger status re-books.
 */
class BookOnOrderStatus implements ObserverInterface
{
    protected $rideBooker;
    protected $itemFulfillment;
    protected $scopeConfig;
    protected $logger;

    public function __construct(
        RideBooker $rideBooker,
        ItemFulfillment $itemFulfillment,
        ScopeConfigInterface $scopeConfig,
        LoggerInterface $logger
    ) {
        $this->rideBooker = $rideBooker;
        $this->itemFulfillment = $itemFulfillment;
        $this->scopeConfig = $scopeConfig;
        $this->logger = $logger;
    }

    public function execute(Observer $observer)
    {
        /** @var Order $order */
        $order = $observer->getEvent()->getOrder();
        if (!$order || !$order->getId()) {
            return;
        }

        $storeId = (int)$order->getStoreId();

        $trigger = (string)$this->scopeConfig->getValue(
            BookingTrigger::XML_PATH_TRIGGER,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        if ($trigger !== BookingTrigger::TRIGGER_ORDER_STATUS) {
            return;
        }

        $targetStatus = (string)$this->scopeConfig->getValue(
            BookingTrigger::XML_PATH_TRIGGER_STATUS,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        if ($targetStatus === '' || $order->getStatus() !== $targetStatus) {
            return;
        }

        // Book on the TRANSITION into the trigger status only. Later saves of
        // an order sitting in that status (adding a comment, the webhook
        // clearing a cancelled ride's references) must not book: re-booking
        // after an Eva-side cancellation is done by moving the order out of
        // the status and back in.
        if ($order->getOrigData('status') === $order->getStatus()) {
            return;
        }

        // Already booked (also stops the re-entrant save_after from our own
        // persistence save inside RideBooker). Re-booking is only possible
        // after Eva's cancellation webhook (event 4) cleared this reference.
        if ($order->getData('eva_ride_id')) {
            return;
        }

        if (in_array($order->getState(), [
            Order::STATE_CANCELED,
            Order::STATE_CLOSED,
            Order::STATE_HOLDED,
        ], true)) {
            return;
        }

        // In whole-cart mode the order's shipping method decides. In per-item
        // mode the per-item flags decide instead (inside RideBooker).
        if (!$this->itemFulfillment->isPerItemMode($storeId)
            && strpos((string)$order->getShippingMethod(), EvaDelivery::CARRIER_CODE) !== 0) {
            return;
        }

        try {
            $this->rideBooker->bookOrder($order);
        } catch (\Exception $e) {
            $this->logger->error(sprintf(
                'Failed to book Eva delivery for order %s on status "%s": %s',
                $order->getIncrementId(),
                $targetStatus,
                $e->getMessage()
            ));

            // Abort the save so the order does not sit in the trigger status
            // without a booked delivery.
            throw new LocalizedException(
                __('Failed to book the Eva delivery, the order status was not changed. Please try again.')
            );
        }
    }
}
