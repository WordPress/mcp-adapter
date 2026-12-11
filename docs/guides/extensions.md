# MCP Protocol Extensions (experimental)

> **Experimental.** `McpExtensionInterface`, `McpResourceExtensionInterface`, `McpToolCallExtensionInterface`, `McpNameParamExtensionInterface`, `McpToolCallInterception`, `McpExtensionError`, `McpRequestContext::client_supports_extension()`, `McpRequestContext::client_extension_settings()`, `McpServer::register_extension()`, `McpServer::offered_extensions()`, `McpServer::get_server_capabilities()`, and the `extensions` key of `mcp_adapter_default_server_config` are marked `@experimental`. They may change or be removed in a minor release. See "Experimental APIs" in [CONTRIBUTING.md](../../CONTRIBUTING.md).

An [MCP extension](https://modelcontextprotocol.io/extensions/overview) is an optional addition to the protocol, identified by a vendor-prefixed identifier such as `io.modelcontextprotocol/ui`. A server advertises the extensions it supports in `capabilities.extensions`, with one settings object per extension.

The adapter lets you register extensions per server. A registered extension is advertised in:

- the `initialize` result, for 2025-11-25 and the legacy versions it serves (`2025-06-18`, `2024-11-05`);
- the `server/discover` result, for 2026-07-28.

The 2025-11-25 schema does not define `capabilities.extensions`. Sending it through `initialize` is the convention the MCP extensions overview describes for older versions.

Extensions are off by default. The adapter advertises nothing until code registers an extension.

## Current limits

This version advertises extensions, routes extension request methods, serves extension-owned resources with tool `_meta` and visibility gating, intercepts tool calls with extension result types, validates optional `Mcp-Name` headers for custom methods, exposes per-request client-extension helpers on `McpRequestContext`, passes request context to the list filters, and maps extension protocol errors. A public notification-handler interface is not available yet.

## Writing an extension

Implement `WP\MCP\Extensions\Contracts\McpExtensionInterface`:

```php
use WP\MCP\Core\McpRequestContext;
use WP\MCP\Core\McpVersionNegotiator;
use WP\MCP\Extensions\Contracts\McpExtensionInterface;

final class MyExtension implements McpExtensionInterface {

	public function get_id(): string {
		return 'com.example/my-extension';
	}

	public function get_protocol_versions(): array {
		// Every version the adapter negotiates. List fewer when the
		// extension's specification defines it for fewer versions.
		return array_merge(
			McpVersionNegotiator::SUPPORTED_PROTOCOL_VERSIONS,
			McpVersionNegotiator::LEGACY_PROTOCOL_VERSIONS
		);
	}

	public function get_settings( McpRequestContext $context ): ?\stdClass {
		// An empty object advertises support with no settings.
		// Return null to not advertise the extension on this request.
		return (object) array( 'mimeTypes' => array( 'text/html' ) );
	}

	public function get_request_handlers( string $protocol_version ): array {
		return array(
			'com.example/ping' => static function ( \WP\McpSchema\Record\JSONRPCRequest $request, McpRequestContext $context ): array {
				return array( 'ok' => true, 'version' => $context->protocol_version() );
			},
		);
	}
}
```

Rules:

- **Identifier.** `{vendor-prefix}/{extension-name}`, with the rules of MCP `_meta` keys and a mandatory prefix. Each prefix label starts with a letter and ends with a letter or digit. Use a reversed domain name you own, such as `com.example/`. The `io.modelcontextprotocol/` prefix is for official MCP extensions.
- **Protocol versions.** These are negotiated identifiers, as `McpRequestContext::protocol_version()` returns them, not schema revisions. A `2025-06-18` client is served by the 2025-11-25 schema but negotiates `2025-06-18`. An extension that lists only `2025-11-25` is not advertised to it. List only the versions the extension's specification defines.
- **Settings.** Return a `\stdClass`, never an array. An empty PHP array is sent as `[]`, which is not a valid settings object.
- **Request handlers.** Map method names to `callable( JSONRPCRequest $request, McpRequestContext $context ): array|WP_Error`. Registration checks collisions per served schema revision, so `tasks/get` is accepted on `2026-07-28` and refused on `2025-11-25` where it is a core method. Duplicate method claims on the same server and protocol version are refused. Methods are routed only when the owning extension is in `offered_extensions()`; otherwise the server answers `-32601`. Results hydrate through the generic `Result` record (adding `_meta["io.modelcontextprotocol/serverInfo"]` and defaulting `resultType` to `complete` on `2026-07-28`, while preserving a `resultType` set by the handler) and record an `extension` observability tag.

## Returning protocol errors

Extension handlers that need to return an explicit JSON-RPC error code and `data` use `WP\MCP\Extensions\McpExtensionError`:

- `McpExtensionError::protocol_error( int $code, string $message, $data = null )` returns a `WP_Error` that maps to that exact JSON-RPC error code and optional `data`.
- `McpExtensionError::missing_capability( \stdClass $required )` returns a `-32021` `MissingRequiredClientCapabilityError` with `data.requiredCapabilities` and HTTP 400.

Any other `WP_Error` returned by an extension handler becomes `-32603` (`Internal error`). The adapter passes integer codes through without policing them; per the MCP specification, codes `-32020` to `-32099` are reserved for codes defined by the negotiated core schema (`-32020` to `-32022`), and third-party extensions should use codes outside `-32768..-32000`.

## Extension resources

Implement `WP\MCP\Extensions\Contracts\McpResourceExtensionInterface` when an extension owns server-readable resources (such as MCP Apps `ui://` or Skills `skill://` resources) or tool `_meta` keys that link to them:

- `get_resources()` returns `McpResource` instances registered atomically into the server's component registry. Registration rejects duplicate URIs, URIs already registered on the server (with RFC 3986 scheme case folding), resources without a valid projection for a served schema, and tool `_meta` keys already owned by another extension.
- `resources/list` and `resources/read` serve an extension's resources only when that extension is in `offered_extensions( $context )`; otherwise `resources/list` omits them and `resources/read` returns resource-not-found (`-32602` on `2026-07-28`, `-32002` on `2025-11-25`).
- When a resource extension is not offered on a request, `tools/list` (after `mcp_adapter_tools_list`) passes each tool through `filter_unoffered_tool( array $tool ): ?array`. Returning `null` omits the tool (for example an Apps tool whose `_meta.ui.visibility` excludes `"model"`). For remaining tools, the adapter strips every key returned by `get_tool_meta_keys()` from `_meta` and drops `_meta` if it becomes empty. When no resource extension is registered, `tools/list` is untouched.

## Checking client support and list filter context

Use `McpRequestContext::client_supports_extension( string $id )` and `McpRequestContext::client_extension_settings( string $id )` to inspect whether the client declared an extension on the current request. `client_supports_extension()` returns `true` only when the client's entry is a JSON object, and `client_extension_settings()` returns a defensive copy of that object or `null`.

The three list filters (`mcp_adapter_tools_list`, `mcp_adapter_resources_list`, and `mcp_adapter_prompts_list`) receive `$request_context` as a fourth argument, preserving backward compatibility with existing 1- to 3-argument callbacks. Callbacks can inspect `$context->client_supports_extension()` to attach per-client `_meta` (such as MCP Apps UI metadata) only for supporting clients.

## Intercepting tool calls

Implement `WP\MCP\Extensions\Contracts\McpToolCallExtensionInterface` when an extension needs to intercept `tools/call` and replace the core `CallToolResult` with an extension result type (such as Tasks `CreateTaskResult` with `resultType: "task"`):

- `intercept_tool_call( McpToolCallInterception $call )` runs on both direct and ability-backed tools after tool lookup, permission checks, and `mcp_adapter_pre_tool_call`, and before `McpTool::execute()`. `McpToolCallInterception` exposes `tool_name()`, `tool()`, `is_ability_backed()`, `arguments()`, `request()`, and `context()`.
- Interceptors run whenever the extension is in `offered_extensions( $context )`, even if the client did not declare the extension, so a tool that cannot run synchronously can return `McpExtensionError::missing_capability()` (`-32021`). Return `null` to run the tool normally.
- When an interceptor returns an array, the adapter refuses it with `-32603` if `client_supports_extension()` is `false`, validates it through `validate_result( 'tools/call', $result )`, verifies that `resultType` is listed in `get_result_types()['tools/call']` (core `resultType` values `complete` and `input_required` are rejected at registration), and encodes the result through the generic `Result` record (bypassing `mcp_adapter_tool_call_result`, core `ToolsHandler` normalization, and `CallToolResult` hydration, while preserving `resultType` and attaching `_meta["io.modelcontextprotocol/serverInfo"]` on `2026-07-28`).

## Mirroring `Mcp-Name` on custom methods

Implement `WP\MCP\Extensions\Contracts\McpNameParamExtensionInterface` when a custom method on `2026-07-28` HTTP mirrors a top-level request parameter in the `Mcp-Name` header (for example `params.taskId` on `tasks/get`, `tasks/update`, and `tasks/cancel`). Return the parameter name from `get_name_param( string $method )`, or `null` when the method does not require `Mcp-Name`. Validation runs only when the owning extension is in `offered_extensions( $context )` and returns `-32020` (`Header mismatch`, HTTP 400) when missing or mismatched.

## Registering on your own server

Register in `mcp_adapter_init`, after creating the server:

```php
add_action( 'mcp_adapter_init', function ( $adapter ) {
	$adapter->create_server( 'my-server', /* ... */ );

	$result = $adapter->get_server( 'my-server' )->register_extension( new MyExtension() );
	if ( is_wp_error( $result ) ) {
		// Validation failure codes: mcp_extension_invalid_id, mcp_extension_duplicate_id,
		// mcp_extension_invalid_protocol_versions, mcp_extension_invalid_request_handlers,
		// mcp_extension_core_method_conflict, mcp_extension_duplicate_method,
		// mcp_extension_invalid_resources, mcp_extension_duplicate_resource_uri,
		// mcp_extension_resource_uri_conflict, mcp_extension_resource_unavailable,
		// mcp_extension_invalid_tool_meta_keys, mcp_extension_tool_meta_key_conflict,
		// mcp_extension_invalid_result_types, mcp_extension_core_result_type_conflict,
		// mcp_extension_duplicate_result_type, mcp_extension_invalid_name_param,
		// or mcp_extension_exception.
		error_log( $result->get_error_message() );
	}
} );
```

Registration is atomic: an extension that fails validation adds nothing. Each attempt is recorded through the server's observability handler as `mcp.extension.registration`, with `status`, `extension_id`, `server_id`, and `failure_reason` on failure.

## Registering on the default server

Use the `extensions` key of `mcp_adapter_default_server_config`:

```php
add_filter( 'mcp_adapter_default_server_config', function ( $config ) {
	$config['extensions'][] = new MyExtension();
	return $config;
} );
```

An entry that is not an `McpExtensionInterface`, or that fails validation, is reported with `_doing_it_wrong()` and skipped.

## What the server offers

`McpServer::offered_extensions( $context )` returns the registered extensions the server offers on one request, keyed by identifier, with their advertised settings. An extension is offered when:

1. its `get_protocol_versions()` includes the negotiated protocol version;
2. its `get_settings()` returns an object; and
3. `mcp_adapter_server_capabilities` keeps its entry.

This is the same set the server advertises in `capabilities.extensions`. The result is computed once per request.

## Changing the advertised capabilities

The `mcp_adapter_server_capabilities` filter runs after the registered extensions are added. It can remove an extension's entry, which stops the server from offering it on that request. It cannot add back a registered extension that the server does not offer on that request, because the negotiated version is not in its list or its settings are null: that entry is removed with a warning. It can also add an entry for an identifier with no registered extension. That entry is only a declaration: the adapter serves nothing for it.

An `extensions` entry that is not an object is removed with a warning. An empty `extensions` map is sent as `{}`.

Do not change `capabilities.extensions` in `mcp_adapter_initialize_response`. The adapter does not read that filter's output back, so the response would no longer match what the server offers.

## Client declarations on legacy versions

A 2025-11-25 or older client declares extensions in `initialize` `params.capabilities.extensions`. The adapter keeps only the entries that are JSON objects. A client's `{}` declares support; `[]` and other values are removed before the session is stored. `McpRequestContext::client_capabilities()->extensions` then reads the same on the handshake and on every later request of the session.

On these versions, an empty object nested inside a settings object comes back as an empty array on later requests. Read legacy client settings leniently.

A 2026-07-28 client declares extensions in each request's `_meta`, and the adapter reads them as sent.
