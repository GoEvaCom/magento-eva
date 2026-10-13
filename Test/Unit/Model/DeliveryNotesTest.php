<?php
namespace GoEvaCom\Integration\Test\Unit\Model;

use GoEvaCom\Integration\Model\DeliveryNotes;
use Magento\Checkout\Model\Session;
use Magento\Framework\Filter\FilterManager;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteIdMask;
use Magento\Quote\Model\QuoteIdMaskFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The checkout "Delivery Instructions" field: saved on the quote (sanitized,
 * truncated to the column limit), for the logged-in customer's session quote
 * or a guest's masked cart id. The endpoint never throws: it reports success
 * or failure as a boolean.
 */
class DeliveryNotesTest extends TestCase
{
    /** @var DeliveryNotes */
    private $deliveryNotes;

    /** @var \PHPUnit\Framework\MockObject\MockObject|CartRepositoryInterface */
    private $cartRepository;

    /** @var \PHPUnit\Framework\MockObject\MockObject|Session */
    private $checkoutSession;

    /** @var \PHPUnit\Framework\MockObject\MockObject|QuoteIdMask */
    private $quoteIdMask;

    /** @var \PHPUnit\Framework\MockObject\MockObject|Quote */
    private $quote;

    protected function setUp(): void
    {
        $this->cartRepository = $this->createMock(CartRepositoryInterface::class);
        $this->checkoutSession = $this->createMock(Session::class);

        $this->quote = $this->createMock(Quote::class);
        $this->quote->method('getId')->willReturn(55);

        $this->quoteIdMask = $this->getMockBuilder(QuoteIdMask::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['load'])
            ->addMethods(['getQuoteId'])
            ->getMock();
        $this->quoteIdMask->method('load')->willReturnSelf();

        $quoteIdMaskFactory = $this->createMock(QuoteIdMaskFactory::class);
        $quoteIdMaskFactory->method('create')->willReturn($this->quoteIdMask);

        // FilterManager resolves filters through __call; expose stripTags.
        $filter = $this->getMockBuilder(FilterManager::class)
            ->disableOriginalConstructor()
            ->addMethods(['stripTags'])
            ->getMock();
        $filter->method('stripTags')->willReturnCallback(
            function ($value) {
                return strip_tags((string)$value);
            }
        );

        $this->deliveryNotes = new DeliveryNotes(
            $this->cartRepository,
            $this->checkoutSession,
            $quoteIdMaskFactory,
            $this->createMock(LoggerInterface::class),
            $filter
        );
    }

    public function testCustomerInstructionsAreSanitizedAndSavedOnTheSessionQuote()
    {
        $this->checkoutSession->method('getQuote')->willReturn($this->quote);
        $this->quote->expects($this->once())->method('setData')
            ->with(DeliveryNotes::COLUMN_NAME, 'Ring twice alert(1)');
        $this->cartRepository->expects($this->once())->method('save')->with($this->quote);

        $saved = $this->deliveryNotes->saveForCustomer('Ring twice <script>alert(1)</script>');

        $this->assertTrue($saved);
    }

    public function testInstructionsAreTruncatedToTheColumnLimit()
    {
        $this->checkoutSession->method('getQuote')->willReturn($this->quote);

        $savedValue = null;
        $this->quote->method('setData')->willReturnCallback(
            function ($key, $value) use (&$savedValue) {
                $savedValue = $value;
            }
        );

        $this->deliveryNotes->saveForCustomer(str_repeat('x', 5000));

        $this->assertSame(1024, mb_strlen($savedValue));
    }

    public function testNoActiveSessionQuoteReportsFailure()
    {
        $emptyQuote = $this->createMock(Quote::class);
        $emptyQuote->method('getId')->willReturn(null);
        $this->checkoutSession->method('getQuote')->willReturn($emptyQuote);
        $this->cartRepository->expects($this->never())->method('save');

        $this->assertFalse($this->deliveryNotes->saveForCustomer('Ring twice'));
    }

    public function testGuestInstructionsResolveTheMaskedCartId()
    {
        $this->quoteIdMask->method('getQuoteId')->willReturn(55);
        $this->cartRepository->method('getActive')->with(55)->willReturn($this->quote);
        $this->cartRepository->expects($this->once())->method('save')->with($this->quote);

        $this->assertTrue($this->deliveryNotes->saveForGuest('masked-cart-id', 'Ring twice'));
    }

    public function testUnknownMaskedCartIdReportsFailure()
    {
        $this->quoteIdMask->method('getQuoteId')->willReturn(null);
        $this->cartRepository->expects($this->never())->method('save');

        $this->assertFalse($this->deliveryNotes->saveForGuest('bogus-id', 'Ring twice'));
    }

    public function testSaveErrorsAreReportedAsFalseNeverThrown()
    {
        $this->checkoutSession->method('getQuote')->willThrowException(new \Exception('session gone'));

        $this->assertFalse($this->deliveryNotes->saveForCustomer('Ring twice'));
    }
}
