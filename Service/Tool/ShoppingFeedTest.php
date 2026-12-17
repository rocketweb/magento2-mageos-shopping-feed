<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Service\Tool;

use MagoAssistant\MageosShoppingFeed\Model\FeedTestRun;
use Magento\Framework\Module\Manager as ModuleManager;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use Psr\Log\LoggerInterface;

class ShoppingFeedTest extends AbstractFeedTool
{
    /**
     * @param ModuleManager $moduleManager
     * @param LoggerInterface $logger
     * @param FeedTestRun $feedTestRun
     */
    public function __construct(
        ModuleManager $moduleManager,
        LoggerInterface $logger,
        private readonly FeedTestRun $feedTestRun
    ) {
        parent::__construct($moduleManager, $logger);
    }

    /**
     * @inheritdoc
     */
    public function getName(): string
    {
        return 'shopping_feed_test';
    }

    /**
     * @inheritdoc
     */
    public function getDescription(): string
    {
        return 'Run a Mage-OS Shopping Feed test generation for one feed and one product SKU. Returns'
            . ' the number of rows the product produces, the rows and the generation log lines. Writes'
            . ' no feed file and changes no feed status. Does not run a full generation.';
    }

    /**
     * @inheritdoc
     */
    public function getParameterSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'feed_id' => [
                    'type' => 'integer',
                    'description' => 'Feed ID from shopping_feed_list.',
                ],
                'sku' => [
                    'type' => 'string',
                    'description' => 'SKU of the product to test.',
                ],
            ],
            'required' => ['feed_id', 'sku'],
        ];
    }

    /**
     * @inheritdoc
     */
    public function getMagentoAcl(array $input = []): string
    {
        return 'MageOS_ShoppingFeed::generate';
    }

    /**
     * @inheritdoc
     */
    public function getFieldClassification(string $action = ''): array
    {
        return [
            'feed_id' => [PiiClass::PUBLIC],
            'feed_name' => [PiiClass::PUBLIC],
            'sku' => [PiiClass::PUBLIC],
            'row_count' => [PiiClass::PUBLIC],
            'rows_truncated' => [PiiClass::PUBLIC],
            'column' => [PiiClass::PUBLIC],
            'value' => [PiiClass::TOKENISE, 'feedvalue'],
            'log_lines' => [PiiClass::TOKENISE, 'feedlog'],
            'log_truncated' => [PiiClass::PUBLIC],
        ];
    }

    /**
     * @inheritdoc
     */
    public function getInstructions(): string
    {
        return 'A zero row count means no rows were generated. Show the log tokens to the admin for details.'
            . ' Keep value and log tokens intact. Long values are cut with an ellipsis.';
    }

    /**
     * @inheritdoc
     */
    public function execute(array $params): array
    {
        $feedId = $params['feed_id'] ?? null;
        $sku = $params['sku'] ?? null;
        if ((!is_int($feedId) && !(is_string($feedId) && ctype_digit($feedId))) || (int)$feedId < 1
            || (int)$feedId > 4294967295
        ) {
            return ['error' => 'feed_id must be a positive integer.'];
        }
        if ((!is_string($sku) && !is_int($sku)) || trim((string)$sku) === '') {
            return ['error' => 'sku is required.'];
        }

        return $this->guarded(fn (): array => $this->feedTestRun->run((int)$feedId, trim((string)$sku)));
    }
}
