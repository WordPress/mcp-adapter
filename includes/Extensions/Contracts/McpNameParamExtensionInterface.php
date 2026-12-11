<?php
/**
 * Optional interface for MCP extensions whose custom methods mirror a parameter in `Mcp-Name`.
 *
 * @package McpAdapter
 */

declare( strict_types=1 );

namespace WP\MCP\Extensions\Contracts;

/**
 * An MCP protocol extension that declares which request parameter each custom
 * method mirrors in the 2026-07-28 HTTP `Mcp-Name` header.
 *
 * For example, the Tasks extension mirrors `params.taskId` in `Mcp-Name` for
 * `tasks/get`, `tasks/update`, and `tasks/cancel`. Methods for which
 * {@see get_name_param()} returns `null` receive no `Mcp-Name` check.
 *
 * @experimental This interface may change or be removed in a minor release.
 *               See "Experimental APIs" in CONTRIBUTING.md.
 * @since n.e.x.t
 */
interface McpNameParamExtensionInterface extends McpExtensionInterface {

	/**
	 * Get the top-level `params` property name mirrored in the 2026-07-28 HTTP `Mcp-Name` header.
	 *
	 * Return `null` when the method does not mirror a parameter in `Mcp-Name`.
	 * The server reads this mapping once per registered custom request method
	 * when it registers the extension.
	 *
	 * @experimental
	 * @since n.e.x.t
	 *
	 * @param string $method Custom request method name.
	 *
	 * @return string|null Non-empty top-level parameter name, or null when not mirrored.
	 */
	public function get_name_param( string $method ): ?string;
}
