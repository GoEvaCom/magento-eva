<?php
namespace GoEvaCom\Integration\Model\Config\Source;

use Magento\Sales\Model\Config\Source\Order\Status;

/**
 * The merchant's existing order statuses, with an explicit "don't touch the
 * status" first choice (the default) instead of the core "-- Please Select --"
 * — these fields are optional and most merchants should leave them off.
 */
class OptionalOrderStatus extends Status
{
    public function toOptionArray()
    {
        $options = parent::toOptionArray();
        $options[0]['label'] = __('No status change (default)');

        return $options;
    }
}
