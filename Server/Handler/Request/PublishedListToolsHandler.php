<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\McpServer\Server\Handler\Request;

use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Error;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Request;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Response;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\ListToolsRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\Result\ListToolsResult;
use Matomo\Dependencies\McpServer\Mcp\Schema\Tool;
use Matomo\Dependencies\McpServer\Mcp\Server\Handler\Request\RequestHandlerInterface;
use Matomo\Dependencies\McpServer\Mcp\Server\Session\SessionInterface;
use Piwik\Log\LoggerInterface;
use Piwik\Plugins\McpServer\Contracts\Events\McpServerEvent;
use Piwik\Plugins\McpServer\Contracts\Events\McpToolsListEvent;
use Piwik\Plugins\McpServer\Server\ObservedCaller;
use Piwik\Plugins\McpServer\Server\ServerEventBridge;

/**
 * Publishes `tools/list` here because, unlike a tool call, its outcome is settled
 * when the handler returns; {@see ServerEventBridge} skips it. A failed listing
 * publishes the generic {@see McpServerEvent}.
 *
 * @implements RequestHandlerInterface<mixed>
 */
final class PublishedListToolsHandler implements RequestHandlerInterface
{
    /**
     * @param RequestHandlerInterface<mixed> $delegate the SDK's own list handler
     */
    public function __construct(
        private readonly RequestHandlerInterface $delegate,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function supports(Request $request): bool
    {
        return $request instanceof ListToolsRequest;
    }

    /**
     * @return Response<mixed>|Error
     */
    public function handle(Request $request, SessionInterface $session): Response|Error
    {
        \assert($request instanceof ListToolsRequest);

        try {
            $result = $this->delegate->handle($request, $session);
        } catch (\Throwable $e) {
            $this->publish($session, null);

            throw $e;
        }

        $this->publish(
            $session,
            $result instanceof Response && $result->result instanceof ListToolsResult ? $result->result : null,
        );

        return $result;
    }

    private function publish(SessionInterface $session, ?ListToolsResult $result): void
    {
        try {
            $caller = ObservedCaller::fromSession($session);

            ServerEventBridge::publishEvent($result === null
                ? new McpServerEvent(McpServerEvent::METHOD_TOOLS_LIST, $caller->sessionId)
                : new McpToolsListEvent(
                    $caller->sessionId,
                    array_values(array_map(static fn (Tool $tool): string => $tool->name, $result->tools)),
                    $caller->transport,
                    $caller->clientName,
                    $caller->clientVersion,
                    $caller->protocolVersion,
                ));
        } catch (\Throwable $e) {
            // Observability must never disrupt the MCP response. Only the exception class is
            // logged: a subscriber's message can quote the client-declared name and version.
            $this->logger->debug('McpServer tools-list event was not published: {exception_class}', [
                'exception_class' => $e::class,
            ]);
        }
    }
}
