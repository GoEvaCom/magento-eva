<?php
namespace GoEvaCom\Integration\Test\Unit\Model\Config\Backend;

use GoEvaCom\Integration\Helper\IntegrationManager;
use GoEvaCom\Integration\Model\Config\Backend\TokenValidator;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\ValidatorException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use PHPUnit\Framework\TestCase;

/**
 * A changed token is validated against the Eva API on save so typos surface
 * immediately, then stored encrypted.
 */
class TokenValidatorTest extends TestCase
{
    /** @var TokenValidator */
    private $tokenValidator;

    /** @var \PHPUnit\Framework\MockObject\MockObject|IntegrationManager */
    private $helper;

    /** @var string|null Token currently stored in configuration. */
    private $storedToken;

    protected function setUp(): void
    {
        $context = $this->createMock(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createMock(ManagerInterface::class));

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            function () {
                return $this->storedToken;
            }
        );

        $this->helper = $this->createMock(IntegrationManager::class);

        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('encrypt')->willReturnCallback(
            function ($value) {
                return '0:3:' . base64_encode($value);
            }
        );

        $this->tokenValidator = new TokenValidator(
            $context,
            $this->createMock(Registry::class),
            $scopeConfig,
            $this->createMock(TypeListInterface::class),
            $encryptor,
            $this->helper
        );
        $this->tokenValidator->setPath('carriers/evadelivery/stagingtoken');
        $this->tokenValidator->setData('field', 'stagingtoken');
    }

    public function testAChangedTokenIsValidatedAgainstTheEvaApi()
    {
        $this->storedToken = 'old-token';
        $this->tokenValidator->setValue('new-token');
        $this->helper->expects($this->once())->method('validateToken')->with('new-token', false);

        $this->tokenValidator->beforeSave();
    }

    public function testAnInvalidTokenBlocksTheSave()
    {
        $this->storedToken = 'old-token';
        $this->tokenValidator->setValue('bad-token');
        $this->helper->method('validateToken')->willThrowException(new \Exception('HTTP 401'));

        $this->expectException(ValidatorException::class);
        $this->expectExceptionMessage('Unable to validate the Eva API token');

        $this->tokenValidator->beforeSave();
    }

    public function testAnUnchangedTokenIsNotRevalidated()
    {
        $this->storedToken = 'same-token';
        $this->tokenValidator->setValue('same-token');
        $this->helper->expects($this->never())->method('validateToken');

        $this->tokenValidator->beforeSave();
    }

    public function testClearingTheTokenIsAllowedWithoutValidation()
    {
        $this->storedToken = 'old-token';
        $this->tokenValidator->setValue('');
        $this->helper->expects($this->never())->method('validateToken');

        $this->tokenValidator->beforeSave();
    }

    public function testTheProductionFieldValidatesAgainstTheProductionEnvironment()
    {
        $this->storedToken = null;
        $this->tokenValidator->setPath('carriers/evadelivery/prodtoken');
        $this->tokenValidator->setData('field', 'prodtoken');
        $this->tokenValidator->setValue('prod-token');
        $this->helper->expects($this->once())->method('validateToken')->with('prod-token', true);

        $this->tokenValidator->beforeSave();
    }

    public function testAValidatedTokenIsStoredEncrypted()
    {
        $this->storedToken = 'old-token';
        $this->tokenValidator->setValue('new-token');

        $this->tokenValidator->beforeSave();

        $this->assertSame('0:3:' . base64_encode('new-token'), $this->tokenValidator->getValue());
        $this->assertTrue($this->tokenValidator->isSaveAllowed());
    }

    public function testTheObscuredPlaceholderKeepsTheSavedToken()
    {
        $this->storedToken = 'old-token';
        $this->tokenValidator->setValue('******');
        $this->helper->expects($this->never())->method('validateToken');

        $this->tokenValidator->beforeSave();

        $this->assertFalse($this->tokenValidator->isSaveAllowed());
    }
}
