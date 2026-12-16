<?php
/**
 * Prepare ability input before checking permissions.
 *
 * @package McpAdapter
 */

declare( strict_types=1 );

namespace WP\MCP\Domain\Utils;

/**
 * Keep direct permission checks consistent with WP_Ability::execute().
 *
 * @since 0.7.2
 */
final class AbilityPermissionChecker {

	/**
	 * Internal WP_Error data key marking errors produced during input preparation.
	 *
	 * @var string
	 */
	private const INPUT_ERROR_DATA_KEY = 'mcp_adapter_input_error';

	/**
	 * Apply input preparation before invoking the ability's permission callback.
	 *
	 * @since 0.7.2
	 *
	 * @param \WP_Ability $ability   Ability to check.
	 * @param mixed       $arguments MCP arguments.
	 * @return bool|\WP_Error
	 */
	public static function check( \WP_Ability $ability, $arguments ) {
		$input = AbilityArgumentNormalizer::normalize( $ability, $arguments );

		// @phpstan-ignore function.alreadyNarrowedType (@todo remove when minimum version is WP7.2)
		if ( method_exists( $ability, 'prepare_input' ) ) {
			$input = $ability->prepare_input( $input );
			return is_wp_error( $input ) ? self::mark_input_error( $input ) : $ability->check_permissions( $input );
		}

		$input = $ability->normalize_input( $input );
		if ( is_wp_error( $input ) ) {
			return self::mark_input_error( $input );
		}

		$validity = $ability->validate_input( $input );
		if ( is_wp_error( $validity ) ) {
			return self::mark_input_error( $validity );
		}

		return $ability->check_permissions( $input );
	}

	/**
	 * Whether the error came from ability input preparation rather than permission checking.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP_Error $error Error returned by check().
	 * @return bool
	 */
	public static function is_input_error( \WP_Error $error ): bool {
		return true === $error->get_error_data( self::INPUT_ERROR_DATA_KEY );
	}

	/**
	 * Tag an input preparation error without altering its primary code, message, or data.
	 *
	 * @param \WP_Error $error Error from input preparation.
	 * @return \WP_Error The same error instance.
	 */
	private static function mark_input_error( \WP_Error $error ): \WP_Error {
		$error->add_data( true, self::INPUT_ERROR_DATA_KEY );

		return $error;
	}
}
