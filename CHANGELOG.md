## Changelog

### Unreleased

- Updated `mcp/sdk` to 0.9.
- Made `McpServer.serverEvent` also report tool calls and tool listings made under MCP revision `2026-07-28`, not only those in sessions opened through `initialize`. Events on that revision carry no session id; the tool events name the calling client instead.
- Added optional `transport`, `clientName`, `clientVersion` and `protocolVersion` to `McpToolsListEvent`, and `protocolVersion` and `inputRequired` to `McpToolCallEvent`. The class docblocks describe when each is set.
- On `2026-07-28`, a tool call that asks for more input publishes one event per retry: the ask has `inputRequired` true and `isError` false, and only the last event carries the result. `errorCode` is always the JSON-RPC code the call failed with.
- Some `2026-07-28` traffic is not observable: `server/discover`, `subscriptions/listen`, methods that revision removed such as `ping`, any request the MCP SDK rejects before dispatching it, and notifications, which the SDK acknowledges without dispatching them. `McpServerEvent` lists them.
- A `2026-07-28` `subscriptions/listen` request is closed after one keep-alive, about a quarter of a second, rather than held open, along with the PHP worker serving it, for the MCP SDK's default of 30 seconds. The MCP server publishes no subscribable notifications, so such a stream could only ever carry keep-alives.
- Added support for MCP protocol revision `2026-07-28`, which carries each request's protocol declaration in the request itself instead of negotiating one through an `initialize` handshake. Clients speaking it were previously rejected with the unsupported-protocol-version error. Handshake-era clients are unaffected: one endpoint serves both, and which one answers is decided per request.
- Changed the protocol error for a `tools/call` naming a tool this server does not expose from `-32601` (method not found) to `-32602` (invalid params), following the SDK: `tools/call` itself exists, it is the tool name in its parameters that does not. This covers a misspelled tool name as well as the raw API tools while the configured access mode hides them.
- Changed `structuredContent` to `null` when a tool returns a list, including an empty array, under the session-based revisions up to `2025-11-25`, which only allow a JSON object there. The list still reaches the client as text in `content`. This affects tools contributed by other plugins; built-in tools return keyed records and are unaffected.
- Changed a tool call whose `structuredContent` does not match the tool's declared `outputSchema` to return an `isError` result naming the mismatch, following the SDK, where it used to send the content unchecked. Built-in tools match their schemas; a tool registered through `McpServer.addTools` that declares an output schema it does not keep now fails.
- Changed the response to an unsupported `MCP-Protocol-Version` header from `-32602` to `-32022` (unsupported protocol version), which carries the versions this server accepts in the error's `data` so a client can pick one and retry. The HTTP status stays `400`.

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
