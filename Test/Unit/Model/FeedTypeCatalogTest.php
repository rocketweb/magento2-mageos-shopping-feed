<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Test\Unit\Model;

use MageOS\ShoppingFeed\Model\FeedTypes\Config as FeedTypesConfig;
use MagoAssistant\MageosShoppingFeed\Model\FeedTypeCatalog;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class FeedTypeCatalogTest extends TestCase
{
    private const DEFINITIONS = [
        'meta_catalog' => [
            'label' => 'Meta Catalog',
            'description' => 'TSV catalog for Meta.',
            'default_feed_config' => [
                'columns' => ['product_columns' => [
                    'title' => ['column' => 'title', 'attribute' => 'name', 'order' => '20'],
                    'id' => ['column' => 'id', 'attribute' => 'directive_id', 'order' => '10', 'param' => '0'],
                    'broken' => 'not a row',
                ]],
                'output_params' => ['format' => 'delimited'],
                'file' => ['feed' => 'meta_catalog_%s.tsv', 'log' => 'mageos_shopping_feed_%s.log'],
            ],
        ],
        'openai_google_compatible' => [
            'label' => 'OpenAI',
            'default_feed_config' => ['output_params' => ['format' => 'delimited']],
        ],
    ];

    public function testDescribesEveryTypeWithColumnsInOutputOrder(): void
    {
        $types = $this->catalog()->getTypes();

        $this->assertSame([
            'type' => 'meta_catalog',
            'label' => 'Meta Catalog',
            'description' => 'TSV catalog for Meta.',
            'default_format' => 'delimited',
            'formats' => ['delimited', 'xml'],
            'default_file_name' => 'meta_catalog_%s.tsv',
            'default_columns' => [
                ['column' => 'id', 'source' => 'directive_id'],
                ['column' => 'title', 'source' => 'name'],
            ],
        ], $types[0]);
        $this->assertSame(['meta_catalog', 'openai_google_compatible'], array_column($types, 'type'));
    }

    public function testReturnsOneTypeWhenNamed(): void
    {
        $types = $this->catalog()->getTypes('openai_google_compatible');

        $this->assertCount(1, $types);
        $this->assertSame(['delimited'], $types[0]['formats'], 'The feed module has no XML preset for it.');
        $this->assertSame([], $types[0]['default_columns']);
    }

    public function testRejectsAnUnknownTypeAndNamesTheKnownOnes(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage(
            'Unknown feed type "meta". Available types: meta_catalog, openai_google_compatible.'
        );

        $this->catalog()->getTypes('meta');
    }

    public function testKnowsWhichTypesExist(): void
    {
        $catalog = $this->catalog();

        $this->assertTrue($catalog->has('meta_catalog'));
        $this->assertFalse($catalog->has('meta'));
        $this->assertFalse($catalog->has(''));
        $this->assertFalse($catalog->has('meta_catalog/default_feed_config'));
        $this->assertSame(['delimited'], $catalog->getFormats('generic'));
        $this->assertSame('Meta Catalog', $catalog->getLabel('meta_catalog'));
        $this->assertSame('gone_type', $catalog->getLabel('gone_type'));
    }

    public function testCustomTypesOfferOnlyTheirConfiguredFormat(): void
    {
        $config = $this->createStub(FeedTypesConfig::class);
        $config->method('getAll')->willReturn([
            'custom' => ['default_feed_config' => ['columns' => [
                'product_columns' => [['column' => 'not an xml name']],
            ]]],
            'xml_only' => ['default_feed_config' => ['output_params' => ['format' => 'xml']]],
        ]);
        $catalog = new FeedTypeCatalog($config);
        $this->assertSame(['delimited'], $catalog->getFormats('custom'));
        $this->assertSame(['xml'], $catalog->getFormats('xml_only'));
    }

    private function catalog(): FeedTypeCatalog
    {
        $config = $this->createStub(FeedTypesConfig::class);
        $config->method('getAll')->willReturn(self::DEFINITIONS);
        $config->method('getFeed')->willReturnCallback(
            static fn (string $name): array => $name === 'meta_catalog/default_feed_config'
                ? self::DEFINITIONS['meta_catalog']['default_feed_config']
                : (self::DEFINITIONS[$name] ?? [])
        );

        return new FeedTypeCatalog($config);
    }
}
