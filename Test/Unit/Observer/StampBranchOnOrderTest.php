<?php
namespace GoEvaCom\Integration\Test\Unit\Observer;

use GoEvaCom\Integration\Model\OriginResolver\BranchCookieOriginResolver;
use GoEvaCom\Integration\Observer\StampBranchOnOrder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\TestCase;

/**
 * In branch-cookie origin mode the customer's branch must be persisted on the
 * order at placement: booking happens later, in the admin, where no customer
 * cookie exists.
 */
class StampBranchOnOrderTest extends TestCase
{
    /** @var StampBranchOnOrder */
    private $observer;

    /** @var \PHPUnit\Framework\MockObject\MockObject|BranchCookieOriginResolver */
    private $branchResolver;

    /** @var string|null Origin mode returned by the scopeConfig mock. */
    private $originMode = 'branch_cookie';

    protected function setUp(): void
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            function () {
                return $this->originMode;
            }
        );

        $this->branchResolver = $this->createMock(BranchCookieOriginResolver::class);

        $this->observer = new StampBranchOnOrder($scopeConfig, $this->branchResolver);
    }

    private function dispatch(DataObject $order)
    {
        $this->observer->execute(new Observer(['event' => new Event(['order' => $order])]));
    }

    public function testTheResolvedBranchIsStampedOnTheOrder()
    {
        $this->branchResolver->method('resolveBranchId')->willReturn('102');
        $order = new DataObject(['store_id' => 1]);

        $this->dispatch($order);

        $this->assertSame('102', $order->getData(BranchCookieOriginResolver::ORDER_BRANCH_COLUMN));
    }

    public function testNothingIsStampedInStoreViewMode()
    {
        $this->originMode = 'store_view';
        $this->branchResolver->expects($this->never())->method('resolveBranchId');
        $order = new DataObject(['store_id' => 1]);

        $this->dispatch($order);

        $this->assertNull($order->getData(BranchCookieOriginResolver::ORDER_BRANCH_COLUMN));
    }

    public function testNoBranchResolvableMeansNoStamp()
    {
        $this->branchResolver->method('resolveBranchId')->willReturn(null);
        $order = new DataObject(['store_id' => 1]);

        $this->dispatch($order);

        $this->assertNull($order->getData(BranchCookieOriginResolver::ORDER_BRANCH_COLUMN));
    }
}
