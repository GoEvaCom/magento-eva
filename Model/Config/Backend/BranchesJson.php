<?php
namespace GoEvaCom\Integration\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\ValidatorException;

/**
 * Validates the Branch Definitions JSON on save, so configuration mistakes
 * surface in the admin instead of silently disabling express delivery.
 */
class BranchesJson extends Value
{
    public function beforeSave()
    {
        $value = trim((string)$this->getValue());
        if ($value === '') {
            return parent::beforeSave();
        }

        $decoded = json_decode($value, true);
        if (!is_array($decoded)) {
            throw new ValidatorException(__(
                'Branch Definitions must be a valid JSON object mapping a branch id to its definition: %1',
                json_last_error_msg()
            ));
        }

        foreach ($decoded as $id => $branch) {
            if (!is_array($branch) || empty($branch['address'])) {
                throw new ValidatorException(__(
                    'Branch "%1" must be an object defining at least an "address".',
                    $id
                ));
            }
        }

        return parent::beforeSave();
    }
}
