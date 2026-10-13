<?php
namespace GoEvaCom\Integration\Model\Config\Source;

use GoEvaCom\Integration\Model\ItemFulfillment;
use Magento\Framework\Data\OptionSourceInterface;

class FulfillmentMode implements OptionSourceInterface
{
    public function toOptionArray()
    {
        return [
            [
                'value' => ItemFulfillment::MODE_CART,
                'label' => __('Whole cart (every item must be Eva-deliverable)'),
            ],
            [
                'value' => ItemFulfillment::MODE_PER_ITEM,
                'label' => __('Per item (mixed fulfillment: pickup, parcel and Eva in one order)'),
            ],
        ];
    }
}
