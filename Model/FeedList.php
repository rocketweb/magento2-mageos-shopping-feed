<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Model;

use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Feed\Source\Status;
use MageOS\ShoppingFeed\Model\ResourceModel\Feed\CollectionFactory;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Filesystem;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The feed grid's rows without its HTML: what each feed is, where it stands and where its file is.
 *
 * Schedules and upload destinations are left out on purpose, so no host, user name, password or
 * SFTP fingerprint can reach the assistant through this class.
 */
class FeedList
{
    public const LIMIT = 100;

    private const STATUS_CODES = [
        Status::STATUS_DISABLED => 'disabled',
        Status::STATUS_SCHEDULED => 'scheduled',
        Status::STATUS_PENDING => 'pending',
        Status::STATUS_PROCESSING => 'processing',
        Status::STATUS_COMPLETED => 'completed',
        Status::STATUS_ERROR => 'error',
    ];

    private const PUBLIC_PREFIX = 'pub/';

    /**
     * @param CollectionFactory $collectionFactory
     * @param FeedTypeCatalog $feedTypes
     * @param StoreManagerInterface $storeManager
     * @param Filesystem $filesystem
     */
    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly FeedTypeCatalog $feedTypes,
        private readonly StoreManagerInterface $storeManager,
        private readonly Filesystem $filesystem
    ) {
    }

    /**
     * Feeds ordered by id, at most LIMIT of them
     *
     * @return array
     */
    public function getFeeds(): array
    {
        $collection = $this->collectionFactory->create();
        $collection->setOrder('id', 'ASC')->setPageSize(self::LIMIT);

        $feeds = [];
        /** @var Feed $feed */
        foreach ($collection as $feed) {
            $feeds[] = $this->describe($feed);
        }
        $total = (int)$collection->getSize();

        return ['total' => $total, 'truncated' => $total > count($feeds), 'feeds' => $feeds];
    }

    /**
     * One feed as the assistant sees it
     *
     * @param Feed $feed
     * @return array
     */
    private function describe(Feed $feed): array
    {
        $messages = $this->messages($feed);
        $storeId = (int)$feed->getData('store_id');
        $type = (string)$feed->getData('type');
        [$storeCode, $storeName] = $this->store($storeId);
        $fileUrl = $this->fileUrl($storeId, (string)($messages['file'] ?? ''));

        return [
            'id' => (int)$feed->getId(),
            'name' => (string)$feed->getData('name'),
            'type' => $type,
            'type_label' => $this->feedTypes->getLabel($type),
            'store_id' => $storeId,
            'store_code' => $storeCode,
            'store_name' => $storeName,
            'status' => self::STATUS_CODES[(int)$feed->getData('status')] ?? 'unknown',
            'file_url' => $fileUrl,
            'rows_exported' => $fileUrl === '' ? 0 : (int)($messages['exported'] ?? 0),
            'generated_at' => $fileUrl === '' ? '' : (string)($messages['date'] ?? ''),
            'updated_at' => (string)$feed->getData('updated_at'),
        ];
    }

    /**
     * Generation messages of a feed; unreadable stored messages count as none
     *
     * @param Feed $feed
     * @return array
     */
    private function messages(Feed $feed): array
    {
        try {
            $messages = $feed->getMessages();
        } catch (\InvalidArgumentException $exception) {
            return [];
        }

        return is_array($messages) ? $messages : [];
    }

    /**
     * Code and name of a store view, empty when it no longer exists
     *
     * @param int $storeId
     * @return string[]
     */
    private function store(int $storeId): array
    {
        try {
            $store = $this->storeManager->getStore($storeId);
        } catch (NoSuchEntityException $exception) {
            return ['', ''];
        }

        return [(string)$store->getCode(), (string)$store->getName()];
    }

    /**
     * Storefront URL of the generated file, empty unless the file exists under pub/
     *
     * @param int $storeId
     * @param string $rootRelativeFile
     * @return string
     */
    private function fileUrl(int $storeId, string $rootRelativeFile): string
    {
        $file = ltrim(str_replace('\\', '/', $rootRelativeFile), '/');
        if (!preg_match(
            '#^pub/media/mageos-shopping-feed/(?:[A-Za-z0-9._-]+/)*[A-Za-z0-9][A-Za-z0-9._-]*\.(txt|xml|tsv|csv)$#D',
            $file
        ) || array_intersect(['.', '..'], explode('/', $file))) {
            return '';
        }
        $publicPath = substr($file, strlen(self::PUBLIC_PREFIX));
        if (!$this->filesystem->getDirectoryRead(DirectoryList::PUB)->isFile($publicPath)) {
            return '';
        }
        try {
            $store = $this->storeManager->getStore($storeId);
            if (!$store instanceof Store) {
                return '';
            }
            $baseUrl = (string)$store->getBaseUrl(UrlInterface::URL_TYPE_WEB);
        } catch (NoSuchEntityException $exception) {
            return '';
        }

        return rtrim($baseUrl, '/') . '/' . $publicPath;
    }
}
