<?php
/**
 * Optional interface for MCP extensions that intercept tool calls and return extension result types.
 *
 * @package McpAdapter
 */

declare( strict_types=1 );

namespace WP\MCP\Extensions\Contracts;

use WP\MCP\Extensions\McpToolCallInterception;

/**
 * An MCP protocol extension that can intercept `tools/call` execution and
 * return an extension-defined result payload (for example, Tasks
 * `CreateTaskResult` with `resultType: "task"`).
 *
 * Interceptors run in registration order after tool lookup, permission checks,
 * and `mcp_adapter_pre_tool_call`, and before `McpTool::execute()`. They run
 * whenever this extension is in {@see \WP\MCP\Core\McpServer::offered_extensions()},
 * even if the client did not declare the extension, so an extension can return
 * {@see \WP\MCP\Extensions\McpExtensionError::missing_capability()} (`-32021`)
 * for tools that cannot run synchronously.
 *
 * @experimental This interface may change or be removed in a minor release.
 *               See "Experimental APIs" in CONTRIBUTING.md.
 * @since n.e.x.t
 */
interface McpToolCallExtensionInterface extends McpExtensionInterface {

	/**
	 * Intercept one validated tool call before execution.
	 *
	 * Return `null` to let the tool execute normally. Return an associative
	 * array to replace the core `CallToolResult` with an extension result
	 * (refused with `-32603` if the client did not declare this extension,
	 * validated through {@see validate_result()}, and checked against
	 * {@see get_result_types()}). Return a `WP_Error` built with
	 * {@see \WP\MCP\Extensions\McpExtensionError} for an explicit protocol
	 * error such as `-32021`; any other `WP_Error` becomes `-32603`.
	 *
	 * @experimental
	 * @since n.e.x.t
	 *
	 * @param \WP\MCP\Extensions\McpToolCallInterception $call Read-only tool-call interception context.
	 *
	 * @return array<string, mixed>|\WP_Error|null Extension result, WP_Error, or null to run the tool as usual.
	 */
	public function intercept_tool_call( McpToolCallInterception $call );

	/**
	 * Get the extension result types this extension adds, keyed by method name.
	 *
	 * For example, `array( 'tools/call' => array( 'task' ) )`. Core result
	 * types (`complete`, `input_required`) cannot be declared. The server
	 * reads this map once, when it registers the extension.
	 *
	 * @experimental
	 * @since n.e.x.t
	 *
	 * @return array<string, list<string>> Method name to non-empty list of resultType strings.
	 */
	public function get_result_types(): array;

	/**
	 * Validate an extension result payload before it is encoded on the wire.
	 *
	 * Return `true` when the payload matches the extension's schema, or a
	 * `WP_Error` to reject it with an internal error (`-32603`).
	 *
	 * @experimental
	 * @since n.e.x.t
	 *
	 * @param string               $method Method name (for example `'tools/call'`).
	 * @param array<string, mixed> $result Extension result payload.
	 *
	 * @return true|\WP_Error True when valid, or WP_Error when invalid.
	 */
	public function validate_result( string $method, array $result );
}
