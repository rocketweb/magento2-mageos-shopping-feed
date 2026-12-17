<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Test\Unit\Service\Tool;

use MagoAssistant\MageosShoppingFeed\Model\FeedCreator;
use MagoAssistant\MageosShoppingFeed\Model\FeedList;
use MagoAssistant\MageosShoppingFeed\Model\FeedTestRun;
use MagoAssistant\MageosShoppingFeed\Model\FeedTypeCatalog;
use MagoAssistant\MageosShoppingFeed\Service\Tool\ShoppingFeedCreate;
use MagoAssistant\MageosShoppingFeed\Service\Tool\ShoppingFeedList;
use MagoAssistant\MageosShoppingFeed\Service\Tool\ShoppingFeedTest;
use MagoAssistant\MageosShoppingFeed\Service\Tool\ShoppingFeedTypes;
use Magento\Framework\Module\Manager as ModuleManager;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Mago's own registry, given the four tools as di.xml gives them.
 */
class RegistryAvailabilityTest extends TestCase
{
    public function testRegistryListsTheToolsWhileTheFeedModuleIsEnabled(): void
    {
        $registry = new ToolRegistry(null, $this->tools(true));

        $this->assertSame(
            ['shopping_feed_list', 'shopping_feed_types', 'shopping_feed_create', 'shopping_feed_test'],
            array_keys($registry->getAllTools())
        );
        $this->assertNotNull($registry->getToolByName('shopping_feed_create'));
    }

    public function testRegistryDropsTheToolsWhenTheFeedModuleIsDisabled(): void
    {
        $registry = new ToolRegistry(null, $this->tools(false));

        $this->assertSame([], $registry->getAllTools());
        $this->assertNull($registry->getToolByName('shopping_feed_create'));
    }

    public function testDiNamesMatchTheToolNames(): void
    {
        foreach ($this->tools(true) as $diName => $tool) {
            $this->assertSame($diName, $tool->getName());
        }
        $di = (string)file_get_contents(dirname(__DIR__, 4) . '/etc/di.xml');
        foreach (array_keys($this->tools(true)) as $diName) {
            $this->assertStringContainsString('<item name="' . $diName . '"', $di);
        }
        $this->assertSame(4, substr_count($di, '\Proxy</argument>'), 'Every feed dependency is lazy.');
    }

    private function tools(bool $feedModuleEnabled): array
    {
        $moduleManager = $this->createStub(ModuleManager::class);
        $moduleManager->method('isEnabled')->willReturn($feedModuleEnabled);
        $logger = $this->createStub(LoggerInterface::class);

        return [
            'shopping_feed_list' => new ShoppingFeedList($moduleManager, $logger, $this->createStub(FeedList::class)),
            'shopping_feed_types' => new ShoppingFeedTypes(
                $moduleManager,
                $logger,
                $this->createStub(FeedTypeCatalog::class)
            ),
            'shopping_feed_create' => new ShoppingFeedCreate(
                $moduleManager,
                $logger,
                $this->createStub(FeedCreator::class)
            ),
            'shopping_feed_test' => new ShoppingFeedTest(
                $moduleManager,
                $logger,
                $this->createStub(FeedTestRun::class)
            ),
        ];
    }
}
