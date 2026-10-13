<?php
namespace GoEvaCom\Integration\Test\Unit\Model;

use GoEvaCom\Integration\Helper\AttributeManager;
use GoEvaCom\Integration\Model\ItemFulfillment;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use PHPUnit\Framework\TestCase;

/**
 * ItemFulfillment decides, item by item, whether an item is delivered by Eva:
 * the product must be flagged Eva-deliverable, and in per-item mode the
 * customer's explicit cart choice (merchant's method field or the
 * additional_data flag) is honored.
 */
class ItemFulfillmentTest extends TestCase
{
    /** @var ItemFulfillment */
    private $itemFulfillment;

    /** @var \PHPUnit\Framework\MockObject\MockObject|ScopeConfigInterface */
    private $scopeConfig;

    protected function setUp(): void
    {
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->itemFulfillment = new ItemFulfillment($this->scopeConfig, new AttributeManager());
    }

    /**
     * Configure the three per-item settings used by every scenario.
     */
    private function configure($mode, $field = 'shipping_method', $evaValues = 'ShipByEva')
    {
        $this->scopeConfig->method('getValue')->willReturnMap([
            [ItemFulfillment::XML_PATH_MODE, 'store', null, $mode],
            [ItemFulfillment::XML_PATH_ITEM_FIELD, 'store', null, $field],
            [ItemFulfillment::XML_PATH_EVA_VALUES, 'store', null, $evaValues],
        ]);
    }

    private function item(array $data = [])
    {
        return new DataObject($data);
    }

    private function eligibleItem(array $data = [])
    {
        return $this->item($data + ['product' => new DataObject(['is_eva_deliverable' => 1])]);
    }

    public function testCartIsTheDefaultModeAndPerItemIsOptIn()
    {
        $this->configure(ItemFulfillment::MODE_CART);
        $this->assertFalse($this->itemFulfillment->isPerItemMode());
    }

    public function testPerItemModeIsDetected()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM);
        $this->assertTrue($this->itemFulfillment->isPerItemMode());
    }

    // ---- getFlag(): reading the customer's explicit choice --------------

    public function testMerchantMethodFieldMatchingAnEvaValueMeansEva()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM);
        $item = $this->item(['shipping_method' => 'ShipByEva']);

        $this->assertTrue($this->itemFulfillment->getFlag($item));
    }

    public function testEvaValueMatchingIsCaseInsensitive()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM);
        $item = $this->item(['shipping_method' => 'SHIPBYEVA']);

        $this->assertTrue($this->itemFulfillment->getFlag($item));
    }

    public function testMerchantMethodFieldWithAnotherMethodMeansNotEva()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM);
        $item = $this->item(['shipping_method' => 'PickupInStore']);

        $this->assertFalse($this->itemFulfillment->getFlag($item));
    }

    public function testEmptyMethodFieldFallsBackToAdditionalDataFlag()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM);
        $item = $this->item(['additional_data' => '{"eva_delivery":true}']);

        $this->assertTrue($this->itemFulfillment->getFlag($item));
    }

    public function testNoChoiceAnywhereReturnsNull()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM);

        $this->assertNull($this->itemFulfillment->getFlag($this->item()));
    }

    public function testForeignNonJsonAdditionalDataIsIgnored()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM);
        $item = $this->item(['additional_data' => 'some|other|module|data']);

        $this->assertNull($this->itemFulfillment->getFlag($item));
    }

    public function testRateRequestAddressItemsAreUnwrappedToTheRealQuoteItem()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM);

        // Rate collection passes quote ADDRESS items; the real quote item
        // (carrying the merchant's column) is reached through getQuoteItem().
        // The unwrap checks method_exists, so the proxy needs a real method.
        $quoteItem = $this->item(['shipping_method' => 'ShipByEva']);
        $addressItem = new class(['quote_item' => $quoteItem]) extends DataObject {
            public function getQuoteItem()
            {
                return $this->getData('quote_item');
            }
        };

        $this->assertTrue($this->itemFulfillment->getFlag($addressItem));
    }

    // ---- setFlag(): stamping the choice on order items -------------------

    public function testSetFlagWritesTheJsonFlag()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM);
        $item = $this->item();

        $this->itemFulfillment->setFlag($item, true);

        $this->assertSame('{"eva_delivery":true}', $item->getAdditionalData());
    }

    public function testSetFlagPreservesOtherJsonContent()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM);
        $item = $this->item(['additional_data' => '{"other_module":"keep me"}']);

        $this->itemFulfillment->setFlag($item, false);

        $this->assertSame(
            ['other_module' => 'keep me', 'eva_delivery' => false],
            json_decode($item->getAdditionalData(), true)
        );
    }

    public function testSetFlagNeverDestroysForeignNonJsonContent()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM);
        $item = $this->item(['additional_data' => 'some|other|module|data']);

        $this->itemFulfillment->setFlag($item, true);

        $this->assertSame('some|other|module|data', $item->getAdditionalData());
    }

    // ---- isEligible() / participates(): the final decision ---------------

    public function testProductFlaggedDeliverableIsEligible()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM);

        $this->assertTrue($this->itemFulfillment->isEligible($this->eligibleItem()));
    }

    public function testProductNotFlaggedIsNotEligible()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM);
        $item = $this->item(['product' => new DataObject(['is_eva_deliverable' => 0])]);

        $this->assertFalse($this->itemFulfillment->isEligible($item));
    }

    public function testEligibleItemWithNoExplicitChoiceParticipatesByDefault()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM);

        $this->assertTrue($this->itemFulfillment->participates($this->eligibleItem()));
    }

    public function testEligibleItemExplicitlySentByAnotherMethodDoesNotParticipate()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM);
        $item = $this->eligibleItem(['shipping_method' => 'ShipByParcel']);

        $this->assertFalse($this->itemFulfillment->participates($item));
    }

    public function testEligibilityAlwaysGatesEvenWhenTheItemIsFlaggedForEva()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM);
        $item = $this->item([
            'product' => new DataObject(['is_eva_deliverable' => 0]),
            'shipping_method' => 'ShipByEva',
        ]);

        $this->assertFalse($this->itemFulfillment->participates($item));
    }

    public function testTheCarrierCodeIsAlwaysAcceptedAsAnEvaValue()
    {
        // Even if the merchant lists only their own symbolic values.
        $this->configure(ItemFulfillment::MODE_PER_ITEM, 'shipping_method', 'ShipByEva');
        $item = $this->item(['shipping_method' => 'evadelivery']);

        $this->assertTrue($this->itemFulfillment->getFlag($item));
    }

    public function testSeveralEvaValuesMayBeListedCommaSeparated()
    {
        $this->configure(ItemFulfillment::MODE_PER_ITEM, 'shipping_method', 'ShipByEva, ExpressEva');
        $item = $this->item(['shipping_method' => 'ExpressEva']);

        $this->assertTrue($this->itemFulfillment->getFlag($item));
    }
}
