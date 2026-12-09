<?php
/**
 * Tests for OAuth discovery request ownership.
 *
 * @package WP\OAuth\Tests
 */

declare( strict_types=1 );

namespace WP\OAuth\Tests;

use WP\OAuth\Discovery;
use WP\OAuth\ProtectedResources;
use WP_UnitTestCase;

/**
 * Covers coexistence with discovery documents owned by other plugins.
 */
final class DiscoveryTest extends WP_UnitTestCase {
	/** @var string|null */
	private $request_method;

	/** @var string|null */
	private $request_uri;

	public function set_up(): void {
		parent::set_up();

		$this->request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : null;
		$this->request_uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : null;

		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'oauth_server_protected_resources', array( $this, 'protected_resources' ) );
	}

	public function tear_down(): void {
		$this->restore_server_value( 'REQUEST_METHOD', $this->request_method );
		$this->restore_server_value( 'REQUEST_URI', $this->request_uri );
		parent::tear_down();
	}

	/**
	 * Restores a server value changed by a test.
	 *
	 * @param string      $key   Server array key.
	 * @param string|null $value Original value, or null when it was absent.
	 */
	private function restore_server_value( string $key, ?string $value ): void {
		if ( null === $value ) {
			unset( $_SERVER[ $key ] );
			return;
		}

		$_SERVER[ $key ] = $value;
	}

	/**
	 * Leaves unknown protected-resource metadata paths for their owner.
	 *
	 * @dataProvider request_methods
	 *
	 * @param string $method HTTP request method.
	 */
	public function test_unknown_protected_resource_suffix_passes_through( string $method ): void {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_SERVER['REQUEST_URI']    = '/.well-known/oauth-protected-resource/wp-json/another-plugin/v1/mcp';

		$discovery = new Discovery( new ProtectedResources() );

		$this->assertTrue( $discovery->maybe_serve( true ) );
	}

	/**
	 * Supplies HTTP methods that must pass through for an unowned resource.
	 *
	 * @return array<string, array{string}> Test cases.
	 */
	public function request_methods(): array {
		return array(
			'GET request'     => array( 'GET' ),
			'OPTIONS request' => array( 'OPTIONS' ),
		);
	}

	/**
	 * Registers the MCP route owned by this OAuth server.
	 *
	 * @param mixed $routes Existing protected routes.
	 * @return mixed Protected routes.
	 */
	public function protected_resources( $routes ) {
		if ( ! is_array( $routes ) ) {
			return $routes;
		}

		$routes[] = '/mcp/mcp-adapter-default-server';

		return $routes;
	}
}
