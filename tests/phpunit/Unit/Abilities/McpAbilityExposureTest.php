<?php
/**
 * Tests the adapter's MCP exposure resolver directly.
 *
 * @package WP\MCP\Tests
 */

declare( strict_types=1 );

namespace WP\MCP\Tests\Unit\Abilities;

use WP\MCP\Abilities\McpAbilityExposure;
use WP\MCP\Tests\TestCase;

final class McpAbilityExposureTest extends TestCase {

	/**
	 * Malformed `meta.mcp` fails closed, even when the high-level flag says public.
	 */
	public function test_is_meta_public_fails_closed_on_malformed_meta(): void {
		$this->assertFalse( McpAbilityExposure::is_meta_public( array( 'mcp' => 'malformed' ) ) );
		$this->assertFalse(
			McpAbilityExposure::is_meta_public(
				array(
					'mcp'    => 'malformed',
					'public' => true,
				)
			)
		);
		$this->assertFalse( McpAbilityExposure::is_meta_public( array( 'annotations' => array( 'readonly' => true ) ) ) );
		$this->assertFalse( McpAbilityExposure::is_meta_public( array() ) );
	}

	/**
	 * An explicit `meta.mcp.public` wins; absent or null inherits the high-level flag.
	 */
	public function test_is_meta_public_resolves_precedence(): void {
		$this->assertTrue( McpAbilityExposure::is_meta_public( array( 'mcp' => array( 'public' => true ) ) ) );
		$this->assertTrue(
			McpAbilityExposure::is_meta_public(
				array(
					'mcp'    => array( 'public' => true ),
					'public' => false,
				)
			)
		);
		$this->assertFalse( McpAbilityExposure::is_meta_public( array( 'mcp' => array( 'public' => false ) ) ) );
		$this->assertTrue(
			McpAbilityExposure::is_meta_public(
				array(
					'mcp'    => array( 'public' => null ),
					'public' => true,
				)
			)
		);
		$this->assertTrue( McpAbilityExposure::is_meta_public( array( 'public' => true ) ) );
		$this->assertFalse( McpAbilityExposure::is_meta_public( array( 'mcp' => array() ) ) );
	}
}
