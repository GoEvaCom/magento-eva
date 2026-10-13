<?php
namespace GoEvaCom\Integration\Model;

use GoEvaCom\Integration\Helper\AttributeManager;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Per-item fulfillment support (mixed-fulfillment carts, as found on
 * storefronts where each cart line carries its own delivery method).
 *
 * In "per_item" mode a single order can mix fulfillment methods: some items
 * picked up in store (ispu), some parcel/truck, others delivered by Eva — each
 * fulfillment group becomes its own shipment (expedition number) and only the
 * Eva group books a ride. On such storefronts the quote's single native
 * shipping method belongs to ONE of the groups, so nothing may be inferred
 * from the order-level shipping method.
 *
 * Integration contract (plug-and-play with such architectures):
 *
 * 1. Item method field (primary). These storefronts typically store each
 *    item's chosen method in a custom quote_item/order_item column (e.g.
 *    `shipping_method`) holding a symbolic value ("PickupInStore",
 *    "ShipByParcel", "ShipByTruck", posted by the cart's per-item radios
 *    through the native checkout/cart/updatePost
 *    as cart[<item_id>][shipping][method]). The merchant configures the field
 *    name ("Per-Item Method Field") and which of its values mean Eva
 *    ("Per-Item Eva Values", e.g. "ShipByEva") — no code against this module.
 *
 * 2. additional_data flag (fallback). For storefronts without such a column,
 *    a JSON flag on the item's native additional_data column:
 *    {"eva_delivery": true|false}. This is also what this module stamps on
 *    order items at placement, so booking never depends on the merchant's
 *    custom columns surviving quote-to-order conversion.
 *
 * Quoting: with no explicit per-item choice, Eva quotes the Eva-deliverable
 * subset (the default pre-selection); once choices exist, exactly the chosen
 * items. At shipment creation only shipments containing Eva items book a
 * ride — a pickup/parcel expedition books nothing.
 */
class ItemFulfillment
{
    public const XML_PATH_MODE = 'carriers/evadelivery/fulfillment_mode';
    public const XML_PATH_ITEM_FIELD = 'carriers/evadelivery/per_item_field';
    public const XML_PATH_EVA_VALUES = 'carriers/evadelivery/per_item_eva_values';

    public const MODE_CART = 'cart';
    public const MODE_PER_ITEM = 'per_item';

    public const FLAG_KEY = 'eva_delivery';

    protected $scopeConfig;
    protected $attributeManager;

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        AttributeManager $attributeManager
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->attributeManager = $attributeManager;
    }

    /**
     * @param int|null $storeId
     * @return bool
     */
    public function isPerItemMode($storeId = null)
    {
        $mode = (string)$this->scopeConfig->getValue(
            self::XML_PATH_MODE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $mode === self::MODE_PER_ITEM;
    }

    /**
     * The customer's explicit Eva choice for a quote/order item, or null when
     * no choice was made. Accepts quote items, quote address items (rate
     * requests) and order items.
     *
     * Reads the merchant's per-item method field first (e.g.
     * quote_item.shipping_method with symbolic values), then the
     * additional_data JSON flag.
     *
     * @param \Magento\Framework\DataObject $item
     * @param int|null $storeId
     * @return bool|null
     */
    public function getFlag($item, $storeId = null)
    {
        $source = $this->unwrap($item);

        $field = trim((string)$this->scopeConfig->getValue(
            self::XML_PATH_ITEM_FIELD,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
        if ($field !== '') {
            $value = trim((string)$source->getData($field));
            if ($value !== '') {
                return in_array(strtolower($value), $this->getEvaValues($storeId), true);
            }
        }

        $raw = $source->getAdditionalData();
        if (!$raw) {
            return null;
        }

        $data = json_decode((string)$raw, true);
        if (!is_array($data) || !array_key_exists(self::FLAG_KEY, $data)) {
            return null;
        }

        return (bool)$data[self::FLAG_KEY];
    }

    /**
     * Rate requests may carry quote ADDRESS items proxying the real quote item;
     * custom columns and additional_data live on the latter.
     *
     * @param \Magento\Framework\DataObject $item
     * @return \Magento\Framework\DataObject
     */
    private function unwrap($item)
    {
        if ($item->getAdditionalData() === null
            && method_exists($item, 'getQuoteItem')
            && $item->getQuoteItem()
        ) {
            return $item->getQuoteItem();
        }

        return $item;
    }

    /**
     * The configured per-item field values meaning "deliver this item with
     * Eva", lowercased (e.g. ["shipbyeva"]). The carrier code is always
     * accepted.
     *
     * @param int|null $storeId
     * @return string[]
     */
    private function getEvaValues($storeId = null)
    {
        $raw = (string)$this->scopeConfig->getValue(
            self::XML_PATH_EVA_VALUES,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        $values = preg_split('/[\s,;]+/', strtolower($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $values[] = 'evadelivery';

        return array_unique($values);
    }

    /**
     * Store the explicit Eva choice on an item, preserving any other
     * additional_data content.
     *
     * additional_data is a shared native column: if another extension stored
     * non-JSON content there, it is left untouched (no flag is stamped rather
     * than destroying foreign data) — booking then relies on the merchant's
     * per-item method field and product eligibility, which gate anyway.
     *
     * @param \Magento\Framework\DataObject $item
     * @param bool $flag
     * @return void
     */
    public function setFlag($item, $flag)
    {
        $raw = (string)$item->getAdditionalData();
        $data = [];

        if (trim($raw) !== '') {
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                return;
            }
        }

        $data[self::FLAG_KEY] = (bool)$flag;

        $item->setAdditionalData(json_encode($data));
    }

    /**
     * Whether the item's product is flagged Eva-deliverable.
     *
     * @param \Magento\Framework\DataObject $item quote or order item exposing getProduct()
     * @return bool
     */
    public function isEligible($item)
    {
        $product = $item->getProduct();

        return $product && (bool)$product->getData($this->attributeManager->getAttributeCode());
    }

    /**
     * Whether the item takes part in the Eva delivery: the explicit customer
     * choice when one exists, otherwise eligibility (the default
     * pre-selection). Eligibility always gates — a flag on a non-deliverable
     * item is ignored.
     *
     * @param \Magento\Framework\DataObject $item
     * @param int|null $storeId
     * @return bool
     */
    public function participates($item, $storeId = null)
    {
        if (!$this->isEligible($item)) {
            return false;
        }

        $flag = $this->getFlag($item, $storeId);

        return $flag === null ? true : $flag;
    }
}
