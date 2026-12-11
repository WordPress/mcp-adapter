<?php
/**
 * Read-only tool-call context passed to extension tool-call interceptors.
 *
 * @package McpAdapter
 */

declare( strict_types=1 );

namespace WP\MCP\Extensions;

use WP\MCP\Core\McpRequestContext;
use WP\MCP\Domain\Tools\McpTool;
use WP\McpSchema\Record\CallToolRequest;

/**
 * Carries the resolved tool, arguments, validated request, and request context
 * for one `tools/call` interception on both direct and ability-backed tools.
 *
 * Constructed by the adapter after tool lookup, permission checks, and
 * `mcp_adapter_pre_tool_call`, and before `McpTool::execute()`.
 *
 * @experimental This class may change or be removed in a minor release.
 *               See "Experimental APIs" in CONTRIBUTING.md.
 * @since n.e.x.t
 */
final class McpToolCallInterception {

	/**
	 * Requested tool name (`params.name`) after lookup succeeded.
	 *
	 * @var string
	 */
	private string $tool_name;

	/**
	 * Resolved, available tool component.
	 *
	 * @var \WP\MCP\Domain\Tools\McpTool
	 */
	private McpTool $tool;

	/**
	 * Tool arguments after `mcp_adapter_pre_tool_call`.
	 *
	 * @var array<string, mixed>
	 */
	private array $arguments;

	/**
	 * Validated `tools/call` request record.
	 *
	 * @var \WP\McpSchema\Record\CallToolRequest
	 */
	private CallToolRequest $request;

	/**
	 * Exact request context for this call.
	 *
	 * @var \WP\MCP\Core\McpRequestContext
	 */
	private McpRequestContext $context;

	/**
	 * Constructor.
	 *
	 * @internal Constructed by the adapter during `tools/call` handling.
	 * @experimental
	 * @since n.e.x.t
	 *
	 * @param string                               $tool_name Resolved tool name.
	 * @param \WP\MCP\Domain\Tools\McpTool         $tool      Resolved tool component.
	 * @param array<string, mixed>                 $arguments Tool arguments after `mcp_adapter_pre_tool_call`.
	 * @param \WP\McpSchema\Record\CallToolRequest $request   Validated `tools/call` request record.
	 * @param \WP\MCP\Core\McpRequestContext       $context   Exact request context.
	 */
	public function __construct(
		string $tool_name,
		McpTool $tool,
		array $arguments,
		CallToolRequest $request,
		McpRequestContext $context
	) {
		$this->tool_name = $tool_name;
		$this->tool      = $tool;
		$this->arguments = self::copy_array( $arguments );
		$this->request   = $request;
		$this->context   = $context;
	}

	/**
	 * Get the requested tool name (`params.name`).
	 *
	 * @experimental
	 * @since n.e.x.t
	 */
	public function tool_name(): string {
		return $this->tool_name;
	}

	/**
	 * Get the resolved, available tool component.
	 *
	 * @experimental
	 * @since n.e.x.t
	 */
	public function tool(): McpTool {
		return $this->tool;
	}

	/**
	 * Whether the resolved tool is backed by a WordPress Ability.
	 *
	 * @experimental
	 * @since n.e.x.t
	 */
	public function is_ability_backed(): bool {
		return $this->tool->is_ability_backed();
	}

	/**
	 * Get a defensive copy of the tool arguments after `mcp_adapter_pre_tool_call`.
	 *
	 * @experimental
	 * @since n.e.x.t
	 *
	 * @return array<string, mixed>
	 */
	public function arguments(): array {
		return self::copy_array( $this->arguments );
	}

	/**
	 * Get the validated `tools/call` request record.
	 *
	 * @experimental
	 * @since n.e.x.t
	 */
	public function request(): CallToolRequest {
		return $this->request;
	}

	/**
	 * Get the exact request context.
	 *
	 * @experimental
	 * @since n.e.x.t
	 */
	public function context(): McpRequestContext {
		return $this->context;
	}

	/**
	 * Copy nested JSON-compatible array values so interceptors cannot mutate shared state.
	 *
	 * @param array<string, mixed> $value Source array.
	 *
	 * @return array<string, mixed>
	 */
	private static function copy_array( array $value ): array {
		$copy = array();
		foreach ( $value as $key => $item ) {
			$copy[ $key ] = self::copy_value( $item );
		}

		return $copy;
	}

	/**
	 * Deep-copy mutable JSON-compatible values while preserving lists and objects.
	 *
	 * @param mixed $value Value to copy.
	 *
	 * @return mixed
	 */
	private static function copy_value( $value ) {
		if ( $value instanceof \stdClass ) {
			$copy = new \stdClass();
			foreach ( get_object_vars( $value ) as $key => $item ) {
				$copy->{$key} = self::copy_value( $item );
			}

			return $copy;
		}

		if ( is_array( $value ) ) {
			$copy = array();
			foreach ( $value as $key => $item ) {
				$copy[ $key ] = self::copy_value( $item );
			}

			return $copy;
		}

		return $value;
	}
}
