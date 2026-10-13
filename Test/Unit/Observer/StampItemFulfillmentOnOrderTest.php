<?php
namespace GoEvaCom\Integration\Test\Unit\Observer;

use GoEvaCom\Integration\Model\ItemFulfillment;
use GoEvaCom\Integration\Observer\StampItemFulfillmentOnOrder;
use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\TestCase;

/**
 * At order placement (per-item mode) every order item is stamped with its
 * resolved Eva flag, so shipment-time booking never depends on the customer's
 * session or the merchant's custom columns surviving quote-to-order copy.
 */
class StampItemFulfillmentOnOrderTest extends TestCase
{
    /** @var StampItemFulfillmentOnOrder */
    private $observer;

    /** @var \PHPUnit\Framework\MockObject\MockObject|ItemFulfillment */
    private $itemFulfillment;

    protected function setUp(): void
    {
        $this->itemFulfillment = $this->createMock(ItemFulfillment::class);
        $this->observer = new StampItemFulfillmentOnOrder($this->itemFulfillment);
    }

    private function dispatch(array $quoteItems, array $orderItems)
    {
        $quote = new DataObject(['store_id' => 1, 'all_items' => $quoteItems]);
        // Quote::getAllItems() reads the items; DataObject magic covers it.
        $order = new DataObject(['all_items' => $orderItems]);

        $this->observer->execute(new Observer([
            'event' => new Event(['order' => $order, 'quote' => $quote]),
        ]));
    }

    public function testNothingIsStampedInWholeCartMode()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(false);
        $this->itemFulfillment->expects($this->never())->method('setFlag');

        $this->dispatch([], []);
    }

    public function testEachOrderItemIsStampedWithItsQuoteItemsResolvedFlag()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(true);

        $evaQuoteItem = new DataObject(['id' => 11]);
        $pickupQuoteItem = new DataObject(['id' => 22]);
        $evaOrderItem = new DataObject(['quote_item_id' => 11]);
        $pickupOrderItem = new DataObject(['quote_item_id' => 22]);

        $this->itemFulfillment->method('participates')->willReturnCallback(
            function ($quoteItem) use ($evaQuoteItem) {
                return $quoteItem === $evaQuoteItem;
            }
        );

        $stamped = [];
        $this->itemFulfillment->method('setFlag')->willReturnCallback(
            function ($orderItem, $flag) use (&$stamped) {
                $stamped[] = [$orderItem, $flag];
            }
        );

        $this->dispatch([$evaQuoteItem, $pickupQuoteItem], [$evaOrderItem, $pickupOrderItem]);

        $this->assertSame([[$evaOrderItem, true], [$pickupOrderItem, false]], $stamped);
    }

    public function testOrderItemsWithoutAMatchingQuoteItemAreSkipped()
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(true);
        $this->itemFulfillment->expects($this->never())->method('setFlag');

        $this->dispatch([], [new DataObject(['quote_item_id' => 99])]);
    }
}
