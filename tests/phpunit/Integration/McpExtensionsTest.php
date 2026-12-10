<?php
/**
 * Extension registration, advertisement and legacy client declarations.
 *
 * @package WP\MCP\Tests
 */

declare( strict_types=1 );

namespace WP\MCP\Tests\Integration;

use WP\MCP\Core\McpRequestContext;
use WP\MCP\Core\McpServer;
use WP\MCP\Tests\Fixtures\DummyObservabilityHandler;
use WP\MCP\Tests\Fixtures\TestExtension;
use WP\MCP\Tests\TestCase;
use WP\MCP\Transport\Infrastructure\HttpRequestContext;
use WP\MCP\Transport\Infrastructure\HttpRequestHandler;
use WP\MCP\Transport\Infrastructure\McpWireOrchestrator;
use WP\McpSchema\Schemas;
use WP_REST_Request;

/** Proves the per-server extension registry on the wire. */
final class McpExtensionsTest extends TestCase {

	private McpServer $server;

	private HttpRequestHandler $http;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( 1 );
		DummyObservabilityHandler::reset();

		$this->server = $this->makeServer();
		$this->http   = new HttpRequestHandler( $this->server->create_transport_context() );
	}

	/** Each extension is advertised only on the negotiated protocol versions it lists, and only with settings. */
	public function test_advertisement_is_gated_on_negotiated_protocol_version(): void {
		$this->assertTrue(
			$this->server->register_extension(
				new TestExtension(
					'com.example/modern',
					array( Schemas::V2026_07_28 ),
					static function ( McpRequestContext $context ): \stdClass {
						return (object) array( 'version' => $context->protocol_version() );
					}
				)
			)
		);
		$this->assertTrue( $this->server->register_extension( new TestExtension( 'com.example/legacy', array( '2025-06-18' ) ) ) );
		$this->assertTrue(
			$this->server->register_extension(
				new TestExtension(
					'com.example/off',
					array( Schemas::V2026_07_28, Schemas::V2025_11_25, '2025-06-18' ),
					static function () {
						return null;
					}
				)
			)
		);

		$defaults = '"prompts":{"listChanged":false},"resources":{"subscribe":false,"listChanged":false},"tools":{"listChanged":false}';
		$this->assertSame( '{' . $defaults . '}', $this->wire_capabilities( $this->initialize( Schemas::V2025_11_25 ) ) );
		$this->assertSame( '{' . $defaults . ',"extensions":{"com.example/legacy":{}}}', $this->wire_capabilities( $this->initialize( '2025-06-18' ) ) );
		$this->assertSame( '{' . $defaults . ',"extensions":{"com.example/modern":{"version":"2026-07-28"}}}', $this->wire_capabilities( $this->discover() ) );
	}

	/** offered_extensions() and the advertised capabilities are the same filtered set, built once per request. */
	public function test_offered_extensions_follow_the_capabilities_filter(): void {
		$kept    = new TestExtension( 'com.example/kept', array( Schemas::V2026_07_28 ) );
		$removed = new TestExtension( 'com.example/removed', array( Schemas::V2026_07_28 ) );
		$this->server->register_extension( $kept );
		$this->server->register_extension( $removed );

		$filter = static function ( array $capabilities ): array {
			unset( $capabilities['extensions']['com.example/removed'] );
			$capabilities['extensions']['com.example/declared'] = new \stdClass();
			$capabilities['extensions']['com.example/invalid']  = array();

			return $capabilities;
		};
		add_filter( 'mcp_adapter_server_capabilities', $filter );
		try {
			$context      = $this->request_context( $this->server, Schemas::V2026_07_28 );
			$offered      = $this->server->offered_extensions( $context );
			$capabilities = $this->server->get_server_capabilities( $context );
		} finally {
			remove_filter( 'mcp_adapter_server_capabilities', $filter );
		}

		$this->assertSame( array( 'com.example/kept' ), array_keys( $offered ) );
		$this->assertSame( '{"com.example/kept":{},"com.example/declared":{}}', wp_json_encode( $capabilities['extensions'], JSON_UNESCAPED_SLASHES ) );
		$this->assertSame( 1, $kept->settings_calls );
	}

	/** The filter cannot offer a registered extension that its protocol versions or null settings withhold. */
	public function test_filter_cannot_offer_a_withheld_registered_extension(): void {
		$this->server->register_extension( new TestExtension( 'com.example/modern', array( Schemas::V2026_07_28 ) ) );
		$this->server->register_extension(
			new TestExtension(
				'com.example/off',
				array( Schemas::V2026_07_28, Schemas::V2025_11_25 ),
				static function () {
					return null;
				}
			)
		);

		$filter = static function ( array $capabilities ): array {
			$capabilities['extensions']['com.example/modern']   = new \stdClass();
			$capabilities['extensions']['com.example/off']      = new \stdClass();
			$capabilities['extensions']['com.example/declared'] = new \stdClass();

			return $capabilities;
		};
		add_filter( 'mcp_adapter_server_capabilities', $filter );
		try {
			$legacy_wire    = $this->wire_capabilities( $this->initialize( Schemas::V2025_11_25 ) );
			$legacy_offered = $this->server->offered_extensions( $this->request_context( $this->server, Schemas::V2025_11_25 ) );
			$modern         = $this->request_context( $this->server, Schemas::V2026_07_28 );
			$modern_offered = $this->server->offered_extensions( $modern );
			$modern_caps    = $this->server->get_server_capabilities( $modern );
		} finally {
			remove_filter( 'mcp_adapter_server_capabilities', $filter );
		}

		$defaults = '"prompts":{"listChanged":false},"resources":{"subscribe":false,"listChanged":false},"tools":{"listChanged":false}';
		$this->assertSame( '{' . $defaults . ',"extensions":{"com.example/declared":{}}}', $legacy_wire );
		$this->assertSame( array(), $legacy_offered );
		$this->assertSame( array( 'com.example/modern' ), array_keys( $modern_offered ) );
		$this->assertSame( '{"com.example/modern":{},"com.example/declared":{}}', wp_json_encode( $modern_caps['extensions'], JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * An empty `extensions` map from the filter is kept as `{}` on both revisions.
	 *
	 * @dataProvider empty_extensions_provider
	 *
	 * @param mixed $empty Empty extensions value the filter returns.
	 */
	public function test_filter_empty_extensions_map_is_kept( $empty ): void {
		$filter = static function ( array $capabilities ) use ( $empty ): array {
			$capabilities['extensions'] = $empty;

			return $capabilities;
		};
		add_filter( 'mcp_adapter_server_capabilities', $filter );
		try {
			$legacy = $this->wire_capabilities( $this->initialize( Schemas::V2025_11_25 ) );
			$modern = $this->wire_capabilities( $this->discover() );
		} finally {
			remove_filter( 'mcp_adapter_server_capabilities', $filter );
		}

		$expected = '{"prompts":{"listChanged":false},"resources":{"subscribe":false,"listChanged":false},"tools":{"listChanged":false},"extensions":{}}';
		$this->assertSame( $expected, $legacy );
		$this->assertSame( $expected, $modern );
	}

	/** @return array<string, array{0: mixed}> */
	public static function empty_extensions_provider(): array {
		return array(
			'object' => array( new \stdClass() ),
			'array'  => array( array() ),
		);
	}

	/**
	 * An invalid extension is refused, records the failure, and adds nothing.
	 *
	 * @dataProvider invalid_extension_provider
	 */
	public function test_invalid_extension_is_refused( callable $make, string $code ): void {
		$this->assertTrue( $this->server->register_extension( new TestExtension( 'com.example/taken', array( Schemas::V2026_07_28 ) ) ) );
		DummyObservabilityHandler::reset();

		$extension = $make();
		$result    = $this->server->register_extension( $extension );

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame(
			array(
				array(
					'event'       => 'mcp.extension.registration',
					'tags'        => array(
						'status'         => 'failed',
						'extension_id'   => $extension->get_id(),
						'server_id'      => 'srv',
						'failure_reason' => $code,
					),
					'duration_ms' => null,
				),
			),
			DummyObservabilityHandler::$events
		);
		$this->assertSame( array( 'com.example/taken' ), array_keys( $this->server->offered_extensions( $this->request_context( $this->server, Schemas::V2026_07_28 ) ) ) );
	}

	/** @return array<string, array{0: callable, 1: string}> */
	public static function invalid_extension_provider(): array {
		return array(
			'no vendor prefix'      => array(
				static function () {
					return new TestExtension( 'my-extension', array( Schemas::V2026_07_28 ) );
				},
				'mcp_extension_invalid_id',
			),
			'label ends in hyphen'  => array(
				static function () {
					return new TestExtension( 'com.example-/ext', array( Schemas::V2026_07_28 ) );
				},
				'mcp_extension_invalid_id',
			),
			'duplicate identifier'  => array(
				static function () {
					return new TestExtension( 'com.example/taken', array( Schemas::V2025_11_25 ) );
				},
				'mcp_extension_duplicate_id',
			),
			'no protocol versions'  => array(
				static function () {
					return new TestExtension( 'com.example/none', array() );
				},
				'mcp_extension_invalid_protocol_versions',
			),
			'has request handlers'  => array(
				static function () {
					return new TestExtension( 'com.example/methods', array( Schemas::V2026_07_28 ), null, array( 'com.example/do' => '__return_true' ) );
				},
				'mcp_extension_request_handlers_unsupported',
			),
		);
	}

	/**
	 * A legacy client's `{}` declares an extension and `[]` does not, on the handshake and on later requests.
	 *
	 * Both arrive as an empty PHP array once the message is associative, so this fails if the
	 * declarations are not cleaned on the decoded message.
	 */
	public function test_legacy_client_extension_declarations_keep_json_object_identity(): void {
		$seen = array();
		$this->server->register_extension(
			new TestExtension(
				'com.example/observer',
				array( Schemas::V2025_11_25 ),
				static function ( McpRequestContext $context ) use ( &$seen ): \stdClass {
					$seen[] = wp_json_encode( $context->client_capabilities()->extensions ?? null, JSON_UNESCAPED_SLASHES );
					return new \stdClass();
				}
			)
		);
		$raw = '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25",'
			. '"capabilities":{"extensions":{"com.example/object":{},"com.example/list":[],"com.example/settings":{"mimeTypes":["text/html"]},"com.example/scalar":true,"com.example/numeric":{"0":"enabled","1":"disabled"}}},'
			. '"clientInfo":{"name":"legacy","version":"1"}}}';

		$initialize = $this->http_post_raw( $raw );
		$this->assertSame( 200, $initialize['status'] );

		$sessions = get_user_meta( get_current_user_id(), self::session_meta_key(), true );
		$stored   = $sessions[ $initialize['headers']['Mcp-Session-Id'] ]['client_params'];
		$this->assertSame(
			array(
				'com.example/object'   => array(),
				'com.example/settings' => array( 'mimeTypes' => array( 'text/html' ) ),
				'com.example/numeric'  => array( 'enabled', 'disabled' ),
			),
			$stored['capabilities']['extensions']
		);

		$orchestrator = new McpWireOrchestrator( $this->server->create_transport_context() );
		$later        = $orchestrator->process( $orchestrator->decode( '{"jsonrpc":"2.0","id":2,"method":"ping"}' ), 'HTTP', array(), $stored );
		$this->assertInstanceOf( McpRequestContext::class, $later['context'] );

		$expected = '{"com.example/object":{},"com.example/settings":{"mimeTypes":["text/html"]},"com.example/numeric":{"0":"enabled","1":"disabled"}}';
		$this->assertSame( array( $expected ), $seen );
		$this->assertSame( $expected, wp_json_encode( $later['context']->client_capabilities()->extensions, JSON_UNESCAPED_SLASHES ) );
	}

	/** Send one legacy initialize and return the raw response JSON. */
	private function initialize( string $protocol_version ): string {
		$response = $this->http_post_raw(
			(string) wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 1,
					'method'  => 'initialize',
					'params'  => array(
						'protocolVersion' => $protocol_version,
						'capabilities'    => new \stdClass(),
						'clientInfo'      => array(
							'name'    => 'legacy',
							'version' => '1',
						),
					),
				)
			)
		);
		$this->assertSame( 200, $response['status'] );

		return $response['json'];
	}

	/** Send one 2026-07-28 server/discover and return the raw response JSON. */
	private function discover(): string {
		$response = $this->http_post_raw(
			(string) wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 2,
					'method'  => 'server/discover',
					'params'  => array(
						'_meta' => array(
							'io.modelcontextprotocol/protocolVersion'    => Schemas::V2026_07_28,
							'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
							'io.modelcontextprotocol/clientInfo'         => array(
								'name'    => 'modern',
								'version' => '1',
							),
						),
					),
				)
			),
			array(
				'MCP-Protocol-Version' => Schemas::V2026_07_28,
				'Mcp-Method'           => 'server/discover',
			)
		);
		$this->assertSame( 200, $response['status'] );

		return $response['json'];
	}

	/** Re-encode the capabilities of one wire response, keeping JSON objects and slashes as sent. */
	private function wire_capabilities( string $json ): string {
		$decoded = json_decode( $json, false, 512, JSON_THROW_ON_ERROR );

		return (string) wp_json_encode( $decoded->result->capabilities, JSON_UNESCAPED_SLASHES );
	}

	/**
	 * @param array<string, string> $headers Request headers.
	 *
	 * @return array{status: int, headers: array<string, string>, json: string}
	 */
	private function http_post_raw( string $raw, array $headers = array() ): array {
		$request = new WP_REST_Request( 'POST', '/mcp' );
		$request->set_body( $raw );
		$request->set_header( 'Content-Type', 'application/json' );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}

		$response = $this->http->handle_request( new HttpRequestContext( $request ) );

		return array(
			'status'  => $response->get_status(),
			'headers' => $response->get_headers(),
			'json'    => (string) wp_json_encode( $response->get_data() ),
		);
	}
}
