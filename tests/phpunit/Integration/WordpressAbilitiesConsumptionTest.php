<?php
/**
 * Tests the adapter consuming the `wordpress/abilities` package.
 *
 * @package WP\MCP\Tests
 */

declare( strict_types=1 );

namespace WP\MCP\Tests\Integration;

use WP\MCP\Abilities\WordpressAbilitiesRegistrar;
use WP\MCP\Autoloader;
use WP\MCP\Core\McpAdapter;
use WP\MCP\Servers\DefaultServerFactory;
use WP\MCP\Tests\TestCase;
use WP\McpSchema\Schemas;
use WordPress\Abilities\Manifest;

/**
 * Exercises the adapter's consumption wiring: the registration gate, the
 * once-per-process registration, and the default server's layered-discovery
 * meta-tool surface.
 *
 * Assertions derive from the installed package's own manifest instead of
 * hard-coded name lists, so the suite holds on hosts where core provides a
 * manifest name itself (the Registrar self-skips), no matter which WordPress
 * version runs. The package's own registration, provenance, category, and
 * exposure behavior are tested in the WordPress/abilities package suite;
 * what is adapter-owned here is the gate, the meta-tool surface, and the
 * boot timing.
 */
final class WordpressAbilitiesConsumptionTest extends TestCase {

	/**
	 * The three meta-tools, the only direct tools the default server must list.
	 *
	 * @var list<string>
	 */
	private const META_TOOLS = array(
		'mcp-adapter/discover-abilities',
		'mcp-adapter/get-ability-info',
		'mcp-adapter/execute-ability',
	);

	/**
	 * The three meta-tools as they appear on the MCP wire (slugs replace `/` with `-`).
	 *
	 * @var list<string>
	 */
	private const WIRE_META_TOOLS = array(
		'mcp-adapter-discover-abilities',
		'mcp-adapter-get-ability-info',
		'mcp-adapter-execute-ability',
	);

	/**
	 * The provenance stamp every package-registered ability carries in its meta.
	 *
	 * @var string
	 */
	private const PACKAGE_SOURCE = 'wordpress/abilities';

	public function setUp(): void {
		parent::setUp();

		// Reset the adapter's server registry so the default-server test starts clean,
		// mirroring the other factory/server tests.
		$this->reset_adapter_caches();
	}

	public function tearDown(): void {
		// Remove the default server created by the tools-list test.
		$this->reset_adapter_caches();

		remove_all_filters( 'mcp_adapter_default_server_config' );
		remove_all_filters( 'mcp_adapter_create_default_server' );
		remove_all_filters( 'mcp_adapter_register_wordpress_abilities' );
		remove_all_actions( 'mcp_adapter_init' );

		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Tests the default server's tools list holds exactly the three meta-tools.
	 *
	 * Package abilities surface through layered discovery instead: regressing P3
	 * (a `DefaultServerFactory` change flooding `tools/list` with the package's
	 * tools) shows up here.
	 */
	public function test_default_server_lists_exactly_the_three_meta_tools(): void {
		$server = $this->create_default_server();

		$tool_names = array_map(
			static function ( $tool ) {
				return $tool->getName();
			},
			$server->get_tools( $server->get_schemas()->forVersion( Schemas::V2025_11_25 ) )
		);

		// The exact-list pin covers P3: a package ability leaking into
		// `tools/list` (any direct auto-discovery) would break this assert.
		$this->assertSame( self::WIRE_META_TOOLS, array_values( $tool_names ) );
	}

	/**
	 * Tests `discover-abilities` lists every exposed package ability with its
	 * identity.
	 */
	public function test_discover_abilities_lists_package_abilities(): void {
		$this->acting_as_admin();

		// The meta-ability defines no input schema: call it without input so the
		// framework skips input validation and runs the permission check directly.
		$result = wp_get_ability( 'mcp-adapter/discover-abilities' )->execute();

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'abilities', $result );

		$listed = array_column( $result['abilities'], 'name' );
		foreach ( $this->exposed_package_names() as $name ) {
			$this->assertContains( $name, $listed, "$name is missing from discovery." );
		}

		foreach ( $result['abilities'] as $entry ) {
			$this->assertNotEmpty( $entry['label'], "{$entry['name']} has no label." );
			$this->assertNotEmpty( $entry['description'], "{$entry['name']} has no description." );
		}
	}

	/**
	 * Tests the package registration gate schedules on `init` priority `PHP_INT_MIN`
	 * before `init` fires and consults its opt-out filter once per process.
	 *
	 * Resetting the once-per-process flag and driving `WordpressAbilitiesRegistrar`
	 * in-process covers both the deferred hook path and the post-`init`
	 * immediate fallback (for both default and opt-out filter branches) where
	 * coverage tracing sees them.
	 */
	public function test_registration_gate_consults_its_filter(): void {
		global $wp_actions;

		$this->assertFalse( Autoloader::is_preloaded_elsewhere() );

		$flag = new \ReflectionProperty( WordpressAbilitiesRegistrar::class, 'registered' );
		if ( PHP_VERSION_ID < 80100 ) {
			$flag->setAccessible( true );
		}

		$seen     = null;
		$listener = static function ( $value ) use ( &$seen ) {
			$seen = (bool) $value;
			return $value;
		};

		$original_init_count = $wp_actions['init'] ?? null;

		try {
			// Pre-`init` path: `schedule()` defers registration to `init` priority `PHP_INT_MIN`
			// without consulting the filter yet.
			$flag->setValue( null, false );
			remove_action( 'init', array( WordpressAbilitiesRegistrar::class, 'register' ), PHP_INT_MIN );
			unset( $wp_actions['init'] );

			add_filter( 'mcp_adapter_register_wordpress_abilities', $listener );
			McpAdapter::instance();

			$this->assertNull( $seen, 'The filter must not run before `init` fires.' );
			$this->assertSame(
				PHP_INT_MIN,
				has_action( 'init', array( WordpressAbilitiesRegistrar::class, 'register' ) ),
				'Registration must be scheduled on `init` at priority `PHP_INT_MIN`.'
			);

			// Calling `schedule()` again before `init` keeps the single hook without
			// consulting the filter prematurely.
			WordpressAbilitiesRegistrar::schedule();
			$this->assertNull( $seen, 'Repeated schedule() calls before `init` must not consult the filter.' );

			// Restore `init` state and clean up the test hook.
			remove_action( 'init', array( WordpressAbilitiesRegistrar::class, 'register' ), PHP_INT_MIN );
			if ( null !== $original_init_count ) {
				$wp_actions['init'] = $original_init_count;
			}

			// Default branch (post-`init` fallback): the filter default passes `true`
			// through, and the registration re-run stays idempotent.
			McpAdapter::instance();

			$this->assertTrue( $seen, 'The gate must consult the filter with its `true` default.' );
			foreach ( $this->exposed_package_names() as $name ) {
				$this->assertTrue( wp_has_ability( $name ), "$name must stay registered." );
			}

			// One-shot guard: a second invocation must not re-consult the filter.
			$seen = null;
			WordpressAbilitiesRegistrar::register();
			$this->assertNull( $seen, 'The gate must not re-consult the filter once run.' );
			remove_filter( 'mcp_adapter_register_wordpress_abilities', $listener );

			// Opt-out branch: the gate must observe the filter declining.
			$flag->setValue( null, false );
			add_filter( 'mcp_adapter_register_wordpress_abilities', '__return_false', 5 );
			add_filter( 'mcp_adapter_register_wordpress_abilities', $listener );

			$seen = null;
			WordpressAbilitiesRegistrar::register();

			$this->assertFalse( $seen, 'The gate must observe the filter declining registration.' );
		} finally {
			remove_action( 'init', array( WordpressAbilitiesRegistrar::class, 'register' ), PHP_INT_MIN );
			if ( null !== $original_init_count ) {
				$wp_actions['init'] = $original_init_count;
			}
			$flag->setValue( null, true );
		}
	}

	/**
	 * Tests that packaged abilities still register (and remain filterable) when
	 * another plugin has already preloaded an older bundled `McpAdapter` class.
	 *
	 * @dataProvider provide_preloaded_bundler_scenarios
	 *
	 * @param string|null $opt_out_hook Hook at which to install the opt-out filter, or null for default opt-in.
	 */
	public function test_preloaded_bundled_adapter_still_registers_package_abilities( ?string $opt_out_hook ): void {
		$opt_in = null === $opt_out_hook;
		$result = $this->fresh_boot( $opt_out_hook, true );

		$this->assertSame( '0.6.1', $result['adapter_version'], $result['bootstrap_output'] );
		$this->assertNull( $result['directory'], $result['bootstrap_output'] );
		$this->assertFalse( $result['plugin_loaded'], $result['bootstrap_output'] );
		$this->assertCount( 1, $result['adapter_notices'], $result['bootstrap_output'] );
		$this->assertStringContainsString( 'Another version of MCP Adapter is already loaded', $result['adapter_notices'][0] );
		$this->assertSame( array(), $result['notices'], $result['bootstrap_output'] );

		$abilities = $result['abilities'];
		$this->assertIsArray( $abilities );

		if ( $opt_in ) {
			foreach ( Manifest::names() as $name ) {
				$this->assertArrayHasKey( $name, $abilities, "$name is missing when a bundled McpAdapter was preloaded." );
			}

			$expected_package = $this->package_registered_names();
			$actual_package   = array();
			foreach ( $expected_package as $name ) {
				if ( self::PACKAGE_SOURCE === ( $abilities[ $name ] ?? null ) ) {
					$actual_package[] = $name;
				}
			}
			$this->assertSame( $expected_package, $actual_package );

			foreach ( array( 'content', 'media', 'site', 'user' ) as $category ) {
				$this->assertContains( $category, $result['categories'] );
			}

			return;
		}

		$this->assertSame(
			array(),
			array_intersect( Manifest::names(), array_keys( $abilities ) ),
			'No manifest ability may register after a preloaded-bundler opt-out boot.'
		);
		$this->assertNotContains( 'media', $result['categories'] );
	}

	/**
	 * Provides preloaded-bundler opt-in and late opt-out scenarios.
	 *
	 * @return array<string, array{string|null}>
	 */
	public static function provide_preloaded_bundler_scenarios(): array {
		return array(
			'preloaded bundler opt-in'                 => array( null ),
			'preloaded bundler plugins_loaded opt-out' => array( 'plugins_loaded' ),
		);
	}

	/**
	 * Tests a real plugin-load boot registers the package and pins the server tools.
	 *
	 * @dataProvider provide_fresh_boot_scenarios
	 *
	 * @param string|null $opt_out_hook Hook at which to install the opt-out filter, or null for default opt-in.
	 */
	public function test_fresh_boot( ?string $opt_out_hook ): void {
		$opt_in = null === $opt_out_hook;
		$result = $this->fresh_boot( $opt_out_hook );

		$this->assertSame( array(), $result['notices'], $result['bootstrap_output'] );
		$this->assertSame( array(), $result['errors'], $result['bootstrap_output'] );
		$this->assertSame( self::WIRE_META_TOOLS, $result['default_tools'] );
		$this->assertTrue( $result['server_created'], $result['bootstrap_output'] );

		$abilities = $result['abilities']; // Ability name => provenance source or null.
		$this->assertIsArray( $abilities );

		// The adapter's own trio always registers.
		foreach ( self::META_TOOLS as $name ) {
			$this->assertArrayHasKey( $name, $abilities );
		}

		if ( $opt_in ) {
			// Every manifest ability registers: from the package, or from the
			// host core providing it (Registrar Gate 2 self-skip). The
			// package-registered subset must match this process's own subset:
			// the fresh boot runs on the same host.
			foreach ( Manifest::names() as $name ) {
				$this->assertArrayHasKey( $name, $abilities, "$name is missing after a default boot." );
			}

			$expected_package = $this->package_registered_names();
			$actual_package   = array();
			foreach ( $expected_package as $name ) {
				if ( self::PACKAGE_SOURCE === ( $abilities[ $name ] ?? null ) ) {
					$actual_package[] = $name;
				}
			}
			$this->assertSame( $expected_package, $actual_package );

			foreach ( array( 'content', 'media', 'site', 'user', 'mcp-adapter' ) as $category ) {
				$this->assertContains( $category, $result['categories'] );
			}

			return;
		}

		// Opt-out: no package registrations of any kind, on any host.
		$this->assertSame(
			array(),
			array_intersect( Manifest::names(), array_keys( $abilities ) ),
			'No manifest ability may register after an opt-out boot.'
		);
		// The `media` category is package-declared only: core never ships it,
		// so it must stay absent. `content` may exist when host core (7.2+)
		// declares it itself, and `site`/`user` are host policy.
		$this->assertNotContains( 'media', $result['categories'], 'The package-declared media category must stay absent after an opt-out boot.' );
		$this->assertContains( 'mcp-adapter', $result['categories'] );
	}

	/**
	 * Provides the opt-in and late-installed opt-out fresh-boot scenarios.
	 *
	 * @return array<string, array{string|null}>
	 */
	public static function provide_fresh_boot_scenarios(): array {
		return array(
			'default opt-in'            => array( null ),
			'plugins_loaded opt-out'    => array( 'plugins_loaded' ),
			'after_setup_theme opt-out' => array( 'after_setup_theme' ),
		);
	}

	/**
	 * Lists the manifest abilities the package itself registered on this host.
	 *
	 * Names whose registry ability carries the package source stamp were
	 * registered by the package; the rest resolve from host core (the
	 * Registrar's Gate 2 self-skip), so the caller decides per name.
	 *
	 * @return list<string> The package-registered ability names, in manifest order.
	 */
	private function package_registered_names(): array {
		$package_registered = array();

		foreach ( Manifest::names() as $name ) {
			$ability = wp_get_ability( $name );
			if ( null === $ability ) {
				continue;
			}

			$meta   = $ability->get_meta();
			$source = is_array( $meta ) ? ( $meta['source'] ?? null ) : null;
			if ( self::PACKAGE_SOURCE === $source ) {
				$package_registered[] = $name;
			}
		}

		return $package_registered;
	}

	/**
	 * Lists the package-registered abilities that carry an MCP exposure flag.
	 *
	 * The core-backport `Info\*` abilities register for API completeness but
	 * deliberately ship no exposure flag: core owns the MCP surface for them
	 * whenever core itself provides them.
	 *
	 * @return list<string> The exposed ability names, in manifest order.
	 */
	private function exposed_package_names(): array {
		$exposed = array();

		foreach ( $this->package_registered_names() as $name ) {
			$entry = Manifest::get( $name );
			if ( null !== $entry && false === strpos( (string) $entry['class'], '\\Info\\' ) ) {
				$exposed[] = $name;
			}
		}

		return $exposed;
	}

	/**
	 * Clears the adapter's server caches, including the reflection-accessed
	 * private static properties that need `setAccessible` on PHP < 8.1.
	 *
	 * @return void
	 */
	private function reset_adapter_caches(): void {
		$reflection = new \ReflectionClass( McpAdapter::instance() );

		$servers_property = $reflection->getProperty( 'servers' );
		if ( PHP_VERSION_ID < 80100 ) {
			$servers_property->setAccessible( true );
		}
		$servers_property->setValue( McpAdapter::instance(), array() );

		$initialized_property = $reflection->getProperty( 'initialized' );
		if ( PHP_VERSION_ID < 80100 ) {
			$initialized_property->setAccessible( true );
		}
		$initialized_property->setValue( null, false );
	}

	/**
	 * Runs the adapter's default server creation in its canonical `mcp_adapter_init` window.
	 *
	 * @return \WP\MCP\Core\McpServer
	 */
	private function create_default_server(): \WP\MCP\Core\McpServer {
		global $wp_current_filter;
		$wp_current_filter[] = 'mcp_adapter_init';

		DefaultServerFactory::create();

		array_pop( $wp_current_filter );

		$server = McpAdapter::instance()->get_server( 'mcp-adapter-default-server' );
		$this->assertNotNull( $server, 'The default server was not created.' );

		return $server;
	}

	/**
	 * Switches the current user to an administrator for the rest of the test.
	 *
	 * @return int The user ID.
	 */
	private function acting_as_admin(): int {
		$user_id = self::factory()->user->create(
			array(
				'user_login' => 'abilities-consume-admin',
				'role'       => 'administrator',
			)
		);
		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * Runs production bootstrap in a fresh WordPress process.
	 *
	 * @param string|null $opt_out_hook      Hook at which to install the opt-out filter, or null for default opt-in.
	 * @param bool        $preloaded_bundler Whether to preload an older bundled `McpAdapter` before activating the plugin.
	 * @return array<string, mixed>
	 */
	private function fresh_boot( ?string $opt_out_hook, bool $preloaded_bundler = false ): array {
		$this->assertTrue( function_exists( 'proc_open' ), 'Consumption regression tests require proc_open().' );
		$core_test_class                      = new \ReflectionClass( \WP_UnitTestCase::class );
		$test_root                            = dirname( $core_test_class->getFileName(), 2 );
		$environment                          = getenv();
		$environment['WP_TESTS_SKIP_INSTALL'] = '1';
		$pipes                                = array();

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Fresh processes exercise the actual one-time WordPress registration hooks.
		$process = proc_open(
			array(
				PHP_BINARY,
				dirname( __DIR__ ) . '/Fixtures/WordpressAbilitiesBootstrap.php',
				$test_root,
				wp_json_encode(
					array(
						'opt_out_hook'      => $opt_out_hook,
						'preloaded_bundler' => $preloaded_bundler,
					)
				),
			),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			null,
			$environment
		);
		$this->assertIsResource( $process );
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit_code = proc_close( $process );
		$this->assertSame( 0, $exit_code, $stdout . $stderr );
		$result = json_decode( (string) $stdout, true );
		$this->assertIsArray( $result, $stdout . $stderr );

		return $result;
	}
}
