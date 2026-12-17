<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Service\Tool;

use MagoAssistant\MageosShoppingFeed\Model\ToolInputException;
use Magento\Framework\Module\Manager as ModuleManager;
use MagoAssistant\Mago\Api\Tool\AvailabilityAwareToolInterface;
use Psr\Log\LoggerInterface;

/**
 * Shared contract of the Shopping Feed tools: they exist only while the feed module is enabled.
 *
 * The feed logic lives in Model classes that di.xml injects as proxies, so nothing from
 * MageOS_ShoppingFeed is constructed when the registry builds a tool that then reports itself
 * unavailable.
 */
abstract class AbstractFeedTool implements AvailabilityAwareToolInterface
{
    public const FEED_MODULE = 'MageOS_ShoppingFeed';

    /**
     * @param ModuleManager $moduleManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ModuleManager $moduleManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritdoc
     */
    public function isAvailable(): bool
    {
        return $this->moduleManager->isEnabled(self::FEED_MODULE);
    }

    /**
     * @inheritdoc
     */
    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * @inheritdoc
     */
    public function isReadOnlyAction(array $input): bool
    {
        return $this->isReadOnly();
    }

    /**
     * @inheritdoc
     */
    public function getInstructions(): string
    {
        return '';
    }

    /**
     * Run the call and turn a failure into an error result the model can explain
     *
     * Only our input errors go to the model. Other exceptions may include paths, SQL or stored data.
     *
     * @param callable $call
     * @return array
     */
    protected function guarded(callable $call): array
    {
        try {
            return $call();
        } catch (ToolInputException $exception) {
            return ['error' => $exception->getMessage()];
        } catch (\Throwable $exception) {
            $this->logger->critical($exception);
            return ['error' => 'Shopping Feed could not complete the request. The error log has the details.'];
        }
    }
}
