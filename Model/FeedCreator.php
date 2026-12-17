<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Model;

use MageOS\ShoppingFeed\Model\Feed\Source\Status;
use MageOS\ShoppingFeed\Model\FeedFactory;
use MageOS\ShoppingFeed\Model\ProductSelection\Selection;
use MageOS\ShoppingFeed\Model\ResourceModel\Feed\CollectionFactory as FeedCollectionFactory;
use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Creates a feed the way the Admin feed form does for a new feed, minus everything optional.
 *
 * The feed starts from the type's defaults (Feed::setType()) and is stored with Feed::save(), which
 * runs Feed::validate() and the feed module's save_before validators. No config row is written
 * directly. The feed module's Feed\Converter is not used because it reads the admin session and
 * the registry, which belong to the feed form.
 */
class FeedCreator
{
    public const FILTER_NONE = 'none';
    public const FILTER_INCLUDE = 'include';
    public const FILTER_EXCLUDE = 'exclude';

    private const CREATE_LOCK = 'mago_shopping_feed_create';
    private const MAX_NAME_LENGTH = 255;
    private const MAX_CATEGORIES = 100;
    private const MAX_CONDITION_CATEGORIES = 1000;

    /** Rule operators of the feed's product conditions: "is one of" and "is not one of". */
    private const CATEGORY_OPERATORS = [self::FILTER_INCLUDE => '()', self::FILTER_EXCLUDE => '!()'];

    /**
     * @param FeedFactory $feedFactory
     * @param FeedCollectionFactory $feedCollectionFactory
     * @param FeedTypeCatalog $feedTypes
     * @param StoreManagerInterface $storeManager
     * @param CategoryCollectionFactory $categoryCollectionFactory
     * @param BackendUrl $backendUrl
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        private readonly FeedFactory $feedFactory,
        private readonly FeedCollectionFactory $feedCollectionFactory,
        private readonly FeedTypeCatalog $feedTypes,
        private readonly StoreManagerInterface $storeManager,
        private readonly CategoryCollectionFactory $categoryCollectionFactory,
        private readonly BackendUrl $backendUrl,
        private readonly LockManagerInterface $lockManager
    ) {
    }

    /**
     * Check the input and resolve it to what create() stores
     *
     * @param array $input
     * @return array
     * @throws LocalizedException
     */
    public function prepare(array $input): array
    {
        $name = $this->name($input['name'] ?? null);
        $type = is_string($input['type'] ?? null) ? trim($input['type']) : '';
        if (!$this->feedTypes->has($type)) {
            throw new ToolInputException(__(
                'Unknown feed type "%1". Available types: %2.',
                $type,
                implode(', ', $this->feedTypes->getCodes())
            ));
        }
        $store = $this->store($input['store'] ?? null);
        $format = $this->format($type, $input['output_format'] ?? null);
        $categoryIds = $this->categoryIds($input['category_ids'] ?? []);
        $filter = $this->filter($input['category_filter'] ?? null, $categoryIds);
        $withSubcategories = $this->flag($input['include_subcategories'] ?? false);
        if ($withSubcategories && $categoryIds === []) {
            throw new ToolInputException(__('include_subcategories needs at least one category ID.'));
        }
        $categories = $filter === self::FILTER_NONE ? [] : $this->categories($categoryIds, (int)$store->getId());
        $subcategoryIds = $withSubcategories
            ? $this->subcategoryIds(array_column($categories, 'path'), $categoryIds)
            : [];
        $categories = array_map(
            static fn (array $category): array => ['id' => $category['id'], 'name' => $category['name']],
            $categories
        );

        $existing = $this->feedCollectionFactory->create()->addFieldToFilter('name', $name)->getFirstItem();
        if ($existing->getId()) {
            throw new ToolInputException(__(
                'A feed named "%1" already exists (ID %2). Choose another name.',
                $name,
                $existing->getId()
            ));
        }

        return [
            'name' => $name,
            'type' => $type,
            'store' => $store,
            'format' => $format,
            'filter' => $filter,
            'categories' => $categories,
            'include_subcategories' => $withSubcategories,
            'subcategory_ids' => $subcategoryIds,
        ];
    }

    /**
     * Create the feed: disabled, without schedule or upload destination
     *
     * @param array $input
     * @return array
     * @throws LocalizedException
     */
    public function create(array $input): array
    {
        // The feed table has no unique name key. Serialize add-on saves across DB collations.
        if (!$this->lockManager->lock(self::CREATE_LOCK, 5)) {
            throw new ToolInputException(__('Another feed is being created. Please try again.'));
        }
        try {
            return $this->saveFeed($this->prepare($input));
        } finally {
            $this->lockManager->unlock(self::CREATE_LOCK);
        }
    }

    /**
     * Save the validated settings while holding the create lock.
     *
     * @param array $prepared
     * @return array
     */
    private function saveFeed(array $prepared): array
    {
        /** @var StoreInterface $store */
        $store = $prepared['store'];

        $feed = $this->feedFactory->create();
        $feed->setData('store_id', (int)$store->getId());
        // Loads the type's default config, columns included.
        $feed->setType($prepared['type']);
        $feed->setData('name', $prepared['name']);
        $feed->setData('status', Status::STATUS_DISABLED);
        // The form's default for Google Shopping is 1, which changes storefront markup. Left off here.
        $feed->setData('use_microdata', 0);
        $feed->setData('schedules', []);
        $feed->setData('uploads', []);

        $config = $feed->getConfig();
        // Stored as a list, the shape the feed form submits.
        $config->setData('columns_product_columns', array_values((array)$config->getData('columns_product_columns')));
        $config->setData('output_params_format', $prepared['format']);
        if ($prepared['format'] === FeedTypeCatalog::FORMAT_XML) {
            $config->setData('file_feed', $this->xmlFileName((string)$config->getData('file_feed')));
        }
        if ($prepared['filter'] !== self::FILTER_NONE) {
            $config->setData(Selection::CONFIG_KEY, [
                'aggregator' => 'all',
                'conditions' => [[
                    'attribute' => 'category_ids',
                    'operator' => self::CATEGORY_OPERATORS[$prepared['filter']],
                    'value' => implode(
                        ',',
                        [...array_column($prepared['categories'], 'id'), ...$prepared['subcategory_ids']]
                    ),
                ]],
            ]);
        }

        // Feed::save(), not the resource model: only the model's save() runs Feed::validate().
        $feed->save();
        $feedId = (int)$feed->getId();

        return [
            'created' => true,
            'id' => $feedId,
            'name' => $prepared['name'],
            'type' => $prepared['type'],
            'type_label' => $this->feedTypes->getLabel($prepared['type']),
            'store_id' => (int)$store->getId(),
            'store_code' => (string)$store->getCode(),
            'store_name' => (string)$store->getName(),
            'status' => 'disabled',
            'output_format' => $prepared['format'],
            'file_name' => str_replace('%s', (string)$feedId, (string)$config->getData('file_feed')),
            'category_filter' => $prepared['filter'],
            'categories' => $prepared['categories'],
            'include_subcategories' => $prepared['include_subcategories'],
            'subcategory_count' => count($prepared['subcategory_ids']),
            'column_count' => count((array)$config->getData('columns_product_columns')),
            'admin_url' => $this->backendUrl->getUrl('mageos_shopping_feed/feed/edit', ['id' => $feedId]),
        ];
    }

    /**
     * Validate the feed name
     *
     * @param mixed $value
     * @return string
     * @throws LocalizedException
     */
    private function name(mixed $value): string
    {
        $name = is_string($value) ? trim($value) : '';
        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new ToolInputException(__(
                'A feed name of 1 to %1 characters without control characters is required.',
                self::MAX_NAME_LENGTH
            ));
        }

        return $name;
    }

    /**
     * Resolve a store view by ID, code or exact name
     *
     * @param mixed $value
     * @return StoreInterface
     * @throws LocalizedException
     */
    private function store(mixed $value): StoreInterface
    {
        $needle = is_string($value) || is_int($value) ? mb_strtolower(trim((string)$value)) : '';
        $stores = $this->storeManager->getStores(false);
        $codes = [];
        $byName = [];
        foreach ($stores as $store) {
            $codes[] = (string)$store->getCode();
            if ($needle === '') {
                continue;
            }
            if ($needle === (string)$store->getId() || $needle === mb_strtolower((string)$store->getCode())) {
                return $store;
            }
            if ($needle === mb_strtolower((string)$store->getName())) {
                $byName[] = $store;
            }
        }
        if (count($byName) === 1) {
            return $byName[0];
        }
        if (count($byName) > 1) {
            throw new ToolInputException(__(
                'Several store views are named "%1". Use one of the codes: %2.',
                $value,
                implode(', ', array_map(
                    static fn (StoreInterface $store): string => (string)$store->getCode(),
                    $byName
                ))
            ));
        }

        throw new ToolInputException(__(
            'Store view "%1" was not found. Available store view codes: %2.',
            is_scalar($value) ? (string)$value : '',
            implode(', ', $codes)
        ));
    }

    /**
     * Resolve the output format; empty or "default" keeps the type's own
     *
     * @param string $type
     * @param mixed $value
     * @return string
     * @throws LocalizedException
     */
    private function format(string $type, mixed $value): string
    {
        if ($value !== null && !is_string($value)) {
            throw new ToolInputException(__('Expected text for output_format.'));
        }
        $format = is_string($value) ? mb_strtolower(trim($value)) : '';
        if ($format === '' || $format === 'default') {
            return $this->feedTypes->getDefaultFormat($type);
        }
        $formats = $this->feedTypes->getFormats($type);
        if (!in_array($format, $formats, true)) {
            throw new ToolInputException(__(
                'Output format "%1" is not available for %2. Available formats: %3.',
                $format,
                $type,
                implode(', ', $formats)
            ));
        }

        return $format;
    }

    /**
     * Normalise category IDs to unique positive integers
     *
     * @param mixed $value
     * @return int[]
     * @throws LocalizedException
     */
    private function categoryIds(mixed $value): array
    {
        if (is_string($value) || is_int($value)) {
            $value = array_map('trim', explode(',', (string)$value));
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new ToolInputException(__('category_ids must be a list of category IDs.'));
        }
        $ids = [];
        foreach ($value as $id) {
            if ((!is_int($id) && !(is_string($id) && ctype_digit($id))) || (int)$id < 1
                || (int)$id > 4294967295
            ) {
                throw new ToolInputException(__('category_ids must contain positive integers only.'));
            }
            $ids[(int)$id] = (int)$id;
        }
        if (count($ids) > self::MAX_CATEGORIES) {
            throw new ToolInputException(__('At most %1 category IDs are accepted.', self::MAX_CATEGORIES));
        }

        return array_values($ids);
    }

    /**
     * Resolve the category filter mode against the given IDs
     *
     * @param mixed $value
     * @param int[] $categoryIds
     * @return string
     * @throws LocalizedException
     */
    private function filter(mixed $value, array $categoryIds): string
    {
        if ($value !== null && !is_string($value)) {
            throw new ToolInputException(__('Expected text for category_filter.'));
        }
        $filter = is_string($value) ? mb_strtolower(trim($value)) : '';
        if ($filter === '') {
            return $categoryIds === [] ? self::FILTER_NONE : self::FILTER_INCLUDE;
        }
        if (!in_array($filter, [self::FILTER_NONE, self::FILTER_INCLUDE, self::FILTER_EXCLUDE], true)) {
            throw new ToolInputException(__('category_filter must be none, include or exclude.'));
        }
        if ($filter === self::FILTER_NONE && $categoryIds !== []) {
            throw new ToolInputException(__(
                'category_ids were given but category_filter is none. Use include or exclude, or leave the IDs out.'
            ));
        }
        if ($filter !== self::FILTER_NONE && $categoryIds === []) {
            throw new ToolInputException(__('category_filter %1 needs at least one category ID.', $filter));
        }

        return $filter;
    }

    /**
     * Load the categories, failing on an ID that does not exist
     *
     * @param int[] $categoryIds
     * @param int $storeId
     * @return array
     * @throws LocalizedException
     */
    private function categories(array $categoryIds, int $storeId): array
    {
        $collection = $this->categoryCollectionFactory->create();
        $collection->setStoreId($storeId)
            ->addAttributeToSelect('name')
            ->addFieldToFilter('entity_id', ['in' => $categoryIds]);

        $names = [];
        $paths = [];
        foreach ($collection as $category) {
            $names[(int)$category->getId()] = (string)$category->getName();
            $paths[(int)$category->getId()] = (string)$category->getData('path');
        }
        $missing = array_diff($categoryIds, array_keys($names));
        if ($missing !== []) {
            throw new ToolInputException(__('Category IDs not found: %1.', implode(', ', $missing)));
        }

        return array_map(
            static fn (int $id): array => ['id' => $id, 'name' => $names[$id], 'path' => $paths[$id]],
            $categoryIds
        );
    }

    /**
     * Read a boolean the model may send as a string
     *
     * @param mixed $value
     * @return bool
     * @throws LocalizedException
     */
    private function flag(mixed $value): bool
    {
        $flag = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($flag === null && $value !== null && $value !== '') {
            throw new ToolInputException(__('include_subcategories must be true or false.'));
        }

        return (bool)$flag;
    }

    /**
     * IDs of every category below the given tree paths, without the given categories themselves
     *
     * The feed's category condition matches direct assignment only, so the subcategories are
     * written into the condition as IDs. Categories added to the tree later are not picked up.
     *
     * @param string[] $paths
     * @param int[] $categoryIds
     * @return int[]
     * @throws LocalizedException
     */
    private function subcategoryIds(array $paths, array $categoryIds): array
    {
        $paths = array_filter($paths, static fn (string $path): bool => $path !== '');
        if ($paths === []) {
            return [];
        }
        $collection = $this->categoryCollectionFactory->create();
        $collection->addPathsFilter(array_map(static fn (string $path): string => $path . '/', $paths));

        // One extra ID proves overflow even when some descendants were selected explicitly.
        $ids = array_map('intval', $collection->getAllIds(self::MAX_CONDITION_CATEGORIES + 1));
        $ids = array_values(array_diff($ids, $categoryIds));
        sort($ids);
        if (count($ids) + count($categoryIds) > self::MAX_CONDITION_CATEGORIES) {
            throw new ToolInputException(__(
                'At most %1 categories including subcategories fit in one feed condition.'
                . ' Choose narrower categories.',
                self::MAX_CONDITION_CATEGORIES
            ));
        }

        return $ids;
    }

    /**
     * Give the default file name the .xml extension the feed form asks for with XML output
     *
     * @param string $fileName
     * @return string
     */
    private function xmlFileName(string $fileName): string
    {
        return (string)preg_replace('/\.(?:txt|csv|tsv)$/i', '.xml', $fileName);
    }
}
