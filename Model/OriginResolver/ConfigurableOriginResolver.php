<?php
namespace GoEvaCom\Integration\Model\OriginResolver;

use GoEvaCom\Integration\Api\OriginResolverInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Routes origin resolution to the mode selected in configuration:
 *
 *  - "store_view" (default): one Magento store view per physical branch;
 *    origin, contact and zones come from the store-view scoped configuration.
 *  - "branch_cookie": single website, branch chosen by a store-locator cookie
 *; origin, contact and zones come from the configured
 *    branch definitions.
 *
 * Merchants with a bespoke store-selection mechanism can still replace the
 * OriginResolverInterface preference entirely (see di.xml).
 */
class ConfigurableOriginResolver implements OriginResolverInterface
{
    public const XML_PATH_ORIGIN_MODE = 'carriers/evadelivery/origin_mode';

    protected $scopeConfig;
    protected $storeViewResolver;
    protected $branchCookieResolver;

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        StoreViewOriginResolver $storeViewResolver,
        BranchCookieOriginResolver $branchCookieResolver
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->storeViewResolver = $storeViewResolver;
        $this->branchCookieResolver = $branchCookieResolver;
    }

    public function getPickupAddress($storeId = null, $context = null)
    {
        return $this->resolver($storeId)->getPickupAddress($storeId, $context);
    }

    public function getPickupContactName($storeId = null, $context = null)
    {
        return $this->resolver($storeId)->getPickupContactName($storeId, $context);
    }

    public function getPickupContactPhone($storeId = null, $context = null)
    {
        return $this->resolver($storeId)->getPickupContactPhone($storeId, $context);
    }

    public function getAllowedZones($storeId = null, $context = null)
    {
        return $this->resolver($storeId)->getAllowedZones($storeId, $context);
    }

    /**
     * @param int|null $storeId
     * @return OriginResolverInterface
     */
    private function resolver($storeId)
    {
        $mode = (string)$this->scopeConfig->getValue(
            self::XML_PATH_ORIGIN_MODE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return $mode === BranchCookieOriginResolver::MODE
            ? $this->branchCookieResolver
            : $this->storeViewResolver;
    }
}
