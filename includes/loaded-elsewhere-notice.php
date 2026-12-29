<?php
/**
 * The notice shown when another copy of MCP Adapter is the one running.
 *
 * This file declares no class or function: it may run while an older copy's
 * classes and functions are already loaded, where any declaration with the same
 * name would be a fatal error. It returns a closure instead.
 *
 * @package WP\MCP
 */

declare( strict_types=1 );

namespace WP\MCP;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Registers the notice for the copy whose file is given.
 *
 * @param string $running_file  A file of the copy that is running: its McpAdapter class, or its loader when the
 *                              class is not loaded yet.
 * @param bool   $known_foreign True when the caller has already found that McpAdapter is another copy's class.
 *                              Otherwise the copy is resolved from McpAdapter itself when the notice runs, because
 *                              Jetpack Autoloader can still select this installation's class after its entry
 *                              point stood down.
 */
return static function ( string $running_file, bool $known_foreign = false ): void {
	$installed_root = trailingslashit( wp_normalize_path( (string) realpath( dirname( __DIR__ ) ) ) );
	add_action(
		'init',
		static function () use ( $running_file, $known_foreign, $installed_root ) {
			if ( ! $known_foreign && class_exists( Core\McpAdapter::class ) ) {
				$class_file = ( new \ReflectionClass( Core\McpAdapter::class ) )->getFileName();
				if ( false !== $class_file ) {
					// This installation's adapter is the one running: there is no conflict to report.
					if ( str_starts_with( wp_normalize_path( (string) realpath( $class_file ) ), $installed_root ) ) {
						return;
					}
					$running_file = $class_file;
				}
			}

			$running_version = '';
			if ( class_exists( Core\McpAdapter::class, false ) && defined( Core\McpAdapter::class . '::VERSION' ) ) {
				$running_version = (string) Core\McpAdapter::VERSION;
			} elseif ( defined( 'WP_MCP_VERSION' ) ) {
				$running_version = (string) WP_MCP_VERSION;
			}

			// The plugin, must-use plugin or theme that carries a file, and whether it is an installed MCP Adapter.
			$carrier_of = static function ( string $path ): array {
				$path = wp_normalize_path( (string) realpath( $path ) );
				foreach (
					array(
						'plugin'    => defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '',
						'mu-plugin' => defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : '',
						'theme'     => get_theme_root(),
					) as $kind => $root
				) {
					$root = wp_normalize_path( (string) realpath( (string) $root ) );
					if ( '' === $root || ! str_starts_with( $path, trailingslashit( $root ) ) ) {
						continue;
					}
					$parts = explode( '/', substr( $path, strlen( trailingslashit( $root ) ) ) );
					$slug  = $parts[0];
					$name  = $slug;
					if ( 'plugin' === $kind ) {
						// Reads the headers of one plugin folder, and only when another copy is running.
						if ( ! function_exists( 'get_plugins' ) ) {
							require_once ABSPATH . 'wp-admin/includes/plugin.php';
						}
						$plugins = get_plugins( '/' . $slug );
						// A folder can hold several plugins: the active one is the one that loaded the copy.
						$active = array_filter(
							array_keys( $plugins ),
							static function ( string $plugin_file ) use ( $slug ): bool {
								return is_plugin_active( $slug . '/' . $plugin_file );
							}
						);
						$chosen = $active ? reset( $active ) : array_key_first( $plugins );
						if ( null !== $chosen && $plugins[ $chosen ]['Name'] ) {
							$name = $plugins[ $chosen ]['Name'];
						}
					} elseif ( 'theme' === $kind && wp_get_theme( $slug )->get( 'Name' ) ) {
						$name = wp_get_theme( $slug )->get( 'Name' );
					}
					return array(
						'name'      => $name,
						// The plugin itself has these files directly in its folder; a bundled copy sits deeper.
						'installed' => 'theme' !== $kind && in_array(
							implode( '/', array_slice( $parts, 1 ) ),
							array( 'includes/Core/McpAdapter.php', 'includes/Autoloader.php', 'includes/loaded-elsewhere-notice.php' ),
							true
						),
					);
				}
				return array(
					'name'      => '',
					'installed' => false,
				);
			};

			$running  = $carrier_of( $running_file );
			$this_one = $carrier_of( __FILE__ );

			// This copy is a bundled one and the installed plugin is running: that is how it should be.
			if ( $running['installed'] && ! $this_one['installed'] ) {
				return;
			}

			$this_version = '';
			if ( is_readable( $installed_root . 'mcp-adapter.php' ) ) {
				$this_version = (string) get_file_data( $installed_root . 'mcp-adapter.php', array( 'Version' => 'Version' ) )['Version'];
			}

			$message = __( 'Another version of MCP Adapter is already loaded and may cause conflicts.', 'mcp-adapter' );
			if ( '' === $running['name'] ) {
				$message .= ' ' . __( 'This is usually caused by an outdated plugin bundling its own copy MCP Adapter as a dependency. Update that plugin to the latest version to ensure compatibility.', 'mcp-adapter' );
			} else {
				$message .= ' ' . sprintf(
					/* translators: 1: plugin, must-use plugin or theme name, 2: the version it carries. */
					__( '%1$s loaded its own copy (%2$s), and only one copy can be loaded at a time.', 'mcp-adapter' ),
					$running['name'],
					'' !== $running_version ? $running_version : __( 'an unknown version', 'mcp-adapter' )
				);
				if ( '' !== $running_version && '' !== $this_version && version_compare( $running_version, $this_version, '>' ) ) {
					// The other copy is newer, so the one to update is the carrier of this copy.
					$message .= ' ' . sprintf(
						/* translators: 1: name of the plugin to update, 2: the version it has. */
						__( 'It is newer than the copy in %1$s (%2$s), so update %1$s.', 'mcp-adapter' ),
						'' !== $this_one['name'] ? $this_one['name'] : 'MCP Adapter',
						$this_version
					);
				} else {
					$message .= ' ' . sprintf(
						/* translators: %s: plugin, must-use plugin or theme name. */
						__( 'Update %s, or ask its developer to require the MCP Adapter plugin instead of bundling it.', 'mcp-adapter' ),
						$running['name']
					);
				}
			}

			// For developers, in debug logs.
			_doing_it_wrong(
				Core\McpAdapter::class,
				esc_html( $message ),
				'0.7.0'
			);

			// For people who can act on it, on the screen where they can: the Plugins screen.
			$show = static function () use ( $message ) {
				$screen  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
				$can_act = is_network_admin() ? current_user_can( 'manage_network_plugins' ) : current_user_can( 'activate_plugins' );
				if ( ! $can_act || ! $screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) ) {
					return;
				}
				wp_admin_notice(
					esc_html( $message ),
					array(
						'type'        => 'warning',
						'dismissible' => true,
					)
				);
			};
			add_action( 'admin_notices', $show );
			add_action( 'network_admin_notices', $show );
		}
	);
};
