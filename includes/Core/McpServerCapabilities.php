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
 * `server/discover` result (2026-07-28) both use this builder, through
 * {@see McpServer::get_server_capabilities()}, so the two revisions advertise
 * the same capabilities.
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
	 * @param \WP\MCP\Core\McpServer         $server     The MCP server instance.
	 * @param \WP\MCP\Core\McpRequestContext $context    Exact request context.
	 * @param array<string, \stdClass>       $extensions Settings of the registered extensions defined for the negotiated protocol version.
	 *
	 * @return array<string, mixed> Logical `ServerCapabilities` data.
	 */
	public static function build( McpServer $server, McpRequestContext $context, array $extensions = array() ): array {
		$capabilities = array(
			'prompts'   => array( 'listChanged' => false ),
			'resources' => array(
				'subscribe'   => false,
				'listChanged' => false,
			),
			'tools'     => array( 'listChanged' => false ),
		);
		if ( array() !== $extensions ) {
			// On `initialize` this extends the 2025-11-25 schema, which has no `extensions` field;
			// SDKs negotiate extensions there by the same convention (MCP extensions overview).
			$capabilities['extensions'] = $extensions;
		}

		/**
		 * Filters the server capabilities advertised to MCP clients.
		 *
		 * Runs for `initialize` (2025-11-25 and the legacy revisions it serves) and
		 * for `server/discover` (2026-07-28). Use it to add or remove
		 * `capabilities.extensions` or `capabilities.experimental` entries.
		 * Read the negotiated revision from `$context->protocol_version()`.
		 *
		 * The extensions registered on the server are already in
		 * `capabilities.extensions`. Removing the entry of a registered extension
		 * stops the server from offering it on this request. An entry for an
		 * identifier that no registered extension has is only a declaration: the
		 * adapter serves nothing for it.
		 *
		 * Give each extension or experimental entry an object value, such as
		 * `new \stdClass()` or `(object) array( ... )`. An `extensions` entry that
		 * is not an object, or whose key is not a string, is removed with a
		 * warning, because a settings value must be a JSON object.
		 *
		 *     add_filter(
		 *         'mcp_adapter_server_capabilities',
		 *         static function ( array $capabilities ): array {
		 *             $capabilities['extensions']['com.example/my-extension'] = new \stdClass();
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
		if ( ! is_array( $filtered ) ) {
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

		return self::without_invalid_extensions( $server, $filtered );
	}

	/**
	 * Remove `extensions` entries that are not JSON objects keyed by a string.
	 *
	 * The 2025-11-25 schema does not check `extensions` values, so the adapter
	 * does, the same way on every revision.
	 *
	 * @param \WP\MCP\Core\McpServer $server       The MCP server instance.
	 * @param array<string, mixed>   $capabilities Filtered capabilities.
	 *
	 * @return array<string, mixed> Capabilities with only object `extensions` entries.
	 */
	private static function without_invalid_extensions( McpServer $server, array $capabilities ): array {
		if ( ! array_key_exists( 'extensions', $capabilities ) ) {
			return $capabilities;
		}

		$value   = $capabilities['extensions'];
		$entries = $value instanceof \stdClass ? get_object_vars( $value ) : ( is_array( $value ) ? $value : null );
		if ( null === $entries ) {
			unset( $capabilities['extensions'] );
			self::log_removed( $server, array( '(extensions)' ) );

			return $capabilities;
		}

		$valid   = array();
		$removed = array();
		foreach ( $entries as $id => $settings ) {
			if ( is_string( $id ) && $settings instanceof \stdClass ) {
				$valid[ $id ] = $settings;
				continue;
			}

			$removed[] = (string) $id;
		}

		if ( array() !== $removed ) {
			self::log_removed( $server, $removed );
		}
		// Assign in place so the key keeps the position the filter gave it.
		if ( array() !== $valid ) {
			$capabilities['extensions'] = $valid;
		} else {
			unset( $capabilities['extensions'] );
		}

		return $capabilities;
	}

	/**
	 * Log removed `extensions` entries.
	 *
	 * @param \WP\MCP\Core\McpServer $server  The MCP server instance.
	 * @param list<string>           $removed Removed entry keys.
	 */
	private static function log_removed( McpServer $server, array $removed ): void {
		$server->get_error_handler()->log(
			'Removed capabilities.extensions entries that are not objects keyed by an extension identifier',
			array(
				'filter'  => 'mcp_adapter_server_capabilities',
				'removed' => $removed,
			),
			'warning'
		);
	}
}
