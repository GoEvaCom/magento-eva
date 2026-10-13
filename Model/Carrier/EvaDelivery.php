<?php
namespace GoEvaCom\Integration\Model\Carrier;

use GoEvaCom\Integration\Api\OriginResolverInterface;
use GoEvaCom\Integration\Helper\IntegrationManager;
use GoEvaCom\Integration\Model\ItemFulfillment;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Quote\Model\Quote\Address\RateResult\ErrorFactory;
use Magento\Quote\Model\Quote\Address\RateResult\MethodFactory;
use Magento\Shipping\Model\Carrier\AbstractCarrier;
use Magento\Shipping\Model\Carrier\CarrierInterface;
use Magento\Shipping\Model\Rate\ResultFactory;
use Psr\Log\LoggerInterface;

class EvaDelivery extends AbstractCarrier implements CarrierInterface
{
    public const CARRIER_CODE = 'evadelivery';

    protected $_code = self::CARRIER_CODE;
    protected $rateResultFactory;
    protected $rateMethodFactory;
    protected $helper;
    protected $originResolver;
    protected $itemFulfillment;

    /**
     * Per-request quote memoization (see collectRates).
     *
     * @var array<string, array|null>
     */
    private $quoteCache = [];

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        ErrorFactory $rateErrorFactory,
        LoggerInterface $logger,
        ResultFactory $rateResultFactory,
        MethodFactory $rateMethodFactory,
        IntegrationManager $helper,
        OriginResolverInterface $originResolver,
        ItemFulfillment $itemFulfillment,
        array $data = []
    ) {
        $this->rateResultFactory = $rateResultFactory;
        $this->rateMethodFactory = $rateMethodFactory;
        $this->helper = $helper;
        $this->originResolver = $originResolver;
        $this->itemFulfillment = $itemFulfillment;

        parent::__construct($scopeConfig, $rateErrorFactory, $logger, $data);
    }

    public function collectRates(RateRequest $request)
    {
        if (!$this->getConfigFlag('active')) {
            return false;
        }

        $deliverableItems = $this->getDeliverableItems($request);
        if (empty($deliverableItems)) {
            return false;
        }

        // A postal code is enough to quote (cart "estimate shipping" blocks send only
        // country/region/postcode). Stay silent until at least the postal code is known —
        // including whitespace-only defaults some estimators send before any input.
        if (!trim((string)$request->getDestPostcode())) {
            return false;
        }

        $storeId = $request->getStoreId();

        // Gradual rollout: only offer Eva inside the branch's allowed zones (FSAs / postal codes).
        $zones = $this->originResolver->getAllowedZones($storeId, $request);
        if (!$this->helper->matchesZones((string)$request->getDestPostcode(), $zones)) {
            return $this->unavailableResult(__(
                $this->getConfigData('specificerrmsg')
                    ?: 'Express delivery is not available for this postal code.'
            ));
        }

        $pickupItems = $this->buildPickupItems($deliverableItems, $request->getStoreId());
        if (empty($pickupItems)) {
            return false;
        }

        // Merchant-set price: no quote API call, the merchant absorbs or
        // margins the difference with Eva's real ride cost.
        if ($this->getConfigData('price_mode') === \GoEvaCom\Integration\Model\Config\Source\PriceMode::MODE_FIXED) {
            return $this->buildResult((float)$this->getConfigData('fixed_price'));
        }

        $toAddress = $this->buildDestinationAddress($request);
        $fromAddress = $this->originResolver->getPickupAddress($storeId, $request);

        // Magento collects rates several times per checkout step (totals,
        // shipping, payment): memoize identical quotes for the request so Eva
        // is called once per origin/destination/content, and a failure is not
        // retried within the same request.
        $cacheKey = hash('sha256', json_encode([$fromAddress, $toAddress, $pickupItems]));
        if (!array_key_exists($cacheKey, $this->quoteCache)) {
            try {
                $this->quoteCache[$cacheKey] = $this->helper->getDeliveryQuote(
                    $pickupItems,
                    $toAddress,
                    $storeId,
                    $fromAddress
                );
            } catch (\Exception $e) {
                $this->_logger->error('Eva Delivery: quote request failed: ' . $e->getMessage());
                $this->quoteCache[$cacheKey] = null;
            }
        }
        $quote = $this->quoteCache[$cacheKey];

        if (!$quote || !isset($quote['price'])) {
            return $this->unavailableResult(__(
                $this->getConfigData('unavailablemsg')
                    ?: 'Express delivery is currently unavailable for this address.'
            ));
        }

        return $this->buildResult((float)$quote['price']);
    }

    /**
     * @param float $price
     * @return \Magento\Shipping\Model\Rate\Result
     */
    private function buildResult($price)
    {
        $method = $this->rateMethodFactory->create();
        $method->setCarrier($this->_code);
        $method->setCarrierTitle($this->getConfigData('title'));
        $method->setMethod($this->_code);
        $method->setMethodTitle($this->getConfigData('name'));
        $method->setPrice($price);
        $method->setCost($price);

        $result = $this->rateResultFactory->create();
        $result->append($method);

        return $result;
    }

    public function getAllowedMethods()
    {
        return [$this->_code => $this->getConfigData('name')];
    }

    /**
     * When "Show Method if Not Applicable" is enabled, return the method as
     * unavailable with an explanatory message (the same UX as core carriers with
     * showmethod/specificerrmsg) instead of hiding it silently.
     *
     * @param \Magento\Framework\Phrase|string $message
     * @return \Magento\Shipping\Model\Rate\Result|false
     */
    private function unavailableResult($message)
    {
        if (!$this->getConfigFlag('showmethod')) {
            return false;
        }

        $error = $this->_rateErrorFactory->create();
        $error->setCarrier($this->_code);
        $error->setCarrierTitle($this->getConfigData('title'));
        $error->setErrorMessage($message);

        $result = $this->rateResultFactory->create();
        $result->append($error);

        return $result;
    }

    /**
     * Geocodable destination from whatever the request carries. Cart estimators send
     * only country/region/postcode; checkout sends the full address. The country is
     * always appended so a bare postal code still geocodes unambiguously.
     *
     * @param RateRequest $request
     * @return string
     */
    private function buildDestinationAddress(RateRequest $request)
    {
        $address = implode(', ', array_filter([
            $request->getDestStreet(),
            $request->getDestCity(),
            $request->getDestRegionCode(),
            $request->getDestPostcode(),
            $request->getDestCountryId() === 'CA' ? 'Canada' : $request->getDestCountryId(),
        ]));

        // Postal codes pasted from emails/chats often carry non-breaking or
        // other exotic spaces, which can make geocoding fail downstream.
        return trim((string)preg_replace('/\s+/u', ' ', $address));
    }

    /**
     * Build the Eva pickup_items payload from the given items (metric units).
     *
     * @param \Magento\Framework\DataObject[] $items
     * @param int|null $storeId
     * @return array
     */
    private function buildPickupItems(array $items, $storeId = null)
    {
        $pickupItems = [];

        foreach ($items as $item) {
            $product = $item->getProduct();
            $pickupItems[] = [
                'name' => $item->getName(),
                'category' => 'General',
                'weight' => $this->helper->convertWeightToKg((float)$item->getWeight(), $storeId),
                'length' => (float)($product->getLength() ?: 0),
                'width' => (float)($product->getWidth() ?: 0),
                'height' => (float)($product->getHeight() ?: 0),
                'quantity' => (int)$item->getQty(),
            ];
        }

        return $pickupItems;
    }

    /**
     * The cart items Eva would deliver, or [] when the method must not show.
     *
     * Whole-cart mode (default): every product in the cart must be flagged
     * Eva-deliverable, and the whole cart is quoted.
     *
     * Per-item mode (mixed fulfillment, e.g. store-locator merchants): the
     * quote covers the Eva-deliverable subset — restricted to the customer's
     * explicit per-item choices once any exist (ItemFulfillment flags set by
     * the merchant's cart UI). Choosing another method for every item hides
     * Eva instead of quoting an empty ride.
     *
     * @param RateRequest $request
     * @return \Magento\Framework\DataObject[]
     */
    private function getDeliverableItems(RateRequest $request)
    {
        $items = [];
        foreach ($request->getAllItems() ?: [] as $item) {
            if ($item->getParentItem() || !$item->getName()) {
                continue;
            }
            $items[] = $item;
        }
        if (empty($items)) {
            return [];
        }

        if (!$this->itemFulfillment->isPerItemMode($request->getStoreId())) {
            foreach ($items as $item) {
                if (!$this->itemFulfillment->isEligible($item)) {
                    return [];
                }
            }

            return $items;
        }

        return array_values(array_filter(
            $items,
            function ($item) use ($request) {
                return $this->itemFulfillment->participates($item, $request->getStoreId());
            }
        ));
    }
}
