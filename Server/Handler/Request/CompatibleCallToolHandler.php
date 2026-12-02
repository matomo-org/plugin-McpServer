<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\McpServer\Server\Handler\Request;

use Matomo\Dependencies\McpServer\Mcp\Schema\Content\TextContent;
use Matomo\Dependencies\McpServer\Mcp\Schema\Enum\ProtocolVersion;
use Matomo\Dependencies\McpServer\Mcp\Schema\Enum\StructuredContent;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Error;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Request;
use Matomo\Dependencies\McpServer\Mcp\Schema\JsonRpc\Response;
use Matomo\Dependencies\McpServer\Mcp\Schema\Request\CallToolRequest;
use Matomo\Dependencies\McpServer\Mcp\Schema\Result\CallToolResult;
use Matomo\Dependencies\McpServer\Mcp\Schema\Result\InputRequiredResult;
use Matomo\Dependencies\McpServer\Mcp\Server\Capability\Discovery\SchemaValidator;
use Matomo\Dependencies\McpServer\Mcp\Server\Capability\Registry\ReferenceHandlerInterface;
use Matomo\Dependencies\McpServer\Mcp\Server\Capability\Registry\ToolReference;
use Matomo\Dependencies\McpServer\Mcp\Server\Capability\RegistryInterface;
use Matomo\Dependencies\McpServer\Mcp\Server\Exception\MissingRequiredClientCapabilityException;
use Matomo\Dependencies\McpServer\Mcp\Server\Exception\RegistryException;
use Matomo\Dependencies\McpServer\Mcp\Server\Exception\SessionRequiredException;
use Matomo\Dependencies\McpServer\Mcp\Server\Exception\ToolNotFoundException;
use Matomo\Dependencies\McpServer\Mcp\Server\Handler\Request\RequestHandlerInterface;
use Matomo\Dependencies\McpServer\Mcp\Server\RequestContext;
use Matomo\Dependencies\McpServer\Mcp\Server\Session\SessionInterface;
use Piwik\Log\LoggerInterface;
use Piwik\Log\NullLogger;
use Piwik\Plugins\McpServer\Contracts\McpToolCallException;
use Piwik\Plugins\McpServer\Support\Normalization\ArgumentIssueException;
use Piwik\Plugins\McpServer\Support\Normalization\IntakeNormalizer;
use Piwik\Plugins\McpServer\Support\Normalization\ToolIntakeProfile;
use Piwik\Plugins\McpServer\Support\Normalization\ToolIntakeProfiles;

/**
 * Adaptation of the SDK's {@see \Matomo\Dependencies\McpServer\Mcp\Server\Handler\Request\CallToolHandler}.
 *
 * The flow mirrors the SDK handler (look up the tool, validate arguments against the
 * input schema, invoke the reference handler, wrap the result). It diverges only where
 * the SDK's strict validation rejects input that our tools can handle, plus one exception
 * type swap:
 *
 * - intake normalization: arguments of tools registered in {@see ToolIntakeProfiles} are reduced
 *   to one canonical form, so equivalent selectors and known key aliases converge. It runs ahead
 *   of validation and the canonical result is what gets validated and dispatched, so a recovery
 *   cannot skip a schema constraint. A recovery is silent; only a contradiction is reported.
 * - objectFieldsAsArrays(): the SDK decodes `arguments` with nested JSON objects kept as
 *   `\stdClass`, while the intake engine reads and writes a parameter object as a PHP array. The
 *   object fields a tool's intake profile registers are therefore folded to arrays before
 *   normalization, so `{}` and `[]` both reach the engine as `[]` and are dispatched as `[]`. A
 *   tool with no profile keeps the SDK's decoding.
 * - normalizeArgumentsForValidation(): after that fold an empty parameter object is `[]`, which
 *   the `SchemaValidator` reads as a JSON array and an `object`-typed field rejects. Substituting
 *   `{}` for validation is what lets a spec-correct client send `{}`, not only a tolerance for the
 *   LLM clients that emit `[]`. The fields that accept it come from the tool's intake profile, so
 *   {@see ToolIntakeProfiles} stays the one place declaring what a tool recovers. A tool with no
 *   profile gets no substitution.
 * - coerceIntegerStringsForValidation(): promotes pure integer strings (e.g. "1") to
 *   integers for `integer`-typed arguments, which smaller LLMs frequently stringify. This covers
 *   every tool, profiled or not, and is the only place the promotion happens; intake profiles
 *   register no retyping of their own.
 * - It catches this plugin's {@see McpToolCallException} rather than the SDK's
 *   ToolCallException.
 *
 * Argument problems leave through two channels: schema validation, and an argument the SDK's
 * `ReferenceHandler` cannot cast or finds missing, keep the SDK handler's JSON-RPC `-32602` `Error`,
 * so a client relying on `-32602` for invalid params keeps seeing it, while an
 * {@see ArgumentIssueException} from normalization returns an `isError` result, which clients
 * surface to the model that can act on it.
 *
 * Unlike the SDK handler, structured output is not validated against the tool's output schema,
 * matching 6.0, with one exception: a `null` result is sent as `structuredContent` only when that
 * schema admits null, and otherwise left out instead of becoming a tool error. Tool-call logging
 * lives in the {@see ObservedCallToolHandler} decorator.
 *
 * @implements RequestHandlerInterface<mixed>
 */
final class CompatibleCallToolHandler implements RequestHandlerInterface
{
    private SchemaValidator $schemaValidator;

    /**
     * @param array<string, class-string> $toolClasses the class registered under each tool name,
     *                                                 so {@see ToolIntakeProfiles} can key on the
     *                                                 class rather than the name
     */
    public function __construct(
        private readonly RegistryInterface $registry,
        private readonly ReferenceHandlerInterface $referenceHandler,
        ?SchemaValidator $schemaValidator = null,
        private readonly array $toolClasses = [],
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $this->schemaValidator = $schemaValidator ?? new SchemaValidator();
    }

    public function supports(Request $request): bool
    {
        return $request instanceof CallToolRequest;
    }

    /**
     * @return Response<CallToolResult|InputRequiredResult>|Error
     */
    public function handle(Request $request, SessionInterface $session): Response|Error
    {
        \assert($request instanceof CallToolRequest);

        $toolName = $request->name;
        $rawArguments = $request->arguments;

        try {
            $reference = $this->registry->getTool($toolName);
        } catch (ToolNotFoundException $e) {
            // `2026-07-28` answers -32602 like the SDK: the method exists, the named tool does not.
            // The handshake revisions keep 6.0's -32601, which clients may branch on.
            if ((new RequestContext($session, $request))->getProtocolVersion()->isModern()) {
                return Error::forInvalidParams($e->getMessage(), $request->getId());
            }

            return Error::forMethodNotFound($e->getMessage(), $request->getId());
        }

        $profile = ToolIntakeProfiles::forToolClass($this->toolClasses[$toolName] ?? null);
        if ($profile !== null) {
            $rawArguments = self::objectFieldsAsArrays($profile, $rawArguments);
            try {
                $rawArguments = (new IntakeNormalizer($profile))->normalize($rawArguments);
            } catch (ArgumentIssueException $e) {
                return $this->sendable($toolName, new Response(
                    $request->getId(),
                    CallToolResult::error([new TextContent($e->getMessage())]),
                ));
            }
        }

        $validationArguments = $this->normalizeArgumentsForValidation($profile, $rawArguments);
        $validationArguments = $this->coerceIntegerStringsForValidation(
            $validationArguments,
            $reference->tool->inputSchema,
        );

        // Mirrors the SDK handler: omitted or `{}` arguments decode to `[]`, which
        // the validator reads as a JSON array against the object input schema.
        $validationErrors = $this->schemaValidator->validateAgainstJsonSchema(
            $validationArguments === [] ? new \stdClass() : $validationArguments,
            $reference->tool->inputSchema,
        );
        if (!empty($validationErrors)) {
            $summaryMessage = "Invalid parameters for tool '{$toolName}': "
                . self::summarizeValidationErrors($validationErrors);

            return Error::forInvalidParams(
                $summaryMessage,
                $request->getId(),
                ['validation_errors' => $validationErrors],
            );
        }

        $rawArguments['_session'] = $session;
        $rawArguments['_request'] = $request;

        try {
            $result = $this->referenceHandler->handle($reference, $rawArguments);
            if ($result instanceof InputRequiredResult) {
                return $this->sendable($toolName, new Response($request->getId(), $result));
            }

            $protocolVersion = (new RequestContext($session, $request))->getProtocolVersion();
            if (!$result instanceof CallToolResult) {
                $structuredContent = self::extractStructuredContent($reference, $result, $protocolVersion);
                if ($structuredContent === null && !$this->outputSchemaAdmitsNull($reference)) {
                    $structuredContent = StructuredContent::Absent;
                }
                // SEP-2106, as the SDK handler: a primitive `structuredContent` needs its JSON in `content`.
                $content = $structuredContent === null || is_scalar($structuredContent)
                    ? [new TextContent(json_encode(
                        $structuredContent,
                        \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR
                        | \JSON_INVALID_UTF8_SUBSTITUTE,
                    ))]
                    : $reference->formatResult($result);
                $result = new CallToolResult($content, structuredContent: $structuredContent);
            }

            return $this->sendable($toolName, new Response($request->getId(), $result));
        } catch (McpToolCallException $e) {
            return $this->sendable(
                $toolName,
                new Response($request->getId(), CallToolResult::error([new TextContent($e->getMessage())])),
            );
        } catch (MissingRequiredClientCapabilityException $e) {
            // Rethrown so the SDK can answer -32021 on 2026-07-28; the catch-all
            // below would turn it into an internal error.
            throw $e;
        } catch (SessionRequiredException $e) {
            // Rethrown like the SDK handler does, so the SDK answers it with its own message.
            throw $e;
        } catch (\Throwable $e) {
            // An argument the SDK's ReferenceHandler cannot cast to the parameter type, or a
            // required one that is missing: invalid params, as the SDK handler answers it.
            if ($e instanceof RegistryException && $e->isInvalidParams()) {
                return Error::forInvalidParams($e->getMessage(), $request->getId());
            }

            return Error::forInternalError('Error while executing tool', $request->getId());
        }
    }

    /**
     * The response, or an internal error if it cannot be JSON-encoded: the SDK reports the call's
     * outcome before encoding and would then fail to send it. The whole response is encoded, as the
     * SDK does, so the nesting limit matches.
     *
     * @param Response<CallToolResult|InputRequiredResult> $response
     * @return Response<CallToolResult|InputRequiredResult>|Error
     */
    private function sendable(string $toolName, Response $response): Response|Error
    {
        try {
            json_encode($response, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->logger->warning(
                'MCP tool {tool_name} returned output that cannot be sent as JSON: {message}',
                ['tool_name' => $toolName, 'message' => $e->getMessage()],
            );

            return Error::forInternalError('Error while executing tool', $response->getId());
        }

        return $response;
    }

    /**
     * Folds the object fields the profile registers from the SDK's `\stdClass` to arrays, the form
     * the intake engine handles. Every nested object inside such a field is folded too, as the
     * SDK's `ReferenceHandler` does for an `array` parameter on dispatch. The SDK's own folding
     * helper is internal to it, hence the local one.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private static function objectFieldsAsArrays(ToolIntakeProfile $profile, array $arguments): array
    {
        $fields = $profile->objectFields;
        if ($profile->parameterContainer !== null) {
            $fields[] = $profile->parameterContainer;
        }

        foreach ($fields as $field) {
            if (($arguments[$field] ?? null) instanceof \stdClass) {
                $arguments[$field] = self::objectsAsArrays($arguments[$field]);
            }
        }

        return $arguments;
    }

    private static function objectsAsArrays(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }

        if (!is_array($value)) {
            return $value;
        }

        return array_map(self::objectsAsArrays(...), $value);
    }

    /**
     * An array stays structured content on every revision, as in 6.0, where the SDK drops a list on
     * the handshake revisions. An array holding `Content` is still left out.
     *
     * @return mixed the structured content, which may be null, or {@see StructuredContent::Absent}
     *               when there is none to send
     */
    private static function extractStructuredContent(
        ToolReference $reference,
        mixed $result,
        ProtocolVersion $protocolVersion,
    ): mixed {
        return $reference->extractStructuredContent(
            $result,
            is_array($result) ? ProtocolVersion::V2026_07_28 : $protocolVersion,
        );
    }

    /**
     * A schema the validator cannot read admits nothing, so the result is left out rather than sent
     * unchecked.
     */
    private function outputSchemaAdmitsNull(ToolReference $reference): bool
    {
        $outputSchema = $reference->tool->outputSchema;

        return $outputSchema !== null
            && $this->schemaValidator->validateAgainstJsonSchema(null, $outputSchema) === [];
    }

    /**
     * The SDK handler's summary of the first three argument validation errors.
     *
     * @param list<array{pointer: string, keyword: string, message: string}> $validationErrors
     */
    private static function summarizeValidationErrors(array $validationErrors): string
    {
        $errorMessages = [];
        foreach ($validationErrors as $errorDetail) {
            $pointer = $errorDetail['pointer'];
            $prefix = $pointer !== '/' && $pointer !== '' ? "Property '{$pointer}': " : '';
            $errorMessages[] = $prefix . $errorDetail['message'];
        }

        $summary = implode('; ', array_slice($errorMessages, 0, 3));
        if (count($errorMessages) > 3) {
            $summary .= '; ...and more errors.';
        }

        return $summary;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function normalizeArgumentsForValidation(?ToolIntakeProfile $profile, array $arguments): array
    {
        if ($profile === null) {
            return $arguments;
        }

        foreach ($profile->objectFields as $field) {
            if (($arguments[$field] ?? null) !== []) {
                continue;
            }

            $arguments[$field] = new \stdClass();
        }

        return $arguments;
    }

    /**
     * Losslessly promotes pure integer strings (e.g. "1") to integers for any top-level
     * argument whose schema requires a bare `integer`. Clients - notably smaller LLMs -
     * routinely emit stringified numbers; without this the strict `integer` check rejects
     * them even though the handler would cast them fine on its own.
     *
     * Scope is deliberately limited to properties whose sole declared type is `integer`.
     * Union parameters (e.g. `oneOf: [integer, string]`) already accept the string form at
     * validation and the handler passes unions through untouched, so coercing them would be
     * a no-op. Values that would change under the round-trip ("1.5", "01", "1e3", integer
     * overflow) or are non-numeric are left untouched so they still surface the normal
     * validation error.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $inputSchema
     *
     * @return array<string, mixed>
     */
    private function coerceIntegerStringsForValidation(array $arguments, array $inputSchema): array
    {
        $properties = $inputSchema['properties'] ?? null;
        if (!is_array($properties)) {
            return $arguments;
        }

        foreach ($arguments as $name => $value) {
            if (!is_string($value) || $value === '') {
                continue;
            }

            $property = $properties[$name] ?? null;
            if (!is_array($property) || ($property['type'] ?? null) !== 'integer') {
                continue;
            }

            if ((string) (int) $value === $value) {
                $arguments[$name] = (int) $value;
            }
        }

        return $arguments;
    }
}
