<?php
namespace GoEvaCom\Integration\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * How the Eva shipping price shown at checkout is determined.
 *
 * - "quote" (default): live quote from the Eva API for the actual items and
 *   addresses — the price the merchant will be charged.
 * - "fixed": a price the merchant sets (e.g. flat 15 $, free delivery
 *   promotions). Eva still bills the real ride cost; the difference is the
 *   merchant's margin or subsidy. No quote API call is made at checkout.
 */
class PriceMode implements OptionSourceInterface
{
    public const MODE_QUOTE = 'quote';
    public const MODE_FIXED = 'fixed';

    public function toOptionArray()
    {
        return [
            [
                'value' => self::MODE_QUOTE,
                'label' => __('Live Eva quote'),
            ],
            [
                'value' => self::MODE_FIXED,
                'label' => __('Fixed price'),
            ],
        ];
    }
}
