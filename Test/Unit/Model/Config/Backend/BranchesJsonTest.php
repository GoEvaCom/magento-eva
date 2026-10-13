<?php
namespace GoEvaCom\Integration\Test\Unit\Model\Config\Backend;

use GoEvaCom\Integration\Model\Config\Backend\BranchesJson;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\ValidatorException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use PHPUnit\Framework\TestCase;

/**
 * The Branch Definitions JSON is validated on save so configuration mistakes
 * surface in the admin instead of silently disabling express delivery.
 */
class BranchesJsonTest extends TestCase
{
    /** @var BranchesJson */
    private $branchesJson;

    protected function setUp(): void
    {
        $context = $this->createMock(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createMock(ManagerInterface::class));

        $this->branchesJson = new BranchesJson(
            $context,
            $this->createMock(Registry::class),
            $this->createMock(ScopeConfigInterface::class),
            $this->createMock(TypeListInterface::class)
        );
    }

    public function testAValidBranchMapIsAccepted()
    {
        $this->branchesJson->setValue('{"102": {"address": "4320 Route 132", "zones": ["J5C"]}}');

        $this->assertSame($this->branchesJson, $this->branchesJson->beforeSave());
    }

    public function testAnEmptyValueIsAccepted()
    {
        $this->branchesJson->setValue('');

        $this->assertSame($this->branchesJson, $this->branchesJson->beforeSave());
    }

    public function testMalformedJsonIsRejected()
    {
        $this->branchesJson->setValue('{definitely not json');

        $this->expectException(ValidatorException::class);
        $this->expectExceptionMessage('must be a valid JSON object');

        $this->branchesJson->beforeSave();
    }

    public function testABranchWithoutAnAddressIsRejected()
    {
        $this->branchesJson->setValue('{"102": {"zones": ["J5C"]}}');

        $this->expectException(ValidatorException::class);
        $this->expectExceptionMessage('at least an "address"');

        $this->branchesJson->beforeSave();
    }
}
