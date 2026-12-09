<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\McpServer\tests\Unit\Server\Handler\Request;

use Matomo\Dependencies\McpServer\Mcp\Schema\ClientCapabilities;
use Matomo\Dependencies\McpServer\Mcp\Schema\Content\TextContent;
use Matomo\Dependencies\McpServer\Mcp\Schema\Enum\ProtocolVersion;
use Matomo\Dependencies\McpServer\Mcp\Schema\Implementation;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Error;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\MessageInterface;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Response;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\CallToolRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\ListRootsRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\RequestMeta;
use Matomo\Dependencies\McpServer\Mcp\Schema\Result\CallToolResult;
use Matomo\Dependencies\McpServer\Mcp\Schema\Result\InputRequiredResult;
use Matomo\Dependencies\McpServer\Mcp\Server\Capability\Registry;
use Matomo\Dependencies\McpServer\Mcp\Server\Capability\Registry\ReferenceHandler;
use Matomo\Dependencies\McpServer\Mcp\Server\Exception\MissingRequiredClientCapabilityException;
use Matomo\Dependencies\McpServer\Mcp\Server\Exception\SessionRequiredException;
use Matomo\Dependencies\McpServer\Mcp\Server\Exception\ToolCallException as SdkToolCallException;
use Matomo\Dependencies\McpServer\Mcp\Server\Handler\Request\CallToolHandler;
use Matomo\Dependencies\McpServer\Mcp\Server\Handler\Request\RequestHandlerInterface;
use Matomo\Dependencies\McpServer\Mcp\Server\Session\InMemorySessionStore;
use Matomo\Dependencies\McpServer\Mcp\Server\Session\Session;
use Matomo\Dependencies\McpServer\Mcp\Server\Session\SessionInterface;
use Matomo\Dependencies\McpServer\Symfony\Component\Uid\Uuid;
use PHPUnit\Framework\TestCase;
use Piwik\Log\LoggerInterface;
use Piwik\Plugins\McpServer\Contracts\McpToolCallException;
use Piwik\Plugins\McpServer\Server\Handler\Request\CompatibleCallToolHandler;
use Piwik\Plugins\McpServer\Server\Handler\Request\ObservedCallToolHandler;
use Piwik\Plugins\McpServer\Support\Logging\McpToolCallOrigin;
use Piwik\Plugins\McpServer\Support\Logging\ToolCallParameterFormatter;
use Psr\Log\NullLogger;

/**
 * @group McpServer
 * @group Plugins
 */
class ObservedCallToolHandlerTest extends TestCase
{
    public function testSuccessLogsTelemetryContextAndReturnsResponse(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createSession('87f14d0f-7d95-4a76-b2db-bf0f1ca6f3a1');
        $request = (new CallToolRequest('demo_tool', ['id' => 4, 'query' => 'abc']))->withId('r-1');

        $registry->registerTool(
            $this->createTool('demo_tool', [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer'],
                    'query' => ['type' => 'string'],
                ],
                'required' => [],
            ]),
            static fn(int $id, string $query): array => ['ok' => $id === 4 && $query === 'abc']
        );

        $logger->expects(self::once())
            ->method('debug')
            ->with(
                'MCP Tool Call successful: {tool_name} [{formatted_arguments}] '
                . '[session={session_id}, response_bytes={response_bytes}]',
                self::callback(static function (array $context): bool {
                    return isset(
                        $context['mcp_session_id'],
                        $context['mcp_tool_name'],
                        $context['mcp_params_mode'],
                        $context['mcp_response_bytes'],
                        $context['tool_name'],
                        $context['formatted_arguments'],
                        $context['session_id'],
                        $context['response_bytes'],
                    )
                        && $context['mcp_session_id'] === '87f14d0f-7d95-4a76-b2db-bf0f1ca6f3a1'
                        && $context['mcp_tool_name'] === 'demo_tool'
                        && $context['mcp_params_mode'] === 'redacted'
                        && $context['tool_name'] === 'demo_tool'
                        && $context['formatted_arguments'] === 'id: <int>, query: <string:3>'
                        && $context['session_id'] === '87f14d0f-7d95-4a76-b2db-bf0f1ca6f3a1'
                        && $context['response_bytes'] === $context['mcp_response_bytes']
                        && is_int($context['mcp_response_bytes'])
                        && $context['mcp_response_bytes'] > 0;
                }),
            );

        $handler = $this->createObservedHandler($registry, $logger, false);
        $response = $handler->handle($request, $session);

        self::assertInstanceOf(Response::class, $response);
        self::assertInstanceOf(CallToolResult::class, $response->result);
        self::assertFalse($response->result->isError);
    }

    public function testUnknownToolReturnsMethodNotFoundAndLogsFailure(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createSession('e6b0fd2f-24a8-4a74-bf74-ec56d99963dd');
        $request = (new CallToolRequest('missing_tool', ['query' => 'secret']))->withId('r-2');

        $logger->expects(self::once())
            ->method('debug')
            ->with(
                'MCP Tool Call failed: {error_message} [{formatted_arguments}] [session={session_id}]',
                self::callback(static fn(array $context): bool => ($context['mcp_params_mode'] ?? null) === 'redacted'
                    && ($context['mcp_session_id'] ?? null) === 'e6b0fd2f-24a8-4a74-bf74-ec56d99963dd'
                    && ($context['error_message'] ?? null) === 'Tool not found: "missing_tool".'
                    && ($context['formatted_arguments'] ?? null) === 'query: <string:6>'
                    && ($context['session_id'] ?? null) === 'e6b0fd2f-24a8-4a74-bf74-ec56d99963dd'),
            );

        $handler = $this->createObservedHandler($registry, $logger, false);
        $error = $handler->handle($request, $session);

        self::assertInstanceOf(Error::class, $error);
        self::assertSame(Error::METHOD_NOT_FOUND, $error->code);
    }

    public function testValidationFailureReturnsInvalidParamsAndKeepsRedactedLogging(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createSession('c552b0bc-8d0c-4e3f-bf2a-e6d6d42d1ecf');
        $request = (new CallToolRequest('demo_tool', ['query' => 'secret']))->withId('r-3');

        $registry->registerTool($this->createTool('demo_tool', [
            'type' => 'object',
            'properties' => ['id' => ['type' => 'integer']],
            'required' => ['id'],
        ]), static fn(int $id): array => ['id' => $id]);

        $logger->expects(self::once())
            ->method('debug')
            ->with(
                self::callback(static function (string $message): bool {
                    return $message === 'MCP Tool Call failed: {error_message} '
                        . '[{formatted_arguments}] [session={session_id}]'
                        && !str_contains($message, 'secret');
                }),
                self::callback(static function (array $context): bool {
                    if (
                        !isset($context['error_message'], $context['formatted_arguments'])
                        || !is_string($context['error_message'])
                        || !is_string($context['formatted_arguments'])
                    ) {
                        return false;
                    }

                    return str_contains($context['error_message'], 'Invalid parameters for tool')
                        && $context['formatted_arguments'] === 'query: <string:6>'
                        && !str_contains($context['formatted_arguments'], 'secret');
                }),
            );

        $handler = $this->createObservedHandler($registry, $logger, false);
        $error = $handler->handle($request, $session);

        self::assertInstanceOf(Error::class, $error);
        self::assertSame(Error::INVALID_PARAMS, $error->code);
    }

    public function testToolCallExceptionReturnsToolErrorResponseAndLogsFailure(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createSession('9d7bbcf8-c0c4-4379-87be-ae04689f80e1');
        $request = (new CallToolRequest('demo_tool', ['id' => 1]))->withId('r-4');

        $registry->registerTool(
            $this->createTool('demo_tool', [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer']],
                'required' => [],
            ]),
            static function (): void {
                throw new McpToolCallException('Tool execution failed');
            },
        );

        $logger->expects(self::once())
            ->method('debug')
            ->with(
                'MCP Tool Call failed: {error_message} [{formatted_arguments}] [session={session_id}]',
                self::callback(static fn(mixed $context): bool => is_array($context)
                    && ($context['error_message'] ?? null) === 'Tool execution failed'
                    && ($context['formatted_arguments'] ?? null) === 'id: <int>'
                    && ($context['session_id'] ?? null) === '9d7bbcf8-c0c4-4379-87be-ae04689f80e1'
                    && ($context['mcp_session_id'] ?? null) === '9d7bbcf8-c0c4-4379-87be-ae04689f80e1'),
            );

        $handler = $this->createObservedHandler($registry, $logger, false);
        $response = $handler->handle($request, $session);

        self::assertInstanceOf(Response::class, $response);
        self::assertInstanceOf(CallToolResult::class, $response->result);
        self::assertTrue($response->result->isError);
    }

    public function testModernEraCallLogsNoSessionInsteadOfTheThrowawayId(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        // What the SDK hands a 2026-07-28 request: a fresh in-memory session
        // carrying that request's own declaration.
        $session = $this->createSession('a7c3e1f0-5b2d-4e8a-9c6f-1d4b7e0a3c52');
        $session->set(RequestMeta::class, new RequestMeta(
            ProtocolVersion::V2026_07_28->value,
            new ClientCapabilities(),
            new Implementation('test-client', '1.0.0'),
        ));
        $request = (new CallToolRequest('demo_tool', []))->withId('r-modern');

        $registry->registerTool(
            $this->createTool('demo_tool', ['type' => 'object', 'properties' => [], 'required' => []]),
            static fn (): CallToolResult => new CallToolResult([new TextContent('ok')]),
        );

        $logger->expects(self::once())
            ->method('debug')
            ->with(
                self::stringStartsWith('MCP Tool Call successful:'),
                self::callback(static fn (mixed $context): bool => is_array($context)
                    && ($context['mcp_session_id'] ?? null) === 'none'
                    && ($context['session_id'] ?? null) === 'none'),
            );

        $this->createObservedHandler($registry, $logger, false)->handle($request, $session);
    }

    public function testUnreadableHandshakeSessionIdIsLoggedAsUnknownNotNone(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createMock(SessionInterface::class);
        $session->method('getId')->willThrowException(new \RuntimeException('no id'));
        $request = (new CallToolRequest('demo_tool', []))->withId('r-unreadable');

        $registry->registerTool(
            $this->createTool('demo_tool', ['type' => 'object', 'properties' => [], 'required' => []]),
            static fn (): CallToolResult => new CallToolResult([new TextContent('ok')]),
        );

        $logger->expects(self::once())
            ->method('debug')
            ->with(
                self::stringStartsWith('MCP Tool Call successful:'),
                self::callback(static fn (mixed $context): bool => is_array($context)
                    && ($context['mcp_session_id'] ?? null) === 'unknown'
                    && ($context['session_id'] ?? null) === 'unknown'),
            );

        $this->createObservedHandler($registry, $logger, false)->handle($request, $session);
    }

    public function testAskForInputIsLoggedAsAnAskNotAFailure(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createSession('3b1f6a52-56d2-4d0e-9b8f-0c51f1f2a7d4');
        $request = (new CallToolRequest('demo_tool', []))->withId('r-ask');

        $registry->registerTool(
            $this->createTool('demo_tool', ['type' => 'object', 'properties' => [], 'required' => []]),
            static fn (): InputRequiredResult => new InputRequiredResult(['roots' => new ListRootsRequest()]),
        );

        $logger->expects(self::once())
            ->method('debug')
            ->with(
                'MCP Tool Call requested client input: {tool_name} [{formatted_arguments}] [session={session_id}]',
                self::callback(static fn (mixed $context): bool => is_array($context)
                    && ($context['tool_name'] ?? null) === 'demo_tool'
                    && ($context['session_id'] ?? null) === '3b1f6a52-56d2-4d0e-9b8f-0c51f1f2a7d4'),
            );

        $response = $this->createObservedHandler($registry, $logger, false)->handle($request, $session);

        self::assertInstanceOf(Response::class, $response);
        self::assertInstanceOf(InputRequiredResult::class, $response->result);
    }

    public function testMissingClientCapabilityIsLoggedAsAFailureAndRethrown(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createSession('8c0d4e2a-91b7-4f3c-a6d5-2e7f9b1c4d60');
        $request = (new CallToolRequest('demo_tool', []))->withId('r-capability');
        $exception = new MissingRequiredClientCapabilityException(new ClientCapabilities(elicitation: true));

        $registry->registerTool(
            $this->createTool('demo_tool', ['type' => 'object', 'properties' => [], 'required' => []]),
            static function () use ($exception): void {
                throw $exception;
            },
        );

        $logger->expects(self::once())
            ->method('debug')
            ->with(
                'MCP Tool Call failed: {error_message} [{formatted_arguments}] [session={session_id}]',
                self::callback(static fn (mixed $context): bool => is_array($context)
                    && ($context['error_message'] ?? null) === $exception->getMessage()
                    && ($context['session_id'] ?? null) === '8c0d4e2a-91b7-4f3c-a6d5-2e7f9b1c4d60'),
            );

        $handler = $this->createObservedHandler($registry, $logger, false);

        $this->expectExceptionObject($exception);
        $handler->handle($request, $session);
    }

    public function testMissingSessionIsLoggedAsAFailureAndRethrown(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createSession('5e2b7c41-0d3a-4f86-9b1e-7a4c2d8f6e03');
        $request = (new CallToolRequest('demo_tool', []))->withId('r-session');
        $exception = new SessionRequiredException('Requests to the client need a session.');

        $registry->registerTool(
            $this->createTool('demo_tool', ['type' => 'object', 'properties' => [], 'required' => []]),
            static function () use ($exception): void {
                throw $exception;
            },
        );

        $logger->expects(self::once())
            ->method('debug')
            ->with(
                'MCP Tool Call failed: {error_message} [{formatted_arguments}] [session={session_id}]',
                self::callback(static fn (mixed $context): bool => is_array($context)
                    && ($context['error_message'] ?? null) === 'Requests to the client need a session.'
                    && ($context['session_id'] ?? null) === '5e2b7c41-0d3a-4f86-9b1e-7a4c2d8f6e03'),
            );

        $handler = $this->createObservedHandler($registry, $logger, false);

        $this->expectExceptionObject($exception);
        $handler->handle($request, $session);
    }

    public function testUnexpectedThrowableReturnsInternalErrorAndLogsFailure(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createSession('f47ac10b-58cc-4372-a567-0e02b2c3d479');
        $request = (new CallToolRequest('demo_tool', ['id' => 1]))->withId('r-5');

        $registry->registerTool(
            $this->createTool('demo_tool', [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer']],
                'required' => [],
            ]),
            static function (): void {
                throw new \RuntimeException('boom');
            },
        );

        $logger->expects(self::once())
            ->method('debug')
            ->with(
                'MCP Tool Call failed: {error_message} [{formatted_arguments}] [session={session_id}]',
                self::callback(static fn(mixed $context): bool => is_array($context)
                    && ($context['error_message'] ?? null) === 'Error while executing tool'
                    && ($context['formatted_arguments'] ?? null) === 'id: <int>'
                    && ($context['session_id'] ?? null) === 'f47ac10b-58cc-4372-a567-0e02b2c3d479'
                    && ($context['mcp_session_id'] ?? null) === 'f47ac10b-58cc-4372-a567-0e02b2c3d479'),
            );

        $handler = $this->createObservedHandler($registry, $logger, false);
        $error = $handler->handle($request, $session);

        self::assertInstanceOf(Error::class, $error);
        self::assertSame(Error::INTERNAL_ERROR, $error->code);
    }

    public function testWrapperMatchesSdkPayloadForSuccessPath(): void
    {
        $session = $this->createSession('df3ecd9b-9f75-4203-abca-9d796ebbb1ab');
        $request = (new CallToolRequest('demo_tool', ['id' => 4, 'query' => 'abc']))->withId('parity-success');

        $registryForObserved = new Registry();
        $registryForSdk = new Registry();

        $tool = $this->createTool('demo_tool', [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer'],
                'query' => ['type' => 'string'],
            ],
            'required' => [],
        ]);

        $callback = static fn(int $id, string $query): array => ['ok' => $id === 4 && $query === 'abc'];
        $registryForObserved->registerTool($tool, $callback);
        $registryForSdk->registerTool($tool, $callback);

        $observed = $this->createObservedHandler($registryForObserved, $this->createMock(LoggerInterface::class), false)
            ->handle($request, $session);
        $sdk = $this->createSdkHandler($registryForSdk)->handle($request, $session);

        self::assertSame($this->encodeMessage($sdk), $this->encodeMessage($observed));
    }

    public function testWrapperMatchesSdkPayloadForFailurePaths(): void
    {
        // On the handshake revisions an unknown tool keeps 6.0's -32601 where the SDK answers
        // -32602; the modern revision is where the two must agree.
        $session = $this->createSession('5f265ef3-bf92-499f-a7a7-f8ca170de6a2');
        $session->set('protocol_version', ProtocolVersion::V2026_07_28->value);

        $cases = [
            [
                'request' => (new CallToolRequest('missing_tool', ['id' => 1]))->withId('parity-missing'),
                'tool' => null,
                'callback' => null,
            ],
            [
                'request' => (new CallToolRequest('demo_tool', ['query' => 'abc']))->withId('parity-invalid'),
                'tool' => $this->createTool('demo_tool', [
                    'type' => 'object',
                    'properties' => ['id' => ['type' => 'integer']],
                    'required' => ['id'],
                ]),
                'callback' => static fn(int $id): array => ['id' => $id],
            ],
            [
                'request' => (new CallToolRequest('demo_tool', ['id' => 1]))->withId('parity-tool-error'),
                'tool' => $this->createTool('demo_tool', [
                    'type' => 'object',
                    'properties' => ['id' => ['type' => 'integer']],
                    'required' => [],
                ]),
                // Each handler can only catch its native tool-call exception type;
                // throwing the matching type into each path is what proves the
                // wrapper still produces the same wire payload as the SDK.
                'observedCallback' => static function (): void {
                    throw new McpToolCallException('Tool execution failed');
                },
                'sdkCallback' => static function (): void {
                    throw new SdkToolCallException('Tool execution failed');
                },
            ],
            [
                'request' => (new CallToolRequest('demo_tool', ['id' => 1]))->withId('parity-internal-error'),
                'tool' => $this->createTool('demo_tool', [
                    'type' => 'object',
                    'properties' => ['id' => ['type' => 'integer']],
                    'required' => [],
                ]),
                'callback' => static function (): void {
                    throw new \RuntimeException('boom');
                },
            ],
        ];

        foreach ($cases as $case) {
            $registryForObserved = new Registry();
            $registryForSdk = new Registry();

            $observedCallback = $case['observedCallback'] ?? $case['callback'];
            $sdkCallback = $case['sdkCallback'] ?? $case['callback'];

            if (isset($case['tool']) && $observedCallback !== null) {
                $registryForObserved->registerTool($case['tool'], $observedCallback);
            }
            if (isset($case['tool']) && $sdkCallback !== null) {
                $registryForSdk->registerTool($case['tool'], $sdkCallback);
            }

            $observed = $this->createObservedHandler(
                $registryForObserved,
                $this->createMock(LoggerInterface::class),
                false,
            )->handle($case['request'], $session);
            $sdk = $this->createSdkHandler($registryForSdk)
                ->handle($case['request'], $session);

            self::assertSame($this->encodeMessage($sdk), $this->encodeMessage($observed));
        }
    }

    public function testFailureLoggingSupportsPercentEncodedParametersInFullMode(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createSession('c7f81059-95ee-406e-89b9-a3f3d8f61373');
        $request = (new CallToolRequest('missing_tool', [
            'segment' => 'pageUrl=^https%253A%252F%252Fexample.org%252Fuser-guide',
        ]))->withId('r-percent-1');

        $logger->expects(self::once())
            ->method('debug')
            ->with(
                'MCP Tool Call failed: {error_message} [{formatted_arguments}] [session={session_id}]',
                self::callback(static function (array $context): bool {
                    $formattedArguments = $context['formatted_arguments'] ?? '';

                    return ($context['mcp_params_mode'] ?? null) === 'full'
                        && ($context['error_message'] ?? null) === 'Tool not found: "missing_tool".'
                        && is_string($formattedArguments)
                        && str_contains($formattedArguments, '%253A')
                        && ($context['session_id'] ?? null) === 'c7f81059-95ee-406e-89b9-a3f3d8f61373';
                }),
            );

        $handler = $this->createObservedHandler($registry, $logger, true);
        $error = $handler->handle($request, $session);

        self::assertInstanceOf(Error::class, $error);
        self::assertSame(Error::METHOD_NOT_FOUND, $error->code);
    }

    public function testFailureLogsAtWarningLevelWhenConfigured(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createSession('4f54af4e-e8fa-41a3-a699-860ea13fae8f');
        $request = (new CallToolRequest('missing_tool', []))->withId('r-warn-1');

        $logger->expects(self::once())
            ->method('warning')
            ->with(
                'MCP Tool Call failed: {error_message} [{formatted_arguments}] [session={session_id}]',
                self::isType('array'),
            );
        $logger->expects(self::never())->method('debug');

        $handler = $this->createObservedHandler($registry, $logger, false, 'WARN');
        $error = $handler->handle($request, $session);

        self::assertInstanceOf(Error::class, $error);
        self::assertSame(Error::METHOD_NOT_FOUND, $error->code);
    }

    public function testFailureLogsAtInfoLevelWhenConfigured(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createSession('0f1e1ac7-f403-44bd-a7cb-a4b1d17c65d5');
        $request = (new CallToolRequest('missing_tool', []))->withId('r-info-1');

        $logger->expects(self::once())
            ->method('info')
            ->with(
                'MCP Tool Call failed: {error_message} [{formatted_arguments}] [session={session_id}]',
                self::isType('array'),
            );
        $logger->expects(self::never())->method('debug');

        $handler = $this->createObservedHandler($registry, $logger, false, 'INFO');
        $error = $handler->handle($request, $session);

        self::assertInstanceOf(Error::class, $error);
        self::assertSame(Error::METHOD_NOT_FOUND, $error->code);
    }

    public function testFailureLogsAtErrorLevelWhenConfigured(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createSession('129f70c8-3136-4f81-a2e2-8d760b6d250c');
        $request = (new CallToolRequest('missing_tool', []))->withId('r-error-1');

        $logger->expects(self::once())
            ->method('error')
            ->with(
                'MCP Tool Call failed: {error_message} [{formatted_arguments}] [session={session_id}]',
                self::isType('array'),
            );
        $logger->expects(self::never())->method('debug');

        $handler = $this->createObservedHandler($registry, $logger, false, 'ERROR');
        $error = $handler->handle($request, $session);

        self::assertInstanceOf(Error::class, $error);
        self::assertSame(Error::METHOD_NOT_FOUND, $error->code);
    }

    public function testHttpOriginIsRecordedWhenSessionHasNoMarker(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createSession('5a8f1a40-2bf4-4d7e-9a5a-7c1cf2c61c20');
        $request = (new CallToolRequest('missing_tool', []))->withId('r-origin-http');

        $logger->expects(self::once())
            ->method('debug')
            ->with(
                self::isType('string'),
                self::callback(static fn(array $context): bool => ($context['mcp_call_origin'] ?? null)
                    === McpToolCallOrigin::ORIGIN_HTTP),
            );

        $handler = $this->createObservedHandler($registry, $logger, false);
        $handler->handle($request, $session);
    }

    public function testInternalOriginIsRecordedWhenSessionMarkerIsSet(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createSession('1b2cb118-3d23-4dbe-9d8a-32d7f0a3d911');
        $session->set(McpToolCallOrigin::SESSION_KEY, McpToolCallOrigin::ORIGIN_INTERNAL);
        $request = (new CallToolRequest('missing_tool', []))->withId('r-origin-internal');

        $logger->expects(self::once())
            ->method('debug')
            ->with(
                self::isType('string'),
                self::callback(static fn(array $context): bool => ($context['mcp_call_origin'] ?? null)
                    === McpToolCallOrigin::ORIGIN_INTERNAL),
            );

        $handler = $this->createObservedHandler($registry, $logger, false);
        $handler->handle($request, $session);
    }

    public function testUnknownOriginMarkerFallsBackToHttp(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createSession('2c3df229-4e34-4ecf-aeab-43e8014ee022');
        $session->set(McpToolCallOrigin::SESSION_KEY, 'something-unexpected');
        $request = (new CallToolRequest('missing_tool', []))->withId('r-origin-unknown');

        $logger->expects(self::once())
            ->method('debug')
            ->with(
                self::isType('string'),
                self::callback(static fn(array $context): bool => ($context['mcp_call_origin'] ?? null)
                    === McpToolCallOrigin::ORIGIN_HTTP),
            );

        $handler = $this->createObservedHandler($registry, $logger, false);
        $handler->handle($request, $session);
    }

    public function testFailureLogsAtDebugWhenVerboseConfigured(): void
    {
        $registry = new Registry();
        $logger = $this->createMock(LoggerInterface::class);
        $session = $this->createSession('80d68e8d-b9de-4a9e-bf4c-33616fe8b0a2');
        $request = (new CallToolRequest('missing_tool', []))->withId('r-verbose-1');

        $logger->expects(self::once())
            ->method('debug')
            ->with(
                'MCP Tool Call failed: {error_message} [{formatted_arguments}] [session={session_id}]',
                self::isType('array'),
            );

        $handler = $this->createObservedHandler($registry, $logger, false, 'VERBOSE');
        $error = $handler->handle($request, $session);

        self::assertInstanceOf(Error::class, $error);
        self::assertSame(Error::METHOD_NOT_FOUND, $error->code);
    }

    /**
     * @param array{
     *     type: 'object',
     *     properties: array<string, mixed>,
     *     required: array<string>|null
     * } $inputSchema
     */
    private function createTool(string $name, array $inputSchema): \Matomo\Dependencies\McpServer\Mcp\Schema\Tool
    {
        return new \Matomo\Dependencies\McpServer\Mcp\Schema\Tool($name, null, $inputSchema, null, null);
    }

    private function createSession(string $uuid): Session
    {
        return new Session(new InMemorySessionStore(), Uuid::fromString($uuid));
    }

    private function createObservedHandler(
        Registry $registry,
        LoggerInterface $logger,
        bool $fullParameterLoggingEnabled,
        string $logLevel = 'DEBUG',
    ): ObservedCallToolHandler {
        return new ObservedCallToolHandler(
            $this->createCompatibleHandler($registry),
            $logger,
            new ToolCallParameterFormatter(),
            $fullParameterLoggingEnabled,
            $logLevel,
        );
    }

    /**
     * @return RequestHandlerInterface<mixed>
     */
    private function createCompatibleHandler(Registry $registry): RequestHandlerInterface
    {
        return new CompatibleCallToolHandler($registry, new ReferenceHandler());
    }

    private function createSdkHandler(Registry $registry): CallToolHandler
    {
        return new CallToolHandler($registry, new ReferenceHandler(), new NullLogger());
    }

    private function encodeMessage(MessageInterface $message): string
    {
        $encoded = json_encode(
            $message->jsonSerialize(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        return is_string($encoded) ? $encoded : '';
    }
}
