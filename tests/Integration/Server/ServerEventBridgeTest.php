<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\McpServer\tests\Integration\Server;

use Matomo\Dependencies\McpServer\Mcp\Schema\ClientCapabilities;
use Matomo\Dependencies\McpServer\Mcp\Schema\Content\TextContent;
use Matomo\Dependencies\McpServer\Mcp\Schema\Enum\ProtocolVersion;
use Matomo\Dependencies\McpServer\Mcp\Schema\Implementation;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Error as JsonRpcError;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Request;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Response;
use Matomo\Dependencies\McpServer\Mcp\Schema\Notification\InitializedNotification;
use Matomo\Dependencies\McpServer\Mcp\Schema\Notification\RootsListChangedNotification;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\CallToolRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\InitializeRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\ListRootsRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\ListToolsRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\PingRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\RequestMeta;
use Matomo\Dependencies\McpServer\Mcp\Schema\Result\CallToolResult;
use Matomo\Dependencies\McpServer\Mcp\Schema\Result\InputRequiredResult;
use Matomo\Dependencies\McpServer\Mcp\Schema\Result\ListToolsResult;
use Matomo\Dependencies\McpServer\Mcp\Schema\Tool;
use Matomo\Dependencies\McpServer\Mcp\Server\Event\ErrorEvent;
use Matomo\Dependencies\McpServer\Mcp\Server\Event\NotificationEvent;
use Matomo\Dependencies\McpServer\Mcp\Server\Event\RequestEvent;
use Matomo\Dependencies\McpServer\Mcp\Server\Event\ResponseEvent;
use Matomo\Dependencies\McpServer\Mcp\Server\Session\InMemorySessionStore;
use Matomo\Dependencies\McpServer\Mcp\Server\Session\Session;
use Matomo\Dependencies\McpServer\Mcp\Server\Session\SessionInterface;
use Matomo\Dependencies\McpServer\Symfony\Component\Uid\Uuid;
use Piwik\Log\LoggerInterface;
use Piwik\Piwik;
use Piwik\Plugins\McpServer\Contracts\Events\McpInitializedEvent;
use Piwik\Plugins\McpServer\Contracts\Events\McpInitializeEvent;
use Piwik\Plugins\McpServer\Contracts\Events\McpServerEvent;
use Piwik\Plugins\McpServer\Contracts\Events\McpToolCallEvent;
use Piwik\Plugins\McpServer\Contracts\Events\McpToolInputRequiredEvent;
use Piwik\Plugins\McpServer\Server\ServerEventBridge;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;

/**
 * Exercises {@see ServerEventBridge::dispatch()} with hand-built SDK events and asserts the
 * neutral {@see McpServerEvent} it re-publishes on the `McpServer.serverEvent` Matomo event.
 *
 * Runs as an integration test so the real {@see Piwik::postEvent()} dispatcher is available;
 * the framework resets registered observers between tests, so the capture observer added in
 * {@see setUp()} cannot leak into other test classes.
 *
 * @group McpServer
 * @group Plugins
 */
class ServerEventBridgeTest extends IntegrationTestCase
{
    private const SESSION_UUID = '87f14d0f-7d95-4a76-b2db-bf0f1ca6f3a1';

    /** @var list<McpServerEvent> */
    private array $captured = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->captured = [];
        Piwik::addAction('McpServer.serverEvent', function (McpServerEvent $event): void {
            $this->captured[] = $event;
        });
    }

    public function testDispatchReturnsTheSameEventInstance(): void
    {
        $bridge = $this->bridge();
        $event = new RequestEvent(
            $this->request(new CallToolRequest('demo', []), 'r-1'),
            $this->session(),
        );

        self::assertSame($event, $bridge->dispatch($event));
    }

    public function testInitializeResponsePublishesInitializeEvent(): void
    {
        $request = $this->request(
            new InitializeRequest('2025-03-26', new ClientCapabilities(), new Implementation('acme-client', '3.1.4')),
            'init-1',
        );

        $this->bridge()->dispatch($this->responseEvent($request, null, $this->session()));

        $event = $this->singleCaptured(McpInitializeEvent::class);
        self::assertSame(McpServerEvent::METHOD_INITIALIZE, $event->method);
        self::assertSame(self::SESSION_UUID, $event->sessionId);
        self::assertSame('acme-client', $event->clientName);
        self::assertSame('3.1.4', $event->clientVersion);
        self::assertSame('2025-03-26', $event->protocolVersion);
        self::assertSame('http', $event->transport);
    }

    public function testCallToolResponsePublishesToolCallTimedFromItsRequestEvent(): void
    {
        $bridge = $this->bridge();
        $request = $this->request(new CallToolRequest('report_get', ['id' => 1]), 'call-1');
        $session = $this->handshakeSession();

        $bridge->dispatch(new RequestEvent($request, $session));
        self::assertSame([], $this->captured, 'Nothing may be published before the call completes.');
        usleep(2000);
        $bridge->dispatch($this->responseEvent($request, $this->callToolResult(false), $session));

        $event = $this->singleCaptured(McpToolCallEvent::class);
        self::assertSame(McpServerEvent::METHOD_TOOLS_CALL, $event->method);
        self::assertSame('report_get', $event->toolName);
        self::assertFalse($event->isError);
        self::assertNull($event->errorCode);
        self::assertGreaterThanOrEqual(1, $event->durationMs);
        // The session identifies a handshake-era caller; its initialize event carries the client.
        self::assertSame(self::SESSION_UUID, $event->sessionId);
        self::assertNull($event->transport);
        self::assertNull($event->clientName);
        self::assertSame(ProtocolVersion::V2025_06_18->value, $event->protocolVersion);
    }

    public function testCallToolWithoutRequestEventReportsZeroDuration(): void
    {
        $request = $this->request(new CallToolRequest('report_get', []), 'call-untimed');

        $this->bridge()->dispatch($this->responseEvent($request, $this->callToolResult(false), $this->session()));

        self::assertSame(0, $this->singleCaptured(McpToolCallEvent::class)->durationMs);
    }

    public function testCallToolResultFlaggedAsErrorPublishesError(): void
    {
        $request = $this->request(new CallToolRequest('report_get', []), 'call-2');

        $this->bridge()->dispatch($this->responseEvent($request, $this->callToolResult(true), $this->session()));

        $event = $this->singleCaptured(McpToolCallEvent::class);
        self::assertTrue($event->isError);
        self::assertNull($event->errorCode);
    }

    /**
     * The code comes from the error the SDK sends, not from where the call failed: the SDK maps a
     * thrown exception, or replaces an ask the client cannot answer, after the handler returned.
     */
    public function testCallToolErrorPublishesTheCodeTheClientReceived(): void
    {
        $bridge = $this->bridge();
        $request = $this->request(new CallToolRequest('report_get', []), 'err-1');
        $error = new JsonRpcError('err-1', JsonRpcError::MISSING_REQUIRED_CLIENT_CAPABILITY, 'roots needed');

        $bridge->dispatch(new RequestEvent($request, $this->session()));
        $bridge->dispatch(new ErrorEvent($error, $request, $this->session(), null));

        $event = $this->singleCaptured(McpToolCallEvent::class);
        self::assertSame('report_get', $event->toolName);
        self::assertTrue($event->isError);
        self::assertSame(JsonRpcError::MISSING_REQUIRED_CLIENT_CAPABILITY, $event->errorCode);
    }

    /**
     * A modern-era call can answer with an ask the client fulfils by retrying. That is neither a
     * failure nor the tool's result, so it is not published as a tool call a subscriber would count.
     */
    public function testCallToolAskForInputPublishesInputRequiredNotACall(): void
    {
        $request = $this->request(new CallToolRequest('report_get', []), 'ask-1');
        $ask = new InputRequiredResult(['roots' => new ListRootsRequest()]);

        $this->bridge()->dispatch($this->responseEvent($request, $ask, $this->modernSession()));

        $event = $this->singleCaptured(McpToolInputRequiredEvent::class);
        self::assertSame(McpServerEvent::METHOD_TOOLS_CALL, $event->method);
        self::assertSame('report_get', $event->toolName);
        self::assertNull($event->sessionId);
        self::assertSame('http', $event->transport);
        self::assertSame('acme-client', $event->clientName);
        self::assertSame('3.1.4', $event->clientVersion);
        self::assertSame(ProtocolVersion::V2026_07_28->value, $event->protocolVersion);
    }

    /**
     * A modern-era request has no session, and the SDK hands it a throwaway one whose id would
     * read as a distinct single-call client. The per-request client declaration takes its place.
     */
    public function testModernEraCallToolPublishesTheCallerInsteadOfASessionId(): void
    {
        $request = $this->request(new CallToolRequest('report_get', []), 'modern-1');

        $this->bridge()->dispatch($this->responseEvent($request, $this->callToolResult(false), $this->modernSession()));

        $event = $this->singleCaptured(McpToolCallEvent::class);
        self::assertNull($event->sessionId);
        self::assertSame('http', $event->transport);
        self::assertSame('acme-client', $event->clientName);
        self::assertSame('3.1.4', $event->clientVersion);
        self::assertSame(ProtocolVersion::V2026_07_28->value, $event->protocolVersion);
    }

    /**
     * Tool listings are published by the list handler decorator. Publishing here as well would
     * report every listing twice.
     */
    public function testListToolsResponseIsLeftToTheHandlerChain(): void
    {
        $request = $this->request(new ListToolsRequest(), 'list-1');

        $result = new ListToolsResult([$this->tool('alpha')]);

        $this->bridge()->dispatch($this->responseEvent($request, $result, $this->session()));

        self::assertSame([], $this->captured);
    }

    public function testRequestEventPublishesNothing(): void
    {
        $request = $this->request(new PingRequest(), 'req-only');

        $this->bridge()->dispatch(new RequestEvent($request, $this->session()));

        self::assertSame([], $this->captured);
    }

    public function testOtherSuccessfulRequestPublishesGenericEvent(): void
    {
        $request = $this->request(new PingRequest(), 'ping-1');

        $this->bridge()->dispatch($this->responseEvent($request, null, $this->session()));

        $event = $this->singleCaptured(McpServerEvent::class);
        self::assertSame(McpServerEvent::class, $event::class);
        self::assertSame(PingRequest::getMethod(), $event->method);
        self::assertSame(self::SESSION_UUID, $event->sessionId);
    }

    public function testNonToolErrorEventPublishesGenericEvent(): void
    {
        $request = $this->request(
            new InitializeRequest('2025-03-26', new ClientCapabilities(), new Implementation('acme', '1.0')),
            'init-error',
        );
        $error = new JsonRpcError('init-error', JsonRpcError::INTERNAL_ERROR, 'boom');

        $this->bridge()->dispatch(new ErrorEvent($error, $request, $this->session(), null));

        $event = $this->singleCaptured(McpServerEvent::class);
        self::assertSame(McpServerEvent::class, $event::class);
        self::assertSame(McpServerEvent::METHOD_INITIALIZE, $event->method);
        self::assertSame(self::SESSION_UUID, $event->sessionId);
    }

    public function testInitializedNotificationPublishesInitializedEvent(): void
    {
        $this->bridge()->dispatch(new NotificationEvent(new InitializedNotification(), $this->session()));

        $event = $this->singleCaptured(McpInitializedEvent::class);
        self::assertSame(McpServerEvent::METHOD_INITIALIZED, $event->method);
        self::assertSame(self::SESSION_UUID, $event->sessionId);
    }

    public function testOtherNotificationPublishesGenericEvent(): void
    {
        $this->bridge()->dispatch(new NotificationEvent(new RootsListChangedNotification(), $this->session()));

        $event = $this->singleCaptured(McpServerEvent::class);
        self::assertSame(McpServerEvent::class, $event::class);
        self::assertSame(RootsListChangedNotification::getMethod(), $event->method);
        self::assertSame(self::SESSION_UUID, $event->sessionId);
    }

    public function testSessionIdIsNullWhenSessionIdCannotBeResolved(): void
    {
        $session = $this->createMock(SessionInterface::class);
        $session->method('getId')->willThrowException(new \RuntimeException('no id'));

        $request = $this->request(
            new InitializeRequest('2025-03-26', new ClientCapabilities(), new Implementation('acme', '1.0')),
            'init-null',
        );

        $this->bridge()->dispatch($this->responseEvent($request, null, $session));

        $event = $this->singleCaptured(McpInitializeEvent::class);
        self::assertNull($event->sessionId);
    }

    public function testFailingSubscriberIsSwallowedAndLogged(): void
    {
        Piwik::addAction('McpServer.serverEvent', static function (): void {
            throw new \RuntimeException('subscriber quoted client-name-sentinel');
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('debug')
            ->with(
                'McpServer observability bridge skipped an event: {exception_class}',
                self::identicalTo(['exception_class' => \RuntimeException::class]),
            );

        $request = $this->request(new CallToolRequest('report_get', []), 'call-throw');
        $event = $this->responseEvent($request, $this->callToolResult(false), $this->modernSession());

        // A failing subscriber must never disrupt the MCP response: dispatch still returns the event.
        self::assertSame($event, (new ServerEventBridge($logger))->dispatch($event));
    }

    private function bridge(): ServerEventBridge
    {
        return new ServerEventBridge($this->createMock(LoggerInterface::class));
    }

    private function session(string $uuid = self::SESSION_UUID): Session
    {
        return new Session(new InMemorySessionStore(), Uuid::fromString($uuid));
    }

    /**
     * A session past `initialize`, which is where the SDK records the version it negotiated.
     * Deliberately not the latest one, so a test cannot pass on a fallback to the SDK default.
     */
    private function handshakeSession(): Session
    {
        $session = $this->session();
        $session->set('protocol_version', ProtocolVersion::V2025_06_18->value);

        return $session;
    }

    private function modernSession(): Session
    {
        $session = $this->handshakeSession();
        $session->set(RequestMeta::class, new RequestMeta(
            ProtocolVersion::V2026_07_28->value,
            new ClientCapabilities(),
            new Implementation('acme-client', '3.1.4'),
        ));

        return $session;
    }

    private function request(Request $request, string $id): Request
    {
        return $request->withId($id);
    }

    private function tool(string $name): Tool
    {
        return new Tool($name, null, ['type' => 'object', 'properties' => [], 'required' => []], null, null);
    }

    private function callToolResult(bool $isError): CallToolResult
    {
        return new CallToolResult([new TextContent('result')], $isError);
    }

    /**
     * @param mixed $result the JSON-RPC result payload the SDK would have produced
     */
    private function responseEvent(Request $request, $result, SessionInterface $session): ResponseEvent
    {
        /** @var Response<mixed> $response */
        $response = new Response($request->getId(), $result);

        return new ResponseEvent($response, $request, $session);
    }

    /**
     * @template T of McpServerEvent
     * @param class-string<T> $expectedType
     * @return T
     */
    private function singleCaptured(string $expectedType): McpServerEvent
    {
        self::assertCount(1, $this->captured, 'Expected exactly one published McpServerEvent.');
        self::assertInstanceOf($expectedType, $this->captured[0]);

        return $this->captured[0];
    }
}
