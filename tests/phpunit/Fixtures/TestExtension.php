<?php

declare(strict_types=1);

namespace WP\MCP\Tests\Fixtures;

use WP\MCP\Core\McpRequestContext;
use WP\MCP\Extensions\Contracts\McpExtensionInterface;

/** Configurable extension for tests. */
final class TestExtension implements McpExtensionInterface {

	private string $id;

	/** @var list<string> */
	private array $protocol_versions;

	/** @var callable(\WP\MCP\Core\McpRequestContext): ?\stdClass */
	private $settings;

	/** @var array<string, callable> */
	private array $handlers;

	/** Number of get_settings() calls. */
	public int $settings_calls = 0;

	/**
	 * @param list<string>                 $protocol_versions Protocol versions.
	 * @param callable|null                $settings          Settings callback; null returns an empty object.
	 * @param array<string, callable>      $handlers          Request handlers.
	 */
	public function __construct( string $id, array $protocol_versions, ?callable $settings = null, array $handlers = array() ) {
		$this->id                = $id;
		$this->protocol_versions = $protocol_versions;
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
		++$this->settings_calls;

		return ( $this->settings )( $context );
	}

	public function get_request_handlers( string $protocol_version ): array {
		return $this->handlers;
	}
}
