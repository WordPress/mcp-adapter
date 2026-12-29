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
		$input = self::prepare_input( $ability, AbilityArgumentNormalizer::normalize( $ability, $arguments ) );
		if ( is_wp_error( $input ) ) {
			$input->add_data( true, self::INPUT_ERROR_DATA_KEY );
			return $input;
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
	 * Prepare normalized input using the public WordPress 7.2 API or the pre-7.2 fallback.
	 *
	 * @param \WP_Ability $ability Ability being checked.
	 * @param mixed       $input   Normalized MCP input.
	 * @return mixed|\WP_Error
	 */
	private static function prepare_input( \WP_Ability $ability, $input ) {
		// @phpstan-ignore function.alreadyNarrowedType (@todo remove when minimum version is WP7.2)
		if ( method_exists( $ability, 'prepare_input' ) ) {
			return $ability->prepare_input( $input );
		}

		$input = $ability->normalize_input( $input );
		if ( is_wp_error( $input ) ) {
			return $input;
		}

		$validity = $ability->validate_input( $input );
		if ( is_wp_error( $validity ) ) {
			return $validity;
		}

		return $input;
	}
}
