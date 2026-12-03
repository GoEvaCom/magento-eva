<?php
namespace GoEvaCom\Integration\Setup\Patch\Data;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Encrypts API tokens that earlier module versions saved as plain text.
 */
class EncryptApiTokens implements DataPatchInterface
{
    private const TOKEN_PATHS = [
        'carriers/evadelivery/prodtoken',
        'carriers/evadelivery/stagingtoken',
    ];

    private $moduleDataSetup;
    private $encryptor;

    public function __construct(
        ModuleDataSetupInterface $moduleDataSetup,
        EncryptorInterface $encryptor
    ) {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->encryptor = $encryptor;
    }

    public function apply()
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable('core_config_data');

        $select = $connection->select()
            ->from($table, ['config_id', 'value'])
            ->where('path IN (?)', self::TOKEN_PATHS);

        foreach ($connection->fetchAll($select) as $row) {
            $value = (string)$row['value'];

            // Eva tokens are alphanumeric; "<key>:<cipher>:<payload>" is already encrypted.
            if ($value === '' || preg_match('/^\d+:\d+:/', $value)) {
                continue;
            }

            $connection->update(
                $table,
                ['value' => $this->encryptor->encrypt($value)],
                ['config_id = ?' => (int)$row['config_id']]
            );
        }

        return $this;
    }

    public static function getDependencies()
    {
        return [];
    }

    public function getAliases()
    {
        return [];
    }
}
