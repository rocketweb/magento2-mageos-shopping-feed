<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Test\Unit\Model;

use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\ResourceModel\Feed\Collection;
use MageOS\ShoppingFeed\Model\ResourceModel\Feed\CollectionFactory;
use MagoAssistant\MageosShoppingFeed\Model\FeedList;
use MagoAssistant\MageosShoppingFeed\Model\FeedTypeCatalog;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\ReadInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class FeedListTest extends TestCase
{
    public function testDescribesAGeneratedFeedWithItsPublicFileUrl(): void
    {
        $feed = $this->feed(
            ['id' => 3, 'name' => 'Meta', 'type' => 'meta_catalog', 'store_id' => 1, 'status' => 4,
                'updated_at' => '2026-11-18 23:51:59'],
            ['file' => 'pub/media/mageos-shopping-feed/meta_catalog_3.tsv', 'exported' => 12,
                'date' => '11/18/26, 3:51 PM']
        );

        $result = $this->feedList([$feed], ['media/mageos-shopping-feed/meta_catalog_3.tsv'])->getFeeds();

        $this->assertSame([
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
        ], $result);
    }

    public function testLeavesTheFileUrlEmptyUntilTheFileExists(): void
    {
        $feed = $this->feed(
            ['id' => 17, 'name' => 'New', 'type' => 'meta_catalog', 'store_id' => 1, 'status' => 0],
            false
        );
        $stale = $this->feed(
            ['id' => 18, 'name' => 'Stale', 'type' => 'meta_catalog', 'store_id' => 1, 'status' => 5],
            ['file' => 'pub/media/mageos-shopping-feed/gone.tsv', 'exported' => 9, 'date' => 'yesterday']
        );

        $feeds = $this->feedList([$feed, $stale], [])->getFeeds()['feeds'];

        $this->assertSame(['disabled', 'error'], array_column($feeds, 'status'));
        $this->assertSame(['', ''], array_column($feeds, 'file_url'));
        $this->assertSame([0, 0], array_column($feeds, 'rows_exported'));
        $this->assertSame(['', ''], array_column($feeds, 'generated_at'));
    }

    public function testNeverLinksAFileOutsideThePublicDirectory(): void
    {
        $feeds = [];
        $paths = [
            'var/log/mageos_shopping_feed_1.log',
            'pub/../app/etc/env.php',
            '/etc/passwd',
            'pub/media/other.csv',
            'pub/media/mageos-shopping-feed/private.log',
            'pub/media/mageos-shopping-feed/../other.csv',
            'pub/media/mageos-shopping-feed/report.csv?key=1',
        ];
        foreach ($paths as $index => $file) {
            $feeds[] = $this->feed(
                ['id' => $index + 1, 'name' => 'F', 'type' => 'generic', 'store_id' => 1, 'status' => 4],
                ['file' => $file]
            );
        }

        $files = array_map(static fn (string $path): string => substr($path, 4), $paths);
        $result = $this->feedList($feeds, $files)->getFeeds();

        $this->assertSame(array_fill(0, count($paths), ''), array_column($result['feeds'], 'file_url'));
    }

    public function testKeepsAFeedWhoseStoreViewWasDeleted(): void
    {
        $feed = $this->feed(
            ['id' => 5, 'name' => 'Orphan', 'type' => 'generic', 'store_id' => 9, 'status' => 1],
            ['file' => 'pub/media/mageos-shopping-feed/f.txt']
        );

        $row = $this->feedList([$feed], ['media/mageos-shopping-feed/f.txt'])->getFeeds()['feeds'][0];

        $this->assertSame(9, $row['store_id']);
        $this->assertSame('', $row['store_code']);
        $this->assertSame('', $row['file_url']);
        $this->assertSame('scheduled', $row['status']);
    }

    public function testReportsWhenMoreFeedsExistThanAreReturned(): void
    {
        $feed = $this->feed(['id' => 1, 'name' => 'F', 'type' => 'generic', 'store_id' => 1, 'status' => 0], false);

        $result = $this->feedList([$feed], [], 250)->getFeeds();

        $this->assertSame(250, $result['total']);
        $this->assertTrue($result['truncated']);
    }

    public function testReturnsNoScheduleUploadOrCredentialFields(): void
    {
        $feed = $this->feed(
            ['id' => 1, 'name' => 'F', 'type' => 'generic', 'store_id' => 1, 'status' => 0,
                'uploads' => [['host' => 'sftp.example.test', 'username' => 'u', 'password' => 'secret',
                    'host_key_fingerprint' => 'SHA256:abc']],
                'schedules' => [['start_at' => 1]]],
            false
        );

        $encoded = json_encode($this->feedList([$feed], [])->getFeeds());

        foreach (['secret', 'sftp.example.test', 'SHA256:abc', 'password', 'fingerprint', 'schedule'] as $needle) {
            $this->assertStringNotContainsString($needle, (string)$encoded);
        }
    }

    private function feed(array $data, array|false $messages): Feed
    {
        $feed = $this->createStub(Feed::class);
        $feed->method('getId')->willReturn($data['id']);
        $feed->method('getData')->willReturnCallback(static fn (string $key = '') => $data[$key] ?? null);
        $feed->method('getMessages')->willReturn($messages);

        return $feed;
    }

    private function feedList(array $feeds, array $existingPublicFiles, ?int $total = null): FeedList
    {
        $collection = $this->createMock(Collection::class);
        $collection->expects($this->once())->method('setOrder')->with('id', 'ASC')->willReturnSelf();
        $collection->expects($this->once())->method('setPageSize')->with(FeedList::LIMIT)->willReturnSelf();
        $collection->method('getIterator')->willReturn(new \ArrayIterator($feeds));
        $collection->method('getSize')->willReturn($total ?? count($feeds));
        $collectionFactory = $this->createStub(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $feedTypes = $this->createStub(FeedTypeCatalog::class);
        $feedTypes->method('getLabel')->willReturnMap([['meta_catalog', 'Meta Catalog'], ['generic', 'Generic']]);

        $store = $this->createStub(Store::class);
        $store->method('getCode')->willReturn('default');
        $store->method('getName')->willReturn('Default Store View');
        $store->method('getBaseUrl')->willReturn('https://example.test/');
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnCallback(
            static fn (int $id) => $id === 1 ? $store : throw new NoSuchEntityException(__('No such store.'))
        );

        $pub = $this->createStub(ReadInterface::class);
        $pub->method('isFile')->willReturnCallback(
            static fn (string $path): bool => in_array($path, $existingPublicFiles, true)
        );
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryRead')->willReturn($pub);

        return new FeedList($collectionFactory, $feedTypes, $storeManager, $filesystem);
    }
}
