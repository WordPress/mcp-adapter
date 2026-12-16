<?php
/**
 * Registers canonical abilities from the `wordpress/abilities` package.
 *
 * @package WP\MCP\Abilities
 */

declare( strict_types=1 );

namespace WP\MCP\Abilities;

use WordPress\Abilities\Registrar;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Schedules and gates one-shot registration of the `wordpress/abilities` package.
 *
 * Lives outside `McpAdapter` so the canonical plugin can still register packaged
 * abilities even when another plugin's bundled copy of `McpAdapter` won class
 * loading.
 */
final class WordpressAbilitiesRegistrar {

	/**
	 * Whether the package's ability registration has been consulted once.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Schedules canonical ability registration at `init` priority `PHP_INT_MIN`
	 * so later plugins, `plugins_loaded` callbacks, and themes
	 * (`after_setup_theme`) can filter `mcp_adapter_register_wordpress_abilities`
	 * while still running before any `init` priority 0 code initializes the
	 * Abilities API registries.
	 *
	 * If `init` has already fired, registration runs immediately.
	 *
	 * @return void
	 */
	public static function schedule(): void {
		if ( self::$registered ) {
			return;
		}

		if ( did_action( 'init' ) ) {
			self::register();
			return;
		}

		if ( false !== has_action( 'init', array( self::class, 'register' ) ) ) {
			return;
		}

		add_action( 'init', array( self::class, 'register' ), PHP_INT_MIN );
	}

	/**
	 * Registers canonical abilities from the `wordpress/abilities` package
	 * once per process, consulting the opt-out filter first.
	 *
	 * @internal For use by adapter initialization only.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}

		self::$registered = true;

		/**
		 * Filters whether to register canonical abilities for core WP entities
		 * (posts, users, content, media, etc.)
		 *
		 * Return false to prevent these abilities from being registered.
		 *
		 * @since n.e.x.t
		 *
		 * @param bool $register_abilities Whether to register WP abilities. Default true.
		 */
		if ( ! (bool) apply_filters( 'mcp_adapter_register_wordpress_abilities', true ) ) {
			return;
		}

		Registrar::register_all();
	}
}
