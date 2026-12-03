<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\McpServer\Server;

use Matomo\Dependencies\McpServer\Mcp\Server\Session\SessionInterface;
use Matomo\Dependencies\McpServer\Mcp\Server\Stateless\RequestMeta;

/**
 * Who made one MCP request, as the {@see \Piwik\Plugins\McpServer\Contracts\Events\McpServerEvent}
 * contract publishes it.
 *
 * A handshake-era caller is identified by its session id alone; its client name/version are on
 * the session's {@see \Piwik\Plugins\McpServer\Contracts\Events\McpInitializeEvent}. A modern-era
 * caller is identified by its per-request declaration and reports no session id: the SDK hands it
 * a throwaway session whose random id would read as a distinct one-call client.
 */
final class ObservedCaller
{
    /**
     * Transport of the public endpoint. The bundled server is only reachable
     * over streamable HTTP, so this is constant for now.
     */
    public const TRANSPORT_HTTP = 'http';

    /**
     * @param bool $modernEra Whether the request declared itself per request (`2026-07-28`)
     *                        rather than belonging to a handshake-era session.
     */
    private function __construct(
        public readonly bool $modernEra,
        public readonly ?string $sessionId,
        public readonly ?string $transport,
        public readonly ?string $clientName,
        public readonly ?string $clientVersion,
        public readonly ?string $protocolVersion,
    ) {
    }

    public static function fromSession(SessionInterface $session): self
    {
        $meta = self::requestMeta($session);

        if ($meta === null) {
            return new self(
                false,
                self::sessionId($session),
                null,
                null,
                null,
                self::negotiatedProtocolVersion($session),
            );
        }

        return new self(
            true,
            null,
            self::TRANSPORT_HTTP,
            $meta->clientInfo?->name,
            $meta->clientInfo?->version,
            $meta->protocolVersion,
        );
    }

    /**
     * Present only on a modern-era request: it is what the stateless dispatcher
     * puts in the throwaway session to carry that request's own declaration.
     */
    private static function requestMeta(SessionInterface $session): ?RequestMeta
    {
        try {
            $meta = $session->get(RequestMeta::class);
        } catch (\Throwable) {
            return null;
        }

        return $meta instanceof RequestMeta ? $meta : null;
    }

    /**
     * Stored by the SDK's initialize handler; null for a session that never completed
     * `initialize` or completed it under an earlier plugin version.
     */
    private static function negotiatedProtocolVersion(SessionInterface $session): ?string
    {
        try {
            $version = $session->get('protocol_version');
        } catch (\Throwable) {
            return null;
        }

        return is_string($version) && $version !== '' ? $version : null;
    }

    private static function sessionId(SessionInterface $session): ?string
    {
        try {
            return $session->getId()->toRfc4122();
        } catch (\Throwable) {
            return null;
        }
    }
}
