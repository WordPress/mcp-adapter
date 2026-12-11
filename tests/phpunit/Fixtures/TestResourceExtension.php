<?php

declare(strict_types=1);

namespace WP\MCP\Tests\Fixtures;

use WP\MCP\Core\McpRequestContext;
use WP\MCP\Extensions\Contracts\McpResourceExtensionInterface;

/** Configurable resource extension for tests. */
final class TestResourceExtension implements McpResourceExtensionInterface {

	private string $id;

	/** @var list<string> */
	private array $protocol_versions;

	/** @var list<\WP\MCP\Domain\Resources\McpResource> */
	private array $resources;

	/** @var list<string> */
	private array $tool_meta_keys;

	/** @var callable(array<string, mixed>): ?array<string, mixed> */
	private $tool_filter;

	/** @var callable(\WP\MCP\Core\McpRequestContext): ?\stdClass */
	private $settings;

	/** @var array<string, callable> */
	private array $handlers;

	/**
	 * @param list<string>                                 $protocol_versions Protocol versions.
	 * @param list<\WP\MCP\Domain\Resources\McpResource>   $resources         Resources owned by this extension.
	 * @param list<string>                                 $tool_meta_keys    Top-level tool `_meta` keys owned by this extension.
	 * @param callable|null                                $tool_filter       Unoffered tool filter callback; null returns the tool unchanged.
	 * @param callable|null                                $settings          Settings callback; null returns an empty object.
	 * @param array<string, callable>                      $handlers          Request handlers.
	 */
	public function __construct(
		string $id,
		array $protocol_versions,
		array $resources = array(),
		array $tool_meta_keys = array(),
		?callable $tool_filter = null,
		?callable $settings = null,
		array $handlers = array()
	) {
		$this->id                = $id;
		$this->protocol_versions = $protocol_versions;
		$this->resources         = $resources;
		$this->tool_meta_keys    = $tool_meta_keys;
		$this->tool_filter       = $tool_filter ?? static function ( array $tool ): array {
			return $tool;
		};
		$this->settings          = $settings ?? static function (): \stdClass {
			return new \stdClass();
		};
		$this->handlers          = $handlers;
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

	public function get_resources(): array {
		return $this->resources;
	}

	public function get_tool_meta_keys(): array {
		return $this->tool_meta_keys;
	}

	public function filter_unoffered_tool( array $tool ): ?array {
		return ( $this->tool_filter )( $tool );
	}
}
