<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Test\Unit\Service\Tool;

use MagoAssistant\MageosShoppingFeed\Model\FeedTypeCatalog;
use MagoAssistant\MageosShoppingFeed\Service\Tool\ShoppingFeedTypes;
use MagoAssistant\MageosShoppingFeed\Test\Unit\ClassificationAssertions;
use MagoAssistant\MageosShoppingFeed\Model\ToolInputException;
use Magento\Framework\Module\Manager as ModuleManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ShoppingFeedTypesTest extends TestCase
{
    use ClassificationAssertions;

    private const TYPES = [[
        'type' => 'meta_catalog',
        'label' => 'Meta Catalog',
        'description' => 'TSV catalog for Meta.',
        'default_format' => 'delimited',
        'formats' => ['delimited', 'xml'],
        'default_file_name' => 'meta_catalog_%s.tsv',
        'default_columns' => [['column' => 'id', 'source' => 'directive_id']],
    ]];

    public function testDeclaresAReadOnlyToolGuardedByTheFeedGridResource(): void
    {
        $tool = $this->tool($this->createStub(FeedTypeCatalog::class));

        $this->assertSame('shopping_feed_types', $tool->getName());
        $this->assertSame('MageOS_ShoppingFeed::grid', $tool->getMagentoAcl());
        $this->assertTrue($tool->isReadOnly());
        $this->assertTrue($tool->isReadOnlyAction(['type' => 'meta_catalog']));
        $this->assertSame(['type'], array_keys($tool->getParameterSchema()['properties']));
        $this->assertArrayNotHasKey('required', $tool->getParameterSchema());
    }

    public function testIsUnavailableWhenTheFeedModuleIsDisabled(): void
    {
        $moduleManager = $this->createStub(ModuleManager::class);
        $moduleManager->method('isEnabled')->willReturn(false);
        $tool = new ShoppingFeedTypes(
            $moduleManager,
            $this->createStub(LoggerInterface::class),
            $this->createStub(FeedTypeCatalog::class)
        );

        $this->assertFalse($tool->isAvailable());
    }

    public function testReturnsAllTypesWithoutAFilter(): void
    {
        $catalog = $this->createMock(FeedTypeCatalog::class);
        $catalog->expects($this->once())->method('getTypes')->with('')->willReturn(self::TYPES);
        $tool = $this->tool($catalog);

        $result = $tool->execute([]);

        $this->assertSame(['types' => self::TYPES], $result);
        $this->assertResultIsClassified($tool->getFieldClassification(), $result);
    }

    public function testPassesTheTrimmedTypeFilter(): void
    {
        $catalog = $this->createMock(FeedTypeCatalog::class);
        $catalog->expects($this->once())->method('getTypes')->with('meta_catalog')->willReturn(self::TYPES);

        $this->tool($catalog)->execute(['type' => ' meta_catalog ']);
    }

    public function testRejectsATypeFilterThatIsNotAString(): void
    {
        $catalog = $this->createMock(FeedTypeCatalog::class);
        $catalog->expects($this->never())->method('getTypes');

        $result = $this->tool($catalog)->execute(['type' => ['meta_catalog']]);
        $this->assertArrayHasKey('error', $result);
    }

    public function testExplainsAnUnknownType(): void
    {
        $catalog = $this->createStub(FeedTypeCatalog::class);
        $catalog->method('getTypes')->willThrowException(new ToolInputException(__('Unknown feed type "x".')));

        $this->assertSame(['error' => 'Unknown feed type "x".'], $this->tool($catalog)->execute(['type' => 'x']));
    }

    private function tool(FeedTypeCatalog $catalog): ShoppingFeedTypes
    {
        return new ShoppingFeedTypes(
            $this->createStub(ModuleManager::class),
            $this->createStub(LoggerInterface::class),
            $catalog
        );
    }
}
