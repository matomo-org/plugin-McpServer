## Changelog

### 6.2.0

- Updated `mcp/sdk` to 0.10.
- The bundled `mcp/sdk` 0.10 and the dependencies updated with it (`symfony/uid` 7.4, `webmozart/assert` 2.5) declare PHP 8.2 or later. The plugin still supports PHP 8.1, and its test suite passes on PHP 8.1.
- `subscriptions/listen` requests are acknowledged and closed at once instead of after one keep-alive.
- `McpServer.serverEvent` now reports `server/discover` with the base `McpServerEvent`.
- Changed error responses: a tool argument that cannot be converted to the tool's parameter type, or a required one that is missing, returns `-32602` instead of `-32603`; params that do not fit the method, such as a `tools/call` without `name`, return `-32602` instead of `-32600`.
- Changed `structuredContent` on `2026-07-28`: for a tool that declares an output schema, a scalar result is sent as `structuredContent` with its JSON as the text content, and so is a `null` result (as `"structuredContent": null` and the text `null`) when that schema admits null; under a schema that does not, a `null` result has no `structuredContent`.
- Changed the text content of a tool result that is an array or object to compact JSON instead of pretty-printed JSON.
- JSON-RPC batch requests are no longer supported: a batch is refused with HTTP 400 and `-32600` on every protocol revision. `2025-03-26`, which requires servers to accept batches, is still negotiated; clients on it must send one message per request.
- A request body that is not valid JSON, and an `initialize` request sent with an `Mcp-Session-Id`, are answered with HTTP 400 instead of 200. The JSON-RPC error in the body is unchanged.
- On session-based revisions, an unexpected server error that escapes request processing, such as a database failure while the session is looked up, is answered with HTTP 500 instead of 200. The `-32603` error in the body is unchanged.
- A `tools/call` whose `arguments` is a JSON array, empty or not, or `null` is refused with `-32602` (HTTP 400 on `2026-07-28`, HTTP 200 within a session on session-based revisions). Send an object, or omit `arguments`.
- A `DELETE` for an unknown or already ended session returns HTTP 404 instead of 200.
- Tool arguments keep their JSON types: `{}` sent for an argument whose schema type is `array`, such as `goalMetricsProcessGoals` of `matomo_report_processed`, is refused with `-32602` instead of being read as an empty list. A value the tool's PHP parameter type cannot take exactly is refused with `-32602` instead of being converted: a list or object for a `string` parameter (was the text `Array`), an integer beyond the platform range (was clamped or wrapped), a fraction for an integer-backed enum (was truncated). An explicit `null` for a nullable parameter with a default reaches the tool as `null` instead of the default.
- Plugin-facing change for tools contributed through `McpServer.addTools`: a nested JSON object in the arguments now reaches `execute()` as `\stdClass` when the parameter has no type or is typed `mixed`, `object` or `\stdClass`. A parameter whose type accepts `array` or `iterable` and neither `object` nor `\stdClass` (such as `array`, `?array`, `iterable` or `array|string`) still receives arrays at every level. To keep receiving arrays, type the parameter `array` (`?array` if it may be `null`), or a union with the other types it takes, such as `array|string`. An `object` property in the tool's input schema now accepts `{}` and still refuses `[]`. `API::callInternalTool()` passes its arguments to the tool as given, so nested PHP arrays from in-process callers stay arrays.

### 6.1.0

- Updated `mcp/sdk` to 0.9.
- Added support for MCP protocol revision `2026-07-28`, which declares the protocol per request instead of through an `initialize` handshake. The same endpoint keeps serving session-based clients. `subscriptions/listen` requests are closed after one keep-alive instead of holding a PHP worker for 30 seconds.
- `McpServer.serverEvent` now also reports tool calls and tool listings on `2026-07-28`. These events carry no session id; tool events identify the client instead. Added optional `transport`, `clientName`, `clientVersion` and `protocolVersion` to `McpToolsListEvent`, `protocolVersion` to `McpToolCallEvent`, and a new `McpToolInputRequiredEvent`. Traffic the SDK answers without dispatching (such as `server/discover`, `subscriptions/listen` and notifications) is not observable; see `McpServerEvent`.
- A tool registered through `McpServer.addTools` with an invalid input schema is now logged and left out, instead of failing every MCP request with HTTP 500.
- Changed error responses: an unsupported `MCP-Protocol-Version` header returns `-32022` (was `-32602`) and lists the accepted versions in `data`; an unknown tool returns `-32602` on `2026-07-28` and through `API::callInternalTool()` (session-based revisions keep `-32601`); a tool result that cannot be JSON-encoded returns `-32603` instead of an empty HTTP 202.
- Changed `structuredContent` to follow the SDK: it is `null` when a tool returns MCP `Content` objects, and on session-based revisions when a returned object encodes as a JSON list. `API::callInternalTool()` keeps a scalar result as `structuredContent` when the tool declares an output schema.
- Upgrade note: during a mixed 6.0.x/6.1.0 rollout, a session-based client's answer to an input request sent by a 6.0.x worker is dropped if it reaches a 6.1.0 worker. Only third-party tools that ask for input are affected.

### 6.0.1

- Added OAuth 2.0 Protected Resource Metadata (RFC 9728) for the MCP endpoint, served at `index.php?module=McpServer&action=protectedResourceMetadata`. While the Matomo `OAuth2` plugin is activated, the endpoint's `401` challenge now advertises it as `WWW-Authenticate: Bearer realm="mcp", resource_metadata="<metadata URL>"`, so MCP clients can discover Matomo's OAuth2 authorization server automatically without web server rewrite rules. Without the `OAuth2` plugin the challenge is unchanged and the metadata URL answers `404`.

### 6.0.0

- Compatibility with Matomo 6.

### 5.1.1

- Updated `mcp/sdk` to 0.7.1.
- Made `matomo_report_processed` always advertise itself as read-only and idempotent to MCP clients, even when browser-triggered archiving or browser-based segment archiving is enabled, because archive materialization while serving a report is no longer treated as a change to Matomo's state.
- Made the report and raw API tools tolerant of further input shapes MCP clients send, so these requests run instead of failing: a redundant `module`/`action` beside `method`, report selectors with surrounding whitespace, `filterLimit`/`filterOffset` for `filter_limit`/`filter_offset`, a parameter object sent as a JSON object string, and `expanded`, `flat` or `segment` sent at the wrong nesting level. See "Argument Handling" in the FAQ for what each tool accepts.
- Fixed `parameters: {}` and `parameters: []` failing with the invalid-parameters protocol error on the `matomo_api_call_*` tools. Omitting `parameters` entirely was unaffected.
- Changed a request that supplies one value in two places and disagrees with itself to be rejected, instead of one location silently winning. This affects `matomo_report_processed` calls that sent `segment` both at the top level and inside `apiParameters`.
- Surfaced argument problems found before schema validation as a tool result error naming the arguments involved. Failures against a tool's published input schema keep the invalid-parameters protocol error, so clients branching on `-32602` are unaffected.
- Improved the errors for a `method` outside the `Module.action` form, and for a `segment` Matomo cannot parse or one naming a field this Matomo does not provide. Neither message repeats the supplied value back, since it may contain personal data.

### 5.1.0

- Updated `mcp/sdk` to 0.7.
- Added a search filter to `matomo_report_list` for finding reports by name, category, or uniqueId.
- Added `McpServer.addTools` and `McpServer.filterTools` events so other plugins can contribute or restrict MCP tool registrations.
- Added the `McpServer.serverEvent` event so other plugins can observe completed MCP requests, received notifications, and explicit session termination through SDK-agnostic events, with richer payloads for initialization and tool activity.
- Clarified the date/period semantics in the `matomo_report_processed` tool description.
- Made the report and API discovery tools tolerant of the input shapes real MCP clients commonly send, so a plausible-but-imprecise argument is accepted instead of failing or resolving to something unintended: report selectors work in the API-method form (`VisitsSummary.get`) as well as the report uniqueId form (`VisitsSummary_get`), whole-bucket shorthand dates are expanded to a full date (`period=year` with `2026`, `period=month` with `2026-01`), stringified numbers are accepted for integer arguments, and `search` filters ignore spaces, underscores, hyphens, and dots.
- Hardened MCP endpoint `Origin` handling for DNS-rebinding protection: a supplied `Origin` is validated against Matomo's trusted deployment hostnames (`[General] trusted_hosts`) and rejected with `403` when it falls outside them, even when `[General] enable_trusted_host_check` is disabled. This is request validation, not CORS support — direct cross-origin browser MCP remains unsupported. Requests without an `Origin` (native MCP clients) are unaffected by this validation.

### 5.0.4

- Updated `mcp/sdk` to 0.5.
- Surfaced nested SegmentEditor validation messages through MCP tool errors instead of collapsing them to the generic failure message.
- Aligned the declared MCP `outputSchema` for the `matomo_api_*` tools so the `result` and `defaultValue` entries serialize as `{}` rather than `[]`, matching the MCP requirement that every schema value is a JSON object.

### 5.0.3

- Added the missing PHP version requirement to `plugin.json` to reflect the plugin's actual runtime requirement.
- Updated the connect guidance so only superusers see the OAuth2 client management link, while other users are told to contact a superuser.

### 5.0.2

- Disabled anonymous access to the MCP API endpoint and connect guidance page.
- Added raw Matomo API discovery and execution MCP tools, with administrator-controlled access modes and privilege limits.
- Added support for exposing subtable reports through the MCP report tools.
- Aligned `matomo_report_processed` so empty `resolvedReport.apiParameters` values serialize as `{}` rather than `[]`, matching the declared MCP output schema.
- Updated `matomo_report_processed` and `matomo_report_metadata` to accept `apiParameters: []` as the empty-input compatibility form.
- Added the full set of MCP tool annotations, including `destructiveHint`, to improve client compatibility and provide explicit tool metadata.
- Updated `matomo_report_processed` so MCP clients see it as read-only when Matomo is configured to avoid browser-triggered archiving for normal and segmented report requests, while still keeping the tool non-idempotent.

### 5.0.1

- Marked the plugin as not compatible with WordPress installations of Matomo

### 5.0.0

- Initial release
- Added MCP over HTTP endpoint
- Added tools for sites, reports, goals, segments, and dimensions
- Added admin page for MCP client setup
