<?php
namespace GoEvaCom\Integration\Test\Unit\Model\OriginResolver;

use GoEvaCom\Integration\Model\OriginResolver\BranchCookieOriginResolver;
use GoEvaCom\Integration\Model\OriginResolver\ConfigurableOriginResolver;
use GoEvaCom\Integration\Model\OriginResolver\StoreViewOriginResolver;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\TestCase;

/**
 * The configurable resolver routes every call to the resolver matching the
 * configured origin mode.
 */
class ConfigurableOriginResolverTest extends TestCase
{
    /** @var ConfigurableOriginResolver */
    private $resolver;

    /** @var \PHPUnit\Framework\MockObject\MockObject|StoreViewOriginResolver */
    private $storeViewResolver;

    /** @var \PHPUnit\Framework\MockObject\MockObject|BranchCookieOriginResolver */
    private $branchCookieResolver;

    /** @var string|null Configured origin mode. */
    private $mode;

    protected function setUp(): void
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            function () {
                return $this->mode;
            }
        );

        $this->storeViewResolver = $this->createMock(StoreViewOriginResolver::class);
        $this->branchCookieResolver = $this->createMock(BranchCookieOriginResolver::class);

        $this->resolver = new ConfigurableOriginResolver(
            $scopeConfig,
            $this->storeViewResolver,
            $this->branchCookieResolver
        );
    }

    public function testStoreViewModeRoutesToTheStoreViewResolver()
    {
        $this->mode = 'store_view';
        $this->storeViewResolver->method('getPickupAddress')->willReturn('store view address');
        $this->branchCookieResolver->expects($this->never())->method('getPickupAddress');

        $this->assertSame('store view address', $this->resolver->getPickupAddress(1));
    }

    public function testBranchCookieModeRoutesToTheBranchCookieResolver()
    {
        $this->mode = 'branch_cookie';
        $this->branchCookieResolver->method('getAllowedZones')->willReturn(['J5C']);
        $this->storeViewResolver->expects($this->never())->method('getAllowedZones');

        $this->assertSame(['J5C'], $this->resolver->getAllowedZones(1));
    }

    public function testAnUnconfiguredModeDefaultsToStoreView()
    {
        $this->mode = null;
        $this->storeViewResolver->method('getPickupContactName')->willReturn('My Store');

        $this->assertSame('My Store', $this->resolver->getPickupContactName(1));
    }
}
