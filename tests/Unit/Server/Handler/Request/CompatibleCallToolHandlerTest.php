<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\McpServer\tests\Unit\Server\Handler\Request;

use Matomo\Dependencies\McpServer\Mcp\Schema\Content\TextContent;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Error;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Response;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\CallToolRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\Result\CallToolResult;
use Matomo\Dependencies\McpServer\Mcp\Schema\Result\InputRequiredResult;
use Matomo\Dependencies\McpServer\Mcp\Server\Capability\Registry;
use Matomo\Dependencies\McpServer\Mcp\Server\Capability\Registry\ReferenceHandler;
use Matomo\Dependencies\McpServer\Mcp\Server\Exception\SessionRequiredException;
use Matomo\Dependencies\McpServer\Mcp\Server\Session\InMemorySessionStore;
use Matomo\Dependencies\McpServer\Mcp\Server\Session\Session;
use Matomo\Dependencies\McpServer\Symfony\Component\Uid\Uuid;
use PHPUnit\Framework\TestCase;
use Piwik\Log\LoggerInterface;
use Piwik\Log\NullLogger;
use Piwik\Plugins\McpServer\Contracts\McpToolCallException;
use Piwik\Plugins\McpServer\McpTools\ReportMetadata;
use Piwik\Plugins\McpServer\Server\Handler\Request\CompatibleCallToolHandler;

/**
 * @group McpServer
 * @group Plugins
 */
class CompatibleCallToolHandlerTest extends TestCase
{
    public function testAcceptsEmptyListApiParametersForReportMetadataCompatibilityPath(): void
    {
        $registry = new Registry();
        $capturedApiParameters = null;
        $request = (new CallToolRequest(ReportMetadata::TOOL_NAME, [
            'idSite' => 1,
            'apiModule' => 'Actions',
            'apiAction' => 'getPageUrls',
            'apiParameters' => [],
        ]))->withId('compat-empty-list');

        $registry->registerTool($this->createTool(ReportMetadata::TOOL_NAME), static function (
            int $idSite,
            string $apiModule,
            string $apiAction,
            array $apiParameters,
        ) use (&$capturedApiParameters): array {
            $capturedApiParameters = $apiParameters;

            return [
                'idSite' => $idSite,
                'apiModule' => $apiModule,
                'apiAction' => $apiAction,
                'apiParameters' => $apiParameters,
            ];
        });

        $handler = $this->createHandler($registry);
        $response = $handler->handle($request, $this->createSession('87f14d0f-7d95-4a76-b2db-bf0f1ca6f3a1'));

        self::assertInstanceOf(Response::class, $response);
        self::assertInstanceOf(CallToolResult::class, $response->result);
        self::assertFalse($response->result->isError);
        self::assertSame([], $capturedApiParameters);
    }

    public function testRejectsNonEmptyListApiParametersAgainstObjectOnlySchema(): void
    {
        $registry = new Registry();
        $request = (new CallToolRequest(ReportMetadata::TOOL_NAME, [
            'idSite' => 1,
            'apiModule' => 'Actions',
            'apiAction' => 'getPageUrls',
            'apiParameters' => ['flat'],
        ]))->withId('compat-non-empty-list');

        $registry->registerTool($this->createTool(ReportMetadata::TOOL_NAME), static function (): array {
            return [];
        });

        $handler = $this->createHandler($registry);
        $error = $handler->handle($request, $this->createSession('e6b0fd2f-24a8-4a74-bf74-ec56d99963dd'));

        self::assertInstanceOf(Error::class, $error);
        self::assertSame(Error::INVALID_PARAMS, $error->code);
        self::assertStringContainsString('Invalid parameters for tool', $error->message);
    }

    /**
     * A stringified integer on a tool that has an intake profile. The profile does not retype:
     * `coerceIntegerStringsForValidation()` gets `'1'` past the `integer` property and the SDK's
     * reference handler casts it against the reflected `int $idSite` on dispatch.
     * {@see testCoercesPureIntegerStringForToolWithoutIntakeProfile} is the same assertion with no
     * profile in play.
     */
    public function testAcceptsPureIntegerStringForIntegerPropertyOnAProfiledTool(): void
    {
        $registry = new Registry();
        $capturedIdSite = null;
        $request = (new CallToolRequest(ReportMetadata::TOOL_NAME, [
            'idSite' => '1',
            'apiModule' => 'Actions',
            'apiAction' => 'getPageUrls',
            'apiParameters' => [],
        ]))->withId('coerce-int-string');

        $registry->registerTool($this->createTool(ReportMetadata::TOOL_NAME), static function (
            int $idSite,
            string $apiModule,
            string $apiAction,
            array $apiParameters,
        ) use (&$capturedIdSite): array {
            $capturedIdSite = $idSite;

            return ['idSite' => $idSite];
        });

        $handler = $this->createHandler($registry);
        $response = $handler->handle($request, $this->createSession('c0e7a2b1-2f3d-4a5b-8c9d-0e1f2a3b4c5d'));

        self::assertInstanceOf(Response::class, $response);
        self::assertInstanceOf(CallToolResult::class, $response->result);
        self::assertFalse($response->result->isError);
        self::assertSame(1, $capturedIdSite);
    }

    /**
     * The same stringified integer with no intake profile in play: `toolClasses` is left empty, so
     * `IntakeNormalizer` never runs and only `coerceIntegerStringsForValidation()` can get `'1'`
     * past the `integer` property, and only the SDK's reference handler can turn it into the
     * `int $idSite` the captured argument asserts.
     *
     * `apiParameters` is omitted because the empty-list substitution is profile-driven.
     */
    public function testCoercesPureIntegerStringForToolWithoutIntakeProfile(): void
    {
        $registry = new Registry();
        $capturedIdSite = null;
        $request = (new CallToolRequest(ReportMetadata::TOOL_NAME, [
            'idSite' => '1',
            'apiModule' => 'Actions',
            'apiAction' => 'getPageUrls',
        ]))->withId('coerce-int-string-unprofiled');

        $registry->registerTool($this->createTool(ReportMetadata::TOOL_NAME), static function (
            int $idSite,
            string $apiModule,
            string $apiAction,
        ) use (&$capturedIdSite): array {
            $capturedIdSite = $idSite;

            return [];
        });

        $handler = new CompatibleCallToolHandler($registry, new ReferenceHandler());
        $response = $handler->handle($request, $this->createSession('a4c1e6f5-6d7b-8e9f-2a3b-4c5d6e7f8091'));

        self::assertInstanceOf(Response::class, $response);
        self::assertInstanceOf(CallToolResult::class, $response->result);
        self::assertFalse($response->result->isError);
        self::assertSame(1, $capturedIdSite);
    }

    public function testRejectsNonIntegerStringForIntegerProperty(): void
    {
        $registry = new Registry();
        $request = (new CallToolRequest(ReportMetadata::TOOL_NAME, [
            'idSite' => '1.5',
            'apiModule' => 'Actions',
            'apiAction' => 'getPageUrls',
            'apiParameters' => [],
        ]))->withId('reject-non-int-string');

        $registry->registerTool($this->createTool(ReportMetadata::TOOL_NAME), static function (): array {
            return [];
        });

        $handler = $this->createHandler($registry);
        $error = $handler->handle($request, $this->createSession('d1f8b3c2-3a4e-5b6c-9d0e-1f2a3b4c5d6e'));

        self::assertInstanceOf(Error::class, $error);
        self::assertSame(Error::INVALID_PARAMS, $error->code);
        self::assertStringContainsString('Invalid parameters for tool', $error->message);
    }

    public function testDoesNotCoerceStringWithinOneOfUnionButStillValidates(): void
    {
        $registry = new Registry();
        $capturedIdGoal = 'unset';

        // Union parameters are intentionally left untouched: the string form already passes
        // validation and the handler receives the raw argument, so "1" stays a string.
        $registry->registerTool($this->createTool(ReportMetadata::TOOL_NAME), static function (
            int $idSite,
            string $apiModule,
            string $apiAction,
            array $apiParameters,
            int|string|null $idGoal = null,
        ) use (&$capturedIdGoal): array {
            $capturedIdGoal = $idGoal;

            return [];
        });
        $handler = $this->createHandler($registry);

        $request = (new CallToolRequest(ReportMetadata::TOOL_NAME, [
            'idSite' => 1,
            'apiModule' => 'Actions',
            'apiAction' => 'getPageUrls',
            'apiParameters' => [],
            'idGoal' => '1',
        ]))->withId('union-numeric');

        $response = $handler->handle($request, $this->createSession('e2a9c4d3-4b5f-6c7d-0e1f-2a3b4c5d6e7f'));

        self::assertInstanceOf(Response::class, $response);
        self::assertInstanceOf(CallToolResult::class, $response->result);
        self::assertFalse($response->result->isError);
        self::assertSame('1', $capturedIdGoal);

        $nonNumericRequest = (new CallToolRequest(ReportMetadata::TOOL_NAME, [
            'idSite' => 1,
            'apiModule' => 'Actions',
            'apiAction' => 'getPageUrls',
            'apiParameters' => [],
            'idGoal' => 'ecommerceOrder',
        ]))->withId('union-non-numeric');

        $response = $handler->handle($nonNumericRequest, $this->createSession('f3b0d5e4-5c6a-7d8e-1f2a-3b4c5d6e7f80'));

        self::assertInstanceOf(Response::class, $response);
        self::assertInstanceOf(CallToolResult::class, $response->result);
        self::assertFalse($response->result->isError);
        self::assertSame('ecommerceOrder', $capturedIdGoal);
    }

    /**
     * The handshake revisions keep the `-32601` 6.0 answered for a tool this server does not
     * expose; `2026-07-28` answers `-32602`, as the SDK does, since `tools/call` itself exists.
     *
     * @dataProvider provideUnknownToolErrorCodeByProtocolVersion
     */
    public function testUnknownToolErrorCodeFollowsTheProtocolRevision(
        ?string $protocolVersion,
        int $expectedCode,
    ): void {
        $session = $this->createSession('a4c1e6f5-6d7b-4e8f-9a2b-4c5d6e7f8091');
        if ($protocolVersion !== null) {
            $session->set('protocol_version', $protocolVersion);
        }

        $handler = new CompatibleCallToolHandler(new Registry(), new ReferenceHandler());
        $error = $handler->handle((new CallToolRequest('missing_tool', []))->withId('missing'), $session);

        self::assertInstanceOf(Error::class, $error);
        self::assertSame($expectedCode, $error->code);
        self::assertSame('Tool not found: "missing_tool".', $error->message);
    }

    /**
     * @return iterable<string, array{string|null, int}>
     */
    public static function provideUnknownToolErrorCodeByProtocolVersion(): iterable
    {
        // Plain values only: PHPUnit runs providers before the plugin registers the scoped SDK
        // autoloader, so no `Matomo\Dependencies\...` class or constant can be referenced here.
        yield 'modern revision' => ['2026-07-28', -32602];
        yield 'latest handshake revision' => ['2025-11-25', -32601];
        yield 'oldest handshake revision' => ['2024-11-05', -32601];
        yield 'no negotiated revision' => [null, -32601];
    }

    /**
     * Omitted and `{}` arguments both decode to `[]`, which must still satisfy an object input
     * schema with nothing required.
     */
    public function testAcceptsEmptyArgumentsForToolWithoutRequiredParameters(): void
    {
        $registry = new Registry();
        $registry->registerTool(
            new \Matomo\Dependencies\McpServer\Mcp\Schema\Tool('no_args', null, [
                'type' => 'object',
                'properties' => ['limit' => ['type' => 'integer']],
                'additionalProperties' => false,
            ], null, null),
            static fn (?int $limit = null): array => ['limit' => $limit],
        );
        $request = (new CallToolRequest('no_args', []))->withId('empty-arguments');

        $handler = new CompatibleCallToolHandler($registry, new ReferenceHandler());
        $response = $handler->handle($request, $this->createSession('b5d2f7a6-7e8c-4f9a-8b3c-5d6e7f8091a2'));

        self::assertInstanceOf(Response::class, $response);
        self::assertInstanceOf(CallToolResult::class, $response->result);
        self::assertFalse($response->result->isError);
    }

    /**
     * Left for the SDK to answer, as its own call handler does. Unreachable over the endpoint,
     * which always runs with sessions, so pinned here.
     */
    public function testSessionRequiredExceptionIsLeftForTheSdk(): void
    {
        $registry = new Registry();
        $registry->registerTool(
            new \Matomo\Dependencies\McpServer\Mcp\Schema\Tool('needs_session', null, [
                'type' => 'object',
                'properties' => [],
            ], null, null),
            static function (): array {
                throw new SessionRequiredException('Requests to the client need a session.');
            },
        );
        $request = (new CallToolRequest('needs_session', []))->withId('needs-session');

        $handler = new CompatibleCallToolHandler($registry, new ReferenceHandler());

        $this->expectException(SessionRequiredException::class);
        $handler->handle($request, $this->createSession('c1e2d3f4-a5b6-4c7d-8e9f-0a1b2c3d4e5f'));
    }

    /**
     * A returned list is `structuredContent` on every revision, as 6.0 sent it, although the SDK
     * leaves it out up to `2025-11-25`, which only define an object there.
     *
     * @dataProvider provideListStructuredContentByProtocolVersion
     */
    public function testListResultIsStructuredContentOnEveryRevision(?string $negotiatedProtocolVersion): void
    {
        $registry = new Registry();
        $registry->registerTool(
            new \Matomo\Dependencies\McpServer\Mcp\Schema\Tool('list_result', null, [
                'type' => 'object',
                'properties' => [],
            ], null, null),
            static fn (): array => ['alpha', 'beta'],
        );
        $request = (new CallToolRequest('list_result', []))->withId('list-result');
        $session = $this->createSession('c6e3a8b7-8f9d-4a0b-9c4d-6e7f8091a2b3');
        if ($negotiatedProtocolVersion !== null) {
            // Where the SDK records the revision, for both eras.
            $session->set('protocol_version', $negotiatedProtocolVersion);
        }

        $handler = new CompatibleCallToolHandler($registry, new ReferenceHandler());
        $response = $handler->handle($request, $session);

        self::assertInstanceOf(Response::class, $response);
        self::assertInstanceOf(CallToolResult::class, $response->result);
        self::assertFalse($response->result->isError);
        self::assertSame(['alpha', 'beta'], $response->result->structuredContent);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function provideListStructuredContentByProtocolVersion(): iterable
    {
        yield 'modern revision' => ['2026-07-28'];
        yield 'latest handshake revision' => ['2025-11-25'];
        yield 'no negotiated revision' => [null];
    }

    /**
     * A tool can build its own result with any JSON value as `structuredContent`; it is sent as
     * built on every revision, as 6.0 did.
     *
     * @dataProvider provideBuiltNonObjectStructuredContentByProtocolVersion
     */
    public function testBuiltNonObjectStructuredContentIsSentAsBuiltOnEveryRevision(
        mixed $structuredContent,
        ?string $protocolVersion,
    ): void {
        $response = $this->callToolWithOutputSchema(
            static fn (): CallToolResult => new CallToolResult(
                [new TextContent('42')],
                true,
                $structuredContent,
                ['trace' => 'kept'],
            ),
            outputSchema: null,
            protocolVersion: $protocolVersion,
        );

        self::assertInstanceOf(Response::class, $response);
        self::assertInstanceOf(CallToolResult::class, $response->result);
        self::assertSame($structuredContent, $response->result->structuredContent);
        self::assertTrue($response->result->isError);
        self::assertSame(['trace' => 'kept'], $response->result->meta);
        self::assertCount(1, $response->result->content);
        self::assertInstanceOf(TextContent::class, $response->result->content[0]);
        self::assertSame('42', $response->result->content[0]->text);
    }

    /**
     * @return iterable<string, array{mixed, string|null}>
     */
    public static function provideBuiltNonObjectStructuredContentByProtocolVersion(): iterable
    {
        yield 'scalar on the modern revision' => [42, '2026-07-28'];
        yield 'list on the modern revision' => [['a', 'b'], '2026-07-28'];
        yield 'scalar on the latest handshake revision' => [42, '2025-11-25'];
        yield 'list on the latest handshake revision' => [['a', 'b'], '2025-11-25'];
        yield 'scalar without a negotiated revision' => [42, null];
        yield 'object on the latest handshake revision' => [['a' => 'b'], '2025-11-25'];
    }

    /**
     * The plugin does not repair invalid UTF-8. The SDK substitutes it in an object result and in
     * the text of an array result, but a returned string and an array's structured content reach
     * the response as they are, so the call fails here instead of after a reported success.
     *
     * @dataProvider provideReturnedValuesWithInvalidUtf8
     */
    public function testReturnedValueWithInvalidUtf8IsALoggedInternalError(\Closure $tool): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(
                self::stringContains('cannot be sent as JSON'),
                self::callback(static fn (array $context): bool => $context['tool_name'] === 'with_output'),
            );

        $response = $this->callToolWithOutputSchema($tool, outputSchema: null, logger: $logger);

        self::assertInstanceOf(Error::class, $response);
        self::assertSame(Error::INTERNAL_ERROR, $response->code);
        self::assertStringNotContainsString('caf', $response->message);
    }

    /**
     * @return iterable<string, array{\Closure}>
     */
    public static function provideReturnedValuesWithInvalidUtf8(): iterable
    {
        yield 'string' => [static fn (): string => "caf\xE9"];
        yield 'array' => [static fn (): array => ['label' => "caf\xE9"]];
    }

    /**
     * A failure message reaches the client as text content, so one that cannot be encoded fails the
     * call the same way a result does, rather than after the call was reported as completed.
     */
    public function testFailureMessageThatCannotBeEncodedIsALoggedInternalError(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(
                self::stringContains('cannot be sent as JSON'),
                self::callback(static fn (array $context): bool => $context['tool_name'] === 'with_output'),
            );

        $response = $this->callToolWithOutputSchema(
            static fn () => throw new McpToolCallException("caf\xE9"),
            outputSchema: null,
            logger: $logger,
        );

        self::assertInstanceOf(Error::class, $response);
        self::assertSame(Error::INTERNAL_ERROR, $response->code);
        self::assertSame('with-output', $response->getId());
    }

    /**
     * `Content` objects already reach the client in `content`, so an array holding them is not
     * sent again as structured content, on any revision.
     *
     * @dataProvider provideListStructuredContentByProtocolVersion
     */
    public function testArrayHoldingContentIsNotStructuredContent(?string $negotiatedProtocolVersion): void
    {
        $response = $this->callToolWithOutputSchema(
            static fn (): array => [new TextContent('alpha'), new TextContent('beta')],
            outputSchema: null,
            protocolVersion: $negotiatedProtocolVersion,
        );

        self::assertInstanceOf(Response::class, $response);
        self::assertInstanceOf(CallToolResult::class, $response->result);
        self::assertFalse($response->result->isError);
        self::assertNull($response->result->structuredContent);
        self::assertCount(2, $response->result->content);
    }

    public function testResultMetaThatCannotBeEncodedIsALoggedInternalError(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(
                self::stringContains('cannot be sent as JSON'),
                self::callback(static fn (array $context): bool => $context['tool_name'] === 'with_output'),
            );

        $response = $this->callToolWithOutputSchema(
            static fn (): CallToolResult => new CallToolResult([new TextContent('ok')], meta: ['note' => "caf\xE9"]),
            outputSchema: null,
            logger: $logger,
        );

        self::assertInstanceOf(Error::class, $response);
        self::assertSame(Error::INTERNAL_ERROR, $response->code);
    }

    /**
     * An encoding failure is a failed call, answered and logged before the SDK can count it as a
     * success.
     */
    public function testOutputThatCannotBeEncodedIsALoggedInternalError(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(
                self::stringContains('cannot be sent as JSON'),
                self::callback(static fn (array $context): bool => $context['tool_name'] === 'with_output'),
            );

        $response = $this->callToolWithOutputSchema(
            static fn (): CallToolResult => new CallToolResult(
                [new TextContent('3')],
                structuredContent: ['count' => 3, 'ratio' => \NAN],
            ),
            outputSchema: null,
            logger: $logger,
        );

        self::assertInstanceOf(Error::class, $response);
        self::assertSame(Error::INTERNAL_ERROR, $response->code);
    }

    /**
     * @param array<string, mixed>|null $outputSchema
     * @return Response<CallToolResult|InputRequiredResult>|Error
     */
    private function callToolWithOutputSchema(
        \Closure $tool,
        ?array $outputSchema = [
            'type' => 'object',
            'properties' => ['count' => ['type' => 'integer']],
            'required' => ['count'],
        ],
        LoggerInterface $logger = new NullLogger(),
        ?string $protocolVersion = null,
    ): Response|Error {
        $registry = new Registry();
        $registry->registerTool(
            new \Matomo\Dependencies\McpServer\Mcp\Schema\Tool('with_output', null, [
                'type' => 'object',
                'properties' => [],
            ], null, null, outputSchema: $outputSchema),
            $tool,
        );
        $request = (new CallToolRequest('with_output', []))->withId('with-output');

        $handler = new CompatibleCallToolHandler($registry, new ReferenceHandler(), logger: $logger);
        $session = $this->createSession('d7f4b9c8-9a0e-4b1c-8d5e-7f8091a2b3c4');
        if ($protocolVersion !== null) {
            $session->set('protocol_version', $protocolVersion);
        }

        return $handler->handle($request, $session);
    }

    /**
     * The class map stands in for what McpServerFactory collects while registering the real tool
     * objects. These cases register a reduced schema under the metadata tool's name, so the map
     * has to name its class for the tool's intake profile to apply.
     */
    private function createHandler(Registry $registry): CompatibleCallToolHandler
    {
        return new CompatibleCallToolHandler(
            $registry,
            new ReferenceHandler(),
            toolClasses: [ReportMetadata::TOOL_NAME => ReportMetadata::class],
        );
    }

    private function createTool(string $name): \Matomo\Dependencies\McpServer\Mcp\Schema\Tool
    {
        return new \Matomo\Dependencies\McpServer\Mcp\Schema\Tool($name, null, [
            'type' => 'object',
            'properties' => [
                'idSite' => ['type' => 'integer'],
                'apiModule' => ['type' => 'string'],
                'apiAction' => ['type' => 'string'],
                'apiParameters' => [
                    'type' => 'object',
                    'additionalProperties' => true,
                ],
                'idGoal' => [
                    'oneOf' => [
                        ['type' => 'integer'],
                        ['type' => 'string'],
                    ],
                ],
            ],
            'required' => ['idSite', 'apiModule', 'apiAction'],
        ], null, null);
    }

    private function createSession(string $uuid): Session
    {
        return new Session(new InMemorySessionStore(), Uuid::fromString($uuid));
    }
}
