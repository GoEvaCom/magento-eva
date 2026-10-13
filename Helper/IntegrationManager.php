<?php
namespace GoEvaCom\Integration\Helper;

use Magento\Directory\Model\RegionFactory;
use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Central client for the Eva API (v3) and module configuration access.
 */
class IntegrationManager extends AbstractHelper
{
    /**
     * Eva ride type for general delivery (see Eva API v3 documentation, "Static IDs").
     */
    public const RIDE_TYPE_DELIVERY = 2;

    /**
     * Marker included in the cancel_reason sent to Eva when the cancellation
     * originates in Magento. Eva echoes the reason back in the event 4
     * webhook, which lets the webhook controller recognize its own echo and
     * not treat it as an Eva-side cancellation.
     */
    public const MAGENTO_CANCEL_MARKER = 'cancelled in Magento';

    private const CONFIG_PATH = 'carriers/evadelivery/';
    private const LBS_TO_KG = 0.453592;

    /**
     * HTTP timeouts (seconds). Quotes run during CHECKOUT rate collection:
     * they must fail fast so a degraded Eva API shows the method as
     * unavailable instead of stalling every shopper's shipping step. Bookings
     * and cancellations run in admin/backend saves and may take longer.
     */
    private const CONNECT_TIMEOUT = 5;
    private const QUOTE_TIMEOUT = 10;
    private const DEFAULT_TIMEOUT = 30;

    protected $httpClientFactory;
    protected $regionFactory;
    protected $storeManager;

    public function __construct(
        Context $context,
        CurlFactory $httpClientFactory,
        RegionFactory $regionFactory,
        StoreManagerInterface $storeManager
    ) {
        $this->httpClientFactory = $httpClientFactory;
        $this->regionFactory = $regionFactory;
        $this->storeManager = $storeManager;
        parent::__construct($context);
    }

    /**
     * Whether the module points to the production environment. Global setting.
     *
     * @return bool
     */
    public function isLive()
    {
        return $this->scopeConfig->isSetFlag(self::CONFIG_PATH . 'islive');
    }

    /**
     * @param bool|null $isLive Defaults to the configured environment.
     * @return string
     */
    public function getApiUrl($isLive = null)
    {
        $isLive = $isLive ?? $this->isLive();
        $path = self::CONFIG_PATH . ($isLive ? 'produrl' : 'stagingurl');

        return rtrim((string)$this->scopeConfig->getValue($path), '/');
    }

    /**
     * Single API token shared by all stores (one token per Eva partner account).
     *
     * @param bool|null $isLive Defaults to the configured environment.
     * @return string
     */
    public function getApiToken($isLive = null)
    {
        $isLive = $isLive ?? $this->isLive();
        $path = self::CONFIG_PATH . ($isLive ? 'prodtoken' : 'stagingtoken');

        return (string)$this->scopeConfig->getValue($path);
    }

    /**
     * @param int|null $storeId
     * @return string|null
     */
    public function getStoreAddress($storeId = null)
    {
        return $this->scopeConfig->getValue('shipping/origin/street_line1', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * @param int|null $storeId
     * @return string|null
     */
    public function getStoreCity($storeId = null)
    {
        return $this->scopeConfig->getValue('shipping/origin/city', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * @param int|null $storeId
     * @return string|null
     */
    public function getStorePostcode($storeId = null)
    {
        return $this->scopeConfig->getValue('shipping/origin/postcode', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * @param int|null $storeId
     * @return string|null
     */
    public function getStoreRegionCode($storeId = null)
    {
        $regionId = $this->scopeConfig->getValue('shipping/origin/region_id', ScopeInterface::SCOPE_STORE, $storeId);
        if (!$regionId) {
            return null;
        }

        $region = $this->regionFactory->create()->load($regionId);

        return $region->getCode() ?: null;
    }

    /**
     * Shipping origin as a single geocodable address string. The origin is scoped per
     * website/store view, so each Magento store (e.g. each branch site) can ship
     * from its own address while sharing one Eva token.
     *
     * @param int|null $storeId Defaults to the current store.
     * @return string|null Null when the origin is not configured.
     */
    public function getOriginAddress($storeId = null)
    {
        $street = $this->getStoreAddress($storeId);
        $city = $this->getStoreCity($storeId);
        $postcode = $this->getStorePostcode($storeId);

        if (!$street || !$city || !$postcode) {
            return null;
        }

        $parts = [$street, $city];
        if ($region = $this->getStoreRegionCode($storeId)) {
            $parts[] = $region;
        }
        $parts[] = $postcode;

        return implode(', ', $parts);
    }

    /**
     * @param int|null $storeId
     * @return string|null
     */
    public function getStoreName($storeId = null)
    {
        return $this->scopeConfig->getValue('general/store_information/name', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * @param int|null $storeId
     * @return string|null
     */
    public function getStorePhone($storeId = null)
    {
        return $this->scopeConfig->getValue('general/store_information/phone', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Convert a weight from the store's configured unit to kilograms (Eva expects metric).
     *
     * @param float $weight
     * @param int|null $storeId
     * @return float
     */
    public function convertWeightToKg($weight, $storeId = null)
    {
        $unit = $this->scopeConfig->getValue('general/locale/weight_unit', ScopeInterface::SCOPE_STORE, $storeId);

        return $unit === 'lbs' ? round($weight * self::LBS_TO_KG, 3) : (float)$weight;
    }

    /**
     * Allowed delivery zones for a store: normalized FSA prefixes (e.g. "H3B") and/or
     * full postal codes (e.g. "H3B4W5"). Empty array = no restriction.
     *
     * @param int|null $storeId
     * @return string[]
     */
    public function getAllowedZones($storeId = null)
    {
        $raw = (string)$this->scopeConfig->getValue(
            self::CONFIG_PATH . 'allowed_zones',
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        $zones = [];
        // Split on commas/semicolons/newlines ONLY: a full postal code keeps
        // its inner space ("J5C 1V9" is one zone, not "J5C" plus junk —
        // splitting it would silently widen the restriction to the whole FSA).
        foreach (preg_split('/[,;\r\n]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            $normalized = $this->normalizePostcode($entry);
            if ($normalized !== '') {
                $zones[] = $normalized;
            }
        }

        return array_values(array_unique($zones));
    }

    /**
     * Whether a destination postal code is inside the store's allowed delivery zones.
     *
     * @param string $postcode
     * @param int|null $storeId
     * @return bool
     */
    public function isDestinationAllowed($postcode, $storeId = null)
    {
        return $this->matchesZones($postcode, $this->getAllowedZones($storeId));
    }

    /**
     * Whether a postal code matches a list of allowed zones. A zone entry matches
     * when it is a prefix of the destination postal code, so "H3B" (FSA) matches
     * "H3B 4W5" and "H3B4W5" matches exactly. An empty list = no restriction.
     *
     * @param string $postcode
     * @param string[] $zones Normalized zones (see getAllowedZones / OriginResolverInterface).
     * @return bool
     */
    public function matchesZones($postcode, array $zones)
    {
        if (empty($zones)) {
            return true;
        }

        $normalized = $this->normalizePostcode($postcode);
        if ($normalized === '') {
            return false;
        }

        foreach ($zones as $zone) {
            if (strpos($normalized, $zone) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $postcode
     * @return string Uppercase, alphanumeric only (e.g. "h3b 4w5" -> "H3B4W5").
     */
    private function normalizePostcode($postcode)
    {
        return (string)preg_replace('/[^A-Z0-9]/', '', strtoupper((string)$postcode));
    }

    /**
     * Public URL Eva calls to push delivery status updates.
     *
     * @return string
     */
    public function getWebhookUrl()
    {
        $baseUrl = $this->storeManager->getStore()->getBaseUrl(UrlInterface::URL_TYPE_WEB);

        return $baseUrl . 'evadelivery/webhook';
    }

    /**
     * Request a delivery price quote.
     *
     * @param array $pickupItems Items formatted per the Eva API (metric units).
     * @param string $toAddress
     * @param int|null $storeId Store whose shipping origin is used as pickup address.
     * @param string|null $fromAddress Pickup address override (from an origin resolver);
     *                                 defaults to the store-view shipping origin.
     * @return array|null ['price' => float (dollars, before tax), 'tax' => float] or null when unavailable.
     * @throws \Exception On configuration errors or API failures.
     */
    public function getDeliveryQuote(array $pickupItems, $toAddress, $storeId = null, $fromAddress = null)
    {
        $fromAddress = $fromAddress ?: $this->getOriginAddress($storeId);
        if (!$fromAddress) {
            throw new \Exception('Eva: shipping origin address is not configured (Stores > Configuration > Sales > Shipping Settings > Origin)');
        }

        $payload = [
            'ride_type_id' => self::RIDE_TYPE_DELIVERY,
            'from_address' => $fromAddress,
            'to_address' => $toAddress,
            'pickup_items' => $pickupItems,
        ];

        $response = $this->request('POST', '/api/v3/rides/quotes', $payload, null, null, self::QUOTE_TIMEOUT);

        if (!isset($response['total_price'])) {
            return null;
        }

        return [
            'price' => $response['total_price'] / 100,
            'tax' => isset($response['total_tax']) ? $response['total_tax'] / 100 : 0.0,
        ];
    }

    /**
     * Book a delivery with Eva.
     *
     * @param string $referenceNumber Sent to Eva as order_number: the customer-facing
     *                                reference used in Eva communications and for in-store
     *                                identification. With per-shipment booking this is the
     *                                shipment increment id.
     * @param array $deliveryData Supports pickup_company_name / pickup_phone_number
     *                            overrides (from an origin resolver) and an optional
     *                            metadata array (e.g. customer_language, order id).
     * @param int|null $storeId Store whose name/phone are the default pickup contact.
     * @return array The Eva order creation response (route with rides[]).
     * @throws \Exception
     */
    public function bookDelivery($referenceNumber, $deliveryData, $storeId = null)
    {
        if (empty($deliveryData['pickup_items'])) {
            throw new \Exception('[Helper] No pickup items provided');
        }

        $payload = [
            'ride_type_id' => self::RIDE_TYPE_DELIVERY,
            'from_address' => $deliveryData['pickup_address'],
            'to_address' => $deliveryData['delivery_address'],
            'pickup_items' => $deliveryData['pickup_items'],
            'order_number' => (string)$referenceNumber,
            'customer_first_name' => $deliveryData['customer_first_name'],
            'customer_last_name' => $deliveryData['customer_last_name'],
            'customer_phone_number' => $deliveryData['customer_phone_number'],
            'customer_email' => $deliveryData['customer_email'],
            'order_note' => $deliveryData['order_note'],
            'tip_amount' => 0,
        ];

        $companyName = $deliveryData['pickup_company_name'] ?? $this->getStoreName($storeId);
        if ($companyName) {
            $payload['pickup_company_name'] = $companyName;
        }
        $companyPhone = $deliveryData['pickup_phone_number'] ?? $this->getStorePhone($storeId);
        if ($companyPhone) {
            $payload['pickup_phone_number'] = $companyPhone;
        }
        if (isset($deliveryData['estimated_total_amount'])) {
            $payload['estimated_total_amount'] = (int)$deliveryData['estimated_total_amount'];
        }
        if (!empty($deliveryData['metadata']) && is_array($deliveryData['metadata'])) {
            $payload['metadata'] = $deliveryData['metadata'];
        }

        return $this->post('/api/v3/rides/', $payload);
    }

    /**
     * Cancel a booked delivery with Eva.
     *
     * @param string $rideId Eva ride id stored at booking time (eva_ride_id).
     * @param string|null $reason Shown to Eva dispatch and in the webhook event.
     * @return array The Eva cancellation response.
     * @throws \Exception When the ride cannot be cancelled (e.g. already
     *                    picked up or already cancelled).
     */
    public function cancelDelivery($rideId, $reason = null)
    {
        return $this->request(
            'DELETE',
            '/api/v3/rides/' . rawurlencode((string)$rideId),
            ['cancel_reason' => (string)($reason ?: 'Cancelled from Magento')]
        );
    }

    /**
     * Validate an API token with a read-only call (list one ride).
     *
     * Validation ONLY — this module never registers or modifies the webhook
     * subscription. The webhook endpoint is fixed (getWebhookUrl()); the Eva
     * team registers it on their side with the API token as the key, which Eva
     * then sends back verbatim in the Authorization header of every webhook
     * call, letting the module authenticate them.
     *
     * @param string $token
     * @param bool $isLive
     * @return array ['webhook_url' => string] The fixed endpoint to give to Eva.
     * @throws \Exception When the token is invalid.
     */
    public function validateToken($token, $isLive)
    {
        if (empty($token)) {
            throw new \Exception('Token is required.');
        }

        $this->request('GET', '/api/v3/rides/?per_page=1', [], $token, $isLive);

        return ['webhook_url' => $this->getWebhookUrl()];
    }

    /**
     * POST a JSON payload to the Eva API.
     *
     * @param string $path
     * @param array $payload
     * @param string|null $token Defaults to the configured token for the environment.
     * @param bool|null $isLive Defaults to the configured environment.
     * @return array Decoded JSON response.
     * @throws \Exception On missing token or non-2xx response.
     */
    private function post($path, array $payload, $token = null, $isLive = null)
    {
        return $this->request('POST', $path, $payload, $token, $isLive);
    }

    /**
     * Send a JSON payload to the Eva API.
     *
     * @param string $method HTTP method (POST, DELETE, ...).
     * @param string $path
     * @param array $payload
     * @param string|null $token Defaults to the configured token for the environment.
     * @param bool|null $isLive Defaults to the configured environment.
     * @param int|null $timeout Total request timeout in seconds (see the timeout constants).
     * @return array Decoded JSON response.
     * @throws \Exception On missing token or non-2xx response.
     */
    private function request($method, $path, array $payload, $token = null, $isLive = null, $timeout = null)
    {
        $apiUrl = $this->getApiUrl($isLive);
        $token = $token ?? $this->getApiToken($isLive);

        if (!$token) {
            throw new \Exception('Eva API token missing (Stores > Configuration > Sales > Shipping Methods > Eva)');
        }

        $client = $this->httpClientFactory->create();
        $client->setOption(CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ]);
        $client->setOption(CURLOPT_RETURNTRANSFER, true);
        $client->setOption(CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
        $client->setOption(CURLOPT_TIMEOUT, $timeout ?: self::DEFAULT_TIMEOUT);
        if ($method !== 'POST') {
            $client->setOption(CURLOPT_CUSTOMREQUEST, $method);
        }
        $client->post($apiUrl . $path, json_encode($payload));

        $status = $client->getStatus();
        $body = $client->getBody();

        if ($status < 200 || $status >= 300) {
            throw new \Exception(sprintf('Eva API request to %s failed: HTTP %s - %s', $path, $status, $body));
        }

        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : [];
    }
}
