<?php
/**
 * Boots WordPress in a fresh process for the `wordpress/abilities` consumption tests.
 *
 * @package WP\MCP\Tests
 *
 * phpcs:disable WordPressVIPMinimum.Files.IncludingFile.UsingVariable -- Includes only repository sources and process-owned fixture files.
 * phpcs:disable WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Writes disposable fixture files under the system temporary directory.
 * phpcs:disable WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink -- Removes disposable fixture files created by this process.
 */

declare( strict_types=1 );

use WP\MCP\Core\McpAdapter;
use WP\MCP\Tests\Fixtures\DummyErrorHandler;
use WP\McpSchema\Schemas;

$wp_abilities_test_configuration = json_decode( $argv[2], true );
$wp_abilities_test_preloaded     = ! empty( $wp_abilities_test_configuration['preloaded_bundler'] );
$wp_abilities_test_notices       = array();
$wp_abilities_test_adapter_warns = array();

require_once $argv[1] . '/includes/functions.php';

/*
 * Opt-out filters can be installed after the plugin loads (for example on
 * `plugins_loaded` or `after_setup_theme`) because `WordpressAbilitiesRegistrar`
 * defers its registration gate until `init` priority `PHP_INT_MIN`.
 */
if ( is_string( $wp_abilities_test_configuration['opt_out_hook'] ?? null ) ) {
	tests_add_filter(
		$wp_abilities_test_configuration['opt_out_hook'],
		static function (): void {
			add_filter( 'mcp_adapter_register_wordpress_abilities', '__return_false' );
		}
	);
}

tests_add_filter(
	'doing_it_wrong_run',
	static function ( $function_name, $message ) use ( &$wp_abilities_test_notices, &$wp_abilities_test_adapter_warns ): void {
		if ( in_array( $function_name, array( 'wp_register_ability', 'wp_register_ability_category' ), true ) ) {
			$wp_abilities_test_notices[] = $function_name;
			return;
		}

		if ( McpAdapter::class === $function_name ) {
			$wp_abilities_test_adapter_warns[] = $message;
		}
	},
	10,
	2
);

if ( $wp_abilities_test_preloaded ) {
	$wp_abilities_test_composer = require dirname( __DIR__, 3 ) . '/vendor/autoload.php';
	$wp_abilities_test_stub     = sys_get_temp_dir() . '/mcp-adapter-preloaded-' . uniqid() . '.php';
	$wp_abilities_test_snapshot = array();
	file_put_contents(
		$wp_abilities_test_stub,
		'<?php namespace WP\\MCP\\Core; final class McpAdapter { public const VERSION = "0.6.1"; }'
	);
	register_shutdown_function(
		static function () use ( $wp_abilities_test_stub ): void {
			if ( file_exists( $wp_abilities_test_stub ) ) {
				unlink( $wp_abilities_test_stub );
			}
		}
	);

	// Keep Jetpack Autoloader deterministic and avoid triggering PHPUnit error conversion on the expected notice.
	tests_add_filter( 'pre_transient_jetpack_autoloader_plugin_paths', '__return_empty_array' );
	tests_add_filter( 'pre_option_active_plugins', '__return_empty_array' );
	tests_add_filter( 'doing_it_wrong_trigger_error', '__return_false' );

	// Unregister Composer's fallback autoloader before loading the plugin so
	// `Autoloader::autoload()` must load `vendor/autoload_packages.php` on its own
	// to make `WordpressAbilitiesRegistrar` and `WordPress\Abilities\*` available.
	tests_add_filter(
		'muplugins_loaded',
		static function () use ( $wp_abilities_test_composer ): void {
			$wp_abilities_test_composer->unregister();
		},
		1
	);

	// Preload an older bundled `McpAdapter` before activating the canonical plugin.
	tests_add_filter(
		'muplugins_loaded',
		static function () use ( $wp_abilities_test_stub ): void {
			require_once $wp_abilities_test_stub;
			require dirname( __DIR__, 3 ) . '/mcp-adapter.php';
		},
		10
	);

	// Capture registered abilities and categories while Composer's fallback is still unregistered.
	tests_add_filter(
		'init',
		static function () use ( &$wp_abilities_test_snapshot ): void {
			$wp_abilities_test_snapshot = array(
				'abilities'  => array_map(
					static function ( $ability ) {
						return $ability->get_meta()['source'] ?? null;
					},
					WP_Abilities_Registry::get_instance()->get_all_registered()
				),
				'categories' => array_keys( WP_Ability_Categories_Registry::get_instance()->get_all_registered() ),
			);
		},
		PHP_INT_MAX
	);

	// Re-register Composer's autoloader before `includes/bootstrap.php` loads PHPUnit test case classes.
	tests_add_filter(
		'wp_loaded',
		static function () use ( $wp_abilities_test_composer ): void {
			$wp_abilities_test_composer->register();
		}
	);

	ob_start();
	require $argv[1] . '/includes/bootstrap.php';

	$wp_abilities_test_result = array(
		'adapter_version'  => McpAdapter::VERSION,
		'directory'        => defined( 'WP_MCP_DIR' ) ? WP_MCP_DIR : null,
		'plugin_loaded'    => class_exists( 'WP\\MCP\\Plugin', false ),
		'adapter_notices'  => $wp_abilities_test_adapter_warns,
		'abilities'        => $wp_abilities_test_snapshot['abilities'] ?? array(),
		'categories'       => $wp_abilities_test_snapshot['categories'] ?? array(),
		'notices'          => $wp_abilities_test_notices,
		'bootstrap_output' => ob_get_clean(),
	);

	echo wp_json_encode( $wp_abilities_test_result );
	exit( 0 );
}

// The test bootstrap loads the Composer autoloader. The plugin's Jetpack Autoloader
// would map WP_CLI to a partial test stub.
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Test fixture constant.
define( 'WP_MCP_AUTOLOAD', false );

tests_add_filter(
	'mcp_adapter_default_server_config',
	static function ( $config ) {
		$config['error_handler'] = DummyErrorHandler::class;
		return $config;
	}
);

ob_start();
require dirname( __DIR__ ) . '/bootstrap.php';

rest_get_server();

$adapter    = McpAdapter::instance();
$server     = $adapter->get_server( 'mcp-adapter-default-server' );
$tool_names = null !== $server
	? array_keys( $server->get_tools( $server->get_schemas()->forVersion( Schemas::V2025_11_25 ) ) )
	: array();

$wp_abilities_test_result = array(
	'abilities'        => array_map(
		static function ( $ability ) {
			return $ability->get_meta()['source'] ?? null;
		},
		WP_Abilities_Registry::get_instance()->get_all_registered()
	),
	'categories'       => array_keys( WP_Ability_Categories_Registry::get_instance()->get_all_registered() ),
	'server_created'   => null !== $server,
	'default_tools'    => $tool_names,
	'notices'          => $wp_abilities_test_notices,
	'errors'           => DummyErrorHandler::$logs,
	'bootstrap_output' => ob_get_clean(),
);

echo wp_json_encode( $wp_abilities_test_result );
