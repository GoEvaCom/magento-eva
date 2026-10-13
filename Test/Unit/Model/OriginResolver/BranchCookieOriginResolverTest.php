<?php
namespace GoEvaCom\Integration\Test\Unit\Model\OriginResolver;

use GoEvaCom\Integration\Model\OriginResolver\BranchCookieOriginResolver;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Store-locator-cookie origin resolution (store-locator model): the pickup
 * branch comes from the customer's cookie at quote time, from the stamped
 * order at booking time, and a missing/inactive branch never quotes from a
 * wrong origin.
 */
class BranchCookieOriginResolverTest extends TestCase
{
    private const BRANCHES = '{
        "102": {"name": "Succursale Sainte-Catherine", "address": "4320 Route 132, Sainte-Catherine", "phone": "450-632-9760", "zones": ["J5A", "J5C", "J4W"]},
        "58": {"name": "Succursale Chambly", "address": "1000 Boulevard Perigny, Chambly", "zones": "J3L, J3G"},
        "99": {"name": "Succursale Fermee", "address": "Somewhere", "active": false}
    }';

    /** @var BranchCookieOriginResolver */
    private $resolver;

    /** @var \PHPUnit\Framework\MockObject\MockObject|CookieManagerInterface */
    private $cookieManager;

    /** @var \PHPUnit\Framework\MockObject\MockObject|LoggerInterface */
    private $logger;

    /** @var array Config values returned by the scopeConfig mock. */
    private $config = [];

    protected function setUp(): void
    {
        $this->config = [
            BranchCookieOriginResolver::XML_PATH_COOKIE_NAME => 'store_number',
            BranchCookieOriginResolver::XML_PATH_BRANCHES => self::BRANCHES,
            BranchCookieOriginResolver::XML_PATH_DEFAULT_BRANCH => '',
        ];

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            function ($path) {
                return $this->config[$path] ?? null;
            }
        );

        $this->cookieManager = $this->createMock(CookieManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->resolver = new BranchCookieOriginResolver(
            $scopeConfig,
            $this->cookieManager,
            new Json(),
            $this->logger
        );
    }

    private function customerAtBranch($cookieValue)
    {
        $this->cookieManager->method('getCookie')->with('store_number')->willReturn($cookieValue);
    }

    // ---- Resolution at quote time (cookie) ----------------------------------

    public function testTheCookieBranchProvidesAddressContactAndZones()
    {
        $this->customerAtBranch('102');

        $this->assertSame('4320 Route 132, Sainte-Catherine', $this->resolver->getPickupAddress(1));
        $this->assertSame('Succursale Sainte-Catherine', $this->resolver->getPickupContactName(1));
        $this->assertSame('450-632-9760', $this->resolver->getPickupContactPhone(1));
        $this->assertSame(['J5A', 'J5C', 'J4W'], $this->resolver->getAllowedZones(1));
    }

    public function testZonesMayBeAStringList()
    {
        $this->customerAtBranch('58');

        $this->assertSame(['J3L', 'J3G'], $this->resolver->getAllowedZones(1));
    }

    public function testAnUnknownBranchFallsBackToTheDefaultBranch()
    {
        $this->config[BranchCookieOriginResolver::XML_PATH_DEFAULT_BRANCH] = '58';
        $this->customerAtBranch('777');

        $this->assertSame('Succursale Chambly', $this->resolver->getPickupContactName(1));
    }

    public function testNoCookieAndNoDefaultMeansNoService()
    {
        $this->customerAtBranch(null);

        $this->assertNull($this->resolver->getPickupAddress(1));
        // A non-matchable zone list: the carrier reports "not available"
        // instead of quoting from a wrong origin.
        $this->assertSame(['ZZNOSERVICE'], $this->resolver->getAllowedZones(1));
    }

    public function testAnInactiveBranchGetsNoService()
    {
        $this->customerAtBranch('99');

        $this->assertSame(['ZZNOSERVICE'], $this->resolver->getAllowedZones(1));
    }

    public function testMaliciousCookieValuesAreRejected()
    {
        // Cookies are client input: only short alphanumeric ids are accepted.
        $this->customerAtBranch('102"; DROP TABLE sales_order; --');

        $this->assertNull($this->resolver->resolveBranchId(1));
    }

    // ---- Resolution at booking time (order) ---------------------------------

    public function testTheBranchStampedOnTheOrderWinsOverAnyCookie()
    {
        // Booking happens in the admin: the admin's own cookie (if any) must
        // never override the branch the customer ordered from.
        $this->customerAtBranch('58');

        $order = $this->createMock(Order::class);
        $order->method('getData')
            ->with(BranchCookieOriginResolver::ORDER_BRANCH_COLUMN)
            ->willReturn('102');

        $this->assertSame('102', $this->resolver->resolveBranchId(1, $order));
        $this->assertSame('4320 Route 132, Sainte-Catherine', $this->resolver->getPickupAddress(1, $order));
    }

    public function testAnOrderStampedWithAnUnknownBranchFallsBackToTheCookie()
    {
        $this->customerAtBranch('58');

        $order = $this->createMock(Order::class);
        $order->method('getData')->willReturn('branch-removed-since');

        $this->assertSame('58', $this->resolver->resolveBranchId(1, $order));
    }

    // ---- Configuration robustness -------------------------------------------

    public function testInvalidBranchJsonDisablesTheServiceAndLogsTheError()
    {
        $this->config[BranchCookieOriginResolver::XML_PATH_BRANCHES] = '{not json';
        $this->customerAtBranch('102');
        $this->logger->expects($this->atLeastOnce())->method('error');

        $this->assertSame([], $this->resolver->getBranches(1));
        $this->assertNull($this->resolver->getPickupAddress(1));
    }

    public function testNoBranchDefinitionsMeansNoBranches()
    {
        $this->config[BranchCookieOriginResolver::XML_PATH_BRANCHES] = '';

        $this->assertSame([], $this->resolver->getBranches(1));
    }
}
