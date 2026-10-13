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
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * "When a shipment is created" booking trigger.
 *
 * Active only when the Booking Trigger configuration is set to "shipment"
 * (the default — see BookOnOrderStatus for the opt-in alternative). Booking is per
 * SHIPMENT: an order fulfilled in several shipments (multi-source inventory,
 * partial fulfillment) books one ride per shipment, each carrying only that
 * shipment's items, referenced by the shipment increment id.
 *
 * In per-item fulfillment mode (mixed orders) the order's
 * native shipping method belongs to only one of the fulfillment groups, so it
 * is not consulted: a shipment books a ride when it contains at least one
 * Eva item, and a shipment with none — the in-store pickup or parcel
 * expedition — books nothing, silently.
 */
class BookOnShipment implements ObserverInterface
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
        $shipment = $observer->getEvent()->getShipment();
        $order = $shipment->getOrder();
        $storeId = (int)$order->getStoreId();

        $trigger = (string)$this->scopeConfig->getValue(
            BookingTrigger::XML_PATH_TRIGGER,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        if ($trigger !== BookingTrigger::TRIGGER_SHIPMENT) {
            // "Order status" trigger: the ride was (or will be) booked at the
            // order level when the order reaches the configured status.
            return;
        }

        // In whole-cart mode the order's shipping method decides. In per-item
        // mode it cannot (a mixed order's single native method belongs to one
        // of the OTHER fulfillment groups, e.g. a parcel group):
        // the per-item flags decide instead (inside RideBooker).
        if (!$this->itemFulfillment->isPerItemMode($storeId)
            && strpos((string)$order->getShippingMethod(), EvaDelivery::CARRIER_CODE) !== 0) {
            return;
        }

        try {
            $this->rideBooker->bookShipment($shipment);
        } catch (\Exception $e) {
            $this->logger->error(sprintf(
                'Failed to book Eva delivery for shipment %s (order %s): %s',
                $shipment->getIncrementId(),
                $order->getIncrementId(),
                $e->getMessage()
            ));

            // Abort the shipment so the order is not marked shipped without a booked delivery.
            throw new LocalizedException(
                __('Failed to book the Eva delivery, the order was not marked as shipped. Please try again.')
            );
        }
    }
}
