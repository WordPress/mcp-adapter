<?php
/**
 * Server capabilities advertised to MCP clients.
 *
 * @package McpAdapter
 */

declare( strict_types=1 );

namespace WP\MCP\Core;

/**
 * Builds the server capabilities for one request.
 *
 * The `initialize` result (2025-11-25 and the legacy revisions it serves) and the
 * `server/discover` result (2026-07-28) both use this builder, so the two
 * revisions advertise the same capabilities.
 *
 * @internal
 * @since n.e.x.t
 */
final class McpServerCapabilities {

	/**
	 * Build the capabilities a server advertises in one request context.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP\MCP\Core\McpServer         $server  The MCP server instance.
	 * @param \WP\MCP\Core\McpRequestContext $context Exact request context.
	 *
	 * @return array<string, mixed> Logical `ServerCapabilities` data.
	 */
	public static function for_request( McpServer $server, McpRequestContext $context ): array {
		$capabilities = array(
			'prompts'   => array( 'listChanged' => false ),
			'resources' => array(
				'subscribe'   => false,
				'listChanged' => false,
			),
			'tools'     => array( 'listChanged' => false ),
		);

		/**
		 * Filters the server capabilities advertised to MCP clients.
		 *
		 * Runs for `initialize` (2025-11-25 and the legacy revisions it serves) and
		 * for `server/discover` (2026-07-28). Use it to add or remove
		 * `capabilities.extensions` or `capabilities.experimental` entries.
		 * Read the negotiated revision from `$context->protocol_version()`.
		 *
		 * Give each extension or experimental entry an object value, such as
		 * `new \stdClass()` or `(object) array( ... )`. The 2025-11-25 schema does
		 * not check `extensions` values, so an empty PHP array is sent as `[]`,
		 * which is not a valid settings object.
		 *
		 *     add_filter(
		 *         'mcp_adapter_server_capabilities',
		 *         static function ( array $capabilities ): array {
		 *             $capabilities['extensions'] = array(
		 *                 'com.example/my-extension' => new \stdClass(),
		 *             );
		 *             return $capabilities;
		 *         }
		 *     );
		 *
		 * The returned array must be valid `ServerCapabilities` data for the
		 * negotiated revision. Invalid data makes the request fail with an internal
		 * error. A value that is not an array is ignored, and the unfiltered
		 * capabilities are used.
		 *
		 * @since n.e.x.t
		 *
		 * @param array<string, mixed>           $capabilities Server capabilities.
		 * @param \WP\MCP\Core\McpServer         $server       The MCP server instance.
		 * @param \WP\MCP\Core\McpRequestContext $context      Exact request context.
		 */
		$filtered = apply_filters( 'mcp_adapter_server_capabilities', $capabilities, $server, $context );
		if ( is_array( $filtered ) ) {
			return $filtered;
		}

		$server->get_error_handler()->log(
			'Filter returned non-array value, falling back to unfiltered capabilities',
			array(
				'filter'        => 'mcp_adapter_server_capabilities',
				'returned_type' => gettype( $filtered ),
			),
			'warning'
		);

		return $capabilities;
	}
}
