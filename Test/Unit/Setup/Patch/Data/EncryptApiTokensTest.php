<?php
namespace GoEvaCom\Integration\Test\Unit\Setup\Patch\Data;

use GoEvaCom\Integration\Setup\Patch\Data\EncryptApiTokens;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\TestCase;

class EncryptApiTokensTest extends TestCase
{
    /** @var \PHPUnit\Framework\MockObject\MockObject|TypeListInterface */
    private $cacheTypeList;

    /** @var array[] Rows returned for the token paths. */
    private $rows = [];

    /** @var array[] Every update performed, as [columns, where]. */
    private $updates = [];

    /** @var EncryptApiTokens */
    private $patch;

    protected function setUp(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturnCallback(
            function () {
                return $this->rows;
            }
        );
        $connection->method('update')->willReturnCallback(
            function ($table, array $columns, $where) {
                $this->updates[] = [$columns, $where];
                return 1;
            }
        );

        $setup = $this->createMock(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($connection);
        $setup->method('getTable')->willReturnArgument(0);

        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('encrypt')->willReturnCallback(
            function ($value) {
                return '0:3:' . base64_encode($value);
            }
        );

        $this->cacheTypeList = $this->createMock(TypeListInterface::class);

        $this->patch = new EncryptApiTokens($setup, $encryptor, $this->cacheTypeList);
    }

    public function testPlainTextTokensAreEncryptedAndTheConfigCacheIsCleaned()
    {
        $this->rows = [['config_id' => '7', 'value' => 'plain-token']];
        $this->cacheTypeList->expects($this->once())->method('cleanType')->with('config');

        $this->patch->apply();

        $this->assertSame(
            [[['value' => '0:3:' . base64_encode('plain-token')], ['config_id = ?' => 7]]],
            $this->updates
        );
    }

    public function testEncryptedAndEmptyTokensAreLeftUntouched()
    {
        $this->rows = [
            ['config_id' => '7', 'value' => '0:3:AbCd+/=='],
            ['config_id' => '8', 'value' => null],
        ];
        $this->cacheTypeList->expects($this->never())->method('cleanType');

        $this->patch->apply();

        $this->assertSame([], $this->updates);
    }
}
