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
	 * @return bool|\WP_Error
	 */
	public static function check( \WP_Ability $ability, $arguments ) {
		return self::check_normalized( $ability, AbilityArgumentNormalizer::normalize( $ability, $arguments ) );
	}

	/**
	 * Prepare already normalized adapter input through the WordPress Abilities API.
	 *
	 * @internal
	 * @param \WP_Ability $ability Ability to check.
	 * @param mixed       $input   Input after adapter normalization.
	 * @return bool|\WP_Error
	 */
	public static function check_normalized( \WP_Ability $ability, $input ) {
		// @phpstan-ignore function.alreadyNarrowedType (@todo remove when minimum version is WP7.2)
		if ( method_exists( $ability, 'prepare_input' ) ) {
			$input = $ability->prepare_input( $input );
			return is_wp_error( $input ) ? $input : $ability->check_permissions( $input );
		}

		$input = $ability->normalize_input( $input );
		if ( is_wp_error( $input ) ) {
			return $input;
		}

		$validity = $ability->validate_input( $input );
		if ( is_wp_error( $validity ) ) {
			return $validity;
		}

		return $ability->check_permissions( $input );
	}
}
