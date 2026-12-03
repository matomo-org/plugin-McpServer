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
 * An MCP `tools/call` request completed: a client or internal bridge invoked a tool and received
 * a result or a protocol error.
 *
 * {@see $isError} is true for an error result and for a protocol error; {@see $errorCode} is the
 * JSON-RPC code of a protocol error, which an internal bridge caller receives as an `isError` result.
 *
 * {@see $transport}, {@see $clientName} and {@see $clientVersion} are null in the handshake era,
 * where the initialize event carries them, and `internal`, `Matomo` and the Matomo version for
 * internal bridge calls. Otherwise they are client-declared and unvalidated, as is {@see $toolName}
 * for an unknown tool: bound and escape them before logging, storing or rendering.
 *
 * {@see $protocolVersion} is the per-request revision on `2026-07-28` and the one negotiated at
 * `initialize` in the handshake era. It is null for internal bridge calls and for sessions with no
 * recorded negotiation, including those initialized before this plugin version.
 */
final class McpToolCallEvent extends McpServerEvent
{
    public function __construct(
        ?string $sessionId,
        public readonly string $toolName,
        public readonly bool $isError,
        public readonly int $durationMs,
        public readonly ?int $errorCode = null,
        public readonly ?string $transport = null,
        public readonly ?string $clientName = null,
        public readonly ?string $clientVersion = null,
        public readonly ?string $protocolVersion = null,
    ) {
        parent::__construct(self::METHOD_TOOLS_CALL, $sessionId);
    }
}
