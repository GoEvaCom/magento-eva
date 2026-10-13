<?php
namespace GoEvaCom\Integration\Model\Config\Source;

use GoEvaCom\Integration\Model\OriginResolver\BranchCookieOriginResolver;
use Magento\Framework\Data\OptionSourceInterface;

class OriginMode implements OptionSourceInterface
{
    public const MODE_STORE_VIEW = 'store_view';

    public function toOptionArray()
    {
        return [
            [
                'value' => self::MODE_STORE_VIEW,
                'label' => __('Per store view (shipping origin configuration)'),
            ],
            [
                'value' => BranchCookieOriginResolver::MODE,
                'label' => __('Store-locator cookie (single website, multiple branches)'),
            ],
        ];
    }
}
