<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\McpServer\Support\Api;

use Piwik\Plugins\McpServer\Server\InternalAccess;

/**
 * Translate the SDK-shaped registry of MCP tools into a flat, framework-only
 * array shape suitable for cross-plugin consumption via the Matomo API layer.
 *
 * No SDK types leak across the boundary - callers see plain arrays. Empty
 * schemas and sub-schemas stay `stdClass`, as the SDK normalizes them, so a
 * consumer re-encoding the catalogue to JSON keeps the spec-valid `{}`
 * instead of `[]`.
 *
 * Behavioural hints are passed through as `?bool` rather than coerced to a
 * default: `null` means the tool did not declare that hint, and consumers
 * decide how to interpret "unknown" (the MCP spec itself leaves that policy
 * to clients — e.g. treating readOnly=false as implicitly destructive unless
 * explicitly stated).
 */
final class InternalToolCatalog
{
    /**
     * @return list<array{
     *     name: string,
     *     title: string|null,
     *     description: string,
     *     inputSchema: array<string, mixed>,
     *     outputSchema: array<string, mixed>|\stdClass|null,
     *     readOnly: bool|null,
     *     destructive: bool|null,
     *     idempotent: bool|null,
     *     openWorld: bool|null
     * }>
     */
    public function build(InternalAccess $access): array
    {
        $entries = [];
        foreach ($access->registry->getTools()->references as $reference) {
            $annotations = $reference->annotations;
            $entries[] = [
                'name' => $reference->name,
                'title' => $reference->title,
                'description' => $reference->description ?? '',
                'inputSchema' => $reference->inputSchema,
                // An empty schema constrains nothing; `[]` would re-encode to a JSON array.
                'outputSchema' => $reference->outputSchema === [] ? new \stdClass() : $reference->outputSchema,
                'readOnly' => $annotations?->readOnlyHint,
                'destructive' => $annotations?->destructiveHint,
                'idempotent' => $annotations?->idempotentHint,
                'openWorld' => $annotations?->openWorldHint,
            ];
        }

        return $entries;
    }
}
