<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Model;

use MageOS\ShoppingFeed\Model\FeedFactory;
use MageOS\ShoppingFeed\Model\Generator\Factory as GeneratorFactory;
use MageOS\ShoppingFeed\Model\Logger as FeedLogger;
use MageOS\ShoppingFeed\Model\Logger\Handler\MemoryStreamFactory;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Framework\Exception\LocalizedException;

/**
 * The feed form's "Test Feed" for one SKU: the generator in test mode, logging to memory.
 *
 * Test mode writes no feed file, uploads nothing and leaves the feed status alone.
 */
class FeedTestRun
{
    public const MAX_ROWS = 5;
    public const MAX_LOG_LINES = 40;
    public const MAX_VALUE_LENGTH = 300;

    /**
     * @param FeedFactory $feedFactory
     * @param GeneratorFactory $generatorFactory
     * @param FeedLogger $feedLogger
     * @param MemoryStreamFactory $memoryStreamFactory
     * @param ProductResource $productResource
     */
    public function __construct(
        private readonly FeedFactory $feedFactory,
        private readonly GeneratorFactory $generatorFactory,
        private readonly FeedLogger $feedLogger,
        private readonly MemoryStreamFactory $memoryStreamFactory,
        private readonly ProductResource $productResource
    ) {
    }

    /**
     * Generate the feed rows of one SKU without writing the feed
     *
     * @param int $feedId
     * @param string $sku
     * @return array
     * @throws LocalizedException
     */
    public function run(int $feedId, string $sku): array
    {
        $feed = $this->feedFactory->create();
        $feed->load($feedId);
        if (!$feed->getId()) {
            throw new ToolInputException(__('Feed %1 was not found.', $feedId));
        }
        if (!$this->productResource->getIdBySku($sku)) {
            throw new ToolInputException(__('No product has the SKU "%1".', $sku));
        }

        $handler = $this->memoryStreamFactory->create();
        // The generator logs to the shared feed logger; in test mode it keeps only a memory handler.
        $handlers = $this->feedLogger->getHandlers();
        try {
            $this->feedLogger->setHandlers([$handler]);
            $generator = $this->generatorFactory->create($feed, null, $sku);
            $generator->run();
            $rows = (array)$generator->getTestOutput();
            $log = (string)$handler->getLogContent();
        } finally {
            $this->feedLogger->setHandlers($handlers);
        }

        $lines = array_values(array_filter(
            array_map('trim', explode("\n", $log)),
            static fn (string $line): bool => $line !== ''
        ));

        return [
            'feed_id' => (int)$feed->getId(),
            'feed_name' => (string)$feed->getData('name'),
            'sku' => $sku,
            'row_count' => count($rows),
            'rows_truncated' => count($rows) > self::MAX_ROWS,
            'rows' => array_map([$this, 'row'], array_slice(array_values($rows), 0, self::MAX_ROWS)),
            'log_truncated' => count($lines) > self::MAX_LOG_LINES,
            'log_lines' => array_map([$this, 'shorten'], array_slice($lines, -self::MAX_LOG_LINES)),
        ];
    }

    /**
     * One generated row as column and value pairs
     *
     * @param mixed $row
     * @return array
     */
    private function row(mixed $row): array
    {
        $cells = [];
        foreach (is_array($row) ? $row : [] as $cell) {
            if (is_array($cell) && isset($cell['label'])) {
                $value = $cell['value'] ?? '';
                $cells[] = [
                    'column' => (string)$cell['label'],
                    'value' => $this->shorten(is_scalar($value) ? (string)$value : ''),
                ];
            }
        }

        return $cells;
    }

    /**
     * Cut a long value so one description cannot fill the model's context
     *
     * @param string $value
     * @return string
     */
    private function shorten(string $value): string
    {
        return mb_strlen($value) > self::MAX_VALUE_LENGTH
            ? mb_substr($value, 0, self::MAX_VALUE_LENGTH) . '…'
            : $value;
    }
}
