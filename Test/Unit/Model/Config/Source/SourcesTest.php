<?php
namespace GoEvaCom\Integration\Test\Unit\Model\Config\Source;

use GoEvaCom\Integration\Model\Config\Source\BookingTrigger;
use GoEvaCom\Integration\Model\Config\Source\FulfillmentMode;
use GoEvaCom\Integration\Model\Config\Source\OptionalOrderStatus;
use GoEvaCom\Integration\Model\Config\Source\OriginMode;
use GoEvaCom\Integration\Model\Config\Source\PriceMode;
use GoEvaCom\Integration\Model\Config\Source\ReferenceMode;
use Magento\Sales\Model\Order\Config as OrderConfig;
use PHPUnit\Framework\TestCase;

/**
 * The admin option sources: stable values (they are stored in config) and the
 * explicit "No status change" default of the optional status fields.
 */
class SourcesTest extends TestCase
{
    private static function values(array $options)
    {
        return array_column($options, 'value');
    }

    public function testBookingTriggerOffersShipmentAndOrderStatus()
    {
        $this->assertSame(
            ['shipment', 'order_status'],
            self::values((new BookingTrigger())->toOptionArray())
        );
    }

    public function testFulfillmentModeOffersWholeCartAndPerItem()
    {
        $this->assertSame(
            ['cart', 'per_item'],
            self::values((new FulfillmentMode())->toOptionArray())
        );
    }

    public function testPriceModeOffersLiveQuoteAndFixed()
    {
        $this->assertSame(
            ['quote', 'fixed'],
            self::values((new PriceMode())->toOptionArray())
        );
    }

    public function testReferenceModeOffersShipmentAndOrderNumber()
    {
        $this->assertSame(
            ['shipment', 'order'],
            self::values((new ReferenceMode())->toOptionArray())
        );
    }

    public function testOriginModeOffersStoreViewAndBranchCookie()
    {
        $this->assertSame(
            ['store_view', 'branch_cookie'],
            self::values((new OriginMode())->toOptionArray())
        );
    }

    public function testOptionalOrderStatusMakesNoStatusChangeTheExplicitFirstChoice()
    {
        $orderConfig = $this->createMock(OrderConfig::class);
        $orderConfig->method('getStateStatuses')->willReturn([
            'processing' => 'Processing',
            'out_for_delivery' => 'Out for Delivery',
        ]);

        $options = (new OptionalOrderStatus($orderConfig))->toOptionArray();

        // The empty first option is relabeled: these fields are optional and
        // "don't touch the status" is the default, not a missing selection.
        $this->assertSame('', $options[0]['value']);
        $this->assertSame('No status change (default)', (string)$options[0]['label']);
        // The merchant's existing statuses follow, untouched.
        $this->assertSame('processing', $options[1]['value']);
    }
}
