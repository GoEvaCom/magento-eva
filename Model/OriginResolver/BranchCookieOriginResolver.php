<?php
namespace GoEvaCom\Integration\Model\OriginResolver;

use GoEvaCom\Integration\Api\OriginResolverInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * Store-locator-cookie origin resolver, for single-website merchants where the
 * customer's branch is chosen by a store locator and persisted in a cookie
 * (the cookie value is the merchant's store-locator id).
 *
 * Fully configuration-driven — no custom code is needed on the merchant side:
 *  - Branch Cookie Name: the cookie carrying the branch id;
 *  - Branch Definitions (JSON): branch id => {name, address, phone, zones, active};
 *  - Default Branch: used when the cookie is absent or unknown.
 *
 * Resolution:
 *  - quote time: the cookie of the current customer request;
 *  - booking time (Order context): the branch persisted on the order at
 *    placement (sales_order.eva_pickup_branch) — no customer cookie exists
 *    when the shipment is created in the admin.
 *
 * A branch that is missing, or defined with "active": false, resolves to a
 * non-matchable zone list so the carrier reports "not available" (or stays
 * hidden) instead of quoting from a wrong origin.
 */
class BranchCookieOriginResolver implements OriginResolverInterface
{
    public const MODE = 'branch_cookie';
    public const ORDER_BRANCH_COLUMN = 'eva_pickup_branch';

    public const XML_PATH_COOKIE_NAME = 'carriers/evadelivery/branch_cookie_name';
    public const XML_PATH_BRANCHES = 'carriers/evadelivery/branches';
    public const XML_PATH_DEFAULT_BRANCH = 'carriers/evadelivery/default_branch';

    /**
     * Never matches a real postal code: makes matchesZones() fail for branches
     * where Eva is not offered, without hiding WHY from the storefront
     * (the carrier shows the configured out-of-zone message).
     */
    private const NO_SERVICE_ZONES = ['ZZNOSERVICE'];

    protected $scopeConfig;
    protected $cookieManager;
    protected $json;
    protected $logger;

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        CookieManagerInterface $cookieManager,
        Json $json,
        LoggerInterface $logger
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->cookieManager = $cookieManager;
        $this->json = $json;
        $this->logger = $logger;
    }

    public function getPickupAddress($storeId = null, $context = null)
    {
        $branch = $this->resolveBranch($storeId, $context);

        return $branch['address'] ?? null;
    }

    public function getPickupContactName($storeId = null, $context = null)
    {
        $branch = $this->resolveBranch($storeId, $context);

        return $branch['name'] ?? null;
    }

    public function getPickupContactPhone($storeId = null, $context = null)
    {
        $branch = $this->resolveBranch($storeId, $context);

        return $branch['phone'] ?? null;
    }

    public function getAllowedZones($storeId = null, $context = null)
    {
        $branch = $this->resolveBranch($storeId, $context);

        if (!$branch || empty($branch['active'])) {
            return self::NO_SERVICE_ZONES;
        }

        $zones = $branch['zones'] ?? [];
        if (is_string($zones)) {
            // Commas/semicolons only: a full postal code keeps its inner
            // space (same reasoning as IntegrationManager::getAllowedZones).
            $zones = array_map('trim', preg_split('/[,;\r\n]+/', $zones, -1, PREG_SPLIT_NO_EMPTY));
        }

        return is_array($zones) ? $zones : [];
    }

    /**
     * The branch id for the current context, used both for resolution and for
     * stamping the order at placement (see Observer\StampBranchOnOrder).
     *
     * @param int|null $storeId
     * @param mixed $context
     * @return string|null
     */
    public function resolveBranchId($storeId = null, $context = null)
    {
        if ($context instanceof Order) {
            $branchId = (string)$context->getData(self::ORDER_BRANCH_COLUMN);
            if ($branchId !== '' && $this->getBranch($branchId, $storeId)) {
                return $branchId;
            }
        }

        $cookieName = (string)$this->scopeConfig->getValue(
            self::XML_PATH_COOKIE_NAME,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        if ($cookieName !== '') {
            $branchId = (string)$this->cookieManager->getCookie($cookieName);
            if ($this->isValidBranchId($branchId) && $this->getBranch($branchId, $storeId)) {
                return $branchId;
            }
        }

        $default = (string)$this->scopeConfig->getValue(
            self::XML_PATH_DEFAULT_BRANCH,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return ($default !== '' && $this->getBranch($default, $storeId)) ? $default : null;
    }

    /**
     * @param string $branchId
     * @param int|null $storeId
     * @return array|null
     */
    public function getBranch($branchId, $storeId = null)
    {
        $branches = $this->getBranches($storeId);

        return $branches[(string)$branchId] ?? null;
    }

    /**
     * Branch definitions from configuration. Each branch defaults to active
     * unless explicitly set to false.
     *
     * @param int|null $storeId
     * @return array[]
     */
    public function getBranches($storeId = null)
    {
        $raw = trim((string)$this->scopeConfig->getValue(
            self::XML_PATH_BRANCHES,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
        if ($raw === '') {
            return [];
        }

        try {
            $decoded = $this->json->unserialize($raw);
        } catch (\InvalidArgumentException $e) {
            $this->logger->error('Eva Delivery: Branch Definitions config is not valid JSON: ' . $e->getMessage());

            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        $branches = [];
        foreach ($decoded as $id => $branch) {
            if (!is_array($branch)) {
                continue;
            }
            $branch['active'] = array_key_exists('active', $branch) ? (bool)$branch['active'] : true;
            $branches[(string)$id] = $branch;
        }

        return $branches;
    }

    /**
     * Cookies are client input: accept only short alphanumeric identifiers
     * before looking them up in the configured branch list.
     *
     * @param string $branchId
     * @return bool
     */
    private function isValidBranchId($branchId)
    {
        return (bool)preg_match('/^[A-Za-z0-9_\-]{1,32}$/', $branchId);
    }

    /**
     * @param int|null $storeId
     * @param mixed $context
     * @return array|null
     */
    private function resolveBranch($storeId, $context)
    {
        $branchId = $this->resolveBranchId($storeId, $context);

        return $branchId !== null ? $this->getBranch($branchId, $storeId) : null;
    }
}
