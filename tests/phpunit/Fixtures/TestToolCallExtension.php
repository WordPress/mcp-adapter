<?php

declare(strict_types=1);

namespace WP\MCP\Tests\Fixtures;

use WP\MCP\Core\McpRequestContext;
use WP\MCP\Extensions\Contracts\McpNameParamExtensionInterface;
use WP\MCP\Extensions\Contracts\McpToolCallExtensionInterface;
use WP\MCP\Extensions\McpToolCallInterception;

/** Configurable tool-call and name-param extension for tests. */
final class TestToolCallExtension implements McpToolCallExtensionInterface, McpNameParamExtensionInterface {

	private string $id;

	/** @var list<string> */
	private array $protocol_versions;

	/** @var array<string, list<string>> */
	private array $result_types;

	/** @var callable(\WP\MCP\Extensions\McpToolCallInterception): (array<string, mixed>|\WP_Error|null) */
	private $interceptor;

	/** @var callable(string, array<string, mixed>): (true|\WP_Error) */
	private $validator;

	/** @var callable(\WP\MCP\Core\McpRequestContext): ?\stdClass */
	private $settings;

	/** @var array<string, callable> */
	private array $handlers;

	/** @var array<string, string|null> */
	private array $name_params;

	/**
	 * @param string                      $id                Extension identifier.
	 * @param list<string>                $protocol_versions Negotiated protocol versions.
	 * @param array<string, list<string>> $result_types      Declared result types per method.
	 * @param callable|null               $interceptor       Tool-call interceptor callback.
	 * @param callable|null               $validator         Result validation callback; null returns true.
	 * @param callable|null               $settings          Settings callback; null returns an empty object.
	 * @param array<string, callable>     $handlers          Custom request handlers.
	 * @param array<string, string|null>  $name_params       Method name to `Mcp-Name` parameter name.
	 */
	public function __construct(
		string $id,
		array $protocol_versions,
		array $result_types = array(),
		?callable $interceptor = null,
		?callable $validator = null,
		?callable $settings = null,
		array $handlers = array(),
		array $name_params = array()
	) {
		$this->id                = $id;
		$this->protocol_versions = $protocol_versions;
		$this->result_types      = $result_types;
		$this->interceptor       = $interceptor ?? static function () {
			return null;
		};
		$this->validator         = $validator ?? static function (): bool {
			return true;
		};
		$this->settings          = $settings ?? static function (): \stdClass {
			return new \stdClass();
		};
		$this->handlers          = $handlers;
		$this->name_params       = $name_params;
	}

	public function get_id(): string {
		return $this->id;
	}

	public function get_protocol_versions(): array {
		return $this->protocol_versions;
	}

	public function get_settings( McpRequestContext $context ): ?\stdClass {
		return ( $this->settings )( $context );
	}

	public function get_request_handlers( string $protocol_version ): array {
		unset( $protocol_version );

		return $this->handlers;
	}

	public function intercept_tool_call( McpToolCallInterception $call ) {
		return ( $this->interceptor )( $call );
	}

	public function get_result_types(): array {
		return $this->result_types;
	}

	public function validate_result( string $method, array $result ) {
		return ( $this->validator )( $method, $result );
	}

	public function get_name_param( string $method ): ?string {
		return $this->name_params[ $method ] ?? null;
	}
}
