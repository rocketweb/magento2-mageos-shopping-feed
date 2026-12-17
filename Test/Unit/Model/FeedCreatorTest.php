<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Test\Unit\Model;

use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Feed\Source\Status;
use MageOS\ShoppingFeed\Model\FeedFactory;
use MageOS\ShoppingFeed\Model\ResourceModel\Feed\Collection as FeedCollection;
use MageOS\ShoppingFeed\Model\ResourceModel\Feed\CollectionFactory as FeedCollectionFactory;
use MagoAssistant\MageosShoppingFeed\Model\FeedCreator;
use MagoAssistant\MageosShoppingFeed\Model\FeedTypeCatalog;
use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Catalog\Model\ResourceModel\Category\Collection as CategoryCollection;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

// The shared doubles carry expectations only in the tests that assert on calls.
#[AllowMockObjectsWithoutExpectations]
class FeedCreatorTest extends TestCase
{
    private const INPUT = [
        'name' => ' Meta slow cookers ',
        'type' => 'meta_catalog',
        'store' => 'WANDS',
        'output_format' => 'default',
        'category_filter' => 'include',
        'category_ids' => [42, '43', 42],
    ];

    private const DEFAULT_COLUMNS = [
        'id' => ['column' => 'id', 'attribute' => 'directive_id', 'order' => '10'],
        'title' => ['column' => 'title', 'attribute' => 'name', 'order' => '20'],
    ];

    /** @var array<string,mixed> Data set on the feed, in call order */
    private array $feedData = [];

    /** @var DataObject The feed's config object */
    private DataObject $feedConfig;

    /**
     * @var Feed&MockObject
     */
    private MockObject $feed;

    /** @var string[] Path prefixes the creator asked subcategories for */
    private array $requestedPaths = [];

    /** @var int|null ID of a feed that already has the requested name */
    private ?int $existingFeedId = null;

    protected function setUp(): void
    {
        $this->feedData = [];
        $this->existingFeedId = null;
        $this->feedConfig = new DataObject();
        $this->feed = $this->createMock(Feed::class);
        $this->feed->method('setData')->willReturnCallback(function (string $key, mixed $value): Feed {
            $this->feedData[$key] = $value;
            return $this->feed;
        });
        // What Feed::setType() does for a new feed: record the type and load its defaults.
        $this->feed->method('setType')->willReturnCallback(function (string $type): Feed {
            $this->feedData['type'] = $type;
            $this->feedConfig->setData([
                'columns_product_columns' => self::DEFAULT_COLUMNS,
                'output_params_format' => 'delimited',
                'file_feed' => 'meta_catalog_%s.tsv',
                'general_feed_dir' => 'pub/media/mageos-shopping-feed',
            ]);
            return $this->feed;
        });
        $this->feed->method('getConfig')->willReturnCallback(fn (): DataObject => $this->feedConfig);
        $this->feed->method('getId')->willReturn(17);
    }

    public function testCreatesADisabledFeedWithoutScheduleOrUpload(): void
    {
        $this->feed->expects($this->once())->method('save')->willReturnSelf();

        $result = $this->creator()->create(self::INPUT);

        $this->assertSame([
            'store_id' => 3,
            'type' => 'meta_catalog',
            'name' => 'Meta slow cookers',
            'status' => Status::STATUS_DISABLED,
            'use_microdata' => 0,
            'schedules' => [],
            'uploads' => [],
        ], $this->feedData);
        $this->assertSame([
            'created' => true,
            'id' => 17,
            'name' => 'Meta slow cookers',
            'type' => 'meta_catalog',
            'type_label' => 'Meta Catalog',
            'store_id' => 3,
            'store_code' => 'wands',
            'store_name' => 'WANDS Store View',
            'status' => 'disabled',
            'output_format' => 'delimited',
            'file_name' => 'meta_catalog_17.tsv',
            'category_filter' => 'include',
            'categories' => [['id' => 42, 'name' => 'Slow Cookers'], ['id' => 43, 'name' => 'Rice Cookers']],
            'include_subcategories' => false,
            'subcategory_count' => 0,
            'column_count' => 2,
            'admin_url' => 'https://example.test/admin/mageos_shopping_feed/feed/edit/id/17/',
        ], $result);
    }

    public function testStoresTheTypeDefaultsAndTheCategoryConditionInTheFeedConfig(): void
    {
        $this->creator()->create(self::INPUT);

        $this->assertSame(array_values(self::DEFAULT_COLUMNS), $this->feedConfig->getData('columns_product_columns'));
        $this->assertSame('delimited', $this->feedConfig->getData('output_params_format'));
        $this->assertSame('meta_catalog_%s.tsv', $this->feedConfig->getData('file_feed'));
        $this->assertSame([
            'aggregator' => 'all',
            'conditions' => [['attribute' => 'category_ids', 'operator' => '()', 'value' => '42,43']],
        ], $this->feedConfig->getData('filters_product_conditions'));
    }

    public function testExcludesCategoriesWithTheIsNotOneOfOperator(): void
    {
        $result = $this->creator()->create(['category_filter' => 'exclude', 'category_ids' => [43]] + self::INPUT);

        $this->assertSame(
            [['attribute' => 'category_ids', 'operator' => '!()', 'value' => '43']],
            $this->feedConfig->getData('filters_product_conditions')['conditions']
        );
        $this->assertSame('exclude', $result['category_filter']);
    }

    public function testAddsTheSubcategoriesOfTheGivenCategoriesToTheCondition(): void
    {
        $result = $this->creator()->create(
            ['category_ids' => [42], 'include_subcategories' => true] + self::INPUT
        );

        $this->assertSame(['1/2/42/'], $this->requestedPaths);
        $this->assertSame(
            [['attribute' => 'category_ids', 'operator' => '()', 'value' => '42,43,44,45']],
            $this->feedConfig->getData('filters_product_conditions')['conditions']
        );
        $this->assertSame([['id' => 42, 'name' => 'Slow Cookers']], $result['categories']);
        $this->assertTrue($result['include_subcategories']);
        $this->assertSame(3, $result['subcategory_count']);
    }

    public function testDoesNotRepeatASubcategoryThatWasAlsoGiven(): void
    {
        $this->creator()->create(
            ['category_filter' => 'exclude', 'category_ids' => [42, 43], 'include_subcategories' => 'true']
            + self::INPUT
        );

        $this->assertSame(
            [['attribute' => 'category_ids', 'operator' => '!()', 'value' => '42,43,44,45']],
            $this->feedConfig->getData('filters_product_conditions')['conditions']
        );
    }

    public function testLeavesSubcategoriesOutUnlessAsked(): void
    {
        $result = $this->creator()->create(['include_subcategories' => false] + self::INPUT);

        $this->assertSame([], $this->requestedPaths);
        $this->assertFalse($result['include_subcategories']);
        $this->assertSame(0, $result['subcategory_count']);
    }

    public function testAppliesNoCategoryConditionWithoutAFilter(): void
    {
        $result = $this->creator()->create(['category_filter' => 'none', 'category_ids' => []] + self::INPUT);

        $this->assertFalse($this->feedConfig->hasData('filters_product_conditions'));
        $this->assertSame('none', $result['category_filter']);
        $this->assertSame([], $result['categories']);
    }

    public function testTreatsCategoryIdsWithoutAModeAsInclude(): void
    {
        $input = self::INPUT;
        unset($input['category_filter'], $input['output_format']);

        $this->assertSame('include', $this->creator()->create($input)['category_filter']);
    }

    public function testXmlOutputGetsAnXmlFileName(): void
    {
        $result = $this->creator()->create(['output_format' => 'xml'] + self::INPUT);

        $this->assertSame('xml', $this->feedConfig->getData('output_params_format'));
        $this->assertSame('meta_catalog_%s.xml', $this->feedConfig->getData('file_feed'));
        $this->assertSame('meta_catalog_17.xml', $result['file_name']);
    }

    public function testLetsTheFeedModulesOwnValidationRejectTheSave(): void
    {
        $this->feed->expects($this->once())
            ->method('save')
            ->willThrowException(new LocalizedException(__('Invalid XML element name: review average.')));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Invalid XML element name: review average.');

        $this->creator()->create(['output_format' => 'xml'] + self::INPUT);
    }

    #[DataProvider('storeReferences')]
    public function testResolvesTheStoreViewByIdCodeOrName(string|int $reference): void
    {
        $this->assertSame(3, $this->creator()->create(['store' => $reference] + self::INPUT)['store_id']);
    }

    public static function storeReferences(): array
    {
        return ['code' => ['wands'], 'code, other case' => ['Wands'], 'id' => [3], 'id as text' => ['3'],
            'name' => ['wands store view']];
    }

    #[DataProvider('invalidInput')]
    public function testRejectsInvalidInputWithoutSaving(array $override, string $message): void
    {
        $this->feed->expects($this->never())->method('save');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);

        $this->creator()->create($override + self::INPUT);
    }

    public static function invalidInput(): array
    {
        return [
            'empty name' => [['name' => '  '], 'A feed name of 1 to 255 characters'],
            'name that is not text' => [['name' => ['x']], 'A feed name of 1 to 255 characters'],
            'overlong name' => [['name' => str_repeat('n', 256)], 'A feed name of 1 to 255 characters'],
            'control character in name' => [['name' => "Meta\nfeed"], 'A feed name of 1 to 255 characters'],
            'unknown type' => [['type' => 'meta'], 'Unknown feed type "meta". Available types: meta_catalog, generic.'],
            'unknown store' => [['store' => 'nope'], 'Store view "nope" was not found. Available store view codes: '
                . 'default, wands, wands_b.'],
            'admin store' => [['store' => 0], 'Store view "0" was not found.'],
            'ambiguous store name' => [['store' => 'Duplicate'], 'Several store views are named "Duplicate". '
                . 'Use one of the codes: default, wands_b.'],
            'format the type lacks' => [['type' => 'generic', 'output_format' => 'xml'],
                'Output format "xml" is not available for generic. Available formats: delimited.'],
            'unknown format' => [['output_format' => 'json'], 'Output format "json" is not available'],
            'unknown filter' => [['category_filter' => 'only'], 'category_filter must be none, include or exclude.'],
            'filter without ids' => [['category_ids' => []], 'category_filter include needs at least one category ID.'],
            'ids without filter' => [['category_filter' => 'none'],
                'category_ids were given but category_filter is none.'],
            'id that is not a number' => [['category_ids' => ['4 OR 1=1']], 'positive integers only'],
            'overflow id' => [['category_ids' => ['4294967296']], 'positive integers only'],
            'object ids' => [['category_ids' => ['bad' => 42]], 'must be a list'],
            'invalid mode' => [['category_filter' => true], 'Expected text for category_filter'],
            'invalid format' => [['output_format' => [1]], 'Expected text for output_format'],
            'no parent' => [
                ['category_filter' => 'none', 'category_ids' => [], 'include_subcategories' => true],
                'include_subcategories needs at least one category ID.',
            ],
            'negative id' => [['category_ids' => [-4]], 'positive integers only'],
            'ids that are not a list' => [['category_ids' => 4.5], 'category_ids must be a list of category IDs.'],
            'too many ids' => [['category_ids' => range(1, 101)], 'At most 100 category IDs are accepted.'],
            'missing category' => [['category_ids' => [42, 999]], 'Category IDs not found: 999.'],
            'subcategory flag that is not a boolean' => [['include_subcategories' => 'deep'],
                'include_subcategories must be true or false.'],
        ];
    }

    public function testLockTimeoutPreventsSaving(): void
    {
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects($this->once())->method('lock')->willReturn(false);
        $lock->expects($this->never())->method('unlock');
        $this->feed->expects($this->never())->method('save');
        $this->expectExceptionMessage('Another feed is being created.');
        $this->creator(lock: $lock)->create(self::INPUT);
    }

    public function testUnlocksAfterAnException(): void
    {
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects($this->once())->method('lock')->willReturn(true);
        $lock->expects($this->once())->method('unlock')->with('mago_shopping_feed_create');
        $this->feed->method('save')->willThrowException(new \RuntimeException('Failed save'));
        $this->expectExceptionMessage('Failed save');
        $this->creator(lock: $lock)->create(self::INPUT);
    }

    public function testRejectsANameThatIsAlreadyTaken(): void
    {
        $this->existingFeedId = 8;
        $this->feed->expects($this->never())->method('save');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('A feed named "Meta slow cookers" already exists (ID 8). Choose another name.');

        $this->creator()->create(self::INPUT);
    }

    public function testPrepareChecksWithoutCreatingAnything(): void
    {
        $feedFactory = $this->createMock(FeedFactory::class);
        $feedFactory->expects($this->never())->method('create');

        $prepared = $this->creator($feedFactory)->prepare(self::INPUT);

        $this->assertSame('Meta slow cookers', $prepared['name']);
        $this->assertSame('delimited', $prepared['format']);
        $this->assertSame('include', $prepared['filter']);
        $this->assertSame([42, 43], array_column($prepared['categories'], 'id'));
    }

    private function creator(
        ?FeedFactory $feedFactory = null,
        ?LockManagerInterface $lock = null
    ): FeedCreator {
        if ($feedFactory === null) {
            $feedFactory = $this->createStub(FeedFactory::class);
            $feedFactory->method('create')->willReturn($this->feed);
        }

        $feedCollection = $this->createStub(FeedCollection::class);
        $feedCollection->method('addFieldToFilter')->willReturnSelf();
        $feedCollection->method('getFirstItem')->willReturnCallback(
            fn (): DataObject => new DataObject(['id' => $this->existingFeedId])
        );
        $feedCollectionFactory = $this->createStub(FeedCollectionFactory::class);
        $feedCollectionFactory->method('create')->willReturn($feedCollection);

        $feedTypes = $this->createStub(FeedTypeCatalog::class);
        $feedTypes->method('has')->willReturnCallback(
            static fn (string $type): bool => in_array($type, ['meta_catalog', 'generic'], true)
        );
        $feedTypes->method('getCodes')->willReturn(['meta_catalog', 'generic']);
        $feedTypes->method('getLabel')->willReturn('Meta Catalog');
        $feedTypes->method('getDefaultFormat')->willReturn('delimited');
        $feedTypes->method('getFormats')->willReturnCallback(
            static fn (string $type): array => $type === 'generic' ? ['delimited'] : ['delimited', 'xml']
        );

        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn([
            $this->store(1, 'default', 'Duplicate'),
            $this->store(3, 'wands', 'WANDS Store View'),
            $this->store(4, 'wands_b', 'Duplicate'),
        ]);

        // 43 is both a category of its own in the input and, with 44 and 45, below 42.
        $categories = [42 => 'Slow Cookers', 43 => 'Rice Cookers', 44 => 'Sous Vide', 45 => 'Programmable'];
        $paths = [42 => '1/2/42', 43 => '1/2/42/43', 44 => '1/2/42/44', 45 => '1/2/42/44/45'];
        $requested = [];
        $this->requestedPaths = [];
        $categoryCollection = $this->createStub(CategoryCollection::class);
        $categoryCollection->method('setStoreId')->willReturnSelf();
        $categoryCollection->method('addAttributeToSelect')->willReturnSelf();
        $categoryCollection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, array $condition) use (&$requested, $categoryCollection) {
                $requested = $condition['in'];
                $this->requestedPaths = [];
                return $categoryCollection;
            }
        );
        $categoryCollection->method('addPathsFilter')->willReturnCallback(
            function (array $prefixes) use ($categoryCollection) {
                $this->requestedPaths = $prefixes;
                return $categoryCollection;
            }
        );
        $categoryCollection->method('getAllIds')->willReturnCallback(
            function (int $limit) use ($paths): array {
                $ids = array_keys(array_filter($paths, fn (string $path): bool => array_filter(
                    $this->requestedPaths,
                    static fn (string $prefix): bool => str_starts_with($path, $prefix)
                ) !== []));
                return array_slice($ids, 0, $limit);
            }
        );
        $categoryCollection->method('getIterator')->willReturnCallback(
            function () use (&$requested, $categories, $paths): \ArrayIterator {
                $ids = array_intersect($requested, array_keys($categories));
                $found = [];
                foreach ($ids as $id) {
                    $found[] = new DataObject(['id' => $id, 'name' => $categories[$id], 'path' => $paths[$id]]);
                }
                return new \ArrayIterator($found);
            }
        );
        $categoryCollectionFactory = $this->createStub(CategoryCollectionFactory::class);
        $categoryCollectionFactory->method('create')->willReturn($categoryCollection);

        $backendUrl = $this->createStub(BackendUrl::class);
        $backendUrl->method('getUrl')->willReturnCallback(
            static fn (string $route, array $params): string => 'https://example.test/admin/' . $route
                . '/id/' . $params['id'] . '/'
        );

        if ($lock === null) {
            $lock = $this->createStub(LockManagerInterface::class);
            $lock->method('lock')->willReturn(true);
        }
        return new FeedCreator(
            $feedFactory,
            $feedCollectionFactory,
            $feedTypes,
            $storeManager,
            $categoryCollectionFactory,
            $backendUrl,
            $lock
        );
    }

    private function store(int $id, string $code, string $name): StoreInterface
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn($id);
        $store->method('getCode')->willReturn($code);
        $store->method('getName')->willReturn($name);

        return $store;
    }
}
