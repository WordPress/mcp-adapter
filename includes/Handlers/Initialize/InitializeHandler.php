<?php
/**
 * Initialize method handler for MCP requests.
 *
 * @package McpAdapter
 */

declare( strict_types=1 );

namespace WP\MCP\Handlers\Initialize;

use WP\MCP\Core\McpRequestContext;
use WP\MCP\Core\McpServer;
use WP\McpSchema\Record\InitializeRequest;
use WP\McpSchema\Record\InitializeResult;

/**
 * Handles the initialize MCP method.
 */
class InitializeHandler {
	/**
	 * The WordPress MCP instance.
	 *
	 * @var \WP\MCP\Core\McpServer
	 */
	private McpServer $mcp;

	/**
	 * Constructor.
	 *
	 * @param \WP\MCP\Core\McpServer $mcp The WordPress MCP instance.
	 */
	public function __construct( McpServer $mcp ) {
		$this->mcp = $mcp;
	}

	/**
	 * Handles the initialize request.
	 *
	 * @since 0.5.0
	 * @since 0.7.0 Accepts an exact validated request record and Core context.
	 *
	 * @param \WP\McpSchema\Record\InitializeRequest $request Validated request.
	 * @param \WP\MCP\Core\McpRequestContext $request_context Exact request context.
	 *
	 * @return \WP\McpSchema\Record\InitializeResult Response with server capabilities and information.
	 */
	public function handle( InitializeRequest $request, McpRequestContext $request_context ): InitializeResult {
		unset( $request );
		$schema = $request_context->schema();
		$result = $schema->fromArray(
			InitializeResult::class,
			array(
				'protocolVersion' => $request_context->protocol_version(),
				'capabilities'    => $this->mcp->get_server_capabilities( $request_context ),
				'serverInfo'      => array(
					'name'    => $this->mcp->get_server_name(),
					'version' => $this->mcp->get_server_version(),
				),
				'instructions'    => $this->mcp->get_server_description(),
			)
		);

		/**
		 * Filters the initialize response before returning to the client.
		 *
		 * Use this filter to change instructions, server information, or other
		 * initialization data dynamically. It runs on `initialize` only, after
		 * `mcp_adapter_server_capabilities`.
		 *
		 * To add or remove server capabilities, such as `capabilities.extensions`
		 * entries, use `mcp_adapter_server_capabilities` instead. That filter
		 * also covers `server/discover`, which 2026-07-28 clients use in place
		 * of `initialize`.
		 *
		 * Do not add, remove, or change `capabilities.extensions` entries here.
		 * The server decides which extensions it offers from
		 * `mcp_adapter_server_capabilities` and does not read this filter's
		 * output back, so a change here makes the response advertise extensions
		 * the server does not offer, or hide extensions it does offer.
		 *
		 * The result is a record and cannot be changed in place. Encode it to
		 * JSON, decode it to objects, change the data, and rebuild it through the
		 * selected schema:
		 *
		 *     $data               = json_decode( (string) wp_json_encode( $result ) );
		 *     $data->instructions = 'Custom instructions.';
		 *     return $schema->fromValue( \WP\McpSchema\Record\InitializeResult::class, $data );
		 *
		 * Do not change the object that `$result->jsonSerialize()` returns. Its
		 * nested values, such as `capabilities`, are still records, so changes
		 * to them do not reach the response. Decode to objects, not to arrays,
		 * so that empty JSON objects stay objects.
		 *
		 * @since 0.5.0
		 * @since 0.7.0 Receives the selected schema as the third argument.
		 *
		 * @param \WP\McpSchema\Record\InitializeResult $result The initialize result record.
		 * @param \WP\MCP\Core\McpServer                $server The MCP server instance.
		 * @param \WP\McpSchema\Schema                   $schema Selected schema.
		 */
		return apply_filters( 'mcp_adapter_initialize_response', $result, $this->mcp, $schema );
	}
}
