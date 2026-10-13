<?php
namespace GoEvaCom\Integration\Observer;

use GoEvaCom\Integration\Model\ItemFulfillment;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * In per-item fulfillment mode, stamp each order item with its resolved Eva
 * flag at order placement (sales_model_service_quote_submit_before), so
 * shipment-time booking never depends on the customer's session: a shipment
 * books a ride only for its flagged items, and a shipment with none (the
 * in-store pickup / parcel expedition) books nothing.
 *
 * The resolved flag is the customer's explicit cart choice when one exists,
 * otherwise the product's Eva-deliverable eligibility (the same default the
 * carrier used to quote).
 */
class StampItemFulfillmentOnOrder implements ObserverInterface
{
    protected $itemFulfillment;

    public function __construct(ItemFulfillment $itemFulfillment)
    {
        $this->itemFulfillment = $itemFulfillment;
    }

    public function execute(Observer $observer)
    {
        $order = $observer->getEvent()->getOrder();
        $quote = $observer->getEvent()->getQuote();

        if (!$this->itemFulfillment->isPerItemMode((int)$quote->getStoreId())) {
            return;
        }

        $storeId = (int)$quote->getStoreId();

        $quoteItems = [];
        foreach ($quote->getAllItems() as $quoteItem) {
            $quoteItems[(int)$quoteItem->getId()] = $quoteItem;
        }

        foreach ($order->getAllItems() as $orderItem) {
            $quoteItem = $quoteItems[(int)$orderItem->getQuoteItemId()] ?? null;
            if (!$quoteItem || $quoteItem->getParentItem()) {
                continue;
            }

            $this->itemFulfillment->setFlag(
                $orderItem,
                $this->itemFulfillment->participates($quoteItem, $storeId)
            );
        }
    }
}
