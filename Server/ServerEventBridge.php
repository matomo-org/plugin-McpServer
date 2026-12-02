<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\McpServer\Server;

use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Request;
use Matomo\Dependencies\McpServer\Mcp\Schema\Notification\InitializedNotification;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\CallToolRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\InitializeRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\ListToolsRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\Result\CallToolResult;
use Matomo\Dependencies\McpServer\Mcp\Schema\Result\InputRequiredResult;
use Matomo\Dependencies\McpServer\Mcp\Server\Event\ErrorEvent;
use Matomo\Dependencies\McpServer\Mcp\Server\Event\NotificationEvent;
use Matomo\Dependencies\McpServer\Mcp\Server\Event\RequestEvent;
use Matomo\Dependencies\McpServer\Mcp\Server\Event\ResponseEvent;
use Matomo\Dependencies\McpServer\Mcp\Server\Session\SessionInterface;
use Piwik\Log\LoggerInterface;
use Piwik\Piwik;
use Piwik\Plugins\McpServer\Contracts\Events\McpInitializedEvent;
use Piwik\Plugins\McpServer\Contracts\Events\McpInitializeEvent;
use Piwik\Plugins\McpServer\Contracts\Events\McpServerEvent;
use Piwik\Plugins\McpServer\Contracts\Events\McpToolCallEvent;
use Piwik\Plugins\McpServer\Contracts\Events\McpToolInputRequiredEvent;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Wires into the bundled MCP SDK via the server builder's PSR-14 seam and publishes one neutral
 * {@see McpServerEvent} for each completed request and received notification on the
 * `McpServer.serverEvent` Matomo event. Internal MCP bridge calls publish through the same Matomo
 * event directly.
 *
 * `tools/call` is published from the final response or error event because the SDK can still
 * change the outcome after the handler returns (remapping exceptions, replacing an ask with
 * `-32021`). `tools/list` is skipped: {@see \Piwik\Plugins\McpServer\Server\Handler\Request\PublishedListToolsHandler}
 * publishes it. Every path is guarded — a failing subscriber must never disrupt the MCP response.
 */
final class ServerEventBridge implements EventDispatcherInterface
{
    /**
     * Keyed by the request object, which the SDK passes unchanged to the request and final events.
     *
     * @var \WeakMap<Request, float>
     */
    private \WeakMap $callStartTimes;

    public function __construct(private readonly LoggerInterface $logger)
    {
        $this->callStartTimes = new \WeakMap();
    }

    public function dispatch(object $event): object
    {
        try {
            if ($event instanceof RequestEvent) {
                $this->onRequest($event);
            } elseif ($event instanceof ResponseEvent) {
                $this->onResponse($event);
            } elseif ($event instanceof NotificationEvent) {
                $this->onNotification($event);
            } elseif ($event instanceof ErrorEvent) {
                $this->onError($event);
            }
        } catch (\Throwable $e) {
            // Observability must never disrupt the MCP response. Only the exception class is
            // logged: a subscriber's message can quote the client-declared name and version.
            $this->logger->debug('McpServer observability bridge skipped an event: {exception_class}', [
                'exception_class' => $e::class,
            ]);
        }

        return $event;
    }

    private function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if ($request instanceof CallToolRequest) {
            $this->callStartTimes[$request] = microtime(true);
        }
    }

    private function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();

        if ($request instanceof ListToolsRequest) {
            return;
        }

        if ($request instanceof CallToolRequest) {
            $result = $event->getResponse()->result;
            // An ask for input is not a completed call: the client answers it by retrying.
            if ($result instanceof InputRequiredResult) {
                $this->publishInputRequired($request, $event->getSession());
                return;
            }

            // Any other result that is not tool output means the call did not produce one.
            $isError = !$result instanceof CallToolResult || $result->isError;
            $this->publishToolCall($request, $event->getSession(), $isError, null);
            return;
        }

        $sessionId = ObservedCaller::fromSession($event->getSession())->sessionId;

        if ($request instanceof InitializeRequest) {
            self::publishEvent(new McpInitializeEvent(
                $sessionId,
                $request->clientInfo->name,
                $request->clientInfo->version,
                $request->protocolVersion,
                ObservedCaller::TRANSPORT_HTTP,
            ));
        } else {
            self::publishEvent(new McpServerEvent($event->getMethod(), $sessionId));
        }
    }

    private function onNotification(NotificationEvent $event): void
    {
        $sessionId = ObservedCaller::fromSession($event->getSession())->sessionId;

        if ($event->getNotification() instanceof InitializedNotification) {
            self::publishEvent(new McpInitializedEvent($sessionId));
            return;
        }

        self::publishEvent(new McpServerEvent($event->getMethod(), $sessionId));
    }

    private function onError(ErrorEvent $event): void
    {
        $request = $event->getRequest();

        if ($request instanceof ListToolsRequest) {
            return;
        }

        if ($request instanceof CallToolRequest) {
            $this->publishToolCall($request, $event->getSession(), true, $event->getError()->code);
            return;
        }

        self::publishEvent(new McpServerEvent(
            $request::getMethod(),
            ObservedCaller::fromSession($event->getSession())->sessionId,
        ));
    }

    private function publishToolCall(
        CallToolRequest $request,
        SessionInterface $session,
        bool $isError,
        ?int $errorCode,
    ): void {
        $caller = ObservedCaller::fromSession($session);

        self::publishEvent(new McpToolCallEvent(
            $caller->sessionId,
            $request->name,
            $isError,
            $this->takeDurationMs($request),
            $errorCode,
            $caller->transport,
            $caller->clientName,
            $caller->clientVersion,
            $caller->protocolVersion,
        ));
    }

    private function publishInputRequired(CallToolRequest $request, SessionInterface $session): void
    {
        $caller = ObservedCaller::fromSession($session);

        self::publishEvent(new McpToolInputRequiredEvent(
            $caller->sessionId,
            $request->name,
            $this->takeDurationMs($request),
            $caller->transport,
            $caller->clientName,
            $caller->clientVersion,
            $caller->protocolVersion,
        ));
    }

    private function takeDurationMs(CallToolRequest $request): int
    {
        $startedAt = $this->callStartTimes[$request] ?? null;
        unset($this->callStartTimes[$request]);

        // Defensive: the SDK always dispatches a call's request event before its final event.
        return $startedAt === null ? 0 : (int) round((microtime(true) - $startedAt) * 1000);
    }

    /**
     * Public so endpoint code outside the SDK event path can publish through the same documented
     * Matomo event call instead of duplicating `McpServer.serverEvent` documentation.
     */
    public static function publishEvent(McpServerEvent $event): void
    {
        /**
         * Triggered once for each completed MCP request, received MCP notification, and explicit
         * session termination handled by the public endpoint. Under MCP revision `2026-07-28` some
         * requests and all notifications are not observed, and there are no sessions; see
         * {@see McpServerEvent}.
         *
         * Successful and failed JSON-RPC requests and notifications observed through the bundled
         * SDK are published here. The streamable-HTTP DELETE session-termination signal is also
         * published after the SDK accepts it, because it does not cross the SDK event seam.
         * Internal tool calls use the same event with synthetic internal session ids.
         *
         * Lets other plugins observe MCP usage without depending on the bundled MCP SDK: the
         * payload is an immutable, plugin-owned {@see McpServerEvent}. Selected methods use richer
         * subclasses with method-specific data; all other methods use the base event. Subscribers
         * must ignore event types they do not recognise, so coverage can expand without breaking
         * them.
         *
         * Usage example:
         *
         *     Piwik::addAction('McpServer.serverEvent', static function (McpServerEvent $event): void {
         *         if ($event instanceof McpToolCallEvent && $event->isError) {
         *             // Record a failed tool call.
         *         }
         *     });
         *
         * @param McpServerEvent $event Immutable description of the observed interaction.
         */
        Piwik::postEvent('McpServer.serverEvent', [$event]);
    }
}
