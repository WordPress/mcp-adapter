<?php
/**
 * Invalid params errors from the wire boundary.
 *
 * @package WP\MCP\Tests
 */

declare( strict_types=1 );

namespace WP\MCP\Tests\Unit\Transport\Infrastructure;

use WP\MCP\Infrastructure\ErrorHandling\Contracts\McpErrorHandlerInterface;
use WP\MCP\Tests\Fixtures\DummyErrorHandler;
use WP\MCP\Tests\TestCase;
use WP\MCP\Transport\Infrastructure\McpWireOrchestrator;
use WP\McpSchema\Exception\ValidationException;

/** @since n.e.x.t */
final class McpWireInvalidParamsTest extends TestCase {

	/**
	 * Non-object initialize params, which the request context reads before
	 * schema hydration.
	 *
	 * @return array<string, array{0: string, 1: string}> Raw params JSON and the type the schema reports.
	 */
	public function non_object_params_provider(): array {
		return array(
			'string'  => array( '"x"', 'string' ),
			'integer' => array( '5', 'integer' ),
			'float'   => array( '1.5', 'number' ),
			'true'    => array( 'true', 'boolean' ),
			'false'   => array( 'false', 'boolean' ),
			'null'    => array( 'null', 'null' ),
			'list'    => array( '[1,2]', 'array' ),
		);
	}

	/**
	 * Non-object initialize params reach schema validation and get its message.
	 *
	 * @dataProvider non_object_params_provider
	 */
	public function test_non_object_initialize_params_get_the_schema_message( string $params, string $type ): void {
		DummyErrorHandler::reset();
		$wire    = new McpWireOrchestrator( $this->makeServer()->create_transport_context() );
		$message = $wire->decode( '{"jsonrpc":"2.0","id":1,"method":"initialize","params":' . $params . '}' );

		$outcome  = $wire->process( $message, 'HTTP' );
		$response = json_decode( (string) wp_json_encode( $outcome['response'] ), true );

		$this->assertSame( 1, $response['id'] );
		$this->assertSame( -32602, $response['error']['code'] );
		$this->assertSame( "Invalid params: /params: Expected object, got {$type}.", $response['error']['message'] );
		$this->assertSame( array(), DummyErrorHandler::$logs );
		$this->assertNull( $outcome['initializeParams'] );
	}

	/** Schema validation messages still reach the client. */
	public function test_schema_validation_messages_are_forwarded(): void {
		$wire = $this->detail_reader();

		$detail = $wire( new ValidationException( '/params/protocolVersion', 'expected string' ) );

		$this->assertSame( '/params/protocolVersion: expected string', $detail );
		$this->assertSame( array(), DummyErrorHandler::$logs );
	}

	/** Other throwables are logged, and the error carries no detail. */
	public function test_other_throwables_are_logged(): void {
		$wire = $this->detail_reader();

		$detail = $wire( new \TypeError( 'Argument #1 must be of type array, called in /srv/example.php on line 1' ) );

		$this->assertSame( '', $detail );
		$this->assertCount( 1, DummyErrorHandler::$logs );
		$this->assertStringContainsString( 'TypeError', DummyErrorHandler::$logs[0]['message'] );
		$this->assertStringContainsString( '/srv/example.php', DummyErrorHandler::$logs[0]['message'] );
	}

	/** A logger that throws does not change the client detail. */
	public function test_throwing_logger_does_not_change_the_detail(): void {
		$context                = $this->makeServer()->create_transport_context();
		$context->error_handler = new class() implements McpErrorHandlerInterface {
			public function log( string $message, array $context = array(), string $type = 'error' ): void {
				throw new \RuntimeException( 'Logger unavailable' );
			}
		};
		$wire                   = new McpWireOrchestrator( $context );
		$reader                 = \Closure::bind(
			fn( \Throwable $throwable ): string => $this->client_error_detail( $throwable, 'initialize' ),
			$wire,
			McpWireOrchestrator::class
		);

		$this->assertSame( '', $reader( new \Error( '/srv/example.php' ) ) );
	}

	/**
	 * Expose the orchestrator's private detail filter for one fresh server.
	 *
	 * @return \Closure(\Throwable): string
	 */
	private function detail_reader(): \Closure {
		DummyErrorHandler::reset();
		$wire = new McpWireOrchestrator( $this->makeServer()->create_transport_context() );

		return \Closure::bind(
			fn( \Throwable $throwable ): string => $this->client_error_detail( $throwable, 'initialize' ),
			$wire,
			McpWireOrchestrator::class
		);
	}
}
