<?php
namespace GoEvaCom\Integration\Test\Unit\Helper;

use GoEvaCom\Integration\Helper\IntegrationManager;
use Magento\Directory\Model\Region;
use Magento\Directory\Model\RegionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * IntegrationManager is the single Eva API client and configuration reader:
 * environment/token selection, origin address composition, metric conversion,
 * delivery-zone matching, and the quote/book/cancel/validate API calls.
 */
class IntegrationManagerTest extends TestCase
{
    /** @var IntegrationManager */
    private $helper;

    /** @var \PHPUnit\Framework\MockObject\MockObject|ScopeConfigInterface */
    private $scopeConfig;

    /** @var \PHPUnit\Framework\MockObject\MockObject|Curl */
    private $curl;

    /** @var array Config values returned by the scopeConfig mock. */
    private $config = [];

    protected function setUp(): void
    {
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->scopeConfig->method('getValue')->willReturnCallback(
            function ($path) {
                return $this->config[$path] ?? null;
            }
        );
        $this->scopeConfig->method('isSetFlag')->willReturnCallback(
            function ($path) {
                return !empty($this->config[$path]);
            }
        );

        $context = $this->createMock(Context::class);
        $context->method('getScopeConfig')->willReturn($this->scopeConfig);

        $this->curl = $this->createMock(Curl::class);
        $curlFactory = $this->createMock(CurlFactory::class);
        $curlFactory->method('create')->willReturn($this->curl);

        // getCode is resolved magically on the Region model; declare it.
        $region = $this->getMockBuilder(Region::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['load'])
            ->addMethods(['getCode'])
            ->getMock();
        $region->method('load')->willReturnSelf();
        $region->method('getCode')->willReturn('QC');
        $regionFactory = $this->createMock(RegionFactory::class);
        $regionFactory->method('create')->willReturn($region);

        $store = $this->createMock(\Magento\Store\Api\Data\StoreInterface::class);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $this->helper = new IntegrationManager($context, $curlFactory, $regionFactory, $storeManager);

        // Sane defaults; individual tests override what they exercise.
        $this->config = [
            'carriers/evadelivery/islive' => 0,
            'carriers/evadelivery/stagingurl' => 'https://api.staging.example',
            'carriers/evadelivery/produrl' => 'https://api.example',
            'carriers/evadelivery/stagingtoken' => 'staging-token',
            'carriers/evadelivery/prodtoken' => 'prod-token',
        ];
    }

    private function apiRespondsWith($status, array $body)
    {
        $this->curl->method('getStatus')->willReturn($status);
        $this->curl->method('getBody')->willReturn(json_encode($body));
    }

    // ---- Environment and token selection ---------------------------------

    public function testStagingUrlAndTokenAreUsedWhenNotLive()
    {
        $this->assertSame('https://api.staging.example', $this->helper->getApiUrl());
        $this->assertSame('staging-token', $this->helper->getApiToken());
    }

    public function testProductionUrlAndTokenAreUsedWhenLive()
    {
        $this->config['carriers/evadelivery/islive'] = 1;

        $this->assertSame('https://api.example', $this->helper->getApiUrl());
        $this->assertSame('prod-token', $this->helper->getApiToken());
    }

    public function testTrailingSlashOnTheConfiguredUrlIsTolerated()
    {
        $this->config['carriers/evadelivery/stagingurl'] = 'https://api.staging.example/';

        $this->assertSame('https://api.staging.example', $this->helper->getApiUrl());
    }

    // ---- Origin address ---------------------------------------------------

    public function testOriginAddressComposesStreetCityRegionAndPostcode()
    {
        $this->config['shipping/origin/street_line1'] = '4320 Route 132';
        $this->config['shipping/origin/city'] = 'Sainte-Catherine';
        $this->config['shipping/origin/region_id'] = '76';
        $this->config['shipping/origin/postcode'] = 'J5C 1V9';

        $this->assertSame(
            '4320 Route 132, Sainte-Catherine, QC, J5C 1V9',
            $this->helper->getOriginAddress()
        );
    }

    public function testOriginAddressIsNullWhenTheOriginIsNotConfigured()
    {
        $this->config['shipping/origin/street_line1'] = '4320 Route 132';
        // No city, no postcode.

        $this->assertNull($this->helper->getOriginAddress());
    }

    // ---- Weight conversion ------------------------------------------------

    public function testPoundsAreConvertedToKilograms()
    {
        $this->config['general/locale/weight_unit'] = 'lbs';

        $this->assertSame(4.536, $this->helper->convertWeightToKg(10.0));
    }

    public function testKilogramsPassThroughUnchanged()
    {
        $this->config['general/locale/weight_unit'] = 'kgs';

        $this->assertSame(10.0, $this->helper->convertWeightToKg(10.0));
    }

    // ---- Delivery zones ---------------------------------------------------

    public function testAllowedZonesAreNormalizedDedupedAndSplitOnAnySeparator()
    {
        $this->config['carriers/evadelivery/allowed_zones'] = "h3b, J5C 1V9;j5a\nH3B";

        $this->assertSame(['H3B', 'J5C1V9', 'J5A'], $this->helper->getAllowedZones());
    }

    public function testEmptyZoneListMeansNoRestriction()
    {
        $this->assertTrue($this->helper->matchesZones('J4W 2T5', []));
    }

    public function testFsaPrefixMatchesAnyPostalCodeInTheZone()
    {
        $this->assertTrue($this->helper->matchesZones('j4w 2t5', ['J4W']));
    }

    public function testFullPostalCodeMatchesExactly()
    {
        $this->assertTrue($this->helper->matchesZones('J4W 2T5', ['J4W2T5']));
        $this->assertFalse($this->helper->matchesZones('J4W 2T9', ['J4W2T5']));
    }

    public function testOutOfZonePostalCodeDoesNotMatch()
    {
        $this->assertFalse($this->helper->matchesZones('G1A 0A2', ['J4W', 'J5C']));
    }

    public function testNonBreakingSpacesAndCaseAreNormalizedAwayWhenMatching()
    {
        // "J4W 2T5" with a non-breaking space, as pasted from an email.
        $this->assertTrue($this->helper->matchesZones("j4w\u{00A0}2t5", ['J4W']));
    }

    // ---- Quotes -----------------------------------------------------------

    public function testQuotePriceAndTaxAreConvertedFromCentsToDollars()
    {
        $this->apiRespondsWith(200, ['total_price' => 2025, 'total_tax' => 303]);

        $quote = $this->helper->getDeliveryQuote(
            [['name' => 'Drill', 'quantity' => 1]],
            '2151 Boulevard Lapiniere, Brossard',
            null,
            '4320 Route 132, Sainte-Catherine'
        );

        $this->assertSame(['price' => 20.25, 'tax' => 3.03], $quote);
    }

    public function testQuoteWithoutATotalPriceMeansUnavailable()
    {
        $this->apiRespondsWith(200, ['message' => 'outside service hours']);

        $quote = $this->helper->getDeliveryQuote([['name' => 'Drill']], 'somewhere', null, 'origin');

        $this->assertNull($quote);
    }

    public function testQuoteWithoutAnyOriginAddressIsAConfigurationError()
    {
        $this->expectExceptionMessage('shipping origin address is not configured');

        $this->helper->getDeliveryQuote([['name' => 'Drill']], 'somewhere');
    }

    // ---- Booking ----------------------------------------------------------

    public function testBookDeliverySendsTheFullEvaPayload()
    {
        $this->apiRespondsWith(200, ['rides' => []]);

        $sent = null;
        $this->curl->method('post')->willReturnCallback(
            function ($url, $body) use (&$sent) {
                $sent = ['url' => $url, 'payload' => json_decode($body, true)];
            }
        );

        $this->helper->bookDelivery('000000123', [
            'pickup_address' => '4320 Route 132, Sainte-Catherine',
            'delivery_address' => '2151 Boulevard Lapiniere, Brossard',
            'pickup_items' => [['name' => 'Drill', 'quantity' => 1]],
            'customer_first_name' => 'Jean',
            'customer_last_name' => 'Tremblay',
            'customer_phone_number' => '+14385550123',
            'customer_email' => 'jean@example.com',
            'order_note' => 'Ring twice',
            'estimated_total_amount' => 1499,
            'pickup_company_name' => 'Succursale Sainte-Catherine',
            'pickup_phone_number' => '450-632-9760',
            'metadata' => ['magento_order_number' => '000000123'],
        ]);

        $this->assertSame('https://api.staging.example/api/v3/rides/', $sent['url']);
        $payload = $sent['payload'];
        $this->assertSame('000000123', $payload['order_number']);
        $this->assertSame(IntegrationManager::RIDE_TYPE_DELIVERY, $payload['ride_type_id']);
        $this->assertSame('Succursale Sainte-Catherine', $payload['pickup_company_name']);
        $this->assertSame(1499, $payload['estimated_total_amount']);
        $this->assertSame(['magento_order_number' => '000000123'], $payload['metadata']);
        $this->assertSame(0, $payload['tip_amount']);
    }

    public function testBookingWithoutPickupItemsIsRejectedBeforeCallingEva()
    {
        $this->curl->expects($this->never())->method('post');
        $this->expectExceptionMessage('No pickup items');

        $this->helper->bookDelivery('000000123', ['pickup_items' => []]);
    }

    // ---- Cancellation -----------------------------------------------------

    public function testCancelDeliverySendsADeleteWithTheReason()
    {
        $this->apiRespondsWith(200, []);

        $options = [];
        $this->curl->method('setOption')->willReturnCallback(
            function ($name, $value) use (&$options) {
                $options[$name] = $value;
            }
        );
        $sent = null;
        $this->curl->method('post')->willReturnCallback(
            function ($url, $body) use (&$sent) {
                $sent = ['url' => $url, 'payload' => json_decode($body, true)];
            }
        );

        $this->helper->cancelDelivery('ride-123', 'Order 000000123 cancelled in Magento');

        $this->assertSame('DELETE', $options[CURLOPT_CUSTOMREQUEST]);
        $this->assertSame('https://api.staging.example/api/v3/rides/ride-123', $sent['url']);
        $this->assertSame('Order 000000123 cancelled in Magento', $sent['payload']['cancel_reason']);
    }

    // ---- Token validation / API errors -----------------------------------

    public function testValidateTokenRequiresAToken()
    {
        $this->expectExceptionMessage('Token is required.');

        $this->helper->validateToken('', false);
    }

    public function testValidTokenReturnsTheWebhookUrlToGiveToEva()
    {
        $this->apiRespondsWith(200, ['rides' => []]);

        $store = $this->createMock(\Magento\Store\Model\Store::class);
        $store->method('getBaseUrl')->willReturn('https://shop.example/');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $context = $this->createMock(Context::class);
        $context->method('getScopeConfig')->willReturn($this->scopeConfig);
        $curlFactory = $this->createMock(CurlFactory::class);
        $curlFactory->method('create')->willReturn($this->curl);
        $regionFactory = $this->createMock(RegionFactory::class);

        $helper = new IntegrationManager($context, $curlFactory, $regionFactory, $storeManager);

        $this->assertSame(
            ['webhook_url' => 'https://shop.example/evadelivery/webhook'],
            $helper->validateToken('some-token', false)
        );
    }

    public function testNon2xxResponsesBecomeExceptionsWithTheApiBody()
    {
        $this->curl->method('getStatus')->willReturn(401);
        $this->curl->method('getBody')->willReturn('{"error":"invalid token"}');

        $this->expectExceptionMessage('HTTP 401');

        $this->helper->validateToken('bad-token', false);
    }

    public function testMissingTokenIsReportedBeforeAnyApiCall()
    {
        $this->config['carriers/evadelivery/stagingtoken'] = '';
        $this->curl->expects($this->never())->method('post');

        $this->expectExceptionMessage('Eva API token missing');

        $this->helper->getDeliveryQuote([['name' => 'Drill']], 'somewhere', null, 'origin');
    }

    public function testQuotesUseTheShortCheckoutTimeout()
    {
        // Quotes run during checkout rate collection and must fail fast.
        $options = [];
        $this->curl->method('setOption')->willReturnCallback(
            function ($name, $value) use (&$options) {
                $options[$name] = $value;
            }
        );
        $this->apiRespondsWith(200, ['total_price' => 1000]);

        $this->helper->getDeliveryQuote([['name' => 'Drill']], 'somewhere', null, 'origin');

        $this->assertSame(5, $options[CURLOPT_CONNECTTIMEOUT]);
        $this->assertSame(10, $options[CURLOPT_TIMEOUT]);
    }
}
