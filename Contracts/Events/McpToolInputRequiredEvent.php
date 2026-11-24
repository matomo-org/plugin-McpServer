<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\McpServer\Contracts\Events;

/**
 * An MCP `tools/call` round on revision `2026-07-28` ended by asking the client for more input.
 *
 * The client answers by retrying the call, whose completion publishes an {@see McpToolCallEvent};
 * count calls on that. A tool may ask once per call: a second ask ends the call with `-32603`.
 * {@see $durationMs} covers this round only. The other fields mean the same as on
 * {@see McpToolCallEvent}; {@see $sessionId} is always null.
 */
final class McpToolInputRequiredEvent extends McpServerEvent
{
    public function __construct(
        ?string $sessionId,
        public readonly string $toolName,
        public readonly int $durationMs,
        public readonly ?string $transport = null,
        public readonly ?string $clientName = null,
        public readonly ?string $clientVersion = null,
        public readonly ?string $protocolVersion = null,
    ) {
        parent::__construct(self::METHOD_TOOLS_CALL, $sessionId);
    }
}
