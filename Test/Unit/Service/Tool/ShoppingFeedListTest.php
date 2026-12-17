<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Test\Unit\Service\Tool;

use MagoAssistant\MageosShoppingFeed\Model\FeedList;
use MagoAssistant\MageosShoppingFeed\Service\Tool\ShoppingFeedList;
use MagoAssistant\MageosShoppingFeed\Test\Unit\ClassificationAssertions;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager as ModuleManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ShoppingFeedListTest extends TestCase
{
    use ClassificationAssertions;

    private const RESULT = [
        'total' => 1,
        'truncated' => false,
        'feeds' => [[
            'id' => 3,
            'name' => 'Meta',
            'type' => 'meta_catalog',
            'type_label' => 'Meta Catalog',
            'store_id' => 1,
            'store_code' => 'default',
            'store_name' => 'Default Store View',
            'status' => 'completed',
            'file_url' => 'https://example.test/media/mageos-shopping-feed/meta_catalog_3.tsv',
            'rows_exported' => 12,
            'generated_at' => '11/18/26, 3:51 PM',
            'updated_at' => '2026-11-18 23:51:59',
        ]],
    ];

    public function testDeclaresAReadOnlyToolGuardedByTheFeedGridResource(): void
    {
        $tool = $this->tool($this->createStub(FeedList::class));

        $this->assertSame('shopping_feed_list', $tool->getName());
        $this->assertSame('MageOS_ShoppingFeed::grid', $tool->getMagentoAcl());
        $this->assertTrue($tool->isReadOnly());
        $this->assertTrue($tool->isReadOnlyAction([]));
        $this->assertNotSame('', $tool->getDescription());
        $this->assertSame('object', $tool->getParameterSchema()['type']);
        $this->assertSame([], $tool->getParameterSchema()['properties']);
    }

    public function testIsAvailableOnlyWhileTheFeedModuleIsEnabled(): void
    {
        $moduleManager = $this->createMock(ModuleManager::class);
        $moduleManager->expects($this->exactly(2))
            ->method('isEnabled')
            ->with('MageOS_ShoppingFeed')
            ->willReturnOnConsecutiveCalls(true, false);
        $tool = new ShoppingFeedList(
            $moduleManager,
            $this->createStub(LoggerInterface::class),
            $this->createStub(FeedList::class)
        );

        $this->assertTrue($tool->isAvailable());
        $this->assertFalse($tool->isAvailable());
    }

    public function testReturnsTheFeedsAndClassifiesEveryField(): void
    {
        $feedList = $this->createStub(FeedList::class);
        $feedList->method('getFeeds')->willReturn(self::RESULT);
        $tool = $this->tool($feedList);

        $this->assertSame(self::RESULT, $tool->execute([]));
        $this->assertResultIsClassified($tool->getFieldClassification(), self::RESULT);
    }

    public function testDoesNotForwardThirdPartyLocalizedErrors(): void
    {
        $feedList = $this->createStub(FeedList::class);
        $feedList->method('getFeeds')->willThrowException(new LocalizedException(__('Private upstream details.')));

        $this->assertStringNotContainsString('Private upstream details.', $this->tool($feedList)->execute([])['error']);
    }

    public function testLogsAnUnexpectedFailureWithoutLeakingIt(): void
    {
        $exception = new \RuntimeException('SQLSTATE[42S02] at /var/www/secret/path');
        $feedList = $this->createStub(FeedList::class);
        $feedList->method('getFeeds')->willThrowException($exception);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('critical')->with($exception);
        $tool = new ShoppingFeedList($this->createStub(ModuleManager::class), $logger, $feedList);

        $result = $tool->execute([]);

        $this->assertSame(['error'], array_keys($result));
        $this->assertStringNotContainsString('SQLSTATE', $result['error']);
        $this->assertStringNotContainsString('/var/www', $result['error']);
    }

    private function tool(FeedList $feedList): ShoppingFeedList
    {
        return new ShoppingFeedList(
            $this->createStub(ModuleManager::class),
            $this->createStub(LoggerInterface::class),
            $feedList
        );
    }
}
