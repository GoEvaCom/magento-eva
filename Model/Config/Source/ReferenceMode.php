<?php
namespace GoEvaCom\Integration\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * Which number is sent to Eva as the ride's order_number — the reference used
 * in Eva's customer communications (SMS/email tracking) and for in-store
 * package identification.
 *
 * - "shipment" (default): the shipment (expedition) increment id. Each
 *   expedition of a multi-shipment order carries its own unambiguous
 *   reference — what the warehouse printed on that package.
 * - "order": the Magento order increment id. Simpler for merchants whose
 *   staff and customers only ever see the order number — but expeditions of
 *   the same order then share one reference.
 *
 * Rides booked by the "order status" trigger have no shipment yet, so they
 * always carry the order number whatever this setting says. Both numbers
 * always travel in the ride metadata when known (magento_order_number,
 * magento_shipment_number), regardless of this choice.
 */
class ReferenceMode implements OptionSourceInterface
{
    public const XML_PATH_REFERENCE_MODE = 'carriers/evadelivery/reference_mode';

    public const MODE_SHIPMENT = 'shipment';
    public const MODE_ORDER = 'order';

    public function toOptionArray()
    {
        return [
            [
                'value' => self::MODE_SHIPMENT,
                'label' => __('Shipment (expedition) number — one reference per expedition'),
            ],
            [
                'value' => self::MODE_ORDER,
                'label' => __('Magento order number — shared by all expeditions of the order'),
            ],
        ];
    }
}
