<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Service\Tool;

use MagoAssistant\MageosShoppingFeed\Model\FeedCreator;
use Magento\Framework\Module\Manager as ModuleManager;
use MagoAssistant\Mago\Api\Tool\ValidatingToolInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use Psr\Log\LoggerInterface;

class ShoppingFeedCreate extends AbstractFeedTool implements ValidatingToolInterface
{
    /**
     * @param ModuleManager $moduleManager
     * @param LoggerInterface $logger
     * @param FeedCreator $feedCreator
     */
    public function __construct(
        ModuleManager $moduleManager,
        LoggerInterface $logger,
        private readonly FeedCreator $feedCreator
    ) {
        parent::__construct($moduleManager, $logger);
    }

    /**
     * @inheritdoc
     */
    public function getName(): string
    {
        return 'shopping_feed_create';
    }

    /**
     * @inheritdoc
     */
    public function getDescription(): string
    {
        return 'Create a Mage-OS Shopping Feed product feed from a feed type\'s defaults, for one store'
            . ' view, optionally limited to or excluding categories by ID, with or without their'
            . ' subcategories. The feed is created disabled,'
            . ' with no schedule and no upload destination. Cannot edit, enable, schedule or delete a'
            . ' feed, and cannot change column mappings.';
    }

    /**
     * @inheritdoc
     */
    public function getParameterSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => [
                    'type' => 'string',
                    'description' => 'Feed name as shown in the feed grid.',
                ],
                'type' => [
                    'type' => 'string',
                    'description' => 'Feed type code from shopping_feed_types, e.g. meta_catalog.',
                ],
                'store' => [
                    'type' => 'string',
                    'description' => 'Store view code, ID or exact name.',
                ],
                'output_format' => [
                    'type' => 'string',
                    'enum' => ['default', 'delimited', 'xml'],
                    'description' => 'default keeps the format of the feed type.',
                ],
                'category_filter' => [
                    'type' => 'string',
                    'enum' => ['none', 'include', 'exclude'],
                    'description' => 'include keeps only products assigned to one of category_ids,'
                        . ' exclude drops them, none applies no category filter.',
                ],
                'category_ids' => [
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                    'description' => 'Category IDs for category_filter. Empty when the filter is none.',
                ],
                'include_subcategories' => [
                    'type' => 'boolean',
                    'description' => 'true also matches every subcategory of category_ids, at any depth.'
                        . ' Use it when the admin names a category that has subcategories, because the'
                        . ' filter matches direct assignment only. Default false.',
                ],
            ],
            'required' => ['name', 'type', 'store'],
        ];
    }

    /**
     * @inheritdoc
     */
    public function getMagentoAcl(array $input = []): string
    {
        return 'MageOS_ShoppingFeed::save';
    }

    /**
     * @inheritdoc
     */
    public function isReadOnly(): bool
    {
        return false;
    }

    /**
     * @inheritdoc
     */
    public function getFieldClassification(string $action = ''): array
    {
        return [
            'created' => [PiiClass::PUBLIC],
            'id' => [PiiClass::PUBLIC],
            'name' => [PiiClass::PUBLIC],
            'type' => [PiiClass::PUBLIC],
            'type_label' => [PiiClass::PUBLIC],
            'store_id' => [PiiClass::PUBLIC],
            'store_code' => [PiiClass::PUBLIC],
            'store_name' => [PiiClass::PUBLIC],
            'status' => [PiiClass::PUBLIC],
            'output_format' => [PiiClass::PUBLIC],
            'file_name' => [PiiClass::PUBLIC],
            'category_filter' => [PiiClass::PUBLIC],
            'include_subcategories' => [PiiClass::PUBLIC],
            'subcategory_count' => [PiiClass::PUBLIC],
            'column_count' => [PiiClass::PUBLIC],
            // Tokenised by Mago whatever is declared here, because it embeds the admin secret key.
            'admin_url' => [PiiClass::TOKENISE, 'url'],
        ];
    }

    /**
     * @inheritdoc
     */
    public function getInstructions(): string
    {
        return 'Tell the admin the feed is disabled, has no schedule and no upload destination, and that'
            . ' they enable and schedule it under Catalog > Shopping Feeds. A category filter matches the'
            . ' categories a product is assigned to directly; with include_subcategories the IDs of the'
            . ' subcategories that exist now are added to the filter (subcategory_count says how many),'
            . ' and a subcategory created later is not. Offer to run'
            . ' shopping_feed_test with a SKU.';
    }

    /**
     * Refuse a call the feed module would reject, before the admin is asked to confirm it
     *
     * @param array $input
     * @return array|null
     */
    public function findRefusal(array $input): ?array
    {
        $result = $this->guarded(function () use ($input): array {
            $this->feedCreator->prepare($input);
            return [];
        });

        return isset($result['error']) ? $result : null;
    }

    /**
     * @inheritdoc
     */
    public function execute(array $params): array
    {
        return $this->guarded(fn (): array => $this->feedCreator->create($params));
    }
}
