<?php
/**
 * Tests canonical plugin selection alongside a Jetpack-based bundler.
 *
 * @package WP\MCP\Tests
 * @since 0.7.1
 */

declare( strict_types=1 );

namespace WP\MCP\Tests\Integration;

use PHPUnit\Framework\TestCase;
use WP\MCP\Core\McpAdapter;

/**
 * Exercises real plugin loading in fresh WordPress processes.
 *
 * @since 0.7.1
 */
final class AutoloaderBootstrapTest extends TestCase {

	/**
	 * The canonical plugin supplies its classes even when a bundler registers first.
	 *
	 * @dataProvider provide_canonical_scenarios
	 * @param string $scenario Whether Jetpack can initially discover the canonical plugin.
	 * @since 0.7.1
	 */
	public function test_canonical_plugin_wins_before_a_bundled_class_is_loaded( string $scenario ): void {
		$result = $this->bootstrap_wordpress( $scenario );

		$this->assertFalse( $result['before_class_loaded'] );
		$this->assertSame( McpAdapter::VERSION, $result['version'] );
		$this->assertSame( $result['canonical_directory'] . 'includes/Core/McpAdapter.php', $result['class_file'] );
		$this->assertSame( $result['canonical_directory'], $result['directory'] );
		$this->assertTrue( $result['plugin_loaded'] );
		$this->assertSame( array(), $result['notices'] );
	}

	/**
	 * Supplies ordinary activation and host-loaded plugin scenarios.
	 *
	 * @return array<string, array{string}>
	 * @since 0.7.1
	 */
	public static function provide_canonical_scenarios(): array {
		return array(
			'ordinary active plugin' => array( 'discoverable' ),
			'host-loaded plugin'     => array( 'undiscovered' ),
		);
	}

	/**
	 * A newer bundled copy that wins arbitration keeps its own directory and is reported.
	 *
	 * @since 0.7.1
	 */
	public function test_newer_bundled_copy_wins_and_is_reported(): void {
		$result = $this->bootstrap_wordpress( 'newer' );

		$this->assertFalse( $result['before_class_loaded'] );
		$this->assertSame( '9.9.9', $result['version'] );
		$this->assertStringContainsString( '/mcp-adapter-bundler-', $result['class_file'] );
		$this->assertStringContainsString( '/mcp-adapter-bundler-', $result['plugin_file'] );
		$this->assertSame( dirname( $result['class_file'] ) . '/', $result['directory'] );
		$this->assertCount( 1, $result['notices'] );
		$this->assertStringContainsString( 'Another version of MCP Adapter is already loaded', $result['notices'][0] );
	}

	/**
	 * A class that PHP has already loaded cannot be replaced by version arbitration.
	 *
	 * @since 0.7.1
	 */
	public function test_already_loaded_bundled_class_is_preserved_and_reported(): void {
		$result = $this->bootstrap_wordpress( 'preloaded' );

		$this->assertSame( '0.6.1', $result['version'] );
		$this->assertStringContainsString( '/mcp-adapter-bundler-', $result['class_file'] );
		$this->assertNull( $result['directory'] );
		$this->assertCount( 1, $result['notices'] );
		$this->assertStringContainsString( 'Another version of MCP Adapter is already loaded', $result['notices'][0] );
	}

	/**
	 * Another copy's entry point loaded first: the installed plugin stands down instead of a fatal error.
	 *
	 * Before, the second Autoloader class declaration was "Cannot declare class WP\\MCP\\Autoloader"
	 * on every request, which took the whole site down.
	 *
	 * @since 0.7.5
	 */
	public function test_bundled_entry_point_loaded_first_is_reported_not_fatal(): void {
		$result = $this->bootstrap_wordpress( 'bundled-entry' );

		$this->assertSame( '0.6.1', $result['version'] );
		$this->assertStringContainsString( '/mcp-adapter-bundler-', $result['class_file'] );
		$this->assertFalse( $result['plugin_loaded'] );
		$this->assertCount( 1, $result['notices'] );
		$this->assertStringContainsString( 'Another version of MCP Adapter is already loaded', $result['notices'][0] );
	}

	/**
	 * A bundled entry point that stops before starting its copy leaves the installed plugin to run.
	 *
	 * Otherwise both copies stand down, and the site has no MCP routes and no notice.
	 *
	 * @dataProvider provide_entry_points_that_return_early
	 * @param string $scenario How the bundler registers its classes.
	 * @since 0.7.5
	 */
	public function test_installed_plugin_runs_when_the_bundled_entry_point_returns_early( string $scenario ): void {
		$result = $this->bootstrap_wordpress( $scenario );

		$this->assertSame( $result['canonical_directory'] . 'includes/Core/McpAdapter.php', $result['class_file'] );
		$this->assertTrue( $result['running'], 'Nothing registers the MCP routes.' );
		$this->assertSame( array(), $result['notices'] );
		$this->assertSame( array(), $result['warnings'] );
	}

	/**
	 * Supplies bundlers whose copy of the entry point finds no nested vendor folder.
	 *
	 * @return array<string, array{string}>
	 * @since 0.7.5
	 */
	public static function provide_entry_points_that_return_early(): array {
		return array(
			'Jetpack Autoloader bundler' => array( 'entry-returns-early' ),
			'plain Composer bundler'     => array( 'entry-returns-early-composer' ),
		);
	}

	/**
	 * A complete older copy that loads first has defined the constants already: they are not defined again.
	 *
	 * @since 0.7.5
	 */
	public function test_constants_of_a_complete_older_copy_are_not_redefined(): void {
		$result = $this->bootstrap_wordpress( 'full-copy-first' );

		$this->assertSame( $result['canonical_directory'] . 'includes/Core/McpAdapter.php', $result['class_file'] );
		$this->assertTrue( $result['running'] );
		$this->assertSame( array(), $result['warnings'] );
	}

	/**
	 * Boots WordPress without carrying loaded Adapter classes into the child process.
	 *
	 * @param string $scenario Plugin discovery and class loading scenario.
	 * @return array<string, mixed>
	 * @since 0.7.1
	 */
	private function bootstrap_wordpress( string $scenario ): array {
		$this->assertTrue( function_exists( 'proc_open' ), 'Autoloader regression tests require proc_open().' );
		$core_test_class                      = new \ReflectionClass( \WP_UnitTestCase::class );
		$test_root                            = dirname( $core_test_class->getFileName(), 2 );
		$environment                          = getenv();
		$environment['WP_TESTS_SKIP_INSTALL'] = '1';
		$pipes                                = array();

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Loaded PHP classes cannot be reset within the PHPUnit process.
		$process = proc_open(
			array( PHP_BINARY, dirname( __DIR__ ) . '/Fixtures/AutoloaderBootstrap.php', $test_root, $scenario ),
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
		$this->assertSame( 0, proc_close( $process ), $stdout . $stderr );
		$result = json_decode( $stdout, true );
		$this->assertIsArray( $result, $stdout . $stderr );
		return $result;
	}
}
