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
	 * Apply input preparation before invoking the ability's permission callback.
	 *
	 * @since 0.7.2
	 *
	 * @param \WP_Ability $ability   Ability to check.
	 * @param mixed       $arguments MCP arguments.
	 * @param bool $input_error Whether input preparation returned an error.
	 * @return bool|\WP_Error
	 */
	public static function check( \WP_Ability $ability, $arguments, bool &$input_error = false ) {
		$input_error = false;
		$input       = AbilityArgumentNormalizer::normalize( $ability, $arguments );

		// @phpstan-ignore function.alreadyNarrowedType (@todo remove when minimum version is WP7.2)
		if ( method_exists( $ability, 'prepare_input' ) ) {
			$input       = $ability->prepare_input( $input );
			$input_error = is_wp_error( $input );
			return $input_error ? $input : $ability->check_permissions( $input );
		}

		$input = $ability->normalize_input( $input );
		if ( is_wp_error( $input ) ) {
			$input_error = true;
			return $input;
		}

		$validity = $ability->validate_input( $input );
		if ( is_wp_error( $validity ) ) {
			$input_error = true;
			return $validity;
		}

		return $ability->check_permissions( $input );
	}
}
