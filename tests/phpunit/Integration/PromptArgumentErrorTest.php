<?php
/**
 * JSON-RPC error codes for prompt arguments the prompt rejects.
 *
 * @package WP\MCP\Tests
 */

declare( strict_types=1 );

namespace WP\MCP\Tests\Integration;

use WP\MCP\Domain\Prompts\McpPrompt;
use WP\MCP\Handlers\Prompts\PromptsHandler;
use WP\MCP\Infrastructure\ErrorHandling\McpErrorFactory;
use WP\MCP\Tests\TestCase;
use WP\McpSchema\Record\GetPromptRequest;
use WP_Error;

/**
 * Rejected prompt arguments answer with -32602, not -32008 or -32603.
 *
 * @group prompts
 */
class PromptArgumentErrorTest extends TestCase {

	/**
	 * The ability registered by the current test.
	 *
	 * @var string
	 */
	private string $ability_name = 'test/prompt-argument-error';

	/**
	 * Remove the per-test ability.
	 */
	public function tearDown(): void {
		if ( wp_has_ability( $this->ability_name ) ) {
			wp_unregister_ability( $this->ability_name );
		}
		parent::tearDown();
	}

	/**
	 * An argument the input schema rejects is Invalid Params, not Permission Denied.
	 */
	public function test_schema_rejected_argument_returns_invalid_params(): void {
		$prompt = $this->make_prompt(
			array(
				'type'       => 'object',
				'properties' => array(
					'focus' => array(
						'type' => 'string',
						'enum' => array( 'all', 'unpaid' ),
					),
				),
			),
			static fn(): array => array( 'text' => 'briefing' )
		);

		$response = $this->get_prompt( $prompt, array( 'focus' => 'revenue' ) );

		$this->assertArrayHasKey( 'error', $response );
		$this->assertSame( McpErrorFactory::INVALID_PARAMS, $response['error']['code'] );
		$this->assertStringContainsString( 'focus', $response['error']['message'] );
	}

	/**
	 * A WP_Error marked as a client error is Invalid Params, not Internal Error.
	 *
	 * @dataProvider client_error_statuses
	 * @param int $status HTTP status in the error data.
	 */
	public function test_prompt_client_error_returns_invalid_params( int $status ): void {
		$prompt = $this->make_prompt(
			$this->focus_schema(),
			static fn(): WP_Error => new WP_Error( 'invalid_focus', 'Invalid focus. Allowed values: "all", "unpaid".', array( 'status' => $status ) )
		);

		$response = $this->get_prompt( $prompt, array( 'focus' => 'revenue' ) );

		$this->assertArrayHasKey( 'error', $response );
		$this->assertSame( McpErrorFactory::INVALID_PARAMS, $response['error']['code'] );
		$this->assertStringContainsString( 'Invalid focus', $response['error']['message'] );
	}

	/**
	 * Statuses that mark a WP_Error as a client error.
	 *
	 * @return array<string,array{int}>
	 */
	public static function client_error_statuses(): array {
		return array(
			'400' => array( 400 ),
			'422' => array( 422 ),
		);
	}

	/**
	 * Other WP_Errors from the prompt stay Internal Error.
	 *
	 * @dataProvider server_error_data
	 * @param mixed $data Error data.
	 */
	public function test_prompt_server_error_stays_internal_error( $data ): void {
		$prompt = $this->make_prompt(
			$this->focus_schema(),
			static fn(): WP_Error => new WP_Error( 'upstream_failed', 'Upstream failed.', $data )
		);

		$response = $this->get_prompt( $prompt, array( 'focus' => 'all' ) );

		$this->assertArrayHasKey( 'error', $response );
		$this->assertSame( McpErrorFactory::INTERNAL_ERROR, $response['error']['code'] );
	}

	/**
	 * Error data that does not mark a client error.
	 *
	 * @return array<string,array{mixed}>
	 */
	public static function server_error_data(): array {
		return array(
			'no data'    => array( '' ),
			'status 500' => array( array( 'status' => 500 ) ),
			'status 403' => array( array( 'status' => 403 ) ),
		);
	}

	/**
	 * Supplying arguments without a schema fails during input preparation.
	 */
	public function test_arguments_without_schema_return_invalid_params(): void {
		$prompt   = $this->make_prompt( array(), '__return_null' );
		$response = $this->get_prompt( $prompt, array( 'focus' => 'all' ) );

		$this->assertSame( McpErrorFactory::INVALID_PARAMS, $response['error']['code'] );
	}

	/**
	 * Validation filters can use their own error codes.
	 */
	public function test_custom_validation_error_returns_invalid_params(): void {
		global $wp_version;
		if ( version_compare( $wp_version, '7.1', '<' ) ) {
			$this->markTestSkipped( 'The input validation filter requires WordPress 7.1 or later.' );
		}

		$prompt = $this->make_prompt( $this->focus_schema(), '__return_null' );
		$reject = static fn(): WP_Error => new WP_Error( 'custom_validation', 'Invalid focus.' );

		add_filter( 'wp_ability_validate_input', $reject );
		try {
			$response = $this->get_prompt( $prompt, array( 'focus' => 'all' ) );
		} finally {
			remove_filter( 'wp_ability_validate_input', $reject );
		}

		$this->assertSame( McpErrorFactory::INVALID_PARAMS, $response['error']['code'] );
		$this->assertStringContainsString( 'Invalid focus.', $response['error']['message'] );
	}

	/**
	 * A permission error stays Permission Denied regardless of its status.
	 *
	 * @dataProvider client_error_statuses
	 * @param int $status HTTP status in the error data.
	 */
	public function test_permission_error_stays_permission_denied( int $status ): void {
		$prompt = $this->make_prompt(
			$this->focus_schema(),
			static fn(): array => array( 'text' => 'briefing' ),
			static fn(): WP_Error => new WP_Error( 'denied', 'Access denied.', array( 'status' => $status ) )
		);

		$response = $this->get_prompt( $prompt, array( 'focus' => 'all' ) );

		$this->assertArrayHasKey( 'error', $response );
		$this->assertSame( McpErrorFactory::PERMISSION_DENIED, $response['error']['code'] );
	}

	/**
	 * A pre-filter short-circuit stays Internal Error, as decided in #152.
	 */
	public function test_pre_filter_error_stays_internal_error(): void {
		$prompt = $this->make_prompt(
			$this->focus_schema(),
			static fn(): array => array( 'text' => 'briefing' )
		);
		$block  = static fn(): WP_Error => new WP_Error( 'blocked', 'Prompt blocked', array( 'status' => 400 ) );

		add_filter( 'mcp_adapter_pre_prompt_get', $block );
		try {
			$response = $this->get_prompt( $prompt, array( 'focus' => 'all' ) );
		} finally {
			remove_filter( 'mcp_adapter_pre_prompt_get', $block );
		}

		$this->assertArrayHasKey( 'error', $response );
		$this->assertSame( McpErrorFactory::INTERNAL_ERROR, $response['error']['code'] );
	}

	/**
	 * Input schema with one optional free-form string argument.
	 *
	 * @return array<string,mixed>
	 */
	private function focus_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'focus' => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * Register an ability and expose it as a prompt.
	 *
	 * @param array         $schema     Input schema.
	 * @param callable      $execute    Execute callback.
	 * @param callable|null $permission Permission callback; allows everyone when null.
	 * @return \WP\MCP\Domain\Prompts\McpPrompt
	 */
	private function make_prompt( array $schema, callable $execute, ?callable $permission = null ): McpPrompt {
		$this->register_ability_in_hook(
			$this->ability_name,
			array(
				'label'               => 'Prompt argument fixture',
				'description'         => 'Rejects some prompt arguments.',
				'category'            => 'test',
				'input_schema'        => $schema,
				'permission_callback' => $permission ?? '__return_true',
				'execute_callback'    => $execute,
				'meta'                => array( 'mcp' => array( 'public' => true ) ),
			)
		);

		$prompt = McpPrompt::fromAbility( wp_get_ability( $this->ability_name ) );
		$this->assertInstanceOf( McpPrompt::class, $prompt );

		return $prompt;
	}

	/**
	 * Call prompts/get on a server that exposes only the given prompt.
	 *
	 * @param \WP\MCP\Domain\Prompts\McpPrompt $prompt    Prompt to call.
	 * @param array<string,string>             $arguments Prompt arguments.
	 * @return array<string,mixed>
	 */
	private function get_prompt( McpPrompt $prompt, array $arguments ): array {
		$server  = $this->makeServer( array(), array(), array( $prompt ) );
		$request = $this->schema()->fromArray(
			GetPromptRequest::class,
			array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => 'prompts/get',
				'params'  => array(
					'name'      => $prompt->get_name(),
					'arguments' => $arguments,
				),
			)
		);

		return ( new PromptsHandler( $server ) )->get_prompt( $request, $this->request_context( $server ) );
	}
}
