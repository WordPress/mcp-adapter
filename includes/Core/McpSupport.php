<?php
/**
 * Resolves whether MCP, and abilities over MCP, are turned on for the site.
 *
 * @package McpAdapter
 */

declare( strict_types=1 );

namespace WP\MCP\Core;

/**
 * Class McpSupport
 *
 * Single source of truth for the two site-owner switches. Both checks live in a class of
 * their own, not as new methods on existing classes: when a site loads classes from two
 * copies of the adapter, an older copy of an existing class would not have the method.
 *
 * Both switches are read while servers are created, on `rest_api_init` (or on `init` under
 * WP-CLI). Add their filters before that. A filter added later does not remove a server
 * that already exists.
 *
 * @since n.e.x.t
 */
final class McpSupport {

	/**
	 * Determines whether MCP is turned on for this site.
	 *
	 * Site owners can turn MCP off in `wp-config.php`:
	 *
	 *     define( 'WP_MCP_SUPPORT', false );
	 *
	 * A false constant always wins, so a plugin cannot turn MCP back on. Without it, the
	 * `mcp_adapter_enabled` filter decides.
	 *
	 * When MCP is off, the `mcp_adapter_init` action does not fire and
	 * `McpAdapter::create_server()` refuses, so no MCP route exists and the WP-CLI
	 * transport has nothing to serve. This also applies when another plugin bundles the
	 * adapter as a package, as long as the copy that loads has this switch.
	 *
	 * @since n.e.x.t
	 *
	 * @return bool Whether MCP is turned on.
	 */
	public static function is_enabled(): bool {
		// Return early if the site owner turned MCP off, so that plugins cannot turn it back on.
		if ( defined( 'WP_MCP_SUPPORT' ) && ! constant( 'WP_MCP_SUPPORT' ) ) {
			return false;
		}

		/**
		 * Filters whether MCP is turned on for this site.
		 *
		 * Return false to stop every server the adapter creates, over HTTP and WP-CLI.
		 * The filter does not run when the `WP_MCP_SUPPORT` constant is set to false.
		 *
		 * @since n.e.x.t
		 *
		 * @param bool $is_enabled Whether MCP is turned on. Default true.
		 */
		return (bool) apply_filters( 'mcp_adapter_enabled', true );
	}

	/**
	 * Determines whether abilities can be reached through MCP on this site.
	 *
	 * Where WordPress provides `wp_supports_abilities()`, site owners can turn off the
	 * Abilities API, or a single channel to it. `mcp` is the channel name the MCP Adapter
	 * checks. WordPress versions without the function have no such switch, so abilities are
	 * always reachable there.
	 *
	 * When this returns false, the default server is not created, and other servers leave
	 * out the tools, resources, and prompts that are created from abilities. A callable
	 * component that runs an ability in its own code is not detected: check this method
	 * before registering one.
	 *
	 * @since n.e.x.t
	 *
	 * @return bool Whether MCP servers can expose abilities.
	 */
	public static function supports_abilities(): bool {
		return ! function_exists( 'wp_supports_abilities' ) || wp_supports_abilities( 'mcp' );
	}
}
