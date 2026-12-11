<?php
/**
 * Interface for MCP protocol extensions served by an MCP server.
 *
 * @package McpAdapter
 */

declare( strict_types=1 );

namespace WP\MCP\Extensions\Contracts;

use WP\MCP\Core\McpRequestContext;

/**
 * An MCP protocol extension that one server offers to its clients.
 *
 * An extension is off until code registers it on a server with
 * {@see \WP\MCP\Core\McpServer::register_extension()}, or through the
 * `extensions` key of `mcp_adapter_default_server_config` for the default
 * server. A registered extension is advertised in `capabilities.extensions` of
 * the `initialize` result (2025-11-25 and the legacy revisions it serves) and
 * of the `server/discover` result (2026-07-28).
 *
 * Extensions may also register custom JSON-RPC request handlers per negotiated
 * protocol version through {@see get_request_handlers()}, own server-readable
 * resources through {@see McpResourceExtensionInterface}, intercept tool calls
 * with custom result types through {@see McpToolCallExtensionInterface}, and
 * declare `Mcp-Name` mirrored request parameters through
 * {@see McpNameParamExtensionInterface}.
 *
 * @experimental This interface may change or be removed in a minor release.
 *               See "Experimental APIs" in CONTRIBUTING.md.
 * @since n.e.x.t
 */
interface McpExtensionInterface {

	/**
	 * Get the extension identifier.
	 *
	 * The identifier is `{vendor-prefix}/{extension-name}`, with the rules of
	 * MCP `_meta` keys and a mandatory prefix, for example
	 * `io.modelcontextprotocol/ui` or `com.example/my-extension`. Official MCP
	 * extensions use the `io.modelcontextprotocol/` prefix. Use a reversed
	 * domain name you own for your own extensions.
	 *
	 * @experimental
	 * @since n.e.x.t
	 *
	 * @return string Extension identifier.
	 */
	public function get_id(): string;

	/**
	 * Get the negotiated protocol versions this extension is defined for.
	 *
	 * These are the identifiers from
	 * {@see \WP\MCP\Core\McpRequestContext::protocol_version()}, such as
	 * `2026-07-28` or `2025-06-18`, not the schema revision that serves them.
	 * List only the versions the extension's specification defines it for.
	 *
	 * An extension whose specification is not tied to one protocol version
	 * lists every version the adapter negotiates:
	 *
	 *     array_merge(
	 *         \WP\MCP\Core\McpVersionNegotiator::SUPPORTED_PROTOCOL_VERSIONS,
	 *         \WP\MCP\Core\McpVersionNegotiator::LEGACY_PROTOCOL_VERSIONS
	 *     )
	 *
	 * The server reads this list once, when it registers the extension.
	 *
	 * @experimental
	 * @since n.e.x.t
	 *
	 * @return list<string> Non-empty list of protocol versions.
	 */
	public function get_protocol_versions(): array;

	/**
	 * Get the settings object advertised for one request.
	 *
	 * The object is sent as `capabilities.extensions[ get_id() ]`. Return an
	 * empty object to advertise support with no settings. Return null to not
	 * advertise the extension for this request.
	 *
	 * @experimental
	 * @since n.e.x.t
	 *
	 * @param \WP\MCP\Core\McpRequestContext $context Exact request context.
	 *
	 * @return \stdClass|null Settings object, or null to not advertise.
	 */
	public function get_settings( McpRequestContext $context ): ?\stdClass;

	/**
	 * Get the custom request handlers served on one protocol version.
	 *
	 * Keys are method names. Values are callables with signature
	 * `callable( \WP\McpSchema\Record\JSONRPCRequest $request, \WP\MCP\Core\McpRequestContext $context ): array|\WP_Error`.
	 * Method names must not collide with core MCP methods of the schema serving
	 * that protocol version or with methods already registered by another
	 * extension on the same server and protocol version.
	 *
	 * The server reads this map once per listed protocol version, when it
	 * registers the extension.
	 *
	 * @experimental
	 * @since n.e.x.t
	 *
	 * @param string $protocol_version Negotiated protocol version.
	 *
	 * @return array<string, callable> Method name to handler.
	 */
	public function get_request_handlers( string $protocol_version ): array;
}
