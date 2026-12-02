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
 * Immutable, SDK-agnostic description of one observed MCP server interaction.
 *
 * Posted on the `McpServer.serverEvent` event so other plugins can observe MCP usage without
 * depending on the bundled MCP SDK. This base type is the stable
 * contract: it carries only the discriminator ({@see $method}) and the session id common to
 * every interaction. Selected methods expose richer data through subclasses in this namespace
 * (e.g. {@see McpToolCallEvent}); other methods use this base event directly.
 *
 * The contract is forward-open by design:
 *  - `$method` is an open string — the constants below are hints, not an exhaustive set.
 *  - New MCP methods can use this base event or a new subclass. New fields are added as
 *    trailing-optional properties. Both approaches are backward compatible.
 *  - Observers MUST ignore methods/types they do not recognise (default to a no-op), so the
 *    server can broaden coverage without breaking existing listeners.
 *
 * Subclasses only ever expose neutral scalars, so a subscriber can never reach (or mutate) the
 * live SDK request/response/session objects.
 *
 * MCP revision `2026-07-28` has no handshake and no session: {@see $sessionId} is null, no session
 * lifecycle event is published, and tool events carry the per-request client identity.
 * `server/discover` is published with this base event. Not observed there:
 * `subscriptions/listen`, removed methods such as `ping`, requests the SDK rejects before
 * dispatch, and notifications. {@see McpToolInputRequiredEvent}
 * shares the `tools/call` method, so count calls by {@see McpToolCallEvent}, not by {@see $method}.
 *
 * A tool call whose client disconnects before the final frame of a streamed response publishes no
 * event; in the handshake era that includes a call waiting on client input, such as an elicitation.
 */
class McpServerEvent
{
    public const METHOD_INITIALIZE  = 'initialize';
    public const METHOD_INITIALIZED = 'notifications/initialized';
    public const METHOD_TOOLS_LIST  = 'tools/list';
    public const METHOD_TOOLS_CALL  = 'tools/call';
    public const METHOD_SESSION_END = 'session/end';

    public function __construct(
        public readonly string $method,
        public readonly ?string $sessionId,
    ) {
    }
}
