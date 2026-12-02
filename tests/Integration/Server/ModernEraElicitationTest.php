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
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Error as JsonRpcError;
use Matomo\Dependencies\McpServer\Mcp\Schema\RequestMeta;
use Matomo\Dependencies\McpServer\Mcp\Server\Server;
use Matomo\Dependencies\McpServer\Mcp\Server\Session\InMemorySessionStore;
use Matomo\Dependencies\McpServer\Psr\Http\Message\ResponseInterface;
use Piwik\Config;
use Piwik\Log\LoggerInterface;
use Piwik\Piwik;
use Piwik\Plugins\McpServer\Contracts\Events\McpServerEvent;
use Piwik\Plugins\McpServer\Contracts\Events\McpToolCallEvent;
use Piwik\Plugins\McpServer\Contracts\Events\McpToolInputRequiredEvent;
use Piwik\Plugins\McpServer\McpServerFactory;
use Piwik\Plugins\McpServer\Support\Logging\ToolCallParameterFormatter;
use Piwik\Plugins\McpServer\tests\Framework\AskingMcpTool;
use Piwik\Plugins\McpServer\tests\Framework\FixedMcpToolsProvider;
use Piwik\Plugins\McpServer\tests\Framework\McpTestHelper;
use Piwik\Tests\Framework\Mock\FakeAccess;
use Piwik\Tests\Framework\TestCase\IntegrationTestCase;
use Psr\Container\ContainerInterface;

/**
 * A `2026-07-28` tool call that asks the client for input: every round is a new HTTP request. The
 * server signs no `requestState`, so a tool can ask once per call.
 *
 * @group McpServer
 * @group Plugins
 */
class ModernEraElicitationTest extends IntegrationTestCase
{
    /** @var array<mixed>|null */
    private ?array $originalMcpServerConfig = null;

    /** @var list<McpToolCallEvent|McpToolInputRequiredEvent> */
    private array $toolEvents = [];

    public function setUp(): void
    {
        parent::setUp();

        $originalConfig = Config::getInstance()->McpServer ?? null;
        $this->originalMcpServerConfig = is_array($originalConfig) ? $originalConfig : null;
        Config::getInstance()->McpServer = [];

        $this->toolEvents = [];
        Piwik::addAction('McpServer.serverEvent', function (McpServerEvent $event): void {
            if ($event instanceof McpToolCallEvent || $event instanceof McpToolInputRequiredEvent) {
                $this->toolEvents[] = $event;
            }
        });
    }

    public function tearDown(): void
    {
        Config::getInstance()->McpServer = $this->originalMcpServerConfig;

        parent::tearDown();
    }

    public function testSingleAskAnsweredOnRetryCompletesTheCall(): void
    {
        $first = $this->callTool($this->buildServer(1), 'round-1');
        self::assertIsArray($first['inputRequests'] ?? null);
        self::assertSame(['elicitation_1'], array_keys($first['inputRequests']));
        self::assertArrayNotHasKey('requestState', $first);

        $final = $this->callTool($this->buildServer(1), 'round-2', [
            'inputResponses' => ['elicitation_1' => $this->answer('north')],
        ]);
        self::assertSame([['type' => 'text', 'text' => 'north']], $final['content']);

        self::assertCount(2, $this->toolEvents);
        self::assertInstanceOf(McpToolInputRequiredEvent::class, $this->toolEvents[0]);
        self::assertInstanceOf(McpToolCallEvent::class, $this->toolEvents[1]);
        self::assertFalse($this->toolEvents[1]->isError);
    }

    /**
     * Carrying the first answer into a further round would need signed state, which this server
     * does not configure: the SDK ends the call with its own fixed message.
     */
    public function testSecondAskEndsTheCallWithAnInternalError(): void
    {
        $first = $this->callTool($this->buildServer(2), 'round-1');
        self::assertIsArray($first['inputRequests'] ?? null);
        self::assertSame(['elicitation_1'], array_keys($first['inputRequests']));

        $eventsBefore = count($this->toolEvents);
        $answer = 'client answer that must not be echoed';
        $response = $this->postToolCall($this->buildServer(2), 'round-2', [
            'inputResponses' => ['elicitation_1' => $this->answer($answer)],
        ]);

        self::assertSame(400, $response->getStatusCode());
        $body = McpTestHelper::getResponseBody($response);
        self::assertStringNotContainsString($answer, $body);
        $error = McpTestHelper::decodeError($response);
        self::assertSame(JsonRpcError::INTERNAL_ERROR, $error->code);
        self::assertSame('The server could not carry its own state across a round of input.', $error->message);
        self::assertSame('round-2', $error->id);

        $roundEvents = array_slice($this->toolEvents, $eventsBefore);
        self::assertCount(1, $roundEvents);
        self::assertInstanceOf(McpToolCallEvent::class, $roundEvents[0]);
        self::assertTrue($roundEvents[0]->isError);
        self::assertSame(JsonRpcError::INTERNAL_ERROR, $roundEvents[0]->errorCode);
    }

    public function testRetryCarryingRequestStateIsRejectedAsInvalidParams(): void
    {
        $response = $this->postToolCall($this->buildServer(1), 'state-1', [
            'inputResponses' => ['elicitation_1' => $this->answer('north')],
            'requestState' => 'any.state',
        ]);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(JsonRpcError::INVALID_PARAMS, McpTestHelper::decodeError($response)->code);
        self::assertSame([], $this->toolEvents);
    }

    /**
     * @return array<string, mixed>
     */
    public function provideContainerConfig(): array
    {
        return [
            'Piwik\Access' => new FakeAccess(),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed> the result of the response
     */
    private function callTool(Server $server, string $id, array $params = []): array
    {
        $response = $this->postToolCall($server, $id, $params);
        self::assertSame(200, $response->getStatusCode(), McpTestHelper::getResponseBody($response));

        return McpTestHelper::decodeResponse($response)->result;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function postToolCall(Server $server, string $id, array $params): ResponseInterface
    {
        return McpTestHelper::postModern($server, 'tools/call', $params + [
            'name' => AskingMcpTool::NAME,
            'arguments' => new \stdClass(),
            '_meta' => [
                RequestMeta::CLIENT_CAPABILITIES => (new ClientCapabilities(elicitation: true))->jsonSerialize(),
            ],
        ], $id);
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(string $value): array
    {
        return ['action' => 'accept', 'content' => ['answer' => $value]];
    }

    /**
     * A fresh factory per round, as each HTTP request builds its own server.
     */
    private function buildServer(int $questions): Server
    {
        $factory = new McpServerFactory(
            $this->createMock(LoggerInterface::class),
            new InMemorySessionStore(),
            $this->createMock(ContainerInterface::class),
            new ToolCallParameterFormatter(),
            new FixedMcpToolsProvider([new AskingMcpTool($questions)]),
        );

        return $factory->createServer();
    }
}
