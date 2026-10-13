<?php
namespace GoEvaCom\Integration\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * When the Eva delivery is booked.
 *
 * - "shipment" (default — the historical behavior): the ride is booked when a
 *   shipment is created. Booking is per SHIPMENT: each shipment containing
 *   Eva items books its own ride, referenced by the shipment number
 *   (multi-source/partial fulfillment).
 *
 * - "order_status" (opt-in): the ride is booked the moment the order reaches
 *   a status the merchant selects among their existing ones (e.g. a "ready
 *   for pickup" status set by their POS). Booking is per
 *   ORDER: one ride carrying the order's Eva items, referenced by the order
 *   number.
 */
class BookingTrigger implements OptionSourceInterface
{
    public const XML_PATH_TRIGGER = 'carriers/evadelivery/booking_trigger';
    public const XML_PATH_TRIGGER_STATUS = 'carriers/evadelivery/booking_trigger_status';

    public const TRIGGER_ORDER_STATUS = 'order_status';
    public const TRIGGER_SHIPMENT = 'shipment';

    public function toOptionArray()
    {
        return [
            [
                'value' => self::TRIGGER_SHIPMENT,
                'label' => __('When a shipment is created'),
            ],
            [
                'value' => self::TRIGGER_ORDER_STATUS,
                'label' => __('When the order reaches a status'),
            ],
        ];
    }
}
