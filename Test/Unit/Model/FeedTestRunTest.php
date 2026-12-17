<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Test\Unit\Model;

use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\FeedFactory;
use MageOS\ShoppingFeed\Model\Generator;
use MageOS\ShoppingFeed\Model\Generator\Factory as GeneratorFactory;
use MageOS\ShoppingFeed\Model\Logger as FeedLogger;
use MageOS\ShoppingFeed\Model\Logger\Handler\MemoryStream;
use MageOS\ShoppingFeed\Model\Logger\Handler\MemoryStreamFactory;
use MagoAssistant\MageosShoppingFeed\Model\FeedTestRun;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

// The shared doubles carry expectations only in the tests that assert on calls.
#[AllowMockObjectsWithoutExpectations]
class FeedTestRunTest extends TestCase
{
    /**
     * @var FeedLogger&MockObject
     */
    private MockObject $feedLogger;

    /**
     * @var GeneratorFactory&MockObject
     */
    private MockObject $generatorFactory;

    protected function setUp(): void
    {
        $this->feedLogger = $this->createMock(FeedLogger::class);
        $this->generatorFactory = $this->createMock(GeneratorFactory::class);
    }

    public function testReturnsRowCountRowsAndLogLines(): void
    {
        $generator = $this->createMock(Generator::class);
        $generator->expects($this->once())->method('run');
        $generator->method('getTestOutput')->willReturn([[
            ['label' => 'id', 'value' => '42'],
            ['label' => 'description', 'value' => str_repeat('a', 400)],
            ['label' => 'sale_price', 'value' => null],
        ]]);
        $feed = $this->feed(17);
        $this->generatorFactory->expects($this->once())
            ->method('create')
            ->with($feed, null, 'SC-100')
            ->willReturn($generator);
        $handler = $this->handler("[15:45:28]: START META_CATALOG FEED #17\n\n[15:45:28]: FINISHED\n");
        $this->expectHandlerRestored();

        $result = $this->testRun($feed, 7, $handler)->run(17, 'SC-100');

        $this->assertSame(17, $result['feed_id']);
        $this->assertSame('Meta slow cookers', $result['feed_name']);
        $this->assertSame('SC-100', $result['sku']);
        $this->assertSame(1, $result['row_count']);
        $this->assertFalse($result['rows_truncated']);
        $this->assertSame(['column' => 'id', 'value' => '42'], $result['rows'][0][0]);
        $this->assertSame(str_repeat('a', FeedTestRun::MAX_VALUE_LENGTH) . '…', $result['rows'][0][1]['value']);
        $this->assertSame('', $result['rows'][0][2]['value']);
        $this->assertSame(
            ['[15:45:28]: START META_CATALOG FEED #17', '[15:45:28]: FINISHED'],
            $result['log_lines']
        );
        $this->assertFalse($result['log_truncated']);
    }

    public function testReportsAProductTheFeedLeavesOut(): void
    {
        $generator = $this->createStub(Generator::class);
        $generator->method('getTestOutput')->willReturn([]);
        $this->generatorFactory->method('create')->willReturn($generator);
        $handler = $this->handler('[15:45:29]: Skipped product(s) [42] - product selection conditions did not match.');

        $result = $this->testRun($this->feed(17), 42, $handler)->run(17, '24-WG01');

        $this->assertSame(0, $result['row_count']);
        $this->assertSame([], $result['rows']);
        $this->assertStringContainsString('conditions did not match', $result['log_lines'][0]);
    }

    public function testCapsRowsAndKeepsTheLastLogLines(): void
    {
        $row = [['label' => 'id', 'value' => '1']];
        $generator = $this->createStub(Generator::class);
        $generator->method('getTestOutput')->willReturn(array_fill(0, FeedTestRun::MAX_ROWS + 3, $row));
        $this->generatorFactory->method('create')->willReturn($generator);
        $lines = array_map(static fn (int $n): string => 'line ' . $n, range(1, FeedTestRun::MAX_LOG_LINES + 10));

        $result = $this->testRun($this->feed(17), 7, $this->handler(implode("\n", $lines)))->run(17, 'MH01');

        $this->assertSame(FeedTestRun::MAX_ROWS + 3, $result['row_count']);
        $this->assertCount(FeedTestRun::MAX_ROWS, $result['rows']);
        $this->assertTrue($result['rows_truncated']);
        $this->assertCount(FeedTestRun::MAX_LOG_LINES, $result['log_lines']);
        $this->assertTrue($result['log_truncated']);
        $this->assertSame('line ' . (FeedTestRun::MAX_LOG_LINES + 10), end($result['log_lines']));
    }

    public function testRejectsAnUnknownFeedWithoutGenerating(): void
    {
        $this->generatorFactory->expects($this->never())->method('create');
        $this->feedLogger->expects($this->never())->method('resetHandler');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Feed 9 was not found.');

        $this->testRun($this->feed(null), 7, $this->handler(''))->run(9, 'SC-100');
    }

    public function testRejectsAnUnknownSkuWithoutGenerating(): void
    {
        $this->generatorFactory->expects($this->never())->method('create');
        $this->feedLogger->expects($this->never())->method('resetHandler');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('No product has the SKU "nope".');

        $this->testRun($this->feed(17), false, $this->handler(''))->run(17, 'nope');
    }

    public function testDetachesTheMemoryHandlerWhenGenerationFails(): void
    {
        $generator = $this->createStub(Generator::class);
        $generator->method('run')->willThrowException(new LocalizedException(__('Invalid rule condition.')));
        $this->generatorFactory->method('create')->willReturn($generator);
        $this->expectHandlerRestored();

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Invalid rule condition.');

        $this->testRun($this->feed(17), 7, $this->handler(''))->run(17, 'SC-100');
    }

    private function expectHandlerRestored(): void
    {
        $original = $this->handler('original');
        $this->feedLogger->method('getHandlers')->willReturn([$original]);
        $calls = 0;
        $this->feedLogger->expects($this->exactly(2))->method('setHandlers')->willReturnCallback(
            function (array $handlers) use (&$calls, $original): FeedLogger {
                if (++$calls === 2) {
                    $this->assertSame([$original], $handlers);
                } else {
                    $this->assertCount(1, $handlers);
                    $this->assertNotSame($original, $handlers[0]);
                }
                return $this->feedLogger;
            }
        );
    }

    private function feed(?int $id): Feed&MockObject
    {
        $feed = $this->createMock(Feed::class);
        $feed->expects($this->once())->method('load')->willReturnSelf();
        $feed->method('getId')->willReturn($id);
        $feed->method('getData')->willReturnCallback(
            static fn (string $key = '') => $key === 'name' ? 'Meta slow cookers' : null
        );

        return $feed;
    }

    private function handler(string $log): MemoryStream
    {
        $handler = $this->createStub(MemoryStream::class);
        $handler->method('getLogContent')->willReturn($log);

        return $handler;
    }

    private function testRun(Feed $feed, int|false $productId, MemoryStream $handler): FeedTestRun
    {
        $feedFactory = $this->createStub(FeedFactory::class);
        $feedFactory->method('create')->willReturn($feed);
        $handlerFactory = $this->createStub(MemoryStreamFactory::class);
        $handlerFactory->method('create')->willReturn($handler);
        $productResource = $this->createStub(ProductResource::class);
        $productResource->method('getIdBySku')->willReturn($productId);

        return new FeedTestRun(
            $feedFactory,
            $this->generatorFactory,
            $this->feedLogger,
            $handlerFactory,
            $productResource
        );
    }
}
