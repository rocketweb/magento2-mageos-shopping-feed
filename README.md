# Mago Assistant add-on: Mage-OS Shopping Feed

Ask [Mago Assistant](https://github.com/mago-assistant/mago) to create a feed in
[Mage-OS Shopping Feed](https://github.com/mage-os/module-shopping-feed) from the admin chat.

> Create a Meta catalog feed for the default store view. Include Slow Cookers and its subcategories.

Mago asks you to confirm the change. The new feed starts disabled, with no schedule or upload
destination. Test it with a SKU, then open the feed form to review the columns and enable it.

## What it does

The module `MagoAssistant_MageosShoppingFeed` adds four tools to Mago's tool registry through
`etc/di.xml`. Nothing in Mago or in Shopping Feed is edited.

| Tool | Access | Magento ACL | What it does |
| --- | --- | --- | --- |
| `shopping_feed_list` | read | `MageOS_ShoppingFeed::grid` | Lists feeds: id, name, type, store view, status, file URL |
| `shopping_feed_types` | read | `MageOS_ShoppingFeed::grid` | Lists feed types with formats, default file name and default columns |
| `shopping_feed_create` | write | `MageOS_ShoppingFeed::save` | Creates a feed from a type's defaults, optionally filtered by category |
| `shopping_feed_test` | read | `MageOS_ShoppingFeed::generate` | Runs a test generation for one feed and one SKU |

The ACL resources are the ones the feed grid, the feed form's Save and the feed form's Test use, so
an admin can do through the chat only what their role already allows in the backend. A write is
confirmed by the admin in the chat panel before it runs.

The tools are available only while `MageOS_ShoppingFeed` is enabled. When it is disabled, Mago does
not offer them to the model and does not list them on its permission screen.

## Requirements

- `mage-os/module-shopping-feed` 1.3.x or a later 1.x release, or the `release/1.3.0` branch
- `mago-assistant/magento2-mago` 1.1 or later in the 1.x series
- PHP 8.2 through 8.5, subject to your store's PHP requirements

## Install

Check `composer show mage-os/module-shopping-feed` first. If your store pins Shopping Feed
to 1.2.5, resolve that constraint before installing. The category filters need the 1.3 product
conditions. On a development store with compatible dependencies, install from GitHub.

```bash
composer config repositories.mago-shopping-feed vcs https://github.com/rocketweb/magento2-mageos-shopping-feed
composer require mago-assistant/magento2-mageos-shopping-feed:dev-main
bin/magento module:enable MagoAssistant_MageosShoppingFeed
bin/magento setup:upgrade
bin/magento cache:flush
```

Check each tool against your store. Substitute a real feed ID and SKU in the last command.

```bash
bin/magento mago:tool:verify shopping_feed_list '{}'
bin/magento mago:tool:verify shopping_feed_types '{"type": "meta_catalog"}'
bin/magento mago:tool:verify shopping_feed_create '{"name": "Meta test", "type": "meta_catalog", "store": "default"}'
bin/magento mago:tool:verify shopping_feed_test '{"feed_id": 1, "sku": "24-MB01"}'
```

`mago:tool:verify` skips the create call unless you add `--allow-write`, which creates the feed.

## shopping_feed_list

Example questions:

- "Which shopping feeds do we have and which ones are disabled?"
- "Give me the file URL of the Google Shopping feed for the default store view."

No parameters. Returns up to 100 feeds ordered by ID. It does not return schedules, upload
destinations or column mappings, so no host, user name, password or SFTP fingerprint can reach the
model through it.

| Field | Privacy class | Notes |
| --- | --- | --- |
| `total` | public | Number of feeds in the store |
| `truncated` | public | True when more than 100 feeds exist |
| `id` | public | Feed ID |
| `name` | public | Feed name |
| `type` | public | Feed type code |
| `type_label` | public | Feed type label |
| `store_id` | public | Store view ID |
| `store_code` | public | Store view code |
| `store_name` | public | Store view name |
| `status` | public | `disabled`, `scheduled`, `pending`, `processing`, `completed` or `error` |
| `file_url` | public | Storefront URL of the generated file; empty until the file exists under `pub/` |
| `rows_exported` | public | Rows in the last generated file |
| `generated_at` | public | When the file was last generated, as the feed grid shows it |
| `updated_at` | public | When the feed was last saved |
| `error` | always sent | Set instead of the fields above when the call fails |

## shopping_feed_types

Example questions:

- "Which feed types can Shopping Feed create?"
- "Which columns does a Meta catalog feed have by default?"

| Parameter | Required | Notes |
| --- | --- | --- |
| `type` | no | A type code to return that type alone |

| Field | Privacy class | Notes |
| --- | --- | --- |
| `type` | public | Type code, e.g. `meta_catalog` |
| `label` | public | Type label |
| `description` | public | Type description from the feed module |
| `default_format` | public | `delimited` or `xml` |
| `formats` | public | Output formats a feed of this type can be saved with |
| `default_file_name` | public | File name template; `%s` is the feed ID |
| `column` | public | Column name, inside `default_columns` |
| `source` | public | Product attribute or directive that fills the column, inside `default_columns` |
| `error` | always sent | |

## shopping_feed_create

Example questions:

- "Create a Meta catalog feed for the WANDS store view limited to the Slow Cookers category."
- "Create a Google Shopping feed called 'Google US' for the default store view as XML, without the Clearance category."

| Parameter | Required | Notes |
| --- | --- | --- |
| `name` | yes | 1 to 255 characters; a name already used by another feed is refused |
| `type` | yes | Type code from `shopping_feed_types` |
| `store` | yes | Store view code, ID or exact name |
| `output_format` | no | `default` (the type's own), `delimited` or `xml` |
| `category_filter` | no | `none`, `include` or `exclude` |
| `category_ids` | no | Category IDs for the filter, at most 100 |
| `include_subcategories` | no | `true` adds every subcategory of `category_ids`, at any depth, to the filter. Default `false` |

What the tool creates:

- A feed with the type's default configuration and default columns, as a new feed gets in the feed form.
- Status **disabled**, **no schedule** and **no upload destination**. The admin enables and
  schedules it under Catalog > Shopping Feeds.
- "Use Microdata" off, for every type. The feed form turns it on for a new Google Shopping feed;
  it changes storefront markup, so the tool leaves that decision to the admin.
- With XML output, the default file name gets the `.xml` extension the feed form asks for.
- A category filter is stored as the feed's product condition "Category is one of" (include) or
  "is not one of" (exclude). It matches the categories a product is assigned to directly, not their
  subcategories. A store whose products sit only in the lowest categories would get an empty feed
  from a parent category alone.
- With `include_subcategories`, the tool looks up the subcategories of each given category and
  writes their IDs into the same condition, 1000 IDs at most. The list is fixed when the feed is
  created: a subcategory added to the catalog later is not in the feed until the condition is
  edited in the feed form.

The tool takes category IDs, not names. The assistant finds the ID with Mago's own catalog tools or
asks for it.

The feed is stored with the feed model's own `save()`, which runs `Feed::validate()` and the feed
module's save validators. The tool checks the inputs before confirmation and again on save.
Generic and OpenAI Google-compatible feeds offer delimited output only. Generic includes a
default column called "review average", which is invalid as an XML element name. The OpenAI
type has no XML preset. The add-on offers additional XML output only for tested built-in types.
Custom feed types use their configured default format.

The tool cannot edit, enable, schedule or delete a feed, set an upload destination or change column
mappings.

| Field | Privacy class | Notes |
| --- | --- | --- |
| `created` | public | `true` |
| `id` | public | ID of the new feed; also the ID of each entry in `categories` |
| `name` | public | Feed name; also the name of each entry in `categories` |
| `type` | public | Type code |
| `type_label` | public | Type label |
| `store_id` | public | Store view ID |
| `store_code` | public | Store view code |
| `store_name` | public | Store view name |
| `status` | public | Always `disabled` |
| `output_format` | public | `delimited` or `xml` |
| `file_name` | public | File the feed will write once generated |
| `category_filter` | public | `none`, `include` or `exclude` |
| `include_subcategories` | public | Whether subcategories were added to the filter |
| `subcategory_count` | public | Number of subcategory IDs added to the filter |
| `column_count` | public | Number of default columns |
| `admin_url` | tokenised (`url`) | Link to the feed form. Mago tokenises the link because it can carry the admin secret key. Mago holds the link for the admin and removes it from the model response |
| `error` | always sent | |

## shopping_feed_test

Example questions:

- "Test feed 17 with SKU 24-MB01."
- "Why is product WS12 missing from the Meta feed?"

| Parameter | Required | Notes |
| --- | --- | --- |
| `feed_id` | yes | Feed ID from `shopping_feed_list` |
| `sku` | yes | SKU of the product to test |

Runs the feed generator in test mode, the same run as the feed form's Test Feed. Test mode writes no
feed file, uploads nothing and does not change the feed status. A row count of 0 means the product
is left out of the feed, and the log lines say why.

At most 5 rows and the last 40 log lines are returned, and values longer than 300 characters are cut.

| Field | Privacy class | Notes |
| --- | --- | --- |
| `feed_id` | public | |
| `feed_name` | public | |
| `sku` | public | |
| `row_count` | public | Rows the product produces in this feed |
| `rows_truncated` | public | True when more than 5 rows were produced |
| `column` | public | Column name, inside `rows` |
| `value` | tokenised (`feedvalue`) | The value the admin sees for this column |
| `log_truncated` | public | True when the log had more than 40 lines |
| `log_lines` | tokenised (`feedlog`) | The admin sees the log lines, including any skip reasons |
| `error` | always sent | |

## Privacy

Mago passes the model the fields marked public in the tables above. That includes feed names,
store codes, file URLs and the SKU you test. Mago replaces preview values, log lines and admin
links with tokens. The admin can read them in the chat panel. The model can count rows and
show those tokens, but it cannot interpret a hidden value or diagnose a hidden log message.

The add-on returns its own validation messages to the chat. Other exceptions go to the store
log. The tools do not return upload credentials or SFTP host key fingerprints.

## Development

Unit tests need a Magento or Mage-OS checkout with dev dependencies. Run that checkout's own PHPUnit:

```bash
MAGENTO_ROOT=/path/to/magento php /path/to/magento/vendor/bin/phpunit -c phpunit.xml.dist
```

When that checkout does not have Mago or Shopping Feed installed, point `MAGO_ASSISTANT_PATH` and
`SHOPPING_FEED_PATH` at their module directories.

```bash
/path/to/magento/vendor/bin/phpcs --standard=Magento2 --extensions=php,xml .
```

Tool classes in `Service/Tool` hold the Mago contract: name, description, schema, ACL and field
classification. The feed logic is in `Model` and is injected as proxies, because Mago's registry
constructs every tool before it asks whether the tool is available.

To add a tool, follow `vendor/mago-assistant/magento2-mago/docs/building-a-tool.md`.

### Integration checks

Use a disposable Mage-OS 4.2.0 installation with the Koti sample catalog, Shopping Feed
`release/1.3.0`, Mago and this module enabled. The test expects the default store, the original
category tree (category 10 with child 11), and SKUs `bed-walnut-cane` and `atlas-pouf`.
Use a clean media directory. Run the check from this module's directory.

```bash
MAGENTO_ROOT=/path/to/magento php Test/Integration/verify.php --disposable-koti-store
```

The check creates disabled feeds in a transaction, tests SKU previews and rolls back the feed
records. Use a disposable installation because IDs advance and extensions may have side effects.
It exercises Mago's chat dispatcher with simulated Magento permissions and verifies the masked
results and admin links. It makes no AI provider call.

## License

MIT.
