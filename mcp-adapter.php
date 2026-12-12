<?php
/**
 * WordPress MCP Adapter
 *
 * @package     mcp-adapter
 * @author      WordPress.org Contributors
 * @copyright   2025 Plugin Contributors
 * @license     GPL-2.0-or-later
 *
 * @wordpress-plugin
 * Plugin Name:       MCP Adapter
 * Plugin URI:        https://github.com/WordPress/mcp-adapter
 * Description:       Adapter for Abilities API, letting the abilities to be used as MCP tools, resources or prompts.
 * Version:           0.7.3
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Author:            WordPress.org Contributors
 * Author URI:        https://github.com/WordPress/mcp-adapter/graphs/contributors
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain:       mcp-adapter
 */

declare (strict_types = 1);

namespace WP\MCP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit();

require_once __DIR__ . '/includes/Autoloader.php';

// If autoloader failed, we cannot proceed.
if ( ! Autoloader::autoload() ) {
	return;
}

// Register canonical WordPress abilities even when another plugin's
// bundled copy of McpAdapter won class loading.
if ( class_exists( Abilities\WordpressAbilitiesRegistrar::class ) ) {
	Abilities\WordpressAbilitiesRegistrar::schedule();
}

// Load the plugin unless another plugin already preloaded McpAdapter.
if ( ! Autoloader::is_preloaded_elsewhere() && class_exists( Plugin::class ) ) {
	Plugin::instance();
}
