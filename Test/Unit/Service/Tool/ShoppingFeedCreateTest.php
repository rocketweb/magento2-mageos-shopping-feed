<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Test\Unit\Service\Tool;

use MagoAssistant\MageosShoppingFeed\Model\FeedCreator;
use MagoAssistant\MageosShoppingFeed\Service\Tool\ShoppingFeedCreate;
use MagoAssistant\MageosShoppingFeed\Test\Unit\ClassificationAssertions;
use MagoAssistant\MageosShoppingFeed\Model\ToolInputException;
use Magento\Framework\Module\Manager as ModuleManager;
use MagoAssistant\Mago\Api\Tool\IrreversibleToolInterface;
use MagoAssistant\Mago\Api\Tool\ValidatingToolInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ShoppingFeedCreateTest extends TestCase
{
    use ClassificationAssertions;

    private const INPUT = [
        'name' => 'Meta slow cookers',
        'type' => 'meta_catalog',
        'store' => 'wands',
        'output_format' => 'default',
        'category_filter' => 'include',
        'category_ids' => [42],
    ];

    private const RESULT = [
        'created' => true,
        'id' => 17,
        'name' => 'Meta slow cookers',
        'type' => 'meta_catalog',
        'type_label' => 'Meta Catalog',
        'store_id' => 3,
        'store_code' => 'wands',
        'store_name' => 'WANDS',
        'status' => 'disabled',
        'output_format' => 'delimited',
        'file_name' => 'meta_catalog_17.tsv',
        'category_filter' => 'include',
        'categories' => [['id' => 42, 'name' => 'Slow Cookers']],
        'include_subcategories' => true,
        'subcategory_count' => 2,
        'column_count' => 23,
        'admin_url' => 'https://example.test/admin/mageos_shopping_feed/feed/edit/id/17/key/abc/',
    ];

    public function testDeclaresAWriteToolGuardedByTheSaveFeedResource(): void
    {
        $tool = $this->tool($this->createStub(FeedCreator::class));

        $this->assertSame('shopping_feed_create', $tool->getName());
        $this->assertSame('MageOS_ShoppingFeed::save', $tool->getMagentoAcl());
        $this->assertSame('MageOS_ShoppingFeed::save', $tool->getMagentoAcl(self::INPUT));
        $this->assertFalse($tool->isReadOnly(), 'A write asks the admin to confirm in the panel.');
        $this->assertFalse($tool->isReadOnlyAction(self::INPUT));
        $this->assertFalse($tool->isReadOnlyAction([]));
        $this->assertInstanceOf(ValidatingToolInterface::class, $tool);
        $this->assertNotInstanceOf(IrreversibleToolInterface::class, $tool);
    }

    public function testOffersOnlyTheParametersOfADisabledUnscheduledFeed(): void
    {
        $schema = $this->tool($this->createStub(FeedCreator::class))->getParameterSchema();

        $this->assertSame(
            ['name', 'type', 'store', 'output_format', 'category_filter', 'category_ids', 'include_subcategories'],
            array_keys($schema['properties'])
        );
        $this->assertSame(['name', 'type', 'store'], $schema['required']);
        $this->assertSame(['default', 'delimited', 'xml'], $schema['properties']['output_format']['enum']);
        $this->assertSame(['none', 'include', 'exclude'], $schema['properties']['category_filter']['enum']);
    }

    public function testIsUnavailableWhenTheFeedModuleIsDisabled(): void
    {
        $moduleManager = $this->createStub(ModuleManager::class);
        $moduleManager->method('isEnabled')->willReturn(false);
        $tool = new ShoppingFeedCreate(
            $moduleManager,
            $this->createStub(LoggerInterface::class),
            $this->createStub(FeedCreator::class)
        );

        $this->assertFalse($tool->isAvailable());
    }

    public function testCreatesTheFeedAndClassifiesEveryField(): void
    {
        $creator = $this->createMock(FeedCreator::class);
        $creator->expects($this->once())->method('create')->with(self::INPUT)->willReturn(self::RESULT);
        $tool = $this->tool($creator);

        $this->assertSame(self::RESULT, $tool->execute(self::INPUT));
        $this->assertResultIsClassified($tool->getFieldClassification(), self::RESULT);
    }

    public function testExplainsARejectedFeed(): void
    {
        $creator = $this->createStub(FeedCreator::class);
        $creator->method('create')
            ->willThrowException(new ToolInputException(__('Invalid XML element name: review average.')));

        $this->assertSame(
            ['error' => 'Invalid XML element name: review average.'],
            $this->tool($creator)->execute(self::INPUT)
        );
    }

    public function testRefusesInvalidInputBeforeTheAdminIsAskedToConfirm(): void
    {
        $creator = $this->createMock(FeedCreator::class);
        $creator->expects($this->once())
            ->method('prepare')
            ->with(self::INPUT)
            ->willThrowException(new ToolInputException(__('Store view "wands" was not found.')));
        $creator->expects($this->never())->method('create');

        $this->assertSame(
            ['error' => 'Store view "wands" was not found.'],
            $this->tool($creator)->findRefusal(self::INPUT)
        );
    }

    public function testDoesNotRefuseValidInput(): void
    {
        $creator = $this->createMock(FeedCreator::class);
        $creator->expects($this->once())->method('prepare')->with(self::INPUT)->willReturn([]);
        $creator->expects($this->never())->method('create');

        $this->assertNull($this->tool($creator)->findRefusal(self::INPUT));
    }

    private function tool(FeedCreator $creator): ShoppingFeedCreate
    {
        return new ShoppingFeedCreate(
            $this->createStub(ModuleManager::class),
            $this->createStub(LoggerInterface::class),
            $creator
        );
    }
}
