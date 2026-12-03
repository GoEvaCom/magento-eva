<?php
namespace GoEvaCom\Integration\Model\Config\Backend;

use GoEvaCom\Integration\Helper\IntegrationManager;
use Magento\Config\Model\Config\Backend\Encrypted;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\ValidatorException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

/**
 * Validates the Eva API token on save (read-only API call; nothing is
 * registered or modified on Eva's side), then stores it encrypted.
 */
class TokenValidator extends Encrypted
{
    protected $helper;

    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        EncryptorInterface $encryptor,
        IntegrationManager $helper,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        $this->helper = $helper;
        parent::__construct(
            $context,
            $registry,
            $config,
            $cacheTypeList,
            $encryptor,
            $resource,
            $resourceCollection,
            $data
        );
    }

    public function beforeSave()
    {
        $value = (string)$this->getValue();

        // All asterisks = the obscured placeholder of an untouched field; the parent keeps the saved token.
        if ($value !== '' && !preg_match('/^\*+$/', $value) && $this->isValueChanged()) {
            $isLive = $this->getField() === 'prodtoken';

            try {
                $this->helper->validateToken($value, $isLive);
            } catch (\Exception $e) {
                throw new ValidatorException(__('Unable to validate the Eva API token: %1', $e->getMessage()));
            }
        }

        parent::beforeSave();

        return $this;
    }
}
