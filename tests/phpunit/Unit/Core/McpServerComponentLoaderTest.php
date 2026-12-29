<?php

declare(strict_types=1);

namespace WP\MCP\Tests\Unit\Core;

use WP\MCP\Core\McpServer;
use WP\MCP\Infrastructure\ErrorHandling\NullMcpErrorHandler;
use WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler;
use WP\MCP\Tests\TestCase;

final class McpServerComponentLoaderTest extends TestCase {

	public function test_failed_deferred_loading_is_rethrown_on_every_lookup(): void {
		$failure = new \RuntimeException( 'Deferred registration failed.' );
		$calls   = 0;

		$server = new McpServer(
			'deferred-server',
			'mcp/v1',
			'/mcp',
			'Deferred Server',
			'Test Description',
			'1.0.0',
			array(),
			NullMcpErrorHandler::class,
			NullMcpObservabilityHandler::class,
			array(),
			array(),
			array(),
			null,
			static function () use ( $failure, &$calls ): void {
				++$calls;
				throw $failure;
			}
		);

		$lookups = array(
			'count_tools'  => static function () use ( $server ): void {
				$server->count_tools();
			},
			'get_mcp_tool' => static function () use ( $server ): void {
				$server->get_mcp_tool( 'mcp-adapter-discover-abilities' );
			},
		);

		foreach ( $lookups as $name => $lookup ) {
			$thrown = null;
			try {
				$lookup();
			} catch ( \Throwable $e ) {
				$thrown = $e;
			}

			$this->assertSame( $failure, $thrown, "{$name}() should rethrow the loader failure instead of reporting a partial registry." );
		}

		$this->assertSame( 1, $calls, 'The failed loader should not run again.' );
	}
}
