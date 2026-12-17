<?php
declare(strict_types=1);

// MAGENTO_ROOT names a Magento or Mage-OS checkout with dev dependencies; run its own PHPUnit.
// When that checkout does not have Mago or Shopping Feed installed, point MAGO_ASSISTANT_PATH and
// SHOPPING_FEED_PATH at their module directories.
$magentoRoot = getenv('MAGENTO_ROOT') ?: '';
$magentoBootstrap = $magentoRoot . '/dev/tests/unit/framework/bootstrap.php';
if ($magentoRoot === '' || !is_file($magentoBootstrap)) {
    throw new RuntimeException(
        'Set MAGENTO_ROOT to a Magento or Mage-OS checkout before running the unit suite.'
    );
}

$testTempDirectory = sys_get_temp_dir() . '/mago-mageos-shopping-feed-unit-tests';
if (!is_dir($testTempDirectory) && !mkdir($testTempDirectory, 0777, true) && !is_dir($testTempDirectory)) {
    throw new RuntimeException('Unable to create the unit-test temporary directory.');
}
define('TESTS_TEMP_DIR', $testTempDirectory);

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
require $magentoBootstrap;
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

$sources = array_filter([
    'MagoAssistant\\MageosShoppingFeed\\' => dirname(__DIR__, 2),
    'MagoAssistant\\Mago\\' => getenv('MAGO_ASSISTANT_PATH') ?: '',
    'MageOS\\ShoppingFeed\\' => getenv('SHOPPING_FEED_PATH') ?: '',
]);
// Appended, so a copy installed in the checkout wins over these paths.
spl_autoload_register(static function (string $class) use ($sources): void {
    foreach ($sources as $prefix => $directory) {
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            continue;
        }
        $path = rtrim($directory, '/') . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path)) {
            require $path;
            return;
        }
    }
});
