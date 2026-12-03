<?php
namespace GoEvaCom\Integration\Setup\Patch\Data;

use Magento\Framework\App\Cache\Type\Config as ConfigCache;
use Magento\Framework\App\Cache\TypeListInterface;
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
    private $cacheTypeList;

    public function __construct(
        ModuleDataSetupInterface $moduleDataSetup,
        EncryptorInterface $encryptor,
        TypeListInterface $cacheTypeList
    ) {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->encryptor = $encryptor;
        $this->cacheTypeList = $cacheTypeList;
    }

    public function apply()
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable('core_config_data');

        $select = $connection->select()
            ->from($table, ['config_id', 'value'])
            ->where('path IN (?)', self::TOKEN_PATHS);

        $encrypted = false;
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
            $encrypted = true;
        }

        // setup:upgrade reloads the config before data patches run and does not flush it afterwards.
        if ($encrypted) {
            $this->cacheTypeList->cleanType(ConfigCache::TYPE_IDENTIFIER);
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
