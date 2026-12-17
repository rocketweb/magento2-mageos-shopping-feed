<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Model;

use MageOS\ShoppingFeed\Model\FeedTypes\Config as FeedTypesConfig;
use Magento\Framework\Exception\LocalizedException;

/**
 * Feed types as mageos_shopping_feed.xml declares them, reduced to what the assistant needs.
 */
class FeedTypeCatalog
{
    public const FORMAT_DELIMITED = 'delimited';
    public const FORMAT_XML = 'xml';

    /** Types whose default columns save and generate in both formats on Shopping Feed 1.3. */
    private const DUAL_FORMAT_TYPES = [
        'google_shopping',
        'google_local_inventory',
        'meta_catalog',
        'pinterest_catalog',
        'tiktok_catalog',
        'microsoft_merchant_center',
    ];

    /**
     * @param FeedTypesConfig $feedTypesConfig
     */
    public function __construct(private readonly FeedTypesConfig $feedTypesConfig)
    {
    }

    /**
     * Whether the feed module declares the type
     *
     * @param string $type
     * @return bool
     */
    public function has(string $type): bool
    {
        return $type !== '' && $this->definition($type) !== [];
    }

    /**
     * Label of a feed type, or the code when the type is unknown
     *
     * @param string $type
     * @return string
     */
    public function getLabel(string $type): string
    {
        return (string)($this->definition($type)['label'] ?? $type);
    }

    /**
     * Output formats a feed of this type can be saved with
     *
     * @param string $type
     * @return string[]
     */
    public function getFormats(string $type): array
    {
        return in_array($type, self::DUAL_FORMAT_TYPES, true)
            ? [self::FORMAT_DELIMITED, self::FORMAT_XML]
            : [$this->getDefaultFormat($type)];
    }

    /**
     * Output format a new feed of this type gets
     *
     * @param string $type
     * @return string
     */
    public function getDefaultFormat(string $type): string
    {
        $format = $this->definition($type)['default_feed_config']['output_params']['format'] ?? '';

        return $format === self::FORMAT_XML ? self::FORMAT_XML : self::FORMAT_DELIMITED;
    }

    /**
     * Type codes the feed module declares
     *
     * @return string[]
     */
    public function getCodes(): array
    {
        return array_map('strval', array_keys((array)$this->feedTypesConfig->getAll()));
    }

    /**
     * Describe all feed types, or the one named
     *
     * @param string $only
     * @return array
     * @throws LocalizedException
     */
    public function getTypes(string $only = ''): array
    {
        if ($only !== '' && !$this->has($only)) {
            throw new ToolInputException(__(
                'Unknown feed type "%1". Available types: %2.',
                $only,
                implode(', ', $this->getCodes())
            ));
        }

        $types = [];
        foreach ($only !== '' ? [$only] : $this->getCodes() as $code) {
            $definition = $this->definition($code);
            $types[] = [
                'type' => $code,
                'label' => (string)($definition['label'] ?? $code),
                'description' => (string)($definition['description'] ?? ''),
                'default_format' => $this->getDefaultFormat($code),
                'formats' => $this->getFormats($code),
                'default_file_name' => (string)($definition['default_feed_config']['file']['feed'] ?? ''),
                'default_columns' => $this->defaultColumns($definition),
            ];
        }

        return $types;
    }

    /**
     * Default columns of a type in output order
     *
     * @param array $definition
     * @return array
     */
    private function defaultColumns(array $definition): array
    {
        $columns = [];
        foreach ((array)($definition['default_feed_config']['columns']['product_columns'] ?? []) as $row) {
            if (is_array($row) && isset($row['column']) && is_scalar($row['column'])) {
                $columns[] = [
                    'column' => (string)$row['column'],
                    'source' => is_scalar($row['attribute'] ?? null) ? (string)$row['attribute'] : '',
                    'order' => is_numeric($row['order'] ?? null) ? (int)$row['order'] : 0,
                ];
            }
        }
        usort($columns, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_map(
            static fn (array $column): array => ['column' => $column['column'], 'source' => $column['source']],
            $columns
        );
    }

    /**
     * Raw definition of a type, or an empty array
     *
     * @param string $type
     * @return array
     */
    private function definition(string $type): array
    {
        $definition = $this->feedTypesConfig->getAll()[$type] ?? null;

        return is_array($definition) ? $definition : [];
    }
}
