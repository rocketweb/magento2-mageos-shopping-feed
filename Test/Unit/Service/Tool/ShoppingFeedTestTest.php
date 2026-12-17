<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Test\Unit\Service\Tool;

use MagoAssistant\MageosShoppingFeed\Model\FeedTestRun;
use MagoAssistant\MageosShoppingFeed\Service\Tool\ShoppingFeedTest;
use MagoAssistant\MageosShoppingFeed\Test\Unit\ClassificationAssertions;
use MagoAssistant\MageosShoppingFeed\Model\ToolInputException;
use Magento\Framework\Module\Manager as ModuleManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ShoppingFeedTestTest extends TestCase
{
    use ClassificationAssertions;

    private const RESULT = [
        'feed_id' => 17,
        'feed_name' => 'Meta slow cookers',
        'sku' => 'SC-100',
        'row_count' => 1,
        'rows_truncated' => false,
        'rows' => [[['column' => 'id', 'value' => '42'], ['column' => 'title', 'value' => 'Slow Cooker']]],
        'log_truncated' => false,
        'log_lines' => ['[15:45:28]: START META_CATALOG FEED #17'],
    ];

    public function testDeclaresAReadOnlyToolGuardedByTheGenerateFeedResource(): void
    {
        $tool = $this->tool($this->createStub(FeedTestRun::class));

        $this->assertSame('shopping_feed_test', $tool->getName());
        $this->assertSame('MageOS_ShoppingFeed::generate', $tool->getMagentoAcl());
        $this->assertTrue($tool->isReadOnly());
        $this->assertTrue($tool->isReadOnlyAction(['feed_id' => 17, 'sku' => 'SC-100']));
        $this->assertSame(['feed_id', 'sku'], array_keys($tool->getParameterSchema()['properties']));
        $this->assertSame(['feed_id', 'sku'], $tool->getParameterSchema()['required']);
    }

    public function testIsUnavailableWhenTheFeedModuleIsDisabled(): void
    {
        $moduleManager = $this->createStub(ModuleManager::class);
        $moduleManager->method('isEnabled')->willReturn(false);
        $tool = new ShoppingFeedTest(
            $moduleManager,
            $this->createStub(LoggerInterface::class),
            $this->createStub(FeedTestRun::class)
        );

        $this->assertFalse($tool->isAvailable());
    }

    public function testRunsTheTestAndClassifiesEveryField(): void
    {
        $testRun = $this->createMock(FeedTestRun::class);
        $testRun->expects($this->once())->method('run')->with(17, 'SC-100')->willReturn(self::RESULT);
        $tool = $this->tool($testRun);

        $this->assertSame(self::RESULT, $tool->execute(['feed_id' => '17', 'sku' => ' SC-100 ']));
        $map = $tool->getFieldClassification();
        $this->assertSame(['tokenise', 'feedvalue'], $map['value']);
        $this->assertSame(['tokenise', 'feedlog'], $map['log_lines']);
        $this->assertResultIsClassified($tool->getFieldClassification(), self::RESULT);
    }

    #[DataProvider('invalidInput')]
    public function testRejectsInvalidInputWithoutRunning(array $params, string $error): void
    {
        $testRun = $this->createMock(FeedTestRun::class);
        $testRun->expects($this->never())->method('run');

        $this->assertSame(['error' => $error], $this->tool($testRun)->execute($params));
    }

    public static function invalidInput(): array
    {
        return [
            'no feed id' => [['sku' => 'SC-100'], 'feed_id must be a positive integer.'],
            'large id' => [['feed_id' => '4294967296', 'sku' => 'X'], 'feed_id must be a positive integer.'],
            'zero feed id' => [['feed_id' => 0, 'sku' => 'SC-100'], 'feed_id must be a positive integer.'],
            'feed id with text' => [['feed_id' => '17 or 1', 'sku' => 'SC-100'], 'feed_id must be a positive integer.'],
            'no sku' => [['feed_id' => 17], 'sku is required.'],
            'blank sku' => [['feed_id' => 17, 'sku' => '  '], 'sku is required.'],
            'sku list' => [['feed_id' => 17, 'sku' => ['SC-100']], 'sku is required.'],
        ];
    }

    public function testExplainsAMissingFeed(): void
    {
        $testRun = $this->createStub(FeedTestRun::class);
        $testRun->method('run')->willThrowException(new ToolInputException(__('Feed 9 was not found.')));

        $this->assertSame(
            ['error' => 'Feed 9 was not found.'],
            $this->tool($testRun)->execute(['feed_id' => 9, 'sku' => 'SC-100'])
        );
    }

    private function tool(FeedTestRun $testRun): ShoppingFeedTest
    {
        return new ShoppingFeedTest(
            $this->createStub(ModuleManager::class),
            $this->createStub(LoggerInterface::class),
            $testRun
        );
    }
}
