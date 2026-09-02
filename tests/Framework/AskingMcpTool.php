<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\McpServer\tests\Framework;

use Matomo\Dependencies\McpServer\Mcp\Schema\Content\TextContent;
use Matomo\Dependencies\McpServer\Mcp\Schema\Elicitation\ElicitationSchema;
use Matomo\Dependencies\McpServer\Mcp\Schema\Elicitation\StringSchemaDefinition;
use Matomo\Dependencies\McpServer\Mcp\Server\ClientGateway;
use Piwik\Plugins\McpServer\Contracts\McpTool;
use Piwik\Plugins\McpServer\Contracts\McpToolAnnotations;

/**
 * A tool contributed the way a plugin could, asking the client a given number of questions through
 * the SDK's gateway and answering with the answers joined by `+`. On `2026-07-28` every ask is a
 * round of its own, and the server supports one ask per call, so a second ask ends the call.
 */
final class AskingMcpTool extends McpTool
{
    public const NAME = 'asking';

    public function __construct(private readonly int $questions)
    {
        parent::__construct();
    }

    protected function init(): void
    {
        $this->name = self::NAME;
        $this->description = 'Test-only MCP tool that asks the client for input.';
        $this->annotations = new McpToolAnnotations(
            readOnlyHint: true,
            destructiveHint: false,
            idempotentHint: true,
            openWorldHint: false,
        );
        $this->inputSchema = ['type' => 'object', 'properties' => new \stdClass()];
    }

    public function execute(ClientGateway $gateway): TextContent
    {
        $schema = new ElicitationSchema(['answer' => new StringSchemaDefinition()], ['answer']);
        $answers = [];
        for ($i = 1; $i <= $this->questions; $i++) {
            $answer = $gateway->elicit(sprintf('Direction %d?', $i), $schema)->content['answer'] ?? null;
            $answers[] = is_string($answer) ? $answer : '';
        }

        return new TextContent(implode('+', $answers));
    }
}
