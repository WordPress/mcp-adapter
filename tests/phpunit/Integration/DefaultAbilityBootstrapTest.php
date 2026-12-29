<?php
/**
 * Tests default ability registration through a fresh WordPress bootstrap.
 *
 * @package WP\MCP\Tests
 */

declare( strict_types=1 );

namespace WP\MCP\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * Exercises default ability registration timing in separate WordPress requests.
 */
final class DefaultAbilityBootstrapTest extends TestCase {

	private const DEFAULT_ABILITIES = array(
		'mcp-adapter/discover-abilities',
		'mcp-adapter/get-ability-info',
		'mcp-adapter/execute-ability',
	);

	/**
	 * Tests that the default abilities register when the default server is enabled.
	 *
	 * @dataProvider provide_enabled_scenarios
	 *
	 * @param string $context Request context.
	 * @param bool   $early_registry Whether another plugin initializes the registry at init priority zero.
	 */
	public function test_default_abilities_register( string $context, bool $early_registry ): void {
		$result = $this->bootstrap_wordpress(
			array(
				'context'        => $context,
				'early_registry' => $early_registry,
				'enabled'        => true,
			)
		);

		foreach ( self::DEFAULT_ABILITIES as $name ) {
			$this->assertContains( $name, $result['abilities'] );
			if ( ! $early_registry ) {
				continue;
			}

			$this->assertContains( $name, $result['early_abilities'] );
		}
		$this->assertContains( 'mcp-adapter', $result['categories'] );
		$this->assertTrue( $result['server_created'] );
		$this->assertSame( array(), $result['notices'] );
		$this->assertSame( array(), $result['errors'] );
	}

	/**
	 * Provides lazy and early registry requests.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function provide_enabled_scenarios(): array {
		return array(
			'lazy registry in REST'  => array( 'rest', false ),
			'early registry in REST' => array( 'rest', true ),
			'early registry in CLI'  => array( 'cli', true ),
		);
	}

	/**
	 * Tests that a theme disabling the default server also skips its abilities.
	 */
	public function test_theme_disabling_default_server_skips_default_abilities(): void {
		$result = $this->bootstrap_wordpress(
			array(
				'context'        => 'rest',
				'early_registry' => true,
				'enabled'        => false,
			)
		);

		foreach ( self::DEFAULT_ABILITIES as $name ) {
			$this->assertNotContains( $name, $result['abilities'] );
		}
		$this->assertNotContains( 'mcp-adapter', $result['categories'] );
		$this->assertFalse( $result['server_created'] );
		$this->assertSame( array(), $result['notices'] );
		$this->assertSame( array(), $result['errors'] );
	}

	/**
	 * Tests that a site with MCP turned off has no server, route, or default ability.
	 *
	 * @dataProvider provide_mcp_off_scenarios
	 *
	 * @param array<string, mixed> $off_switch How MCP is turned off.
	 */
	public function test_mcp_turned_off_creates_no_server( array $off_switch ): void {
		$result = $this->bootstrap_wordpress(
			array_merge(
				array(
					'context'        => 'rest',
					'early_registry' => false,
					'enabled'        => true,
					'custom_server'  => true,
					'refire_init'    => true,
				),
				$off_switch
			)
		);

		$this->assertFalse( $result['init_fired'] );
		$this->assertSame( array(), $result['mcp_routes'] );
		foreach ( self::DEFAULT_ABILITIES as $name ) {
			$this->assertNotContains( $name, $result['abilities'] );
		}
		$this->assertSame( array(), $result['notices'] );
		// The fixture fires `mcp_adapter_init` itself after the bootstrap, and server creation still refuses.
		$this->assertSame( array(), $result['servers'] );
	}

	/**
	 * Provides the ways a site turns MCP off.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function provide_mcp_off_scenarios(): array {
		return array(
			'constant, with a filter that turns MCP back on' => array(
				array(
					'mcp_support_constant' => false,
					'mcp_enabled_filter'   => true,
				),
			),
			'filter' => array( array( 'mcp_enabled_filter' => false ) ),
		);
	}

	/**
	 * Tests that a custom server keeps its callable tool and its ability tool by default.
	 */
	public function test_custom_server_exposes_callable_and_ability_tools(): void {
		$result = $this->bootstrap_wordpress(
			array(
				'context'        => 'rest',
				'early_registry' => false,
				'enabled'        => true,
				'custom_server'  => true,
			)
		);

		$this->assertSame( array( 'callable-tool', 'test-always-allowed' ), $result['custom_tools'] );
		$this->assertSame( array( '/custom/v1', '/custom/v1/mcp', '/mcp', '/mcp/mcp-adapter-default-server' ), $result['mcp_routes'] );
		$this->assertSame( array(), $result['errors'] );
	}

	/**
	 * Tests that closing the `mcp` abilities channel removes abilities from MCP and nothing else.
	 */
	public function test_closed_abilities_channel_keeps_only_callable_tools(): void {
		if ( ! function_exists( 'wp_supports_abilities' ) ) {
			$this->markTestSkipped( 'wp_supports_abilities() needs WordPress 7.3.' );
		}

		$result = $this->bootstrap_wordpress(
			array(
				'context'           => 'rest',
				'early_registry'    => false,
				'enabled'           => true,
				'custom_server'     => true,
				'abilities_channel' => false,
			)
		);

		$this->assertSame( array( 'custom' ), $result['servers'] );
		$this->assertSame( array( 'callable-tool' ), $result['custom_tools'] );
		foreach ( self::DEFAULT_ABILITIES as $name ) {
			$this->assertNotContains( $name, $result['abilities'] );
		}
		$this->assertSame( array(), $result['notices'] );
		$this->assertSame( array(), $result['errors'] );
	}

	/**
	 * Runs production bootstrap with fresh singleton and registry state.
	 *
	 * @param array<string, mixed> $configuration Bootstrap scenario.
	 * @return array<string, mixed>
	 */
	private function bootstrap_wordpress( array $configuration ): array {
		$this->assertTrue( function_exists( 'proc_open' ), 'Lifecycle regression tests require proc_open().' );
		$core_test_class                      = new \ReflectionClass( \WP_UnitTestCase::class );
		$test_root                            = dirname( $core_test_class->getFileName(), 2 );
		$environment                          = getenv();
		$environment['WP_TESTS_SKIP_INSTALL'] = '1';
		$pipes                                = array();

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Fresh processes exercise the actual one-time WordPress registration hooks.
		$process = proc_open(
			array( PHP_BINARY, dirname( __DIR__ ) . '/Fixtures/DefaultAbilityBootstrap.php', $test_root, wp_json_encode( $configuration ) ),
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
		$result = json_decode( $stdout, true );
		$this->assertIsArray( $result, $stdout . $stderr );
		return $result;
	}
}
