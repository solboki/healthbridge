<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Mcp;

use Exception;

/**
 * A tool was called with something it cannot use. The message is written
 * for the assistant that called it, so that it can correct its request.
 */
class ToolException extends Exception {
}
