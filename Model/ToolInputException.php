<?php
declare(strict_types=1);

namespace MagoAssistant\MageosShoppingFeed\Model;

use Magento\Framework\Exception\LocalizedException;

/**
 * Validation messages safe to return through Mago's unfiltered error field.
 */
class ToolInputException extends LocalizedException
{
}
