<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Test\Integration;

use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Feed\Source\Status;
use MageOS\ShoppingFeed\Model\Logger;
use MageOS\ShoppingFeed\Model\ProductSelection\Selection;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use MagoAssistant\Mago\Service\Acl\ToolAccess;
use MagoAssistant\Mago\Service\Ai\ChatService;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Service\Skills\PermissionChecker;
use MagoAssistant\Mago\Service\Tool\ToolCallGate;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;
use ReflectionMethod;
use RuntimeException;

if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--disposable-koti-store' || !getenv('MAGENTO_ROOT')) {
    throw new RuntimeException('See README.md for disposable Koti store requirements.');
}
require getenv('MAGENTO_ROOT') . '/app/bootstrap.php';

// Supply explicit grants while using Mago's own permission checker, executor and privacy filter.
$auth = new class implements AuthorizationInterface {
    /** @var string */
    public string $grant = '';
    /** @var bool */
    public bool $write = true;

    /** @inheritdoc */
    public function isAllowed($resource, $privilege = null): bool
    {
        return match ($resource) {
            'MagoAssistant_Mago::assistant_read' => true,
            'MagoAssistant_Mago::assistant_write' => $this->write,
            default => $resource === 'MageOS_ShoppingFeed::' . $this->grant,
        };
    }
};

$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$resource = $om->get(ResourceConnection::class);
$db = $resource->getConnection();
$checker = $om->create(PermissionChecker::class, ['authorization' => $auth]);
$access = $om->create(ToolAccess::class, ['authorization' => $auth, 'permissionChecker' => $checker]);
$registry = $om->create(ToolRegistry::class, ['permissionChecker' => $checker]);
$args = ['toolRegistry' => $registry, 'toolAccess' => $access];
if (class_exists(ToolCallGate::class)) {
    $args['toolCallGate'] = $om->create(ToolCallGate::class, $args);
}
$chat = $om->create(ChatService::class, $args);
$privacy = $om->get(PrivacyService::class);
// Exercise the same internal dispatch as chat without making a provider call.
$execute = new ReflectionMethod(ChatService::class, 'executeTool');
$confirm = new ReflectionMethod(ChatService::class, 'requiresConfirmation');
$links = new ReflectionMethod(ChatService::class, 'takeEntityLinksMarkdown');
$tag = 'Mago ' . bin2hex(random_bytes(5));
$sku = 'bed-walnut-cane';
$base = ['store' => 'default', 'type' => 'google_shopping'];
$create = $registry->getToolByName('shopping_feed_create');
$test = $registry->getToolByName('shopping_feed_test');
$logger = $om->get(Logger::class);
$feedTable = $resource->getTableName('mageos_shopping_feed_feed');
$load = static fn (int $id): array => $db->fetchRow($db->select()->from($feedTable)->where('id = ?', $id));
$count = static fn (): int => (int)$db->fetchOne($db->select()->from($feedTable, ['COUNT(*)']));
$before = $count();
$check($before < 80, 'Use a fresh disposable store with fewer than 80 feeds.');
$types = $registry->getToolByName('shopping_feed_types')->execute([])['types'];
$cases = [];
foreach ($types as $type) {
    foreach ($type['formats'] as $format) {
        $cases[$type['type'] . '-' . $format] = ['type' => $type['type'], 'output_format' => $format];
    }
}
$check(count($types) === 8 && count($cases) === 14, 'Expected the 14 built-in Shopping Feed 1.3 formats.');
foreach (['include', 'exclude'] as $filter) {
    foreach ([false, true] as $sub) {
        $cases[$filter . (int)$sub] = [
            'category_ids' => [10],
            'category_filter' => $filter,
            'include_subcategories' => $sub,
        ];
    }
}

$db->beginTransaction();
try {
    foreach (['generic', 'openai_google_compatible', 'meta_catalog/default_feed_config'] as $type) {
        $invalid = ['type' => $type, 'output_format' => 'xml', 'name' => $tag] + $base;
        $check(isset($create->findRefusal($invalid)['error']), "Expected refusal for $type");
    }
    foreach ($cases as $case => $settings) {
        $input = $settings + ['name' => "$tag $case"] + $base;
        $check($create->findRefusal($input) === null, "Unexpected refusal for $case");
        $result = $create->execute($input);
        $check(isset($result['id']), "Could not create $case");
        $id = $result['id'];
        if ($case === 'google_shopping-delimited') {
            $previewId = $id;
        }
        $check(isset($create->findRefusal($input)['error']), "Duplicate allowed for $case");
        $row = $load($id);
        $check((int)$row['status'] === Status::STATUS_DISABLED && !(int)$row['use_microdata'], "Status for $case");
        $check($row['name'] === $input['name'] && $row['type'] === $input['type'], "Identity for $case");
        $feed = $om->create(Feed::class)->load($id);
        $check($feed->getStore()->getCode() === 'default', "Store for $case");
        $check($feed->getConfig('output_params_format') === $result['output_format'], "Format for $case");
        $file = sprintf($feed->getConfig('file_feed'), $id);
        $check($file === $result['file_name'], "Filename for $case");
        $path = BP . '/' . trim($feed->getConfig('general_feed_dir'), '/') . '/' . $file;
        $check(!is_file($path), "Use a clean media directory for $case");
        $columns = $feed->getConfig('columns_product_columns');
        $check(count($columns) === $result['column_count'] && count($columns) > 0, "Columns for $case");
        $handlers = $logger->getHandlers();
        $run = $test->execute(['feed_id' => $id, 'sku' => $sku]);
        $check(isset($run['row_count']), "Preview failed for $case");
        if (isset($settings['category_filter'])) {
            $condition = $feed->getConfig(Selection::CONFIG_KEY)['conditions'][0];
            $include = $settings['category_filter'] === 'include';
            $sub = $settings['include_subcategories'];
            $check($condition['operator'] === ($include ? '()' : '!()'), "Operator for $case");
            $check(in_array('11', explode(',', $condition['value']), true) === $sub, "Descendants for $case");
            $check(($run['row_count'] > 0) === ($include === $sub), "Child SKU for $case");
            $other = $test->execute(['feed_id' => $id, 'sku' => 'atlas-pouf']);
            $check(($other['row_count'] > 0) !== $include, "Unrelated SKU for $case");
        } elseif (in_array($input['type'], [
            'meta_catalog',
            'tiktok_catalog',
            'microsoft_merchant_center',
            'openai_google_compatible',
        ], true)) {
            $check($run['row_count'] === 0, "Expected missing sample identifiers for $case");
            $why = implode(' ', $run['log_lines']);
            $check((bool)preg_match('/brand|identifier/', $why), "Unexpected sample product skip for $case");
        } else {
            $check($run['row_count'] === 1 && !empty($run['rows'][0]), "Empty columns for $case");
        }
        $check($row === $load($id) && !is_file($path), "Preview changed feed or wrote output for $case");
        $check($handlers === $logger->getHandlers(), "Preview changed logger handlers for $case");
        foreach (['upload', 'schedule', 'queue'] as $suffix) {
            $table = $resource->getTableName('mageos_shopping_feed_feed_' . $suffix);
            $query = $db->select()->from($table, ['COUNT(*)'])->where('feed_id = ?', $id);
            $check((int)$db->fetchOne($query) === 0, "Unexpected $suffix for $case");
        }
    }

    $permissions = ['list' => 'grid', 'types' => 'grid', 'create' => 'save', 'test' => 'generate'];
    foreach (['', 'grid', 'save', 'generate'] as $grant) {
        $auth->grant = $grant;
        foreach ($permissions as $tool => $permission) {
            $input = match ($tool) {
                'test' => ['feed_id' => $previewId, 'sku' => $sku],
                'create' => ['name' => "$tag permissions"] + $base,
                'types' => ['type' => 'meta_catalog'],
                default => [],
            };
            $call = ['name' => 'shopping_feed_' . $tool, 'input' => $input];
            $allowed = $permission === $grant;
            $needsConfirmation = $confirm->invoke($chat, $call, null);
            $check($needsConfirmation === ($allowed && $tool === 'create'), "Confirmation for $grant / $tool");
            $out = $execute->invoke($chat, $call, null);
            $check($allowed === !isset($out['error']), "Permission for $grant / $tool");
            if (!$allowed) {
                $check(str_starts_with($out['error'], 'Access denied'), "Expected an ACL denial for $grant / $tool");
                continue;
            }
            if ($tool === 'test') {
                $check(!empty($out['rows'][0]) && !empty($out['log_lines']), 'No preview to check');
                $values = [...array_column($out['rows'][0], 'value'), ...$out['log_lines']];
                foreach ($values as $value) {
                    if ($value !== '') {
                        $check(str_starts_with($value, 'mago://feed'), 'Unprotected value');
                        $check($privacy->rehydrate($value) !== $value, 'Unresolved token');
                    }
                }
            }
            if ($tool === 'create') {
                $link = $links->invoke($chat);
                $check(!isset($out['admin_url']) && str_contains($link, 'mago://url_'), 'Admin URL in result');
                $check(str_contains($privacy->rehydrate($link), 'mageos_shopping_feed/feed/edit'), 'Edit link');
            }
        }
    }
    $auth->write = false;
    $auth->grant = 'save';
    $call = ['name' => 'shopping_feed_create', 'input' => ['name' => "$tag blocked"] + $base];
    $check(isset($execute->invoke($chat, $call, null)['error']), 'Missing Mago write permission');
    $check($count() === $before + count($cases) + 1, 'Unexpected creation count');
} finally {
    $db->rollBack();
}
$check($count() === $before, 'Feed count changed after rollback');
printf("Passed %d checks across %d feed configurations and 16 permission combinations.\n", $checks, count($cases));
