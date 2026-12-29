<?php
/**
 * Integration tests for per-call WordPress user grants.
 *
 * @package WP\MCP\Tests
 */

declare( strict_types=1 );

namespace WP\MCP\Tests\Integration;

use WP\MCP\Core\McpRequestContext;
use WP\MCP\Core\McpServer;
use WP\MCP\Domain\Tools\McpTool;
use WP\MCP\Handlers\Tools\ToolsHandler;
use WP\MCP\Infrastructure\Observability\FailureReason;
use WP\MCP\Tests\Fixtures\DummyErrorHandler;
use WP\MCP\Tests\TestCase;
use WP\McpSchema\Record\CallToolRequest;
use WP_Error;

/** Exercises tool-call grants through normal permission and execution callbacks. */
final class ToolCallUserTest extends TestCase {

	private const ABILITY_NAME = 'test/tool-call-user';

	/** Remove the ability fixture and let WordPress reset test hooks and users. */
	public function tearDown(): void {
		if ( wp_has_ability( self::ABILITY_NAME ) ) {
			wp_unregister_ability( self::ABILITY_NAME );
		}
		parent::tearDown();
	}

	/** Both tool types support grants. */
	public static function tool_types(): array {
		return array(
			'ability'  => array( true ),
			'callable' => array( false ),
		);
	}

	/**
	 * A signed-out request must pass the usual capability check as the granted user.
	 *
	 * @dataProvider tool_types
	 * @param bool $ability_backed Whether to test an ability-backed tool.
	 */
	public function test_signed_out_call_with_and_without_grant( bool $ability_backed ): void {
		$admin      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( 0 );
		$executions = array();
		$execute    = static function () use ( &$executions ): array {
			$executions[] = get_current_user_id();
			return array( 'user_id' => get_current_user_id() );
		};
		$permission = static fn(): bool => current_user_can( 'manage_options' );
		if ( $ability_backed ) {
			$this->register_ability_in_hook(
				self::ABILITY_NAME,
				array(
					'label'               => 'Tool grant fixture',
					'description'         => 'Returns the executing user ID.',
					'category'            => 'test',
					'permission_callback' => $permission,
					'execute_callback'    => $execute,
				)
			);
			$tool = McpTool::fromAbility( wp_get_ability( self::ABILITY_NAME ) );
			$this->assertInstanceOf( McpTool::class, $tool );
		} else {
			$tool = $this->direct_tool( $execute, $permission );
		}
		$server = $this->makeServer( array( $tool ) );
		$this->assertTrue( $this->call( $server, $tool )['isError'] );

		$limited_grant = static fn(): int => $subscriber;
		add_filter( 'mcp_adapter_tool_call_user', $limited_grant );
		$this->assertTrue( $this->call( $server, $tool )['isError'] );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertSame( array(), $executions );
		remove_filter( 'mcp_adapter_tool_call_user', $limited_grant );

		add_filter( 'mcp_adapter_tool_call_user', static fn(): int => $admin );
		$result = $this->call( $server, $tool );
		$this->assertFalse( $result['isError'] );
		$this->assertSame( $admin, $result['structuredContent']->user_id );
		$this->assertSame( array( $admin ), $executions );
		$this->assertSame( 0, get_current_user_id() );
	}

	/** Null and invalid return types must preserve an authenticated caller. */
	public function test_no_grant_preserves_current_user(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$tool   = $this->direct_tool( static fn(): array => array( 'user_id' => get_current_user_id() ) );
		$server = $this->makeServer( array( $tool ) );

		$baseline = $this->call( $server, $tool );
		$this->assertFalse( $baseline['isError'] );
		$this->assertSame( $admin, $baseline['structuredContent']->user_id );
		foreach ( array( null, 0, -1, true, (string) $admin, (float) $admin, array(), new \stdClass(), $admin ) as $value ) {
			$filter = static fn() => $value;
			add_filter( 'mcp_adapter_tool_call_user', $filter );
			$this->assertEquals( $baseline, $this->call( $server, $tool ) );
			$this->assertSame( $admin, get_current_user_id() );
			remove_filter( 'mcp_adapter_tool_call_user', $filter );
		}
	}

	/** A refusal returns its message and logs a permission failure without calling the tool. */
	public function test_error_and_missing_user_refuse_before_permission(): void {
		$tool   = $this->direct_tool(
			function (): void {
				$this->fail( 'A refused tool must not execute.' );
			},
			function (): bool {
				$this->fail( 'A refused tool must not check permissions.' );
				return true;
			}
		);
		$server = $this->makeServer( array( $tool ) );
		foreach ( array( new WP_Error( 'claim_refused', 'Claim refused.' ), PHP_INT_MAX ) as $grant ) {
			$filter = static fn() => $grant;
			add_filter( 'mcp_adapter_tool_call_user', $filter );
			$result = $this->call( $server, $tool );
			$this->assertTrue( $result['isError'] );
			$this->assertSame( is_wp_error( $grant ) ? 'Claim refused.' : 'The granted tool user does not exist.', $result['content'][0]['text'] );
			$log = end( DummyErrorHandler::$logs );
			$this->assertSame( 'Tool permission check failed', $log['message'] );
			$this->assertSame( FailureReason::PERMISSION_CHECK_FAILED, $log['context']['failure_reason'] );
			$this->assertSame( $server->get_server_id(), $log['context']['server_id'] );
			$this->assertSame( 1, $log['context']['request_id'] );
			remove_filter( 'mcp_adapter_tool_call_user', $filter );
		}
	}

	/** The grant hook sees the original context; pre-call and result hooks see the granted user. */
	public function test_filter_arguments_and_user_scope(): void {
		$caller = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $caller );
		$tool    = $this->direct_tool( static fn( array $args ): array => $args );
		$server  = $this->makeServer( array( $tool ) );
		$context = $this->request_context( $server );
		$seen    = array();
		add_filter(
			'mcp_adapter_tool_call_user',
			static function ( ...$values ) use ( &$seen, $admin ): int {
				$seen['grant'] = array( get_current_user_id(), $values );
				return $admin;
			},
			10,
			6
		);
		add_filter(
			'mcp_adapter_pre_tool_call',
			static function ( array $args ) use ( &$seen ): array {
				$seen['pre'] = get_current_user_id();
				return $args + array( 'prepared' => true );
			}
		);
		add_filter(
			'mcp_adapter_tool_call_result',
			static function ( array $result ) use ( &$seen ): array {
				$seen['result'] = get_current_user_id();
				return $result + array( 'filtered' => true );
			}
		);

		$args   = array( 'post_id' => 42 );
		$result = $this->call( $server, $tool, $args, $context );
		$this->assertFalse( $result['isError'] );
		$this->assertSame(
			$args + array(
				'prepared' => true,
				'filtered' => true,
			),
			(array) $result['structuredContent']
		);
		$this->assertSame( array( $caller, array( null, $args, $tool->get_name(), $tool, $server, $context ) ), $seen['grant'] );
		$this->assertSame( $admin, $seen['pre'] );
		$this->assertSame( $admin, $seen['result'] );
		$this->assertSame( $caller, get_current_user_id() );
	}

	/** Cover both tool failure modes and the pre-execution early return. */
	public function test_current_user_restored_after_failures(): void {
		$caller = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $caller );
		add_filter( 'mcp_adapter_tool_call_user', static fn(): int => $admin );
		$seen   = array();
		$tool   = $this->direct_tool(
			static function ( array $args ) use ( &$seen ): WP_Error {
				$seen[] = get_current_user_id();
				if ( $args['throw'] ) {
					throw new \RuntimeException( 'Unexpected tool failure.' );
				}
				return new WP_Error( 'expected_failure', 'Expected tool failure.' );
			}
		);
		$server = $this->makeServer( array( $tool ) );

		$result = $this->call( $server, $tool, array( 'throw' => false ) );
		$this->assertTrue( $result['isError'] );
		$this->assertSame( 'Expected tool failure.', $result['content'][0]['text'] );
		$this->assertSame( $caller, get_current_user_id() );

		$result = $this->call( $server, $tool, array( 'throw' => true ) );
		$this->assertTrue( $result['isError'] );
		$this->assertSame( 'The callback threw an exception.', $result['content'][0]['text'] );
		$this->assertSame( $caller, get_current_user_id() );

		add_filter( 'mcp_adapter_pre_tool_call', static fn(): WP_Error => new WP_Error( 'blocked', 'Blocked before execution.' ) );
		$result = $this->call( $server, $tool );
		$this->assertTrue( $result['isError'] );
		$this->assertSame( 'Blocked before execution.', $result['content'][0]['text'] );
		$this->assertSame( $caller, get_current_user_id() );
		$this->assertSame( array( $admin, $admin ), $seen );
	}

	/** Build a direct callable tool, protected by a capability by default. */
	private function direct_tool( callable $handler, ?callable $permission = null ): McpTool {
		$tool = McpTool::fromArray(
			array(
				'name'       => 'grant_fixture',
				'permission' => $permission ?? static fn(): bool => current_user_can( 'manage_options' ),
				'handler'    => $handler,
			)
		);
		$this->assertInstanceOf( McpTool::class, $tool );
		return $tool;
	}

	/** Call a tool through the handler with a validated request. */
	private function call( McpServer $server, McpTool $tool, array $args = array(), ?McpRequestContext $context = null ): array {
		$context = $context ?? $this->request_context( $server );
		$request = $context->schema()->fromArray(
			CallToolRequest::class,
			array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => 'tools/call',
				'params'  => array(
					'name'      => $tool->get_name(),
					'arguments' => (object) $args,
				),
			)
		);
		return ( new ToolsHandler( $server ) )->call_tool( $request, $context );
	}
}
