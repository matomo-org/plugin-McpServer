<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\McpServer\tests\Integration\Server;

use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Error as JsonRpcError;
use Matomo\Dependencies\McpServer\Mcp\Server\Server;
use Matomo\Dependencies\McpServer\Mcp\Server\Session\InMemorySessionStore;
use Matomo\Dependencies\McpServer\Psr\Http\Message\ResponseInterface;
use Piwik\Config;
use Piwik\Log\LoggerInterface;
use Piwik\Plugins\McpServer\Contracts\McpTool;
use Piwik\Plugins\McpServer\Contracts\McpToolAnnotations;
use Piwik\Plugins\McpServer\Contracts\McpToolCallException;
use Piwik\Plugins\McpServer\Contracts\Ports\Api\ApiCallQueryServiceInterface;
use Piwik\Plugins\McpServer\Contracts\Ports\Api\ApiMethodSummaryQueryServiceInterface;
use Piwik\Plugins\McpServer\Contracts\Ports\Reports\ReportMetadataQueryServiceInterface;
use Piwik\Plugins\McpServer\Contracts\Ports\Reports\ReportProcessedQueryServiceInterface;
use Piwik\Plugins\McpServer\Contracts\Records\Api\ApiMethodSummaryRecord;
use Piwik\Plugins\McpServer\McpServerFactory;
use Piwik\Plugins\McpServer\McpTools\ApiCallRead;
use Piwik\Plugins\McpServer\McpTools\ReportMetadata;
use Piwik\Plugins\McpServer\McpTools\ReportProcessed;
use Piwik\Plugins\McpServer\Support\Access\RawApiAccessMode;
use Piwik\Plugins\McpServer\Support\Api\ApiMethodOperationClassifier;
use Piwik\Plugins\McpServer\Support\Logging\ToolCallParameterFormatter;
use Piwik\Plugins\McpServer\tests\Framework\FixedMcpToolsProvider;
use Piwik\Plugins\McpServer\tests\Framework\McpTestHelper;
use Piwik\Plugins\McpServer\tests\Framework\McpTestIntLevel;
use Piwik\Plugins\McpServer\tests\Framework\StatefulSystemSettingsStub;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Psr\Container\ContainerInterface;

/**
 * `tools/call` as a client sends it, in both protocol eras: arguments decoded by the SDK from the
 * request body, and the result as the client receives it.
 *
 * The report and raw API tools run with their real classes, so their intake profiles apply, over
 * ports that record what reached them and then end the call.
 *
 * @group McpServer
 * @group Plugins
 */
class CallToolWireTest extends IntegrationTestCase
{
    private const HANDSHAKE = 'handshake';
    private const MODERN = 'modern';
    private const CAPTURED = 'captured by the test port';

    /** @var array<mixed>|null */
    private ?array $originalMcpServerConfig = null;

    /** @var array<string, mixed>|null */
    private ?array $captured = null;

    private ?Server $server = null;

    private ?string $sessionId = null;

    public function setUp(): void
    {
        parent::setUp();

        $originalConfig = Config::getInstance()->McpServer ?? null;
        $this->originalMcpServerConfig = is_array($originalConfig) ? $originalConfig : null;
        Config::getInstance()->McpServer = [];
        $this->captured = null;
        $this->server = null;
        $this->sessionId = null;
    }

    public function tearDown(): void
    {
        Config::getInstance()->McpServer = $this->originalMcpServerConfig;

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideEras(): iterable
    {
        yield 'handshake era' => [self::HANDSHAKE];
        yield 'modern era' => [self::MODERN];
    }

    /**
     * A `segment` nested in `apiParameters` is lifted to the top level.
     *
     * @dataProvider provideEras
     */
    public function testNestedSegmentIsLiftedOutOfApiParameters(string $era): void
    {
        $this->callReportProcessed($era, [
            'apiParameters' => (object) ['segment' => 'browserCode==FF', 'flat' => 1],
        ]);

        self::assertSame('browserCode==FF', $this->capturedValue('segment'));
        self::assertSame(['flat' => 1], $this->capturedValue('apiParameters'));
    }

    /**
     * A top-level report control is relocated into the `apiParameters` object the client sent.
     *
     * @dataProvider provideEras
     */
    public function testTopLevelControlIsRelocatedIntoSuppliedApiParameters(string $era): void
    {
        $this->callReportProcessed($era, [
            'expanded' => true,
            'apiParameters' => (object) ['flat' => 1],
        ]);

        self::assertSame(['flat' => 1, 'expanded' => true], $this->capturedValue('apiParameters'));
    }

    /**
     * @dataProvider provideEras
     */
    public function testTopLevelControlIsRelocatedIntoEmptyApiParameters(string $era): void
    {
        $this->callReportProcessed($era, [
            'expanded' => true,
            'apiParameters' => new \stdClass(),
        ]);

        self::assertSame(['expanded' => true], $this->capturedValue('apiParameters'));
    }

    /**
     * Two locations that disagree are reported as a tool error, the channel a model reads.
     *
     * @dataProvider provideEras
     */
    public function testConflictingNestedSegmentIsAToolErrorAndPerformsNoCall(string $era): void
    {
        $result = $this->callTool($era, ReportProcessed::TOOL_NAME, self::reportArguments([
            'segment' => 'browserCode==FF',
            'apiParameters' => (object) ['segment' => 'browserCode==CH'],
        ]));

        self::assertTrue($result['isError'] ?? null);
        self::assertSame(
            "Conflicting values supplied at '/apiParameters/segment' and '/segment'. "
            . 'Supply one of them, or supply equal values.',
            self::text($result),
        );
        self::assertNull($this->captured);
    }

    /**
     * `{}` and `[]` both reach the tool as an empty parameter set.
     *
     * @dataProvider provideEmptyParameterObjects
     */
    public function testEmptyApiParametersReachTheToolAsAnEmptyArray(string $era, mixed $empty): void
    {
        $this->callReportProcessed($era, ['apiParameters' => $empty]);

        self::assertSame([], $this->capturedValue('apiParameters'));
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function provideEmptyParameterObjects(): iterable
    {
        foreach (self::provideEras() as $label => [$era]) {
            yield "{$label}, {}" => [$era, new \stdClass()];
            yield "{$label}, []" => [$era, []];
        }
    }

    /**
     * @dataProvider provideEras
     */
    public function testGoalListIsDispatchedAsAList(string $era): void
    {
        $this->callReportProcessed($era, ['goalMetricsProcessGoals' => [1, '2']]);

        self::assertSame([1, '2'], $this->capturedValue('goalMetricsProcessGoals'));
    }

    /**
     * @dataProvider provideEras
     */
    public function testReportMetadataApiParametersAreDispatchedAsAnArray(string $era): void
    {
        $result = $this->callTool($era, ReportMetadata::TOOL_NAME, [
            'idSite' => 1,
            'apiModule' => 'Goals',
            'apiAction' => 'get',
            'apiParameters' => (object) ['idGoal' => '1'],
        ]);

        self::assertSame(self::CAPTURED, self::text($result));
        self::assertSame(['idGoal' => '1'], $this->capturedValue('apiParameters'));
    }

    /**
     * Every object nested in `parameters` reaches the raw API tool as an array, the empty one too.
     *
     * @dataProvider provideEras
     */
    public function testRawApiParametersAreDispatchedAsArrays(string $era): void
    {
        $result = $this->callTool($era, ApiCallRead::TOOL_NAME, [
            'method' => 'VisitsSummary.get',
            'parameters' => (object) [
                'period' => 'day',
                'filter' => (object) ['column' => 'nb_visits'],
                'options' => new \stdClass(),
            ],
        ]);

        self::assertSame(self::CAPTURED, self::text($result));
        self::assertSame(
            ['period' => 'day', 'filter' => ['column' => 'nb_visits'], 'options' => []],
            $this->capturedValue('parameters'),
        );
    }

    /**
     * @dataProvider provideEras
     */
    public function testEmptyRawApiParametersObjectIsDispatchedAsAnEmptyArray(string $era): void
    {
        $result = $this->callTool($era, ApiCallRead::TOOL_NAME, [
            'method' => 'VisitsSummary.get',
            'parameters' => new \stdClass(),
        ]);

        self::assertSame(self::CAPTURED, self::text($result));
        self::assertSame([], $this->capturedValue('parameters'));
    }

    /**
     * A contributed tool has no intake profile, so its object fields keep the SDK's decoding: an
     * empty JSON object validates against `type: object`, and a JSON list does not.
     *
     * @dataProvider provideEras
     */
    public function testContributedToolObjectFieldKeepsTheSdkDecoding(string $era): void
    {
        $tool = $this->objectFieldTool();

        $accepted = $this->callTool($era, 'object_field_tool', ['filters' => new \stdClass()], [$tool]);
        self::assertFalse($accepted['isError'] ?? false);
        self::assertSame('{"filters":[]}', self::text($accepted));

        $error = $this->callToolExpectingError($era, 'object_field_tool', ['filters' => []], [$tool]);
        self::assertSame(self::errorStatus($era), $error['status']);
        self::assertSame(JsonRpcError::INVALID_PARAMS, $error['code']);
    }

    /**
     * Pins the decoding rule documented on {@see McpTool}. The empty nested object tells arrays and
     * `\stdClass` apart: folded at every level it encodes as `[]`, left a `\stdClass` below the top
     * level it would encode as `{}`.
     *
     * @dataProvider provideEras
     */
    public function testContributedToolUntypedParameterReceivesNestedObjectsAsStdClass(string $era): void
    {
        $nested = (object) ['period' => (object) ['from' => 'day'], 'filters' => new \stdClass()];

        $result = $this->callTool(
            $era,
            'decoding_tool',
            [
                'untyped' => $nested,
                'loose' => $nested,
                'typed' => $nested,
                'iter' => $nested,
                'union' => $nested,
                'object' => $nested,
                'std' => $nested,
            ],
            [$this->decodingTool()],
        );

        self::assertFalse($result['isError'] ?? false);
        self::assertSame(
            '{"untyped":"stdClass","loose":"stdClass","loosePeriod":"stdClass",'
            . '"typed":{"period":{"from":"day"},"filters":[]},'
            . '"iter":{"period":{"from":"day"},"filters":[]},'
            . '"union":{"period":{"from":"day"},"filters":[]},'
            . '"object":"stdClass","objectPeriod":"stdClass","std":"stdClass","stdPeriod":"stdClass"}',
            self::text($result),
        );
    }

    /**
     * The same value at a relocation source and at its target inside `apiParameters` is one value,
     * an empty JSON object included, so the call is dispatched rather than reported as a conflict.
     *
     * @dataProvider provideEras
     */
    public function testSameObjectAtRelocationSourceAndTargetIsDispatched(string $era): void
    {
        $this->callReportProcessed($era, [
            'expanded' => new \stdClass(),
            'apiParameters' => (object) ['expanded' => new \stdClass()],
        ]);

        self::assertSame(['expanded' => []], $this->capturedValue('apiParameters'));
    }

    /**
     * The same JSON object nested in `apiParameters` and at its lift target agrees, so the lifted
     * value reaches the schema, which rejects a non-string `segment` as invalid params rather than
     * as a conflict between the two locations.
     *
     * @dataProvider provideEras
     */
    public function testSameObjectAtLiftSourceAndTargetReachesSchemaValidation(string $era): void
    {
        $error = $this->callToolExpectingError(
            $era,
            ReportProcessed::TOOL_NAME,
            self::reportArguments([
                'segment' => new \stdClass(),
                'apiParameters' => (object) ['segment' => new \stdClass()],
            ]),
            $this->builtInTools(),
        );

        self::assertSame(self::errorStatus($era), $error['status']);
        self::assertSame(JsonRpcError::INVALID_PARAMS, $error['code']);
        self::assertNull($this->captured);
    }

    /**
     * An alias and its canonical key holding the same JSON object agree, so the value reaches the
     * schema, which rejects it as invalid params rather than as a conflict between the two.
     *
     * @dataProvider provideEras
     */
    public function testSameObjectAtAliasAndCanonicalKeyReachesSchemaValidation(string $era): void
    {
        $error = $this->callToolExpectingError(
            $era,
            ReportProcessed::TOOL_NAME,
            self::reportArguments(['filterLimit' => new \stdClass(), 'filter_limit' => new \stdClass()]),
            $this->builtInTools(),
        );

        self::assertSame(self::errorStatus($era), $error['status']);
        self::assertSame(JsonRpcError::INVALID_PARAMS, $error['code']);
        self::assertNull($this->captured);
    }

    /**
     * `mcp/sdk` 0.10 keeps `{}` a JSON object, so an `array`-typed argument refuses it.
     *
     * @dataProvider provideEras
     */
    public function testEmptyObjectForAnArrayTypedArgumentIsInvalidParams(string $era): void
    {
        $error = $this->callToolExpectingError(
            $era,
            ReportProcessed::TOOL_NAME,
            self::reportArguments(['goalMetricsProcessGoals' => new \stdClass()]),
            $this->builtInTools(),
        );

        self::assertSame(self::errorStatus($era), $error['status']);
        self::assertSame(JsonRpcError::INVALID_PARAMS, $error['code']);
        self::assertNull($this->captured);
    }

    /**
     * A value the tool's parameter type cannot take is invalid params, as the SDK answers it.
     *
     * @dataProvider provideEras
     */
    public function testArgumentThatCannotBeCastIsInvalidParams(string $era): void
    {
        $error = $this->callToolExpectingError(
            $era,
            'typed_tool',
            ['count' => 'many', 'label' => 'x'],
            [$this->typedTool()],
        );

        self::assertSame(JsonRpcError::INVALID_PARAMS, $error['code']);
        self::assertStringStartsWith('Parameter `count`: ', $error['message']);
    }

    /**
     * A value the parameter type cannot take exactly is refused instead of converted: a list or
     * object for a `string`, an integer beyond the platform range, a fraction for an integer-backed
     * enum.
     *
     * @dataProvider provideInexactArguments
     *
     * @param array<string, mixed> $arguments
     */
    public function testArgumentTheParameterTypeCannotTakeExactlyIsInvalidParams(
        string $era,
        array $arguments,
        string $parameter,
    ): void {
        $error = $this->callToolExpectingError($era, 'typed_tool', $arguments, [$this->typedTool()]);

        self::assertSame(self::errorStatus($era), $error['status']);
        self::assertSame(JsonRpcError::INVALID_PARAMS, $error['code']);
        self::assertStringStartsWith("Parameter `{$parameter}`: ", $error['message']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function provideInexactArguments(): iterable
    {
        $cases = [
            'list for a string' => [['count' => 1, 'label' => ['x']], 'label'],
            'object for a string' => [['count' => 1, 'label' => (object) ['x' => 1]], 'label'],
            'integer string beyond the range' => [['count' => '99999999999999999999', 'label' => 'x'], 'count'],
            'number beyond the range' => [['count' => 1.0e20, 'label' => 'x'], 'count'],
            'fraction for an int-backed enum' => [['count' => 1, 'label' => 'x', 'level' => 1.5], 'level'],
        ];

        foreach (self::provideEras() as $label => [$era]) {
            foreach ($cases as $case => [$arguments, $parameter]) {
                yield "{$label}, {$case}" => [$era, $arguments, $parameter];
            }
        }
    }

    /**
     * An explicit `null` for a nullable parameter with a default reaches the tool as `null`; an
     * omitted one still gets the default.
     *
     * @dataProvider provideEras
     */
    public function testExplicitNullForANullableParameterWithADefaultReachesTheTool(string $era): void
    {
        $explicit = $this->callTool($era, 'typed_tool', ['count' => 1, 'label' => 'x', 'mode' => null], [
            $this->typedTool(),
        ]);
        $structured = $explicit['structuredContent'] ?? null;
        self::assertIsArray($structured);
        self::assertArrayHasKey('mode', $structured);
        self::assertNull($structured['mode']);

        $omitted = $this->callTool($era, 'typed_tool', ['count' => 1, 'label' => 'x'], [$this->typedTool()]);
        $structured = $omitted['structuredContent'] ?? null;
        self::assertIsArray($structured);
        self::assertSame('default', $structured['mode'] ?? null);
    }

    /**
     * @dataProvider provideEras
     */
    public function testMissingRequiredArgumentIsInvalidParams(string $era): void
    {
        $error = $this->callToolExpectingError($era, 'typed_tool', ['count' => 3], [$this->typedTool()]);

        self::assertSame(JsonRpcError::INVALID_PARAMS, $error['code']);
        self::assertSame('Missing required argument `label`.', $error['message']);
    }

    /**
     * @dataProvider provideEras
     */
    public function testFailureInsideTheToolIsStillAnInternalError(string $era): void
    {
        $tool = $this->resultTool('throwing_tool', static function (): never {
            throw new \RuntimeException('database is gone');
        });

        $error = $this->callToolExpectingError($era, 'throwing_tool', new \stdClass(), [$tool]);

        self::assertSame(JsonRpcError::INTERNAL_ERROR, $error['code']);
        self::assertSame('Error while executing tool', $error['message']);
    }

    /**
     * @dataProvider provideEras
     */
    public function testToolFailureIsStillAToolError(string $era): void
    {
        $tool = $this->resultTool('failing_tool', static function (): never {
            throw new McpToolCallException('No such report.');
        });

        $result = $this->callTool($era, 'failing_tool', new \stdClass(), [$tool]);

        self::assertTrue($result['isError'] ?? null);
        self::assertSame('No such report.', self::text($result));
    }

    /**
     * @dataProvider provideEras
     */
    public function testArrayResultTextIsCompactJson(string $era): void
    {
        $tool = $this->resultTool('array_tool', static fn (): array => ['name' => 'demo', 'rows' => [1, 2]]);

        $result = $this->callTool($era, 'array_tool', new \stdClass(), [$tool]);

        self::assertSame('{"name":"demo","rows":[1,2]}', self::text($result));
        self::assertSame(['name' => 'demo', 'rows' => [1, 2]], $result['structuredContent'] ?? null);
    }

    /**
     * Without an output schema a string result is text only, in every era.
     *
     * @dataProvider provideEras
     */
    public function testStringResultWithoutOutputSchemaHasNoStructuredContent(string $era): void
    {
        $tool = $this->resultTool('string_tool', static fn (): string => 'plain words');

        $result = $this->callTool($era, 'string_tool', new \stdClass(), [$tool]);

        self::assertArrayNotHasKey('structuredContent', $result);
        self::assertSame('plain words', self::text($result));
    }

    /**
     * SEP-2106: on `2026-07-28` a scalar result a tool's output schema declares is structured
     * content, and its JSON is the text. The handshake revisions accept only an object there, so
     * the result stays text only.
     */
    public function testStringResultWithOutputSchemaIsStructuredOnlyOnTheModernRevision(): void
    {
        $tool = $this->resultTool('string_schema_tool', static fn (): string => 'plain words', ['type' => 'string']);

        $modern = $this->callTool(self::MODERN, 'string_schema_tool', new \stdClass(), [$tool]);
        self::assertSame('plain words', $modern['structuredContent'] ?? null);
        self::assertSame('"plain words"', self::text($modern));

        $this->server = null;
        $handshake = $this->callTool(self::HANDSHAKE, 'string_schema_tool', new \stdClass(), [$tool]);
        self::assertArrayNotHasKey('structuredContent', $handshake);
        self::assertSame('plain words', self::text($handshake));
    }

    /**
     * An explicit `null` result a tool's output schema declares is sent as `"structuredContent":
     * null` on `2026-07-28`, unlike a result with nothing to send, which leaves the member out.
     */
    public function testNullResultWithOutputSchemaIsExplicitNullOnlyOnTheModernRevision(): void
    {
        $tool = $this->resultTool('null_schema_tool', static fn (): mixed => null, ['type' => 'null']);

        $modern = $this->callTool(self::MODERN, 'null_schema_tool', new \stdClass(), [$tool]);
        self::assertArrayHasKey('structuredContent', $modern);
        self::assertNull($modern['structuredContent']);
        self::assertSame('null', self::text($modern));

        $this->server = null;
        $handshake = $this->callTool(self::HANDSHAKE, 'null_schema_tool', new \stdClass(), [$tool]);
        self::assertArrayNotHasKey('structuredContent', $handshake);
        self::assertSame('(null)', self::text($handshake));
    }

    /**
     * A `null` result is structured content only where the tool's output schema admits null; under
     * one that does not, the member is left out and the text is the plain rendering, in every era.
     *
     * @dataProvider provideEras
     */
    public function testNullResultUnderASchemaForbiddingNullHasNoStructuredContent(string $era): void
    {
        $tool = $this->resultTool('object_schema_tool', static fn (): mixed => null, ['type' => 'object']);

        $result = $this->callTool($era, 'object_schema_tool', new \stdClass(), [$tool]);

        self::assertArrayNotHasKey('structuredContent', $result);
        self::assertSame('(null)', self::text($result));
    }

    /**
     * `mcp/sdk` 0.10 requires `arguments` to be a JSON object; a list, empty or not, is refused.
     * The handshake revisions answer a JSON-RPC error inside a session with HTTP 200.
     *
     * @dataProvider provideListArguments
     *
     * @param list<mixed> $arguments
     */
    public function testListArgumentsAreRefusedAsInvalidParams(string $era, array $arguments): void
    {
        $error = $this->callToolExpectingError($era, 'array_tool', $arguments, [
            $this->resultTool('array_tool', static fn (): array => ['ok' => true]),
        ]);

        self::assertSame(self::errorStatus($era), $error['status']);
        self::assertSame(JsonRpcError::INVALID_PARAMS, $error['code']);
        self::assertSame('Parameter "arguments" must be an object.', $error['message']);
    }

    /**
     * @return iterable<string, array{string, list<mixed>}>
     */
    public static function provideListArguments(): iterable
    {
        foreach (self::provideEras() as $label => [$era]) {
            yield "{$label}, empty list" => [$era, []];
            yield "{$label}, non-empty list" => [$era, ['value']];
        }
    }

    /**
     * `null` is not an object either: refused like a list.
     *
     * @dataProvider provideEras
     */
    public function testNullArgumentsAreRefusedAsInvalidParams(string $era): void
    {
        $tools = [$this->resultTool('array_tool', static fn (): array => ['ok' => true])];

        $response = $this->postParams($era, ['name' => 'array_tool', 'arguments' => null], $tools);
        $error = McpTestHelper::decodeError($response);

        self::assertSame(self::errorStatus($era), $response->getStatusCode());
        self::assertSame(JsonRpcError::INVALID_PARAMS, $error->code);
        self::assertSame('Parameter "arguments" must be an object.', $error->message);
    }

    /**
     * @dataProvider provideEras
     */
    public function testOmittedArgumentsAreAnEmptyObject(string $era): void
    {
        $tool = $this->resultTool('array_tool', static fn (): array => ['ok' => true]);

        $result = $this->callTool($era, 'array_tool', null, [$tool]);

        self::assertFalse($result['isError'] ?? false);
        self::assertSame(['ok' => true], $result['structuredContent'] ?? null);
    }

    /**
     * The HTTP status of a JSON-RPC error answer: the modern era maps it onto the status, the
     * handshake era sends it with 200 within the session.
     */
    private static function errorStatus(string $era): int
    {
        return $era === self::MODERN ? 400 : 200;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function callReportProcessed(string $era, array $arguments): void
    {
        $result = $this->callTool($era, ReportProcessed::TOOL_NAME, self::reportArguments($arguments));

        self::assertSame(self::CAPTURED, self::text($result), 'Expected the call to reach the tool.');
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private static function reportArguments(array $arguments): array
    {
        return [
            'idSite' => 1,
            'period' => 'day',
            'date' => '2026-01-01',
            'reportUniqueId' => 'Actions_getPageUrls',
        ] + $arguments;
    }

    private function capturedValue(string $name): mixed
    {
        self::assertIsArray($this->captured, 'Expected the call to reach the tool.');
        self::assertArrayHasKey($name, $this->captured);

        return $this->captured[$name];
    }

    /**
     * The call's result as decoded from the response body, so members left out stay distinguishable
     * from members sent as `null`.
     *
     * @param array<string, mixed>|\stdClass|list<mixed>|null $arguments null leaves `arguments` out
     * @param list<McpTool>|null $tools
     * @return array<string, mixed>
     */
    private function callTool(string $era, string $name, array|\stdClass|null $arguments, ?array $tools = null): array
    {
        $response = $this->post($era, $name, $arguments, $tools);
        $body = McpTestHelper::getResponseBody($response);
        self::assertSame(200, $response->getStatusCode(), $body);

        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $result = $decoded['result'] ?? null;
        self::assertIsArray($result, $body);

        /** @var array<string, mixed> $result */
        return $result;
    }

    /**
     * @param array<string, mixed>|\stdClass|list<mixed> $arguments
     * @param list<McpTool> $tools
     * @return array{status: int, code: int, message: string}
     */
    private function callToolExpectingError(string $era, string $name, array|\stdClass $arguments, array $tools): array
    {
        $response = $this->post($era, $name, $arguments, $tools);
        $error = McpTestHelper::decodeError($response);

        return ['status' => $response->getStatusCode(), 'code' => $error->code, 'message' => $error->message];
    }

    /**
     * @param array<string, mixed>|\stdClass|list<mixed>|null $arguments
     * @param list<McpTool>|null $tools
     */
    private function post(string $era, string $name, array|\stdClass|null $arguments, ?array $tools): ResponseInterface
    {
        $params = ['name' => $name];
        if ($arguments !== null) {
            $params['arguments'] = $arguments;
        }

        return $this->postParams($era, $params, $tools);
    }

    /**
     * @param array<string, mixed> $params the `tools/call` params as sent
     * @param list<McpTool>|null $tools
     */
    private function postParams(string $era, array $params, ?array $tools): ResponseInterface
    {
        $server = $this->server ??= $this->buildServer($tools ?? $this->builtInTools());

        if ($era === self::MODERN) {
            return McpTestHelper::postModern($server, 'tools/call', $params, 'wire-call');
        }

        $this->sessionId ??= McpTestHelper::initializeSession($server);
        // Built by hand: the helper's request object always encodes `arguments` as an object.
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id' => 'wire-call',
            'method' => 'tools/call',
            'params' => $params,
        ], JSON_THROW_ON_ERROR);

        return McpTestHelper::postJson($server, $body, ['Mcp-Session-Id' => $this->sessionId]);
    }

    /**
     * @param list<McpTool> $tools
     */
    private function buildServer(array $tools): Server
    {
        $this->sessionId = null;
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
     * @return list<McpTool>
     */
    private function builtInTools(): array
    {
        $processed = $this->createMock(ReportProcessedQueryServiceInterface::class);
        $processed->method('getProcessedReport')->willReturnCallback(function (mixed ...$arguments): never {
            $this->captured = [
                'apiParameters' => $arguments[6],
                'goalMetricsProcessGoals' => $arguments[8],
                'segment' => $arguments[9],
            ];

            throw new McpToolCallException(self::CAPTURED);
        });

        $metadata = $this->createMock(ReportMetadataQueryServiceInterface::class);
        $metadata->method('getReportMetadataByModuleAction')->willReturnCallback(
            function (mixed ...$arguments): never {
                $this->captured = ['apiParameters' => $arguments[3]];

                throw new McpToolCallException(self::CAPTURED);
            },
        );

        $summaries = $this->createMock(ApiMethodSummaryQueryServiceInterface::class);
        $summaries->method('getApiMethodSummaryBySelector')->willReturn(new ApiMethodSummaryRecord(
            'VisitsSummary',
            'get',
            'VisitsSummary.get',
            [],
            ApiMethodOperationClassifier::CATEGORY_READ,
        ));
        $calls = $this->createMock(ApiCallQueryServiceInterface::class);
        $calls->method('callApi')->willReturnCallback(function (mixed ...$arguments): never {
            $this->captured = ['parameters' => $arguments[1]];

            throw new McpToolCallException(self::CAPTURED);
        });
        $settings = new StatefulSystemSettingsStub();
        $settings->currentRawApiAccessMode = RawApiAccessMode::READ;

        return [
            new ReportProcessed($processed),
            new ReportMetadata($metadata),
            new ApiCallRead($calls, $summaries, $settings),
        ];
    }

    /**
     * @param array<string, mixed> $result
     */
    private static function text(array $result): string
    {
        $contents = $result['content'] ?? null;
        self::assertIsArray($contents);
        $content = $contents[0] ?? null;
        self::assertIsArray($content);
        self::assertSame('text', $content['type'] ?? null);
        self::assertIsString($content['text'] ?? null);

        return $content['text'];
    }

    private function typedTool(): McpTool
    {
        return new class () extends McpTool {
            protected function init(): void
            {
                $this->name = 'typed_tool';
                $this->description = 'Test-only tool whose schema is looser than its parameter types.';
                $this->annotations = new McpToolAnnotations(
                    readOnlyHint: true,
                    destructiveHint: false,
                    idempotentHint: true,
                    openWorldHint: false,
                );
                $this->inputSchema = [
                    'type' => 'object',
                    'properties' => [
                        'count' => ['description' => 'Any value; execute() needs an int.'],
                        'label' => ['description' => 'Any value; execute() needs it.'],
                        'mode' => ['description' => 'Any value; execute() takes a string or null.'],
                        'level' => ['description' => 'Any value; execute() takes an int-backed enum.'],
                    ],
                ];
            }

            /**
             * @return array<string, mixed>
             */
            public function execute(
                int $count,
                string $label,
                ?string $mode = 'default',
                ?McpTestIntLevel $level = null,
            ): array {
                return ['count' => $count, 'label' => $label, 'mode' => $mode, 'level' => $level?->value];
            }
        };
    }

    private function objectFieldTool(): McpTool
    {
        return new class () extends McpTool {
            protected function init(): void
            {
                $this->name = 'object_field_tool';
                $this->description = 'Test-only contributed tool with an object-typed field.';
                $this->annotations = new McpToolAnnotations(
                    readOnlyHint: true,
                    destructiveHint: false,
                    idempotentHint: true,
                    openWorldHint: false,
                );
                $this->inputSchema = [
                    'type' => 'object',
                    'properties' => [
                        'filters' => ['type' => 'object'],
                    ],
                ];
            }

            /**
             * @param array<string, mixed>|null $filters
             */
            public function execute(?array $filters = null): string
            {
                return (string) json_encode(['filters' => $filters]);
            }
        };
    }

    private function decodingTool(): McpTool
    {
        return new class () extends McpTool {
            protected function init(): void
            {
                $this->name = 'decoding_tool';
                $this->description = 'Test-only contributed tool reporting how its arguments arrive.';
                $this->annotations = new McpToolAnnotations(
                    readOnlyHint: true,
                    destructiveHint: false,
                    idempotentHint: true,
                    openWorldHint: false,
                );
                $this->inputSchema = [
                    'type' => 'object',
                    'properties' => [
                        'untyped' => ['type' => 'object'],
                        'loose' => ['type' => 'object'],
                        'typed' => ['type' => 'object'],
                        'iter' => ['type' => 'object'],
                        'union' => ['type' => 'object'],
                        'object' => ['type' => 'object'],
                        'std' => ['type' => 'object'],
                    ],
                ];
            }

            /**
             * @param mixed $untyped deliberately without a native type
             * @param array<string, mixed>|null $typed
             * @param iterable<mixed>|null $iter
             * @param array<string, mixed>|string|null $union
             */
            public function execute(
                $untyped = null,
                mixed $loose = null,
                ?array $typed = null,
                ?iterable $iter = null,
                array|string|null $union = null,
                ?object $object = null,
                ?\stdClass $std = null,
            ): string {
                $loosePeriod = match (true) {
                    $loose instanceof \stdClass => $loose->period ?? null,
                    is_array($loose) => $loose['period'] ?? null,
                    default => null,
                };

                return (string) json_encode([
                    'untyped' => get_debug_type($untyped),
                    'loose' => get_debug_type($loose),
                    'loosePeriod' => get_debug_type($loosePeriod),
                    'typed' => $typed,
                    'iter' => is_array($iter) ? $iter : get_debug_type($iter),
                    'union' => $union,
                    'object' => get_debug_type($object),
                    'objectPeriod' => get_debug_type($object->period ?? null),
                    'std' => get_debug_type($std),
                    'stdPeriod' => get_debug_type($std->period ?? null),
                ]);
            }
        };
    }

    /**
     * @param array<string, mixed>|null $outputSchema
     */
    private function resultTool(string $name, \Closure $result, ?array $outputSchema = null): McpTool
    {
        return new class ($name, $result, $outputSchema) extends McpTool {
            /**
             * @param array<string, mixed>|null $declaredOutputSchema
             */
            public function __construct(
                private string $toolName,
                private \Closure $result,
                private ?array $declaredOutputSchema,
            ) {
                parent::__construct();
            }

            protected function init(): void
            {
                $this->name = $this->toolName;
                $this->description = 'Test-only tool returning a fixed result.';
                $this->annotations = new McpToolAnnotations(
                    readOnlyHint: true,
                    destructiveHint: false,
                    idempotentHint: true,
                    openWorldHint: false,
                );
                $this->inputSchema = ['type' => 'object', 'additionalProperties' => false];
                $this->outputSchema = $this->declaredOutputSchema;
            }

            public function execute(): mixed
            {
                return ($this->result)();
            }
        };
    }
}
