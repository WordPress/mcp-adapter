<?php
/**
 * Boots WordPress in a fresh process for default ability registration lifecycle tests.
 *
 * @package WP\MCP\Tests
 */

declare( strict_types=1 );

use WP\MCP\Core\McpAdapter;
use WP\MCP\Domain\Tools\McpTool;
use WP\MCP\Tests\Fixtures\DummyErrorHandler;
use WP\MCP\Transport\HttpTransport;

$wp_mcp_test_configuration = json_decode( $argv[2], true );
$wp_mcp_test_notices       = array();
$wp_mcp_test_early_names   = array();

if ( 'cli' === $wp_mcp_test_configuration['context'] ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Select the real adapter CLI initialization path.
	define( 'WP_CLI', true );
}

if ( false === ( $wp_mcp_test_configuration['mcp_support_constant'] ?? true ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Plugin constant a site owner sets in wp-config.php.
	define( 'WP_MCP_SUPPORT', false );
}

// The test bootstrap loads the Composer autoloader. The plugin's Jetpack Autoloader would map WP_CLI to a partial test stub.
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Plugin constant.
define( 'WP_MCP_AUTOLOAD', false );

// phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable -- Test library path supplied by the parent PHPUnit process.
require_once $argv[1] . '/includes/functions.php';

// A theme can install this filter after the adapter plugin has loaded.
tests_add_filter(
	'after_setup_theme',
	static function () use ( $wp_mcp_test_configuration ) {
		if ( isset( $wp_mcp_test_configuration['mcp_enabled_filter'] ) ) {
			add_filter( 'mcp_adapter_enabled', $wp_mcp_test_configuration['mcp_enabled_filter'] ? '__return_true' : '__return_false' );
		}

		if ( false === ( $wp_mcp_test_configuration['abilities_channel'] ?? true ) ) {
			add_filter(
				'wp_supports_abilities_channel',
				static function ( $is_enabled, $channel ) {
					return 'mcp' === $channel ? false : $is_enabled;
				},
				10,
				2
			);
		}

		if ( $wp_mcp_test_configuration['enabled'] ) {
			return;
		}

		add_filter( 'mcp_adapter_create_default_server', '__return_false' );
	}
);

// Another plugin creates its own server with one callable tool and one ability tool.
if ( $wp_mcp_test_configuration['custom_server'] ?? false ) {
	tests_add_filter(
		'wp_abilities_api_categories_init',
		static function () {
			wp_register_ability_category(
				'test',
				array(
					'label'       => 'Test',
					'description' => 'Test abilities',
				)
			);
		}
	);
	tests_add_filter(
		'wp_abilities_api_init',
		static function () {
			wp_register_ability(
				'test/always-allowed',
				array(
					'label'               => 'Always Allowed',
					'description'         => 'Returns a simple payload',
					'category'            => 'test',
					'execute_callback'    => static function () {
						return array( 'ok' => true );
					},
					'permission_callback' => '__return_true',
				)
			);
		}
	);
	tests_add_filter(
		'mcp_adapter_init',
		static function ( McpAdapter $adapter ) {
			$adapter->create_server(
				'custom',
				'custom/v1',
				'mcp',
				'Custom',
				'Custom server',
				'1.0.0',
				array( HttpTransport::class ),
				DummyErrorHandler::class,
				null,
				array(
					McpTool::fromArray(
						array(
							'name'    => 'callable-tool',
							'handler' => static function () {
								return array();
							},
						)
					),
					'test/always-allowed',
				)
			);
		}
	);
}

// Another plugin initializes the Abilities API registry before the adapter initializes.
tests_add_filter(
	'init',
	static function () use ( $wp_mcp_test_configuration, &$wp_mcp_test_early_names ) {
		if ( ! $wp_mcp_test_configuration['early_registry'] ) {
			return;
		}

		$wp_mcp_test_early_names = array_keys( WP_Abilities_Registry::get_instance()->get_all_registered() );
	},
	0
);

tests_add_filter(
	'mcp_adapter_default_server_config',
	static function ( $config ) {
		$config['error_handler'] = DummyErrorHandler::class;
		return $config;
	}
);

tests_add_filter(
	'doing_it_wrong_run',
	static function ( $function_name, $message ) use ( &$wp_mcp_test_notices ) {
		if ( ! in_array( $function_name, array( 'wp_register_ability', 'wp_register_ability_category' ), true ) ) {
			return;
		}

		$wp_mcp_test_notices[] = $message;
	},
	10,
	2
);

ob_start();
require dirname( __DIR__ ) . '/bootstrap.php';

if ( 'rest' === $wp_mcp_test_configuration['context'] ) {
	rest_get_server();
}

$wp_mcp_test_init_fired = did_action( 'mcp_adapter_init' ) > 0;

// Other code, such as another copy of the adapter, can fire the action that creates servers.
if ( $wp_mcp_test_configuration['refire_init'] ?? false ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The adapter's own action.
	do_action( 'mcp_adapter_init', McpAdapter::instance() );
}

$wp_mcp_test_custom_server = McpAdapter::instance()->get_server( 'custom' );
$wp_mcp_test_custom_tools  = array();
foreach ( array( 'callable-tool', 'test-always-allowed' ) as $wp_mcp_test_tool_name ) {
	if ( null === $wp_mcp_test_custom_server || null === $wp_mcp_test_custom_server->get_mcp_tool( $wp_mcp_test_tool_name ) ) {
		continue;
	}

	$wp_mcp_test_custom_tools[] = $wp_mcp_test_tool_name;
}

$wp_mcp_test_routes = 'rest' === $wp_mcp_test_configuration['context'] ? array_keys( rest_get_server()->get_routes() ) : array();
$wp_mcp_test_routes = array_values( preg_grep( '#^/(mcp|custom)(/|$)#', $wp_mcp_test_routes ) ?: array() );
sort( $wp_mcp_test_routes );

$wp_mcp_test_result = array(
	'abilities'        => array_keys( WP_Abilities_Registry::get_instance()->get_all_registered() ),
	'categories'       => array_keys( WP_Ability_Categories_Registry::get_instance()->get_all_registered() ),
	'early_abilities'  => $wp_mcp_test_early_names,
	'server_created'   => null !== McpAdapter::instance()->get_server( 'mcp-adapter-default-server' ),
	'servers'          => array_keys( McpAdapter::instance()->get_servers() ),
	'custom_tools'     => $wp_mcp_test_custom_tools,
	'mcp_routes'       => $wp_mcp_test_routes,
	'init_fired'       => $wp_mcp_test_init_fired,
	'notices'          => $wp_mcp_test_notices,
	'errors'           => DummyErrorHandler::$logs,
	'bootstrap_output' => ob_get_clean(),
);

echo wp_json_encode( $wp_mcp_test_result );
