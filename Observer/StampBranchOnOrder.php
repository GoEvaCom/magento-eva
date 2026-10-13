<?php
namespace GoEvaCom\Integration\Observer;

use GoEvaCom\Integration\Model\OriginResolver\BranchCookieOriginResolver;
use GoEvaCom\Integration\Model\OriginResolver\ConfigurableOriginResolver;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * In "branch_cookie" origin mode, freezes the customer's branch onto the order
 * at placement (sales_order.eva_pickup_branch). Rides are booked when the
 * shipment is created, in the admin, where the customer's store-locator cookie
 * does not exist: the order itself must carry the branch the quote was
 * computed against.
 *
 * No-op in the default "store_view" mode.
 */
class StampBranchOnOrder implements ObserverInterface
{
    protected $scopeConfig;
    protected $branchResolver;

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        BranchCookieOriginResolver $branchResolver
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->branchResolver = $branchResolver;
    }

    public function execute(Observer $observer)
    {
        $order = $observer->getEvent()->getOrder();
        if (!$order) {
            return;
        }

        $mode = (string)$this->scopeConfig->getValue(
            ConfigurableOriginResolver::XML_PATH_ORIGIN_MODE,
            ScopeInterface::SCOPE_STORE,
            $order->getStoreId()
        );
        if ($mode !== BranchCookieOriginResolver::MODE) {
            return;
        }

        $branchId = $this->branchResolver->resolveBranchId((int)$order->getStoreId());
        if ($branchId !== null) {
            $order->setData(BranchCookieOriginResolver::ORDER_BRANCH_COLUMN, $branchId);
        }
    }
}
