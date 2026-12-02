<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\McpServer\tests\Framework;

/**
 * Integer-backed enum for tests that pin how a tool parameter of such a type is cast.
 */
enum McpTestIntLevel: int
{
    case Low = 1;
    case High = 2;
}
