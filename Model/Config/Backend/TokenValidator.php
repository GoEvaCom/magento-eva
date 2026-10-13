<?php
namespace GoEvaCom\Integration\Model\Config\Backend;

use GoEvaCom\Integration\Helper\IntegrationManager;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\ValidatorException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;

/**
 * Validates the Eva API token on save (read-only API call; nothing is
 * registered or modified on Eva's side). The token stays a plain
 * admin-editable configuration value.
 */
class TokenValidator extends Value
{
    protected $helper;

    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        IntegrationManager $helper,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        $this->helper = $helper;
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    public function beforeSave()
    {
        $value = $this->getValue();

        if (!empty($value) && $this->isValueChanged()) {
            $isLive = $this->getField() === 'prodtoken';

            try {
                $this->helper->validateToken($value, $isLive);
            } catch (\Exception $e) {
                throw new ValidatorException(__('Unable to validate the Eva API token: %1', $e->getMessage()));
            }
        }

        return parent::beforeSave();
    }
}
