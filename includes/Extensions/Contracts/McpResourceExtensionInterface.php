<?php
/**
 * Optional interface for MCP extensions that own server resources.
 *
 * @package McpAdapter
 */

declare( strict_types=1 );

namespace WP\MCP\Extensions\Contracts;

/**
 * An MCP protocol extension that contributes server-readable resources and
 * optionally owns tool `_meta` keys that link to those resources.
 *
 * Resources returned by {@see get_resources()} are registered atomically into
 * the server's component registry when the extension is registered. They are
 * included in `resources/list` and readable through `resources/read` only on
 * requests where the server offers this extension.
 *
 * When this extension is not offered on a request, `tools/list` passes each
 * tool through {@see filter_unoffered_tool()} and strips every key in
 * {@see get_tool_meta_keys()} from remaining tools' `_meta`, dropping `_meta`
 * when it becomes empty.
 *
 * @experimental This interface may change or be removed in a minor release.
 *               See "Experimental APIs" in CONTRIBUTING.md.
 * @since n.e.x.t
 */
interface McpResourceExtensionInterface extends McpExtensionInterface {

	/**
	 * Get the resources owned by this extension.
	 *
	 * The server reads this list once, when it registers the extension.
	 *
	 * @experimental
	 * @since n.e.x.t
	 *
	 * @return list<\WP\MCP\Domain\Resources\McpResource> Resources this extension owns.
	 */
	public function get_resources(): array;

	/**
	 * Get top-level tool `_meta` keys that link to this extension's resources.
	 *
	 * For example, `array( 'ui', 'ui/resourceUri' )`. The server reads this
	 * list once, when it registers the extension, and rejects keys already
	 * owned by another extension on the same server.
	 *
	 * @experimental
	 * @since n.e.x.t
	 *
	 * @return list<string> Top-level tool `_meta` keys.
	 */
	public function get_tool_meta_keys(): array;

	/**
	 * Adjust or hide a listed tool when this extension is not offered on the request.
	 *
	 * Return null to omit the tool from `tools/list` (for example an Apps tool
	 * whose `_meta.ui.visibility` excludes `"model"`), or return the tool array
	 * for the adapter to strip this extension's owned `_meta` keys.
	 *
	 * @experimental
	 * @since n.e.x.t
	 *
	 * @param array<string, mixed> $tool Serialized tool entry from `tools/list`.
	 *
	 * @return array<string, mixed>|null Filtered tool array, or null to omit the tool.
	 */
	public function filter_unoffered_tool( array $tool ): ?array;
}
