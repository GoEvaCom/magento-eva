<?php
namespace GoEvaCom\Integration\Test\Unit\Model\Carrier;

use GoEvaCom\Integration\Api\OriginResolverInterface;
use GoEvaCom\Integration\Helper\IntegrationManager;
use GoEvaCom\Integration\Model\Carrier\EvaDelivery;
use GoEvaCom\Integration\Model\ItemFulfillment;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Quote\Model\Quote\Address\RateResult\Error;
use Magento\Quote\Model\Quote\Address\RateResult\ErrorFactory;
use Magento\Quote\Model\Quote\Address\RateResult\Method;
use Magento\Quote\Model\Quote\Address\RateResult\MethodFactory;
use Magento\Shipping\Model\Rate\Result;
use Magento\Shipping\Model\Rate\ResultFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The checkout carrier: decides when the Eva method shows, at what price
 * (fixed or live quote), and how unavailability is surfaced.
 */
class EvaDeliveryTest extends TestCase
{
    /** @var EvaDelivery */
    private $carrier;

    /** @var \PHPUnit\Framework\MockObject\MockObject|IntegrationManager */
    private $helper;

    /** @var \PHPUnit\Framework\MockObject\MockObject|OriginResolverInterface */
    private $originResolver;

    /** @var \PHPUnit\Framework\MockObject\MockObject|ItemFulfillment */
    private $itemFulfillment;

    /** @var \PHPUnit\Framework\MockObject\MockObject|Result */
    private $rateResult;

    /** @var Method Captured when the carrier returns a priced method. */
    private $method;

    /** @var Error Captured when the carrier returns an unavailable message. */
    private $error;

    /** @var array Carrier configuration returned by the scopeConfig mock. */
    private $config = [];

    protected function setUp(): void
    {
        $this->config = [
            'active' => 1,
            'title' => 'Eva',
            'name' => 'Eva Local Delivery',
            'price_mode' => 'quote',
            'showmethod' => 0,
            'specificerrmsg' => 'Out of zone.',
            'unavailablemsg' => 'Unavailable right now.',
        ];

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            function ($path) {
                return $this->config[str_replace('carriers/evadelivery/', '', $path)] ?? null;
            }
        );
        $scopeConfig->method('isSetFlag')->willReturnCallback(
            function ($path) {
                return !empty($this->config[str_replace('carriers/evadelivery/', '', $path)]);
            }
        );

        $priceCurrency = $this->createMock(\Magento\Framework\Pricing\PriceCurrencyInterface::class);
        $priceCurrency->method('round')->willReturnArgument(0);
        $priceCurrency->method('convertAndRound')->willReturnArgument(0);
        $this->method = new Method($priceCurrency);
        $methodFactory = $this->createMock(MethodFactory::class);
        $methodFactory->method('create')->willReturn($this->method);

        $this->error = new Error();
        $errorFactory = $this->createMock(ErrorFactory::class);
        $errorFactory->method('create')->willReturn($this->error);

        $this->rateResult = $this->createMock(Result::class);
        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->method('create')->willReturn($this->rateResult);

        $this->helper = $this->createMock(IntegrationManager::class);
        $this->helper->method('convertWeightToKg')->willReturnArgument(0);
        // Delegate zone matching to the real implementation's simple logic.
        $this->helper->method('matchesZones')->willReturnCallback(
            function ($postcode, array $zones) {
                if (empty($zones)) {
                    return true;
                }
                $normalized = (string)preg_replace('/[^A-Z0-9]/', '', strtoupper($postcode));
                foreach ($zones as $zone) {
                    if (strpos($normalized, $zone) === 0) {
                        return true;
                    }
                }
                return false;
            }
        );

        $this->originResolver = $this->createMock(OriginResolverInterface::class);
        $this->originResolver->method('getAllowedZones')->willReturn([]);
        $this->originResolver->method('getPickupAddress')->willReturn('4320 Route 132, Sainte-Catherine');

        $this->itemFulfillment = $this->createMock(ItemFulfillment::class);

        $this->carrier = new EvaDelivery(
            $scopeConfig,
            $errorFactory,
            $this->createMock(LoggerInterface::class),
            $resultFactory,
            $methodFactory,
            $this->helper,
            $this->originResolver,
            $this->itemFulfillment,
            []
        );
    }

    /**
     * A rate request carrying one in-zone, Eva-deliverable item by default.
     */
    private function rateRequest(array $overrides = [])
    {
        $this->itemFulfillment->method('isPerItemMode')->willReturn(false);
        $this->itemFulfillment->method('isEligible')->willReturn(true);

        $request = new RateRequest();
        $request->setAllItems($overrides['items'] ?? [$this->cartItem()]);
        $request->setDestPostcode($overrides['postcode'] ?? 'J4W 2T5');
        $request->setDestCountryId('CA');
        $request->setDestCity('Brossard');
        $request->setStoreId(1);

        return $request;
    }

    private function cartItem(array $data = [])
    {
        return new DataObject($data + [
            'name' => 'Drill',
            'qty' => 1,
            'weight' => 2.5,
            'product' => new DataObject(['length' => 30, 'width' => 10, 'height' => 8]),
        ]);
    }

    // ---- Visibility gates -------------------------------------------------

    public function testDisabledCarrierCollectsNothing()
    {
        $this->config['active'] = 0;

        $this->assertFalse($this->carrier->collectRates($this->rateRequest()));
    }

    public function testNoPostalCodeYetMeansNoQuoteAttempt()
    {
        // Cart estimators send empty/whitespace postcodes before any input.
        $this->helper->expects($this->never())->method('getDeliveryQuote');

        $this->assertFalse($this->carrier->collectRates($this->rateRequest(['postcode' => '  '])));
    }

    public function testEmptyCartCollectsNothing()
    {
        $this->assertFalse($this->carrier->collectRates($this->rateRequest(['items' => []])));
    }

    // ---- Zone restriction -------------------------------------------------

    public function testOutOfZoneDestinationIsHiddenByDefault()
    {
        $this->originResolver = $this->refreshResolverWithZones(['J5C']);

        $this->assertFalse($this->carrier->collectRates($this->rateRequest(['postcode' => 'G1A 0A2'])));
    }

    public function testOutOfZoneDestinationShowsTheConfiguredMessageWhenShowmethodIsOn()
    {
        $this->config['showmethod'] = 1;
        $this->originResolver = $this->refreshResolverWithZones(['J5C']);
        $this->rateResult->expects($this->once())->method('append')->with($this->error);

        $result = $this->carrier->collectRates($this->rateRequest(['postcode' => 'G1A 0A2']));

        $this->assertSame($this->rateResult, $result);
        $this->assertSame('Out of zone.', (string)$this->error->getErrorMessage());
    }

    /**
     * Rebuild the carrier with an origin resolver enforcing the given zones.
     */
    private function refreshResolverWithZones(array $zones)
    {
        $resolver = $this->createMock(OriginResolverInterface::class);
        $resolver->method('getAllowedZones')->willReturn($zones);
        $resolver->method('getPickupAddress')->willReturn('4320 Route 132, Sainte-Catherine');

        $this->carrier = new EvaDelivery(
            $this->readProperty($this->carrier, '_scopeConfig'),
            $this->readProperty($this->carrier, '_rateErrorFactory'),
            $this->createMock(LoggerInterface::class),
            $this->readProperty($this->carrier, 'rateResultFactory'),
            $this->readProperty($this->carrier, 'rateMethodFactory'),
            $this->helper,
            $resolver,
            $this->itemFulfillment,
            []
        );

        return $resolver;
    }

    private function readProperty($object, $name)
    {
        $reflection = new \ReflectionProperty($object, $name);
        $reflection->setAccessible(true);

        return $reflection->getValue($object);
    }

    // ---- Pricing ----------------------------------------------------------

    public function testFixedPriceModeNeverCallsTheQuoteApi()
    {
        $this->config['price_mode'] = 'fixed';
        $this->config['fixed_price'] = '14.99';
        $this->helper->expects($this->never())->method('getDeliveryQuote');
        $this->rateResult->expects($this->once())->method('append')->with($this->method);

        $result = $this->carrier->collectRates($this->rateRequest());

        $this->assertSame($this->rateResult, $result);
        $this->assertSame(14.99, $this->method->getPrice());
    }

    public function testLiveQuoteModePricesFromTheEvaApi()
    {
        $this->helper->method('getDeliveryQuote')->willReturn(['price' => 20.25, 'tax' => 3.03]);

        $this->carrier->collectRates($this->rateRequest());

        $this->assertSame(20.25, $this->method->getPrice());
    }

    public function testQuoteFailureHidesTheMethodByDefault()
    {
        $this->helper->method('getDeliveryQuote')->willThrowException(new \Exception('API down'));

        $this->assertFalse($this->carrier->collectRates($this->rateRequest()));
    }

    public function testQuoteFailureShowsTheUnavailableMessageWhenShowmethodIsOn()
    {
        $this->config['showmethod'] = 1;
        $this->helper->method('getDeliveryQuote')->willReturn(null);

        $result = $this->carrier->collectRates($this->rateRequest());

        $this->assertSame($this->rateResult, $result);
        $this->assertSame('Unavailable right now.', (string)$this->error->getErrorMessage());
    }

    public function testIdenticalQuotesAreMemoizedWithinTheRequest()
    {
        // Magento collects rates several times per checkout step; Eva must be
        // called once for the same origin/destination/content.
        $this->helper->expects($this->once())->method('getDeliveryQuote')
            ->willReturn(['price' => 20.25, 'tax' => 0.0]);

        $this->carrier->collectRates($this->rateRequest());
        $this->carrier->collectRates($this->rateRequest());
    }

    public function testAFailedQuoteIsNotRetriedWithinTheRequest()
    {
        $this->helper->expects($this->once())->method('getDeliveryQuote')
            ->willThrowException(new \Exception('API down'));

        $this->carrier->collectRates($this->rateRequest());
        $this->carrier->collectRates($this->rateRequest());
    }

    // ---- Item gating ------------------------------------------------------

    public function testWholeCartModeRequiresEveryItemToBeEvaDeliverable()
    {
        $itemFulfillment = $this->createMock(ItemFulfillment::class);
        $itemFulfillment->method('isPerItemMode')->willReturn(false);
        // Second item (the BBQ) is not deliverable: Eva must not show at all.
        $itemFulfillment->method('isEligible')->willReturnOnConsecutiveCalls(true, false);
        $this->itemFulfillment = $itemFulfillment;
        $this->refreshResolverWithZones([]);

        $request = new RateRequest();
        $request->setAllItems([$this->cartItem(), $this->cartItem(['name' => 'BBQ'])]);
        $request->setDestPostcode('J4W 2T5');
        $request->setDestCountryId('CA');

        $this->assertFalse($this->carrier->collectRates($request));
    }

    public function testPerItemModeQuotesOnlyTheParticipatingItems()
    {
        $itemFulfillment = $this->createMock(ItemFulfillment::class);
        $itemFulfillment->method('isPerItemMode')->willReturn(true);
        $itemFulfillment->method('participates')->willReturnCallback(
            function (DataObject $item) {
                return $item->getName() === 'Drill';
            }
        );
        $this->itemFulfillment = $itemFulfillment;
        $this->refreshResolverWithZones([]);

        $sentItems = null;
        $this->helper->method('getDeliveryQuote')->willReturnCallback(
            function (array $pickupItems) use (&$sentItems) {
                $sentItems = $pickupItems;
                return ['price' => 20.25, 'tax' => 0.0];
            }
        );

        $request = new RateRequest();
        $request->setAllItems([$this->cartItem(), $this->cartItem(['name' => 'BBQ'])]);
        $request->setDestPostcode('J4W 2T5');
        $request->setDestCountryId('CA');

        $this->carrier->collectRates($request);

        $this->assertCount(1, $sentItems);
        $this->assertSame('Drill', $sentItems[0]['name']);
    }

    public function testPerItemModeWithEveryItemSentAnotherWayHidesEva()
    {
        $itemFulfillment = $this->createMock(ItemFulfillment::class);
        $itemFulfillment->method('isPerItemMode')->willReturn(true);
        $itemFulfillment->method('participates')->willReturn(false);
        $this->itemFulfillment = $itemFulfillment;
        $this->refreshResolverWithZones([]);

        $request = new RateRequest();
        $request->setAllItems([$this->cartItem()]);
        $request->setDestPostcode('J4W 2T5');
        $request->setDestCountryId('CA');

        $this->assertFalse($this->carrier->collectRates($request));
    }

    public function testChildItemsOfConfigurablesAreIgnored()
    {
        $child = $this->cartItem(['parent_item' => new DataObject()]);

        $this->assertFalse($this->carrier->collectRates($this->rateRequest(['items' => [$child]])));
    }

    // ---- Destination formatting -------------------------------------------

    public function testDestinationAddressNormalizesExoticWhitespace()
    {
        $sentAddress = null;
        $this->helper->method('getDeliveryQuote')->willReturnCallback(
            function (array $items, $toAddress) use (&$sentAddress) {
                $sentAddress = $toAddress;
                return ['price' => 20.25, 'tax' => 0.0];
            }
        );

        // Postal code pasted with a non-breaking space.
        $this->carrier->collectRates($this->rateRequest(['postcode' => "J4W\u{00A0}2T5"]));

        $this->assertSame('Brossard, J4W 2T5, Canada', $sentAddress);
    }

    // ---- Extension points -------------------------------------------------

    public function testItemSelectionAndPayloadStayPublicForMerchantPlugins()
    {
        $this->assertTrue((new \ReflectionMethod(EvaDelivery::class, 'getDeliverableItems'))->isPublic());
        $this->assertTrue((new \ReflectionMethod(EvaDelivery::class, 'buildPickupItems'))->isPublic());
    }
}
