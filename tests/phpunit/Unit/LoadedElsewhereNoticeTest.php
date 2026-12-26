<?php
/**
 * Tests the notice shown when another copy of MCP Adapter is running.
 *
 * @package WP\MCP\Tests
 */

declare( strict_types=1 );

namespace WP\MCP\Tests\Unit;

use WP\MCP\Core\McpAdapter;
use WP\MCP\Tests\TestCase;

/**
 * Covers includes/loaded-elsewhere-notice.php.
 */
final class LoadedElsewhereNoticeTest extends TestCase {

	/**
	 * A disposable plugin folder that "bundles" a copy.
	 *
	 * @var string
	 */
	private string $plugin_dir;

	/**
	 * Creates the bundling plugin.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->plugin_dir = WP_PLUGIN_DIR . '/mcp-notice-bundler-' . uniqid();
		wp_mkdir_p( $this->plugin_dir . '/vendor/wordpress/mcp-adapter/includes/Core' );
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Test-owned plugin header.
		file_put_contents( $this->plugin_dir . '/plugin.php', "<?php\n/**\n * Plugin Name: Example Bundler\n */\n" );
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Test-owned stand-in for a bundled class file.
		file_put_contents( $this->plugin_dir . '/vendor/wordpress/mcp-adapter/includes/Core/McpAdapter.php', '<?php' );
		wp_cache_delete( 'plugins', 'plugins' );
	}

	/**
	 * Removes the bundling plugin.
	 */
	public function tear_down(): void {
		// phpcs:disable WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink, WordPressVIPMinimum.Functions.RestrictedFunctions.directory_rmdir -- Removes only the test-owned folder.
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->plugin_dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $files as $file ) {
			$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
		}
		rmdir( $this->plugin_dir );
		// phpcs:enable
		wp_cache_delete( 'plugins', 'plugins' );
		parent::tear_down();
	}

	/**
	 * The notice names the plugin that carries the running copy, and the version running.
	 */
	public function test_names_the_plugin_that_bundles_the_running_copy(): void {
		$messages = $this->notice_for( $this->plugin_dir . '/vendor/wordpress/mcp-adapter/includes/Core/McpAdapter.php' );

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( 'Another version of MCP Adapter is already loaded', $messages[0] );
		$this->assertStringContainsString( 'Example Bundler loaded its own copy (' . McpAdapter::VERSION . ')', $messages[0] );
		$this->assertStringContainsString( 'Update Example Bundler, or ask its developer', $messages[0] );
	}

	/**
	 * A copy bundled in a theme is reported under the theme's name.
	 */
	public function test_names_the_theme_that_bundles_the_running_copy(): void {
		$theme_dir = get_theme_root() . '/mcp-notice-theme-' . uniqid();
		wp_mkdir_p( $theme_dir . '/vendor' );
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Test-owned theme header.
		file_put_contents( $theme_dir . '/style.css', "/*\nTheme Name: Example Theme\n*/\n" );
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Test-owned stand-in for a bundled class file.
		file_put_contents( $theme_dir . '/vendor/McpAdapter.php', '<?php' );

		$messages = $this->notice_for( $theme_dir . '/vendor/McpAdapter.php' );

		// phpcs:disable WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink, WordPressVIPMinimum.Functions.RestrictedFunctions.directory_rmdir -- Removes only the test-owned theme.
		unlink( $theme_dir . '/vendor/McpAdapter.php' );
		unlink( $theme_dir . '/style.css' );
		rmdir( $theme_dir . '/vendor' );
		rmdir( $theme_dir );
		// phpcs:enable

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( 'Example Theme loaded its own copy', $messages[0] );
	}

	/**
	 * When a folder holds several plugins, the active one is named, not the first one found.
	 */
	public function test_names_the_active_plugin_of_the_folder(): void {
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Test-owned plugin header.
		file_put_contents( $this->plugin_dir . '/addon.php', "<?php\n/**\n * Plugin Name: Example Add-on\n */\n" );
		$active = basename( $this->plugin_dir ) . '/plugin.php';
		add_filter(
			'pre_option_active_plugins',
			static function () use ( $active ) {
				return array( $active );
			}
		);

		$messages = $this->notice_for( $this->plugin_dir . '/vendor/wordpress/mcp-adapter/includes/Core/McpAdapter.php' );

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( 'Example Bundler loaded its own copy', $messages[0] );
		$this->assertStringNotContainsString( 'Example Add-on', $messages[0] );
	}

	/**
	 * When the running copy is the newer one, the plugin to update is the one with the older copy.
	 */
	public function test_a_newer_running_copy_names_the_older_one_to_update(): void {
		$bundled_notice = $this->bundle_this_notice( '0.0.1' );

		$other_dir = WP_PLUGIN_DIR . '/mcp-notice-other-' . uniqid();
		wp_mkdir_p( $other_dir );
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Test-owned stand-in for a newer bundled class file.
		file_put_contents( $other_dir . '/McpAdapter.php', '<?php' );

		$messages = $this->notice_for( $other_dir . '/McpAdapter.php', true, $bundled_notice );

		// phpcs:disable WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink, WordPressVIPMinimum.Functions.RestrictedFunctions.directory_rmdir -- Removes only the test-owned folder.
		unlink( $other_dir . '/McpAdapter.php' );
		rmdir( $other_dir );
		// phpcs:enable

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( 'It is newer than the copy in Example Bundler (0.0.1), so update Example Bundler.', $messages[0] );
		$this->assertStringNotContainsString( 'ask its developer', $messages[0] );
	}

	/**
	 * A bundled copy says nothing when the installed plugin is the one running.
	 */
	public function test_a_bundled_copy_is_silent_when_the_installed_plugin_runs(): void {
		$bundled_notice = $this->bundle_this_notice( '0.0.1' );
		$installed_file = (string) ( new \ReflectionClass( McpAdapter::class ) )->getFileName();

		$this->assertSame( array(), $this->notice_for( $installed_file, true, $bundled_notice, false ) );
	}

	/**
	 * A copy kept in the bundler's own includes folder is still a bundled copy.
	 */
	public function test_a_copy_inside_an_includes_folder_is_reported(): void {
		$copy = $this->plugin_dir . '/includes/mcp-adapter/includes/Core/McpAdapter.php';
		wp_mkdir_p( dirname( $copy ) );
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Test-owned stand-in for a bundled class file.
		file_put_contents( $copy, '<?php' );

		$messages = $this->notice_for( $copy, true, $this->bundle_this_notice( '0.0.1' ) );

		$this->assertCount( 1, $messages );
	}

	/**
	 * A copy outside the plugin, must-use plugin and theme folders gets the general advice.
	 */
	public function test_unknown_carrier_gets_the_general_advice(): void {
		$messages = $this->notice_for( get_temp_dir() . 'somewhere/McpAdapter.php' );

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( 'This is usually caused by an outdated plugin bundling its own copy', $messages[0] );
	}

	/**
	 * After the entry point stood down, Jetpack can still select this installation's McpAdapter: no conflict is reported.
	 */
	public function test_no_notice_when_this_installation_is_the_one_running(): void {
		$messages = $this->notice_for( $this->plugin_dir . '/vendor/wordpress/mcp-adapter/includes/Autoloader.php', false );

		$this->assertSame( array(), $messages );
	}

	/**
	 * Puts the notice file, and an entry point of the given version, in the bundling plugin.
	 *
	 * @param string $version The version of the bundled copy.
	 * @return string The path of the bundled notice file.
	 */
	private function bundle_this_notice( string $version ): string {
		$root = $this->plugin_dir . '/vendor/wordpress/mcp-adapter';
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Test-owned entry point header.
		file_put_contents( $root . '/mcp-adapter.php', "<?php\n/**\n * Plugin Name: MCP Adapter\n * Version: $version\n */\n" );
		copy( dirname( __DIR__, 3 ) . '/includes/loaded-elsewhere-notice.php', $root . '/includes/loaded-elsewhere-notice.php' );
		return $root . '/includes/loaded-elsewhere-notice.php';
	}

	/**
	 * Registers the notice for a file, runs its deferred init step and returns the logged messages.
	 *
	 * @param string $running_file  A file of the running copy.
	 * @param bool   $known_foreign Whether the caller already knows McpAdapter is another copy's class.
	 * @param string $notice_file   The notice file to run; this repository's by default.
	 * @param bool   $reported      Whether a notice is expected.
	 * @return string[]
	 */
	private function notice_for( string $running_file, bool $known_foreign = true, string $notice_file = '', bool $reported = true ): array {
		$messages = array();
		$capture  = static function ( $function_name, $message ) use ( &$messages ) {
			if ( McpAdapter::class !== $function_name ) {
				return;
			}
			$messages[] = $message;
		};
		add_action( 'doing_it_wrong_run', $capture, 10, 2 );
		add_filter( 'doing_it_wrong_trigger_error', '__return_false' );
		if ( $known_foreign && $reported ) {
			$this->setExpectedIncorrectUsage( McpAdapter::class );
		}

		if ( '' === $notice_file ) {
			$notice_file = dirname( __DIR__, 3 ) . '/includes/loaded-elsewhere-notice.php';
		}
		// phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable -- This repository's file, or the test's copy of it.
		( require $notice_file )( $running_file, $known_foreign );
		$entries = $GLOBALS['wp_filter']['init']->callbacks[10];
		$notice  = end( $entries )['function'];
		$notice();

		remove_action( 'doing_it_wrong_run', $capture, 10 );
		return $messages;
	}
}
