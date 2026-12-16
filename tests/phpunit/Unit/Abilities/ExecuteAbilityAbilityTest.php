<?php
/**
 * Tests for ExecuteAbilityAbility class.
 *
 * @package WP\MCP\Tests
 */

declare( strict_types=1 );

namespace WP\MCP\Tests\Unit\Abilities;

use WP\MCP\Abilities\ExecuteAbilityAbility;
use WP\MCP\Core\McpRequestContext;
use WP\MCP\Handlers\Tools\ToolsHandler;
use WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler;
use WP\MCP\Tests\Fixtures\DummyErrorHandler;
use WP\MCP\Tests\TestCase;
use WP\McpSchema\Record\CallToolRequest;
use WP_Error;

/**
 * Test ExecuteAbilityAbility functionality.
 */
final class ExecuteAbilityAbilityTest extends TestCase {

	/**
	 * User ID for authenticated tests.
	 *
	 * @var int
	 */
	private $user_id;

	public function setUp(): void {
		parent::setUp();
		$this->user_id = $this->factory()->user->create(
			array(
				'user_login' => 'testuser',
				'user_pass'  => 'testpass',
				'user_email' => 'test@example.com',
				'role'       => 'administrator',
			)
		);
		// Set current user for each test
		wp_set_current_user( $this->user_id );
	}

	public function tearDown(): void {
		// Reset current user after each test
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	public function test_register_creates_ability(): void {
		// The ability should already be registered by parent class
		$ability = wp_get_ability( 'mcp-adapter/execute-ability' );

		$this->assertNotNull( $ability );
		$this->assertEquals( 'mcp-adapter/execute-ability', $ability->get_name() );
		$this->assertEquals( 'Execute Ability', $ability->get_label() );
		$this->assertStringContainsString( 'Execute a WordPress ability with the provided parameters', $ability->get_description() );
	}

	public function test_check_permission_with_valid_ability(): void {
		$result = ExecuteAbilityAbility::check_permission(
			array(
				'ability_name' => 'test/always-allowed',
				'parameters'   => array(),
			)
		);

		$this->assertTrue( $result );
	}

	public function test_check_permission_with_permission_denied_ability(): void {
		$result = ExecuteAbilityAbility::check_permission(
			array(
				'ability_name' => 'test/permission-denied',
				'parameters'   => array(),
			)
		);

		$this->assertFalse( $result );
	}

	public function test_check_permission_with_missing_ability_name(): void {
		$result = ExecuteAbilityAbility::check_permission(
			array(
				'parameters' => array(),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'missing_ability_name', $result->get_error_code() );
	}

	public function test_check_permission_with_empty_ability_name(): void {
		$result = ExecuteAbilityAbility::check_permission(
			array(
				'ability_name' => '',
				'parameters'   => array(),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'missing_ability_name', $result->get_error_code() );
	}

	public function test_check_permission_with_nonexistent_ability(): void {
		$result = ExecuteAbilityAbility::check_permission(
			array(
				'ability_name' => 'nonexistent/ability',
				'parameters'   => array(),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'ability_not_found', $result->get_error_code() );
	}

	public function test_check_permission_with_wp_error_result(): void {
		// Create a mock ability that returns WP_Error for permission check
		$this->register_ability_in_hook(
			'test/wp-error-permission',
			array(
				'label'               => 'WP Error Permission Test',
				'description'         => 'Returns WP_Error for permission',
				'category'            => 'test',
				'execute_callback'    => static function () {
					return array( 'test' => 'result' ); },
				'permission_callback' => static function () {
					return new WP_Error( 'permission_denied', 'Custom permission error' );
				},
				'meta'                => array(
					'mcp' => array(
						'public' => true, // Expose via MCP for testing
					),
				),
			)
		);

		$result = ExecuteAbilityAbility::check_permission(
			array(
				'ability_name' => 'test/wp-error-permission',
				'parameters'   => array(),
			)
		);

		// WP_Error should be returned as-is
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'permission_denied', $result->get_error_code() );
		$this->assertEquals( 'Custom permission error', $result->get_error_message() );

		// Clean up
		wp_unregister_ability( 'test/wp-error-permission' );
	}

	public function test_check_permission_requires_authentication(): void {
		// Test with no authenticated user
		wp_set_current_user( 0 );

		$result = ExecuteAbilityAbility::check_permission(
			array(
				'ability_name' => 'test/always-allowed',
				'parameters'   => array(),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'authentication_required', $result->get_error_code() );

		// Restore authenticated user for other tests
		wp_set_current_user( $this->user_id );
	}

	public function test_check_permission_requires_capability(): void {
		// Create a user with no role (no capabilities)
		$limited_user_id = wp_insert_user(
			array(
				'user_login' => 'limiteduser',
				'user_pass'  => 'testpass',
				'user_email' => 'limited@example.com',
			)
		);

		// Explicitly remove all capabilities
		$user = new \WP_User( $limited_user_id );
		$user->set_role( '' ); // Remove all roles
		$user->remove_all_caps();

		wp_set_current_user( $limited_user_id );

		$result = ExecuteAbilityAbility::check_permission(
			array(
				'ability_name' => 'test/always-allowed',
				'parameters'   => array(),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'insufficient_capability', $result->get_error_code() );

		// Clean up
		wp_delete_user( $limited_user_id );
		wp_set_current_user( $this->user_id );
	}

	public function test_check_permission_with_public_mcp_metadata(): void {
		// Test ability with mcp.public=true (should be allowed)
		$result = ExecuteAbilityAbility::check_permission(
			array(
				'ability_name' => 'test/always-allowed',
				'parameters'   => array(),
			)
		);
		$this->assertTrue( $result );

		// Create a test ability without mcp.public metadata (should be blocked)
		$this->register_ability_in_hook(
			'test/not-public-mcp',
			array(
				'label'               => 'Not Public MCP Test',
				'description'         => 'Ability without mcp.public metadata',
				'category'            => 'test',
				'input_schema'        => array( 'type' => 'object' ),
				'execute_callback'    => static function () {
					return array( 'test' => 'result' ); },
				'permission_callback' => static function () {
					return true; },
				// No mcp.public metadata - should default to false
			)
		);

		$result = ExecuteAbilityAbility::check_permission(
			array(
				'ability_name' => 'test/not-public-mcp',
				'parameters'   => array(),
			)
		);
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'ability_not_found', $result->get_error_code() );

		// Clean up
		wp_unregister_ability( 'test/not-public-mcp' );
	}

	public function test_check_permission_with_nonexistent_ability_for_mcp_check(): void {
		// Test with an ability that doesn't exist (should fail at MCP exposure check)
		$result = ExecuteAbilityAbility::check_permission(
			array(
				'ability_name' => 'nonexistent/test-ability',
				'parameters'   => array(),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'ability_not_found', $result->get_error_code() );
	}

	public function test_execute_with_valid_ability(): void {
		$result = ExecuteAbilityAbility::execute(
			array(
				'ability_name' => 'test/always-allowed',
				'parameters'   => array(),
			)
		);

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'success', $result );
		$this->assertArrayHasKey( 'data', $result );
		$this->assertTrue( $result['success'] );

		$data = $result['data'];
		$this->assertArrayHasKey( 'ok', $data );
		$this->assertArrayHasKey( 'echo', $data );
		$this->assertTrue( $data['ok'] );
		$this->assertEquals( array(), $data['echo'] );
	}

	public function test_execute_with_missing_ability_name(): void {
		$result = ExecuteAbilityAbility::execute(
			array(
				'parameters' => array(),
			)
		);

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'success', $result );
		$this->assertArrayHasKey( 'error', $result );
		$this->assertFalse( $result['success'] );
		$this->assertEquals( 'Ability name is required', $result['error'] );
	}

	public function test_execute_with_empty_ability_name(): void {
		$result = ExecuteAbilityAbility::execute(
			array(
				'ability_name' => '',
				'parameters'   => array(),
			)
		);

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'success', $result );
		$this->assertArrayHasKey( 'error', $result );
		$this->assertFalse( $result['success'] );
		$this->assertEquals( 'Ability name is required', $result['error'] );
	}

	public function test_execute_with_nonexistent_ability(): void {
		$result = ExecuteAbilityAbility::execute(
			array(
				'ability_name' => 'nonexistent/ability',
				'parameters'   => array(),
			)
		);

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'success', $result );
		$this->assertArrayHasKey( 'error', $result );
		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'nonexistent/ability', $result['error'] );
		$this->assertStringContainsString( 'not found', $result['error'] );
	}

	public static function data_returned_errors(): array {
		return array(
			'ordinary error'              => array( 'execution_failed', 'Custom execution error', false ),
			'forwarded core exception'    => array( 'ability_callback_exception', 'The callback threw an exception.', true ),
			'forwarded adapter exception' => array( 'mcp_execution_failed', 'The callback threw an exception.', true ),
			'core error with diagnostics' => array( 'ability_callback_exception', 'Private callback detail', true ),
		);
	}

	/**
	 * @dataProvider data_returned_errors
	 */
	public function test_execute_with_ability_returning_wp_error( string $code, string $message, bool $should_log ): void {
		$this->register_ability_in_hook(
			'test/wp-error-execution',
			array(
				'label'               => 'WP Error Execution Test',
				'description'         => 'Returns WP_Error for execution',
				'category'            => 'test',
				'execute_callback'    => static fn() => new WP_Error(
					$code,
					$message,
					array(
						'exception_message' => 'Original failure',
						'request_id'        => 'upstream',
					)
				),
				'permission_callback' => '__return_true',
			)
		);

		$log          = tmpfile();
		$previous_log = ini_set( 'error_log', stream_get_meta_data( $log )['uri'] );
		try {
			$result = ExecuteAbilityAbility::with_error_handler(
				new ErrorLogMcpErrorHandler(),
				static fn() => ExecuteAbilityAbility::execute( array( 'ability_name' => 'test/wp-error-execution' ) ),
				array( 'request_id' => 11 )
			);

			$this->assertFalse( $result['success'] );
			$entry = stream_get_contents( $log );
			if ( ! $should_log ) {
				$this->assertSame( 'Custom execution error', $result['error'] );
				$this->assertSame( '', $entry );
				return;
			}

			$this->assertSame( 'The callback threw an exception.', $result['error'] );
			preg_match( '/\{.*\}/', $entry, $matches );
			$context = json_decode( $matches[0], true, 512, JSON_THROW_ON_ERROR );
			$this->assertSame( 'Original failure', $context['exception_message'] );
			$this->assertSame( 11, $context['request_id'] );
		} finally {
			ini_set( 'error_log', $previous_log );
			fclose( $log );
			wp_unregister_ability( 'test/wp-error-execution' );
		}
	}

	public function test_execute_with_ability_throwing_exception(): void {
		// Create a mock ability that throws exception
		$this->register_ability_in_hook(
			'test/exception-execution',
			array(
				'label'               => 'Exception Execution Test',
				'description'         => 'Throws exception for execution',
				'category'            => 'test',
				'execute_callback'    => static function () {
					throw new \RuntimeException( 'Test execution exception' );
				},
				'permission_callback' => static function () {
					return true; },
				'meta'                => array(
					'mcp' => array(
						'public' => true, // Expose via MCP for testing
					),
				),
			)
		);

		$result = ExecuteAbilityAbility::execute(
			array(
				'ability_name' => 'test/exception-execution',
				'parameters'   => array(),
			)
		);

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'success', $result );
		$this->assertArrayHasKey( 'error', $result );
		$this->assertFalse( $result['success'] );
		$this->assertSame( 'The callback threw an exception.', $result['error'] );

		// Clean up
		wp_unregister_ability( 'test/exception-execution' );
	}

	public function test_execute_through_server_logs_exception_to_server_error_handler(): void {
		$this->register_ability_in_hook(
			'test/server-exception-execution',
			array(
				'label'               => 'Server Exception Execution Test',
				'description'         => 'Throws exception to verify server error handler logging',
				'category'            => 'test',
				'execute_callback'    => static function () {
					throw new \RuntimeException( 'Server logged boom' );
				},
				'permission_callback' => '__return_true',
				'meta'                => array(
					'mcp' => array(
						'public' => true,
					),
				),
			)
		);

		try {
			DummyErrorHandler::reset();
			$server  = $this->makeServer( array( 'mcp-adapter/execute-ability' ) );
			$handler = new ToolsHandler( $server );
			$request = $this->schema()->fromArray(
				CallToolRequest::class,
				array(
					'jsonrpc' => '2.0',
					'id'      => 11,
					'method'  => 'tools/call',
					'params'  => array(
						'name'      => 'mcp-adapter-execute-ability',
						'arguments' => array(
							'ability_name' => 'test/server-exception-execution',
							'parameters'   => array(),
						),
					),
				)
			);

			$request_context = new McpRequestContext(
				$this->schema(),
				new \stdClass(),
				null,
				'test',
				array( 'session_id' => 'session-execute-ability' )
			);
			$response        = $handler->call_tool( $request, $request_context );

			$this->assertTrue( $response['isError'] );
			$this->assertSame( 'The callback threw an exception.', $response['content'][0]['text'] );
			$this->assertCount( 1, DummyErrorHandler::$logs );
			$this->assertSame( 'Ability execution threw an exception', DummyErrorHandler::$logs[0]['message'] );
			$this->assertSame( 'test/server-exception-execution', DummyErrorHandler::$logs[0]['context']['ability_name'] );
			$this->assertStringContainsString( 'Server logged boom', DummyErrorHandler::$logs[0]['context']['exception_message'] );
			$this->assertSame( $server->get_server_id(), DummyErrorHandler::$logs[0]['context']['server_id'] );
			$this->assertSame( 11, DummyErrorHandler::$logs[0]['context']['request_id'] );
			$this->assertSame( 'session-execute-ability', DummyErrorHandler::$logs[0]['context']['session_id'] );
		} finally {
			wp_unregister_ability( 'test/server-exception-execution' );
		}
	}

	public function test_ability_has_correct_schema(): void {
		$ability = wp_get_ability( 'mcp-adapter/execute-ability' );

		$input_schema = $ability->get_input_schema();
		$this->assertIsArray( $input_schema );
		$this->assertEquals( 'object', $input_schema['type'] );
		$this->assertArrayHasKey( 'properties', $input_schema );
		$this->assertArrayHasKey( 'ability_name', $input_schema['properties'] );
		$this->assertArrayHasKey( 'parameters', $input_schema['properties'] );
		$this->assertEquals( array( 'ability_name', 'parameters' ), $input_schema['required'] );

		$output_schema = $ability->get_output_schema();
		$this->assertIsArray( $output_schema );
		$this->assertEquals( 'object', $output_schema['type'] );
		$this->assertArrayHasKey( 'properties', $output_schema );
		$this->assertArrayHasKey( 'success', $output_schema['properties'] );
		$this->assertArrayHasKey( 'data', $output_schema['properties'] );
		$this->assertArrayHasKey( 'error', $output_schema['properties'] );
		$this->assertEquals( array( 'success' ), $output_schema['required'] );
	}

	/**
	 * Test that output schema data property has type defined to prevent PHP warnings.
	 *
	 * Regression test for https://github.com/WordPress/mcp-adapter/issues/109
	 * WordPress REST API expects 'type' key to be defined in schema properties.
	 */
	public function test_output_schema_data_property_has_type_defined(): void {
		$ability       = wp_get_ability( 'mcp-adapter/execute-ability' );
		$output_schema = $ability->get_output_schema();

		$data_schema = $output_schema['properties']['data'];

		// Verify 'type' key exists (fixes PHP Warning: Undefined array key "type")
		$this->assertArrayHasKey( 'type', $data_schema, 'Data property must have type defined to prevent PHP warnings in REST API' );
	}

	/**
	 * Test that output schema data property accepts any JSON type for flexibility.
	 *
	 * The data property can return different types depending on the executed ability,
	 * so it must accept objects, arrays, strings, numbers, booleans, and null.
	 */
	public function test_output_schema_data_property_accepts_all_json_types(): void {
		$ability       = wp_get_ability( 'mcp-adapter/execute-ability' );
		$output_schema = $ability->get_output_schema();

		$data_schema = $output_schema['properties']['data'];
		$type        = $data_schema['type'];

		// Type should be an array for union types (JSON Schema 2020-12)
		$this->assertIsArray( $type, 'Data type should be an array to support multiple types' );

		// Verify all JSON primitive types are allowed
		$expected_types = array( 'object', 'array', 'string', 'number', 'integer', 'boolean', 'null' );
		foreach ( $expected_types as $expected_type ) {
			$this->assertContains( $expected_type, $type, "Data property should accept type: {$expected_type}" );
		}
	}

	public function test_ability_has_correct_annotations(): void {
		$ability = wp_get_ability( 'mcp-adapter/execute-ability' );
		$meta    = $ability->get_meta();

		$this->assertIsArray( $meta );
		$this->assertArrayHasKey( 'annotations', $meta );

		$annotations = $meta['annotations'];
		$this->assertFalse( $annotations['readonly'] );
		$this->assertTrue( $annotations['destructive'] );
		$this->assertFalse( $annotations['idempotent'] );
	}
}
