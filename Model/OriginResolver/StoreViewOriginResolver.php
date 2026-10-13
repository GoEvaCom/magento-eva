<?php
namespace GoEvaCom\Integration\Model\OriginResolver;

use GoEvaCom\Integration\Api\OriginResolverInterface;
use GoEvaCom\Integration\Helper\IntegrationManager;

/**
 * Default origin resolver: one Magento store view = one physical branch.
 * Reads the pickup origin, contact and allowed zones from the store-view
 * scoped configuration. The context is not needed in this model.
 */
class StoreViewOriginResolver implements OriginResolverInterface
{
    protected $helper;

    public function __construct(IntegrationManager $helper)
    {
        $this->helper = $helper;
    }

    public function getPickupAddress($storeId = null, $context = null)
    {
        return $this->helper->getOriginAddress($storeId);
    }

    public function getPickupContactName($storeId = null, $context = null)
    {
        return $this->helper->getStoreName($storeId);
    }

    public function getPickupContactPhone($storeId = null, $context = null)
    {
        return $this->helper->getStorePhone($storeId);
    }

    public function getAllowedZones($storeId = null, $context = null)
    {
        return $this->helper->getAllowedZones($storeId);
    }
}
