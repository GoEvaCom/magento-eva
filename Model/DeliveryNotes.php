<?php
namespace GoEvaCom\Integration\Model;

use GoEvaCom\Integration\Api\DeliveryNotesInterface;
use Magento\Checkout\Model\Session;
use Magento\Framework\Filter\FilterManager;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\QuoteIdMaskFactory;
use Psr\Log\LoggerInterface;

/**
 * Saves the customer's delivery instructions on the quote
 * (quote.eva_delivery_note), from the checkout shipping step (see
 * view/frontend/web/js/view/checkout/shipping/delivery-notes.js). The note is
 * copied to the order at booking time and sent to Eva as the ride's
 * order_note, where the driver sees it.
 */
class DeliveryNotes implements DeliveryNotesInterface
{
    const COLUMN_NAME = 'eva_delivery_note';

    private $cartRepository;
    private $checkoutSession;
    private $quoteIdMaskFactory;
    private $logger;
    private $filter;

    public function __construct(
        CartRepositoryInterface $cartRepository,
        Session $checkoutSession,
        QuoteIdMaskFactory $quoteIdMaskFactory,
        LoggerInterface $logger,
        FilterManager $filter
    ) {
        $this->cartRepository = $cartRepository;
        $this->checkoutSession = $checkoutSession;
        $this->quoteIdMaskFactory = $quoteIdMaskFactory;
        $this->logger = $logger;
        $this->filter = $filter;
    }

    /**
     * @inheritDoc
     */
    public function saveForCustomer($deliveryInstructions)
    {
        try {
            $quote = $this->checkoutSession->getQuote();
            if (!$quote || !$quote->getId()) {
                return false;
            }

            return $this->saveOnQuote($quote, $deliveryInstructions);
        } catch (\Exception $e) {
            $this->logger->error('Eva Delivery: could not save delivery instructions: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @inheritDoc
     */
    public function saveForGuest($cartId, $deliveryInstructions)
    {
        try {
            $quoteIdMask = $this->quoteIdMaskFactory->create()->load($cartId, 'masked_id');
            if (!$quoteIdMask->getQuoteId()) {
                return false;
            }

            $quote = $this->cartRepository->getActive($quoteIdMask->getQuoteId());

            return $this->saveOnQuote($quote, $deliveryInstructions);
        } catch (\Exception $e) {
            $this->logger->error('Eva Delivery: could not save guest delivery instructions: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @param \Magento\Quote\Api\Data\CartInterface $quote
     * @param string $deliveryInstructions
     * @return bool
     */
    private function saveOnQuote($quote, $deliveryInstructions)
    {
        $quote->setData(self::COLUMN_NAME, $this->sanitize($deliveryInstructions));
        $this->cartRepository->save($quote);

        return true;
    }

    /**
     * Strip tags and enforce the 1024-char database column limit.
     *
     * @param string $deliveryInstructions
     * @return string
     */
    private function sanitize($deliveryInstructions)
    {
        $deliveryInstructions = $this->filter->stripTags((string)$deliveryInstructions);

        return mb_substr($deliveryInstructions, 0, 1024);
    }
}
