<?php
/**
 * Ability for executing WordPress abilities.
 *
 * @package McpAdapter
 */

declare( strict_types=1 );

namespace WP\MCP\Abilities;

use WP\MCP\Domain\Tools\McpTool;
use WP\MCP\Domain\Utils\AbilityArgumentNormalizer;
use WP\MCP\Domain\Utils\AbilityPermissionChecker;
use WP\MCP\Domain\Utils\McpAbilityMeta;
use WP\MCP\Domain\Utils\ThrowableGuardTrait;
use WP\MCP\Infrastructure\ErrorHandling\Contracts\McpErrorHandlerInterface;
use WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler;
use WP_Error;

/**
 * Execute Ability - Executes a WordPress ability with provided parameters.
 *
 * This ability provides the primary execution layer for running any registered
 * WordPress ability through the MCP protocol.
 *
 * SECURITY CONSIDERATIONS:
 * - This ability has openWorldHint=true, allowing execution of any registered ability
 * - Only abilities with effective MCP public exposure can be executed via default MCP server.
 * - Requires proper WordPress capability checks for secure operation
 * - Caller identity verification is enforced through WordPress authentication
 *
 * @see https://developer.wordpress.org/apis/security/ for detailed security guidance
 */
final class ExecuteAbilityAbility {
	use McpAbilityHelperTrait;
	use ThrowableGuardTrait;

	/**
	 * Active server error handlers and request correlation context for scoped execute-ability calls.
	 *
	 * @var list<array{handler: \WP\MCP\Infrastructure\ErrorHandling\Contracts\McpErrorHandlerInterface, context: array<string, mixed>}>
	 */
	private static array $error_handlers = array();

	/**
	 * Run a callback with a server error handler scoped for ability execution logging.
	 *
	 * @internal
	 *
	 * @since 0.7.4
	 *
	 * @template T
	 * @param \WP\MCP\Infrastructure\ErrorHandling\Contracts\McpErrorHandlerInterface $error_handler Server error handler.
	 * @param callable(): T                                                           $callback      Callback to run.
	 * @param array<string, mixed>                                                    $log_context   Optional request correlation fields.
	 * @return T
	 */
	public static function with_error_handler( McpErrorHandlerInterface $error_handler, callable $callback, array $log_context = array() ) {
		self::$error_handlers[] = array(
			'handler' => $error_handler,
			'context' => $log_context,
		);

		try {
			return $callback();
		} finally {
			array_pop( self::$error_handlers );
		}
	}

	/**
	 * Register the ability.
	 */
	public static function register(): void {
		wp_register_ability(
			'mcp-adapter/execute-ability',
			array(
				'label'               => 'Execute Ability',
				'description'         => 'Execute a WordPress ability with the provided parameters. This is the primary execution layer that can run any registered ability.',
				'category'            => 'mcp-adapter',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'ability_name' => array(
							'type'        => 'string',
							'description' => 'The full name of the ability to execute',
						),
						'parameters'   => array(
							'type'        => 'object',
							'description' => 'Parameters to pass to the ability',
						),
					),
					'required'   => array( 'ability_name', 'parameters' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success' => array( 'type' => 'boolean' ),
						'data'    => array(
							'type'        => array(
								'object',
								'array',
								'string',
								'number',
								'integer',
								'boolean',
								'null',
							),
							'description' => 'The result data from the ability execution',
						),
						'error'   => array(
							'type'        => 'string',
							'description' => 'Error message if execution failed',
						),
					),
					'required'   => array( 'success' ),
				),
				'permission_callback' => array( self::class, 'check_permission' ),
				'execute_callback'    => array( self::class, 'execute' ),
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => false,
					),
				),
			)
		);
	}

	/**
	 * Let a call through this tool run as a task when the target ability asks for it.
	 *
	 * @since 0.8.0
	 *
	 * @param mixed                        $support   Task support of the tool being called.
	 * @param mixed                        $arguments Tool arguments.
	 * @param \WP\MCP\Domain\Tools\McpTool $tool      Tool being called.
	 *
	 * @return mixed The target ability's `meta.mcp.task` when it sets one, or the unchanged value.
	 */
	public static function task_support( $support, $arguments, McpTool $tool ) {
		if ( 'mcp-adapter/execute-ability' !== ( $tool->get_adapter_meta()['ability'] ?? null ) ) {
			return $support;
		}

		$ability_name = is_array( $arguments ) ? ( $arguments['ability_name'] ?? null ) : null;
		$ability      = is_string( $ability_name ) && wp_has_ability( $ability_name ) ? wp_get_ability( $ability_name ) : null;
		if ( null === $ability ) {
			return $support;
		}

		$mcp_meta = McpAbilityMeta::mcp( $ability );

		return is_array( $mcp_meta ) ? ( $mcp_meta['task'] ?? $support ) : $support;
	}

	/**
	 * Execute the ability execution functionality.
	 *
	 * Note: Permission checks are handled by the WP_Ability::execute() framework method
	 * before this callback is invoked. This ensures all ability executions are properly
	 * authorized by the framework.
	 *
	 * @see \WP_Ability::execute()
	 *
	 * @param array $input Input parameters containing ability_name and parameters.
	 *
	 * @return array Array containing execution results.
	 */
	public static function execute( $input = array() ): array {
		$ability_name = $input['ability_name'] ?? '';
		// Note: Use null coalescing instead of empty() to preserve empty arrays/objects ({} → [])
		$parameters = $input['parameters'] ?? null;

		if ( empty( $ability_name ) ) {
			return array(
				'success' => false,
				'error'   => 'Ability name is required',
			);
		}

		$ability = wp_has_ability( $ability_name ) ? wp_get_ability( $ability_name ) : null;

		if ( ! $ability ) {
			return array(
				'success' => false,
				'error'   => self::ability_not_found_message( $ability_name ),
			);
		}

		// Normalize parameters for ability's schema requirements
		// Empty {} from MCP is treated as null for abilities without input schema
		$parameters = AbilityArgumentNormalizer::normalize( $ability, $parameters );

		$result = self::guard( 'mcp_execution_failed', static fn() => $ability->execute( $parameters ) );

		if ( is_wp_error( $result ) ) {
			$error_data = $result->get_error_data();
			if (
				in_array( $result->get_error_code(), array( 'mcp_execution_failed', 'ability_callback_exception' ), true )
				&& is_array( $error_data )
				&& isset( $error_data['exception_message'] )
			) {
				self::log_exception( $ability_name, $error_data );
			}

			return array(
				'success' => false,
				'error'   => $result->get_error_message(),
			);
		}

		return array(
			'success' => true,
			'data'    => $result,
		);
	}

	/**
	 * Check permissions for executing abilities.
	 *
	 * Validates user capabilities, caller identity, and MCP exposure restrictions.
	 *
	 * @param array $input Input parameters containing ability_name and parameters.
	 *
	 * @return bool|\WP_Error True if the user has permission to execute the specified ability.
	 */
	public static function check_permission( $input = array() ) {
		$ability_name = $input['ability_name'] ?? '';

		if ( empty( $ability_name ) ) {
			return new WP_Error( 'missing_ability_name', 'Ability name is required' );
		}

		// Validate user authentication and capabilities
		$user_check = self::validate_user_access();
		if ( is_wp_error( $user_check ) ) {
			return $user_check;
		}

		// Check MCP exposure restrictions
		$exposure_check = self::check_ability_mcp_exposure( $ability_name );
		if ( is_wp_error( $exposure_check ) ) {
			return $exposure_check;
		}

		// Get the target ability
		$ability = wp_get_ability( $ability_name );
		if ( ! $ability ) {
			return new WP_Error( 'ability_not_found', "Ability '{$ability_name}' not found" );
		}

		// Normalize parameters for ability's schema requirements
		// Empty {} from MCP is treated as null for abilities without input schema
		$parameters        = $input['parameters'] ?? null;
		$permission_result = AbilityPermissionChecker::check( $ability, $parameters );

		// Return WP_Error as-is, or convert other values to boolean
		if ( is_wp_error( $permission_result ) ) {
			return $permission_result;
		}

		return (bool) $permission_result;
	}

	/**
	 * Validate user authentication and basic capabilities for execute ability.
	 *
	 * @return bool|\WP_Error True if valid, WP_Error if validation fails.
	 */
	private static function validate_user_access() {
		// Verify caller identity - ensure the user is authenticated
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'authentication_required', 'User must be authenticated to access this ability' );
		}

		/**
		 * Filters the capability required to execute abilities.
		 *
		 * This is intentionally set to 'read' as the minimum baseline capability.
		 * Each ability defines its own permission_callback that enforces the actual
		 * capability requirements for that specific operation. This filter serves
		 * only as a gate to prevent completely unauthenticated or capability-less
		 * users from reaching the ability execution layer.
		 *
		 * @since 0.3.0
		 *
		 * @param string $capability The required capability. Default 'read'.
		 */
		$required_capability = apply_filters( 'mcp_adapter_execute_ability_capability', 'read' );
		// phpcs:ignore WordPress.WP.Capabilities.Undetermined -- Capability is determined dynamically via filter
		if ( ! current_user_can( $required_capability ) ) {
			return new WP_Error(
				'insufficient_capability',
				sprintf( 'User lacks required capability: %s', $required_capability )
			);
		}

		return true;
	}

	/**
	 * Log an exception raised by an executed ability.
	 *
	 * Uses the calling server's error handler when invoked through an MCP server,
	 * and falls back to the default error-log handler for direct ability calls.
	 *
	 * @since 0.7.4
	 *
	 * @param string               $ability_name Executed ability name.
	 * @param array<string, mixed> $error_data   Error data captured by the guard.
	 */
	private static function log_exception( string $ability_name, array $error_data ): void {
		$scoped        = array() !== self::$error_handlers ? end( self::$error_handlers ) : null;
		$error_handler = null !== $scoped ? $scoped['handler'] : new ErrorLogMcpErrorHandler();
		$log_context   = null !== $scoped ? $scoped['context'] : array();

		try {
			$error_handler->log(
				'Ability execution threw an exception',
				array( 'ability_name' => $ability_name ) + $log_context + $error_data
			);
		} catch ( \Throwable $logging_error ) {
			// Keep the tool error response intact if the configured logger fails.
			return;
		}
	}
}
