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
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Error as JsonRpcError;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\MessageInterface;
use Matomo\Dependencies\McpServer\Mcp\Schema\Notification\InitializedNotification;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\ListRootsRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\ListToolsRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\PingRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\RequestMeta;
use Matomo\Dependencies\McpServer\Mcp\Schema\Result\CallToolResult;
use Matomo\Dependencies\McpServer\Mcp\Schema\Result\InputRequiredResult;
use Matomo\Dependencies\McpServer\Mcp\Server\Exception\MissingRequiredClientCapabilityException;
use Matomo\Dependencies\McpServer\Mcp\Server\Server;
use Matomo\Dependencies\McpServer\Mcp\Server\Session\InMemorySessionStore;
use Piwik\Config;
use Piwik\Log\LoggerInterface;
use Piwik\Piwik;
use Piwik\Plugins\McpServer\Contracts\Events\McpInitializedEvent;
use Piwik\Plugins\McpServer\Contracts\Events\McpInitializeEvent;
use Piwik\Plugins\McpServer\Contracts\Events\McpServerEvent;
use Piwik\Plugins\McpServer\Contracts\Events\McpToolCallEvent;
use Piwik\Plugins\McpServer\Contracts\Events\McpToolInputRequiredEvent;
use Piwik\Plugins\McpServer\Contracts\Events\McpToolsListEvent;
use Piwik\Plugins\McpServer\Contracts\McpTool;
use Piwik\Plugins\McpServer\Contracts\McpToolAnnotations;
use Piwik\Plugins\McpServer\McpServerFactory;
use Piwik\Plugins\McpServer\Support\Logging\ToolCallParameterFormatter;
use Piwik\Plugins\McpServer\tests\Framework\FixedMcpToolsProvider;
use Piwik\Plugins\McpServer\tests\Framework\McpTestHelper;
use Piwik\Plugins\McpServer\tests\Framework\StubMcpTool;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Psr\Container\ContainerInterface;

/**
 * End to end: real JSON-RPC traffic in both protocol eras reaches `McpServer.serverEvent`.
 *
 * @group McpServer
 * @group Plugins
 */
class ServerEventBridgeRegistrationTest extends IntegrationTestCase
{
    /** @var array<mixed>|null */
    private ?array $originalMcpServerConfig = null;

    /** @var list<McpServerEvent> */
    private array $captured = [];

    public function setUp(): void
    {
        parent::setUp();

        $originalConfig = Config::getInstance()->McpServer ?? null;
        $this->originalMcpServerConfig = is_array($originalConfig) ? $originalConfig : null;
        Config::getInstance()->McpServer = [];

        $this->captured = [];
        Piwik::addAction('McpServer.serverEvent', function (McpServerEvent $event): void {
            $this->captured[] = $event;
        });
    }

    public function tearDown(): void
    {
        Config::getInstance()->McpServer = $this->originalMcpServerConfig;

        parent::tearDown();
    }

    public function testInitializeRequestPublishesInitializeEvent(): void
    {
        $server = $this->buildServer();

        McpTestHelper::initializeSession($server);

        $event = $this->onlyCaptured(McpInitializeEvent::class);
        self::assertSame('test-client', $event->clientName);
        self::assertSame('1.0.0', $event->clientVersion);
        self::assertSame('http', $event->transport);
        self::assertSame(MessageInterface::PROTOCOL_VERSION->value, $event->protocolVersion);
        self::assertNotNull($event->sessionId);
    }

    public function testInitializedNotificationPublishesInitializedEvent(): void
    {
        $server = $this->buildServer();
        $sessionId = McpTestHelper::initializeSession($server);

        $notification = json_encode(
            new InitializedNotification(),
            JSON_THROW_ON_ERROR,
        );
        McpTestHelper::postJson($server, $notification, ['Mcp-Session-Id' => $sessionId]);

        $event = $this->onlyCaptured(McpInitializedEvent::class);
        self::assertSame($sessionId, $event->sessionId);
    }

    public function testListToolsRequestPublishesToolNames(): void
    {
        $server = $this->buildServer();
        $sessionId = McpTestHelper::initializeSession($server);

        $response = McpTestHelper::postJson(
            $server,
            McpTestHelper::makeListToolsRequest('list-1'),
            ['Mcp-Session-Id' => $sessionId],
        );
        McpTestHelper::decodeResponse($response);

        $event = $this->onlyCaptured(McpToolsListEvent::class);
        self::assertSame([], $event->toolNames);
        self::assertSame($sessionId, $event->sessionId);
    }

    /**
     * The list decorator publishes a failed listing and the bridge skips the SDK's error event
     * for it, so a client error still yields exactly one event.
     */
    public function testFailedListToolsRequestPublishesOneGenericEvent(): void
    {
        $server = $this->buildServer();
        $sessionId = McpTestHelper::initializeSession($server);
        $this->captured = [];
        $request = (new ListToolsRequest('not-a-cursor'))->withId('list-bad-cursor-1');

        $response = McpTestHelper::postJson(
            $server,
            json_encode($request, JSON_THROW_ON_ERROR),
            ['Mcp-Session-Id' => $sessionId],
        );
        McpTestHelper::decodeError($response);

        // Every event is a McpServerEvent, so this also asserts nothing else was published.
        $event = $this->onlyCaptured(McpServerEvent::class);
        self::assertSame(McpServerEvent::class, $event::class);
        self::assertSame(ListToolsRequest::getMethod(), $event->method);
        self::assertSame($sessionId, $event->sessionId);
    }

    public function testOtherHandledRequestPublishesGenericEvent(): void
    {
        $server = $this->buildServer();
        $sessionId = McpTestHelper::initializeSession($server);
        $request = (new PingRequest())->withId('ping-1');

        $response = McpTestHelper::postJson(
            $server,
            json_encode($request, JSON_THROW_ON_ERROR),
            ['Mcp-Session-Id' => $sessionId],
        );
        McpTestHelper::decodeResponse($response);

        $matches = array_values(array_filter(
            $this->captured,
            static fn (McpServerEvent $event): bool => $event->method === PingRequest::getMethod(),
        ));

        self::assertCount(1, $matches);
        self::assertSame(McpServerEvent::class, $matches[0]::class);
        self::assertSame($sessionId, $matches[0]->sessionId);
    }

    /**
     * A modern-era tool call is published once, with the client identity instead of a session id.
     */
    public function testModernEraToolCallPublishesToolCallEvent(): void
    {
        $server = $this->buildServer([new StubMcpTool('demo_tool')]);

        $response = McpTestHelper::postModern(
            $server,
            'tools/call',
            ['name' => 'demo_tool', 'arguments' => ['value' => 'x']],
            'modern-call-1',
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $this->captured);

        $event = $this->onlyCaptured(McpToolCallEvent::class);
        self::assertSame('demo_tool', $event->toolName);
        self::assertFalse($event->isError);
        // No handshake means no session to report; the client re-declares itself per request.
        self::assertNull($event->sessionId);
        self::assertSame('http', $event->transport);
        self::assertSame('test-client', $event->clientName);
        self::assertSame('1.0.0', $event->clientVersion);
    }

    /**
     * A result that cannot be encoded as JSON is an internal error for both the client and the
     * event, not a success the SDK then fails to send.
     *
     * @dataProvider provideResultsThatCannotBeEncoded
     *
     * @param array<string, mixed>|null $meta
     */
    public function testModernEraResultThatCannotBeEncodedPublishesWhatTheClientReceived(
        string $text,
        ?array $meta,
    ): void {
        $built = new CallToolResult([new TextContent($text)], meta: $meta);
        $server = $this->buildServer([$this->resultTool('encoding_tool', $built)]);

        $response = McpTestHelper::postModern(
            $server,
            'tools/call',
            ['name' => 'encoding_tool', 'arguments' => new \stdClass()],
            'modern-encoding-1',
        );

        $event = $this->onlyCaptured(McpToolCallEvent::class);
        self::assertTrue($event->isError);
        self::assertSame(JsonRpcError::INTERNAL_ERROR, $event->errorCode);
        self::assertSame(JsonRpcError::INTERNAL_ERROR, McpTestHelper::decodeError($response)->code);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>|null}>
     */
    public static function provideResultsThatCannotBeEncoded(): iterable
    {
        // Plain values only: PHPUnit runs providers before the plugin registers the scoped SDK
        // autoloader, so the result is built in the test rather than here.
        yield 'invalid UTF-8 in text content' => ["caf\xE9", null];
        yield 'invalid UTF-8 in _meta' => ['ok', ['note' => "caf\xE9"]];
    }

    /**
     * A modern-era call that needs input the client declared it can give answers with the ask,
     * and the client retries with the answer as a new request.
     */
    public function testModernEraAskForInputPublishesInputRequired(): void
    {
        $server = $this->buildServer([$this->askingTool('asking_tool')]);

        $response = McpTestHelper::postModern(
            $server,
            'tools/call',
            [
                'name' => 'asking_tool',
                'arguments' => new \stdClass(),
                '_meta' => [RequestMeta::CLIENT_CAPABILITIES => (new ClientCapabilities(roots: true))->jsonSerialize()],
            ],
            'modern-ask-1',
        );

        self::assertSame(200, $response->getStatusCode());
        $event = $this->onlyCaptured(McpToolInputRequiredEvent::class);
        self::assertSame('asking_tool', $event->toolName);
        self::assertSame([], array_filter(
            $this->captured,
            static fn (McpServerEvent $event): bool => $event instanceof McpToolCallEvent,
        ));
    }

    /**
     * The SDK replaces an ask the client did not declare it can answer with `-32021` after the
     * handler returned; the event reports that, not the ask.
     */
    public function testModernEraAskTheClientCannotAnswerPublishesTheRefusal(): void
    {
        $server = $this->buildServer([$this->askingTool('asking_tool')]);

        $response = McpTestHelper::postModern(
            $server,
            'tools/call',
            ['name' => 'asking_tool', 'arguments' => new \stdClass()],
            'modern-ask-2',
        );

        self::assertSame(400, $response->getStatusCode());
        $event = $this->onlyCaptured(McpToolCallEvent::class);
        self::assertTrue($event->isError);
        self::assertSame(JsonRpcError::MISSING_REQUIRED_CLIENT_CAPABILITY, $event->errorCode);
    }

    /**
     * The modern era answers this exception with `-32021`, not the internal error a handler would
     * guess from the throw.
     */
    public function testModernEraMissingCapabilityExceptionPublishesTheCodeTheClientReceived(): void
    {
        $server = $this->buildServer([$this->askingTool('needy_tool', throwMissingCapability: true)]);

        $response = McpTestHelper::postModern(
            $server,
            'tools/call',
            ['name' => 'needy_tool', 'arguments' => new \stdClass()],
            'modern-needy-1',
        );

        self::assertSame(400, $response->getStatusCode());
        $event = $this->onlyCaptured(McpToolCallEvent::class);
        self::assertTrue($event->isError);
        self::assertSame(JsonRpcError::MISSING_REQUIRED_CLIENT_CAPABILITY, $event->errorCode);
    }

    /**
     * On a handshake-era session the SDK collects the input within the call, which publishes once.
     * The test client declares no roots capability, so the SDK refuses the ask.
     */
    public function testHandshakeEraAskTheClientCannotAnswerPublishesTheRefusalOnce(): void
    {
        $server = $this->buildServer([$this->askingTool('asking_tool')]);
        $sessionId = McpTestHelper::initializeSession($server);
        $this->captured = [];

        $response = McpTestHelper::postJson(
            $server,
            McpTestHelper::makeCallToolRequest('asking_tool', [], 'ask-handshake-1'),
            ['Mcp-Session-Id' => $sessionId],
        );
        McpTestHelper::decodeError($response);

        self::assertCount(1, $this->captured);
        $event = $this->onlyCaptured(McpToolCallEvent::class);
        self::assertSame($sessionId, $event->sessionId);
        self::assertTrue($event->isError);
        self::assertSame(JsonRpcError::MISSING_REQUIRED_CLIENT_CAPABILITY, $event->errorCode);
    }

    public function testModernEraListToolsPublishesToolNames(): void
    {
        $server = $this->buildServer([new StubMcpTool('demo_tool')]);

        $response = McpTestHelper::postModern($server, 'tools/list', [], 'modern-list-1');

        self::assertSame(200, $response->getStatusCode());

        $event = $this->onlyCaptured(McpToolsListEvent::class);
        self::assertSame(['demo_tool'], $event->toolNames);
        self::assertNull($event->sessionId);
    }

    /**
     * The SDK dispatches its events for modern-era requests too, but the session it hands them is
     * a throwaway whose id must not reach subscribers.
     */
    public function testModernEraOtherRequestPublishesGenericEventWithoutSessionId(): void
    {
        $server = $this->buildServer();

        McpTestHelper::postModern($server, 'resources/list', [], 'modern-resources-1');

        self::assertCount(1, $this->captured);
        self::assertSame(McpServerEvent::class, $this->captured[0]::class);
        self::assertSame('resources/list', $this->captured[0]->method);
        self::assertNull($this->captured[0]->sessionId);
    }

    /**
     * `mcp/sdk` 0.10 answers `server/discover` through a request handler that dispatches the SDK
     * events, so it is published like any other request: once, without a session id.
     */
    public function testModernEraServerDiscoverPublishesOneGenericEventWithoutSessionId(): void
    {
        $server = $this->buildServer();

        $response = McpTestHelper::postModern($server, 'server/discover', [], 'modern-discover-1');

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $this->captured);
        self::assertSame(McpServerEvent::class, $this->captured[0]::class);
        self::assertSame('server/discover', $this->captured[0]->method);
        self::assertNull($this->captured[0]->sessionId);
    }

    /**
     * `subscriptions/listen` is still answered inside the SDK, ahead of any handler and any SDK
     * event, so nothing is published for it.
     */
    public function testModernEraSubscriptionsListenPublishesNothing(): void
    {
        $server = $this->buildServer();

        $response = McpTestHelper::postJson(
            $server,
            McpTestHelper::makeModernRequest('subscriptions/listen', [], 'modern-listen-1'),
            McpTestHelper::modernHeaders('subscriptions/listen') + ['Accept' => 'text/event-stream'],
        );
        // The SDK flushes the stream's frames as output; a callback buffer keeps them.
        $streamed = '';
        ob_start(static function (string $chunk) use (&$streamed): string {
            $streamed .= $chunk;

            return '';
        });
        try {
            $response->getBody()->getContents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"resultType":"complete"', $streamed);
        self::assertSame([], $this->captured);
    }

    /**
     * Build a server with an empty tool set so the wiring is exercised without depending on the
     * shipped tools; the fixed tools provider bypasses container resolution.
     *
     * @param list<\Piwik\Plugins\McpServer\Contracts\McpTool> $tools
     */
    private function buildServer(array $tools = []): Server
    {
        $factory = new McpServerFactory(
            $this->createMock(LoggerInterface::class),
            new InMemorySessionStore(),
            $this->createMock(ContainerInterface::class),
            new ToolCallParameterFormatter(),
            new FixedMcpToolsProvider($tools),
        );

        return $factory->createServer();
    }

    /**
     * A tool contributed the way a plugin could, through the SDK types this plugin's own tools
     * never use: it asks for the client's roots, or fails for lacking that capability.
     */
    private function askingTool(string $name, bool $throwMissingCapability = false): McpTool
    {
        return new class ($name, $throwMissingCapability) extends McpTool {
            public function __construct(private string $toolName, private bool $throwMissingCapability)
            {
                parent::__construct();
            }

            protected function init(): void
            {
                $this->name = $this->toolName;
                $this->description = 'Test-only MCP tool that asks the client for input.';
                $this->annotations = new McpToolAnnotations(
                    readOnlyHint: true,
                    destructiveHint: false,
                    idempotentHint: true,
                    openWorldHint: false,
                );
                $this->inputSchema = ['type' => 'object', 'properties' => new \stdClass()];
            }

            public function execute(): InputRequiredResult
            {
                if ($this->throwMissingCapability) {
                    throw new MissingRequiredClientCapabilityException(new ClientCapabilities(roots: true));
                }

                return new InputRequiredResult(['roots' => new ListRootsRequest()]);
            }
        };
    }

    /**
     * A tool contributed the way a plugin could, building its own SDK result.
     */
    private function resultTool(string $name, CallToolResult $result): McpTool
    {
        return new class ($name, $result) extends McpTool {
            public function __construct(private string $toolName, private CallToolResult $result)
            {
                parent::__construct();
            }

            protected function init(): void
            {
                $this->name = $this->toolName;
                $this->description = 'Test-only MCP tool that returns a prepared result.';
                $this->annotations = new McpToolAnnotations(
                    readOnlyHint: true,
                    destructiveHint: false,
                    idempotentHint: true,
                    openWorldHint: false,
                );
                $this->inputSchema = ['type' => 'object', 'properties' => new \stdClass()];
            }

            public function execute(): CallToolResult
            {
                return $this->result;
            }
        };
    }

    /**
     * @template T of McpServerEvent
     * @param class-string<T> $expectedType
     * @return T
     */
    private function onlyCaptured(string $expectedType): McpServerEvent
    {
        $matches = array_values(array_filter(
            $this->captured,
            static fn (McpServerEvent $event): bool => $event instanceof $expectedType,
        ));

        self::assertCount(1, $matches, sprintf('Expected exactly one %s to be published.', $expectedType));

        return $matches[0];
    }
}
