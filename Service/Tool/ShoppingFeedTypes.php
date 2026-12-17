<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Service\Tool;

use MagoAssistant\MageosShoppingFeed\Model\FeedTypeCatalog;
use Magento\Framework\Module\Manager as ModuleManager;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use Psr\Log\LoggerInterface;

class ShoppingFeedTypes extends AbstractFeedTool
{
    /**
     * @param ModuleManager $moduleManager
     * @param LoggerInterface $logger
     * @param FeedTypeCatalog $feedTypes
     */
    public function __construct(
        ModuleManager $moduleManager,
        LoggerInterface $logger,
        private readonly FeedTypeCatalog $feedTypes
    ) {
        parent::__construct($moduleManager, $logger);
    }

    /**
     * @inheritdoc
     */
    public function getName(): string
    {
        return 'shopping_feed_types';
    }

    /**
     * @inheritdoc
     */
    public function getDescription(): string
    {
        return 'List the feed types Mage-OS Shopping Feed can create (Google Shopping, Meta Catalog and'
            . ' others) with the type code, output formats, default file name and default columns.'
            . ' Use it to find the type code before shopping_feed_create.';
    }

    /**
     * @inheritdoc
     */
    public function getParameterSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'type' => [
                    'type' => 'string',
                    'description' => 'A type code such as meta_catalog to return that type alone.'
                        . ' Leave empty for all types.',
                ],
            ],
        ];
    }

    /**
     * @inheritdoc
     */
    public function getMagentoAcl(array $input = []): string
    {
        return 'MageOS_ShoppingFeed::grid';
    }

    /**
     * @inheritdoc
     */
    public function getFieldClassification(string $action = ''): array
    {
        return [
            'type' => [PiiClass::PUBLIC],
            'label' => [PiiClass::PUBLIC],
            'description' => [PiiClass::PUBLIC],
            'default_format' => [PiiClass::PUBLIC],
            'formats' => [PiiClass::PUBLIC],
            'default_file_name' => [PiiClass::PUBLIC],
            'column' => [PiiClass::PUBLIC],
            'source' => [PiiClass::PUBLIC],
        ];
    }

    /**
     * @inheritdoc
     */
    public function getInstructions(): string
    {
        return 'In default_columns, source is the product attribute or the directive that fills the'
            . ' column. %s in default_file_name is replaced with the feed id.';
    }

    /**
     * @inheritdoc
     */
    public function execute(array $params): array
    {
        if (isset($params['type']) && !is_string($params['type'])) {
            return ['error' => 'type must be a feed type code.'];
        }
        $type = trim($params['type'] ?? '');

        return $this->guarded(fn (): array => ['types' => $this->feedTypes->getTypes($type)]);
    }
}
