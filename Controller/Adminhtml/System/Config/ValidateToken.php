<?php
namespace GoEvaCom\Integration\Controller\Adminhtml\System\Config;

use GoEvaCom\Integration\Helper\IntegrationManager;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * Handles the "Validate Token" button in the carrier configuration.
 */
class ValidateToken extends Action
{
    protected $jsonFactory;
    protected $helper;

    public function __construct(
        Context $context,
        JsonFactory $jsonFactory,
        IntegrationManager $helper
    ) {
        $this->jsonFactory = $jsonFactory;
        $this->helper = $helper;
        parent::__construct($context);
    }

    public function execute()
    {
        $result = $this->jsonFactory->create();

        $token = (string)$this->getRequest()->getParam('token');
        $isLive = (bool)$this->getRequest()->getParam('is_live');

        // The obscured field posts asterisks until it is edited: validate the saved token.
        if (preg_match('/^\*+$/', $token)) {
            $token = $this->helper->getApiToken($isLive);
        }

        if (!$token) {
            return $result->setData([
                'success' => false,
                'message' => __('Token is required.'),
            ]);
        }

        try {
            $validation = $this->helper->validateToken($token, $isLive);

            return $result->setData([
                'success' => true,
                'message' => __(
                    'Token is valid! Webhook endpoint to provide to the Eva team: %1',
                    $validation['webhook_url']
                ),
            ]);
        } catch (\Exception $e) {
            return $result->setData([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }
    }

    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed('Magento_Shipping::carriers');
    }
}
