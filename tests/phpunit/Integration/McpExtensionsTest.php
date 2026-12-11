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
use WP\MCP\Domain\Prompts\McpPrompt;
use WP\MCP\Domain\Resources\McpResource;
use WP\MCP\Domain\Tools\McpTool;
use WP\MCP\Extensions\McpExtensionError;
use WP\MCP\Extensions\McpToolCallInterception;
use WP\MCP\Tests\Fixtures\DummyObservabilityHandler;
use WP\MCP\Tests\Fixtures\TestExtension;
use WP\MCP\Tests\Fixtures\TestResourceExtension;
use WP\MCP\Tests\Fixtures\TestToolCallExtension;
use WP\MCP\Tests\TestCase;
use WP\MCP\Transport\Infrastructure\HttpRequestContext;
use WP\MCP\Transport\Infrastructure\HttpRequestHandler;
use WP\MCP\Transport\Infrastructure\McpWireOrchestrator;
use WP\McpSchema\Record\JSONRPCNotification;
use WP\McpSchema\Record\JSONRPCRequest;
use WP\McpSchema\Record\Tool;
use WP\McpSchema\Schemas;
use WP_Error;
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
		$existing_resource = McpResource::fromArray(
			array(
				'uri'        => 'ui://existing/view.html',
				'name'       => 'existing',
				'handler'    => static function (): string {
					return '<p>existing</p>';
				},
				'permission' => '__return_true',
			)
		);
		$this->assertInstanceOf( McpResource::class, $existing_resource );
		$this->assertTrue(
			$this->server->register_extension(
				new TestResourceExtension(
					'com.example/taken',
					array( Schemas::V2026_07_28 ),
					array( $existing_resource ),
					array( 'ui' ),
					null,
					null,
					array( 'com.example/claimed' => static function (): array { return array(); } )
				)
			)
		);
		$resource_count_before = $this->server->count_resources();
		DummyObservabilityHandler::reset();

		$extension = $make();
		$result    = $this->server->register_extension( $extension );

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( $resource_count_before, $this->server->count_resources() );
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
			'no vendor prefix'             => array(
				static function () {
					return new TestExtension( 'my-extension', array( Schemas::V2026_07_28 ) );
				},
				'mcp_extension_invalid_id',
			),
			'duplicate identifier'         => array(
				static function () {
					return new TestExtension( 'com.example/taken', array( Schemas::V2025_11_25 ) );
				},
				'mcp_extension_duplicate_id',
			),
			'no protocol versions'         => array(
				static function () {
					return new TestExtension( 'com.example/none', array() );
				},
				'mcp_extension_invalid_protocol_versions',
			),
			'core method on 2025'          => array(
				static function () {
					return new TestExtension(
						'com.example/tasks-legacy',
						array( Schemas::V2025_11_25 ),
						null,
						array(
							'tasks/get' => static function (): array {
								return array();
							},
						)
					);
				},
				'mcp_extension_core_method_conflict',
			),
			'duplicate method on version'  => array(
				static function () {
					return new TestExtension(
						'com.example/dup-method',
						array( Schemas::V2026_07_28 ),
						null,
						array(
							'com.example/claimed' => static function (): array {
								return array();
							},
						)
					);
				},
				'mcp_extension_duplicate_method',
			),
			'resource URI scheme conflict' => array(
				static function () {
					$fresh = McpResource::fromArray(
						array(
							'uri'        => 'ui://fresh/one.html',
							'name'       => 'fresh',
							'handler'    => static function (): string {
								return '<p>fresh</p>';
							},
							'permission' => '__return_true',
						)
					);
					$clash = McpResource::fromArray(
						array(
							'uri'        => 'UI://existing/view.html',
							'name'       => 'clash',
							'handler'    => static function (): string {
								return '<p>clash</p>';
							},
							'permission' => '__return_true',
						)
					);
					return new TestResourceExtension( 'com.example/uri-clash', array( Schemas::V2026_07_28 ), array( $fresh, $clash ) );
				},
				'mcp_extension_resource_uri_conflict',
			),
			'duplicate resource URI'       => array(
				static function () {
					$first  = McpResource::fromArray(
						array(
							'uri'        => 'ui://dup/view.html',
							'name'       => 'first',
							'handler'    => static function (): string {
								return '<p>first</p>';
							},
							'permission' => '__return_true',
						)
					);
					$second = McpResource::fromArray(
						array(
							'uri'        => 'UI://dup/view.html',
							'name'       => 'second',
							'handler'    => static function (): string {
								return '<p>second</p>';
							},
							'permission' => '__return_true',
						)
					);
					return new TestResourceExtension( 'com.example/dup-uri', array( Schemas::V2026_07_28 ), array( $first, $second ) );
				},
				'mcp_extension_duplicate_resource_uri',
			),
			'colliding tool meta key'      => array(
				static function () {
					return new TestResourceExtension( 'com.example/meta-clash', array( Schemas::V2026_07_28 ), array(), array( 'ui' ) );
				},
				'mcp_extension_tool_meta_key_conflict',
			),
		);
	}

	/**
	 * Custom request methods route when offered on 2026-07-28 and 2025-11-25, bypass the
	 * core continuation guard, preserve/default resultType + serverInfo, tag observability,
	 * and return -32601 when unoffered.
	 */
	public function test_custom_request_methods_route_when_offered_and_preserve_result_shape(): void {
		$tasks_ext = new TestExtension(
			'io.modelcontextprotocol/tasks',
			array( Schemas::V2026_07_28 ),
			null,
			array(
				'tasks/update' => static function ( JSONRPCRequest $request ): array {
					$params = $request->getParams();

					return array(
						'resultType' => 'task',
						'taskId'     => $params->taskId ?? '',
						'received'   => $params->inputResponses ?? null,
						'error'      => 'domain-error-note',
					);
				},
				'tasks/get'    => static function ( JSONRPCRequest $request ): array {
					return array(
						'taskId' => $request->getParams()->taskId ?? '',
						'status' => 'running',
					);
				},
			)
		);
		$echo_ext  = new TestExtension(
			'com.example/echo',
			array( Schemas::V2026_07_28, Schemas::V2025_11_25 ),
			null,
			array(
				'com.example/echo' => static function ( JSONRPCRequest $request, McpRequestContext $context ): array {
					return array(
						'version' => $context->protocol_version(),
						'value'   => $request->getParams()->value ?? null,
					);
				},
			)
		);
		$this->assertTrue( $this->server->register_extension( $tasks_ext ) );
		$this->assertTrue( $this->server->register_extension( $echo_ext ) );
		DummyObservabilityHandler::reset();

		// 1. 2026-07-28 tasks/update with inputResponses & requestState (allowed for extensions, keeps resultType: task + domain error field).
		$update = $this->post_modern(
			'tasks/update',
			array(
				'taskId'         => 'task-42',
				'requestState'   => 'step-1',
				'inputResponses' => array( 'confirm' => true ),
			)
		);
		$this->assertSame( 200, $update['status'] );
		$this->assertSame(
			'{"jsonrpc":"2.0","id":10,"result":{"resultType":"task","taskId":"task-42","received":{"confirm":true},"error":"domain-error-note","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Srv","version":"0.0.1"}}}}',
			$this->normalize_json( $update['json'] )
		);

		// 2. 2026-07-28 tasks/get defaults resultType to complete and tags observability with extension.
		$get = $this->post_modern( 'tasks/get', array( 'taskId' => 'task-42' ) );
		$this->assertSame( 200, $get['status'] );
		$this->assertSame(
			'{"jsonrpc":"2.0","id":10,"result":{"taskId":"task-42","status":"running","resultType":"complete","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Srv","version":"0.0.1"}}}}',
			$this->normalize_json( $get['json'] )
		);
		$request_events = array_values(
			array_filter(
				DummyObservabilityHandler::$events,
				static fn( array $event ): bool => 'mcp.request' === $event['event']
			)
		);
		$this->assertSame( 'io.modelcontextprotocol/tasks', $request_events[0]['tags']['extension'] );
		$this->assertSame( 'success', $request_events[0]['tags']['status'] );

		// 3. Core methods still reject continuation parameters with -32602.
		$core_guard = $this->post_modern( 'tools/list', array( 'inputResponses' => array( 'x' => 1 ) ) );
		$this->assertSame( 400, $core_guard['status'] );
		$core_guard_body = json_decode( $core_guard['json'], true );
		$this->assertSame( -32602, $core_guard_body['error']['code'] );

		// 4. 2025-11-25 custom method routes over legacy session, while 2026-only tasks/get returns -32601.
		$session_id  = $this->start_legacy_session( Schemas::V2025_11_25 );
		$legacy_echo = $this->post_legacy( $session_id, 'com.example/echo', array( 'value' => 'hi' ) );
		$this->assertSame( 200, $legacy_echo['status'] );
		$this->assertSame(
			'{"jsonrpc":"2.0","id":11,"result":{"version":"2025-11-25","value":"hi"}}',
			$this->normalize_json( $legacy_echo['json'] )
		);

		$legacy_tasks = $this->post_legacy( $session_id, 'tasks/get', array( 'taskId' => 'task-42' ) );
		$this->assertSame( 404, $legacy_tasks['status'] );
		$this->assertSame( -32601, json_decode( $legacy_tasks['json'], true )['error']['code'] );

		// 5. Removing an extension via capabilities filter turns its custom method into -32601.
		$withhold = static function ( array $capabilities ): array {
			unset( $capabilities['extensions']['com.example/echo'] );

			return $capabilities;
		};
		add_filter( 'mcp_adapter_server_capabilities', $withhold );
		try {
			$blocked = $this->post_modern( 'com.example/echo', array( 'value' => 'blocked' ) );
		} finally {
			remove_filter( 'mcp_adapter_server_capabilities', $withhold );
		}
		$this->assertSame( 404, $blocked['status'] );
		$this->assertSame( -32601, json_decode( $blocked['json'], true )['error']['code'] );
	}

	/**
	 * Extension protocol errors map code, message, data, and HTTP status; other WP_Errors stay -32603.
	 */
	public function test_extension_protocol_errors_preserve_code_data_and_http_status(): void {
		$ext = new TestExtension(
			'com.example/errors',
			array( Schemas::V2026_07_28, Schemas::V2025_11_25 ),
			null,
			array(
				'com.example/fail' => static function ( JSONRPCRequest $request ): WP_Error {
					$kind = $request->getParams()->kind ?? '';
					if ( 'missing_cap' === $kind ) {
						return McpExtensionError::missing_capability(
							(object) array( 'extensions' => (object) array( 'io.modelcontextprotocol/tasks' => new \stdClass() ) )
						);
					}
					if ( 'invalid_params' === $kind ) {
						return McpExtensionError::protocol_error( -32602, 'Unknown skill', array( 'uri' => 'skill://missing' ) );
					}
					if ( 'custom_code' === $kind ) {
						return McpExtensionError::protocol_error( -32023, 'NotFound', array( 'kind' => 'event' ) );
					}

					return new WP_Error( 'boom', 'Upstream failed' );
				},
			)
		);
		$this->assertTrue( $this->server->register_extension( $ext ) );

		$missing_cap = $this->post_modern( 'com.example/fail', array( 'kind' => 'missing_cap' ) );
		$this->assertSame( 400, $missing_cap['status'] );
		$this->assertSame(
			'{"jsonrpc":"2.0","id":10,"error":{"code":-32021,"message":"Missing required client capability","data":{"requiredCapabilities":{"extensions":{"io.modelcontextprotocol/tasks":{}}}}}}',
			$this->normalize_json( $missing_cap['json'] )
		);

		$invalid_2026 = $this->post_modern( 'com.example/fail', array( 'kind' => 'invalid_params' ) );
		$this->assertSame( 400, $invalid_2026['status'] );
		$this->assertSame(
			'{"jsonrpc":"2.0","id":10,"error":{"code":-32602,"message":"Unknown skill","data":{"uri":"skill://missing"}}}',
			$this->normalize_json( $invalid_2026['json'] )
		);

		$session_id   = $this->start_legacy_session( Schemas::V2025_11_25 );
		$invalid_2025 = $this->post_legacy( $session_id, 'com.example/fail', array( 'kind' => 'invalid_params' ) );
		$this->assertSame( 200, $invalid_2025['status'] );
		$this->assertSame( -32602, json_decode( $invalid_2025['json'], true )['error']['code'] );

		$custom_code = $this->post_modern( 'com.example/fail', array( 'kind' => 'custom_code' ) );
		$this->assertSame( 200, $custom_code['status'] );
		$this->assertSame(
			'{"jsonrpc":"2.0","id":10,"error":{"code":-32023,"message":"NotFound","data":{"kind":"event"}}}',
			$this->normalize_json( $custom_code['json'] )
		);

		$plain = $this->post_modern( 'com.example/fail', array( 'kind' => 'other' ) );
		$this->assertSame( 500, $plain['status'] );
		$this->assertSame(
			'{"jsonrpc":"2.0","id":10,"error":{"code":-32603,"message":"Internal error: Upstream failed"}}',
			$this->normalize_json( $plain['json'] )
		);
	}

	/**
	 * Extension notifications reject core notification names, dispatch only when offered,
	 * and answer HTTP 202 with observability logging on failure.
	 */
	public function test_extension_notifications_dispatch_when_offered_and_answer_202(): void {
		$received = array();
		$this->assertTrue( $this->server->register_extension( new TestExtension( 'com.example/notify', array( Schemas::V2026_07_28, Schemas::V2025_11_25 ) ) ) );
		$registry = $this->server->get_extension_registry();

		// Core notification names are rejected per served revision.
		$core_2026 = $registry->register_notification_handlers( 'com.example/notify', Schemas::V2026_07_28, array( 'notifications/cancelled' => '__return_null' ) );
		$this->assertWPError( $core_2026 );
		$this->assertSame( 'mcp_extension_core_notification_conflict', $core_2026->get_error_code() );

		$core_2025 = $registry->register_notification_handlers( 'com.example/notify', Schemas::V2025_11_25, array( 'notifications/initialized' => '__return_null' ) );
		$this->assertWPError( $core_2025 );
		$this->assertSame( 'mcp_extension_core_notification_conflict', $core_2025->get_error_code() );

		$this->assertTrue(
			$registry->register_notification_handlers(
				'com.example/notify',
				Schemas::V2026_07_28,
				array(
					'notifications/com.example/ping' => static function ( JSONRPCNotification $notification, McpRequestContext $context ) use ( &$received ): void {
						$received[] = array( $notification->getMethod(), $context->protocol_version(), $notification->getParams()->value ?? null );
					},
					'notifications/com.example/boom' => static function (): void {
						throw new \RuntimeException( 'notification exploded' );
					},
				)
			)
		);

		// Duplicate notification claim is rejected.
		$dup = $registry->register_notification_handlers( 'com.example/notify', Schemas::V2026_07_28, array( 'notifications/com.example/ping' => '__return_null' ) );
		$this->assertWPError( $dup );
		$this->assertSame( 'mcp_extension_duplicate_notification', $dup->get_error_code() );

		DummyObservabilityHandler::reset();

		// Dispatches when offered and answers 202 with empty body.
		$ok = $this->post_modern_notification( 'notifications/com.example/ping', array( 'value' => 'hello' ) );
		$this->assertSame( 202, $ok['status'] );
		$this->assertSame( 'null', $ok['json'] );
		$this->assertSame( array( array( 'notifications/com.example/ping', Schemas::V2026_07_28, 'hello' ) ), $received );

		// Handler failure still answers 202 and records observability error tagged with extension.
		$failed = $this->post_modern_notification( 'notifications/com.example/boom', array() );
		$this->assertSame( 202, $failed['status'] );
		$this->assertSame( 'null', $failed['json'] );
		$notif_events = array_values(
			array_filter(
				DummyObservabilityHandler::$events,
				static fn( array $event ): bool => 'mcp.notification' === $event['event']
			)
		);
		$this->assertCount( 2, $notif_events );
		$this->assertSame( 'com.example/notify', $notif_events[1]['tags']['extension'] );
		$this->assertSame( 'error', $notif_events[1]['tags']['status'] );
		$this->assertSame( 'notification exploded', $notif_events[1]['tags']['failure_reason'] );

		// Withholding the extension prevents dispatch and still returns 202.
		$withhold = static function ( array $capabilities ): array {
			unset( $capabilities['extensions']['com.example/notify'] );

			return $capabilities;
		};
		add_filter( 'mcp_adapter_server_capabilities', $withhold );
		try {
			$skipped = $this->post_modern_notification( 'notifications/com.example/ping', array( 'value' => 'ignored' ) );
		} finally {
			remove_filter( 'mcp_adapter_server_capabilities', $withhold );
		}
		$this->assertSame( 202, $skipped['status'] );
		$this->assertCount( 1, $received );
	}

	/**
	 * Extension resources gate resources/list and resources/read on offered_extensions();
	 * unoffered resource extensions hide app-only tools and strip owned tool _meta keys
	 * while preserving empty JSON objects on remaining fields.
	 */
	public function test_extension_resources_and_unoffered_tool_visibility_gating(): void {
		$dual_tool = McpTool::fromArray(
			array(
				'name'        => 'show-chart',
				'description' => 'Show chart',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => new \stdClass(),
				),
				'handler'     => static function (): array {
					return array( 'ok' => true );
				},
				'permission'  => '__return_true',
				'meta'        => array(
					'ui'   => array(
						'resourceUri' => 'ui://probe/chart.html',
						'visibility'  => array( 'model', 'app' ),
					),
					'keep' => new \stdClass(),
				),
			)
		);
		$only_ui_meta_tool = McpTool::fromArray(
			array(
				'name'        => 'simple-chart',
				'description' => 'Simple chart',
				'inputSchema' => array( 'type' => 'object' ),
				'handler'     => static function (): array {
					return array( 'ok' => true );
				},
				'permission'  => '__return_true',
				'meta'        => array(
					'ui/resourceUri' => 'ui://probe/chart.html',
				),
			)
		);
		$app_only_tool = McpTool::fromArray(
			array(
				'name'        => 'refresh-chart',
				'description' => 'App-only refresh',
				'inputSchema' => array( 'type' => 'object' ),
				'handler'     => static function (): array {
					return array( 'ok' => true );
				},
				'permission'  => '__return_true',
				'meta'        => array(
					'ui' => array(
						'resourceUri' => 'ui://probe/chart.html',
						'visibility'  => array( 'app' ),
					),
				),
			)
		);
		$core_resource = McpResource::fromArray(
			array(
				'uri'        => 'wordpress://core/readme',
				'name'       => 'readme',
				'handler'    => static function (): string {
					return 'core-doc';
				},
				'permission' => '__return_true',
			)
		);
		$ui_resource = McpResource::fromArray(
			array(
				'uri'        => 'ui://probe/chart.html',
				'name'       => 'chart',
				'mimeType'   => 'text/html;profile=mcp-app',
				'handler'    => static function (): array {
					return array(
						array(
							'uri'      => 'ui://probe/chart.html',
							'mimeType' => 'text/html;profile=mcp-app',
							'text'     => '<main>chart</main>',
						),
					);
				},
				'permission' => '__return_true',
			)
		);

		$server = $this->makeServer( array( $dual_tool, $only_ui_meta_tool, $app_only_tool ), array( $core_resource ) );
		$http   = new HttpRequestHandler( $server->create_transport_context() );

		// Baseline with no resource extension registered: tools/list leaves _meta untouched.
		$before = $this->post_modern_on( $http, 'tools/list', array() );
		$this->assertSame( 200, $before['status'] );
		$before_tools = json_decode( $before['json'], false )->result->tools;
		$this->assertCount( 3, $before_tools );
		$this->assertSame( 'ui://probe/chart.html', $before_tools[0]->_meta->ui->resourceUri );

		// Register Apps-like resource extension on 2026-07-28 and 2025-11-25.
		$apps_ext = new TestResourceExtension(
			'io.modelcontextprotocol/ui',
			array( Schemas::V2026_07_28, Schemas::V2025_11_25 ),
			array( $ui_resource ),
			array( 'ui', 'ui/resourceUri' ),
			static function ( array $tool ): ?array {
				$visibility = $tool['_meta']['ui']['visibility'] ?? null;
				if ( is_array( $visibility ) && ! in_array( 'model', $visibility, true ) ) {
					return null;
				}

				return $tool;
			}
		);
		$this->assertTrue( $server->register_extension( $apps_ext ) );

		// Offered on 2026-07-28: ui:// listed, readable (including scheme-folded UI://), and all 3 tools keep _meta.
		$list_offered = json_decode( $this->post_modern_on( $http, 'resources/list', array() )['json'], true );
		$this->assertSame( array( 'wordpress://core/readme', 'ui://probe/chart.html' ), array_column( $list_offered['result']['resources'], 'uri' ) );

		$read_offered = $this->post_modern_on(
			$http,
			'resources/read',
			array( 'uri' => 'UI://probe/chart.html' ),
			array( 'Mcp-Name' => 'UI://probe/chart.html' )
		);
		$this->assertSame( 200, $read_offered['status'] );
		$read_data = json_decode( $read_offered['json'], true );
		$this->assertSame( '<main>chart</main>', $read_data['result']['contents'][0]['text'] );
		$this->assertSame( 'text/html;profile=mcp-app', $read_data['result']['contents'][0]['mimeType'] );

		$tools_offered = json_decode( $this->post_modern_on( $http, 'tools/list', array() )['json'], true );
		$this->assertSame( array( 'show-chart', 'simple-chart', 'refresh-chart' ), array_column( $tools_offered['result']['tools'], 'name' ) );

		// Unoffered: withhold Apps via capabilities filter on 2026-07-28 and 2025-11-25.
		$withhold = static function ( array $capabilities ): array {
			unset( $capabilities['extensions']['io.modelcontextprotocol/ui'] );

			return $capabilities;
		};
		add_filter( 'mcp_adapter_server_capabilities', $withhold );
		try {
			$list_hidden = json_decode( $this->post_modern_on( $http, 'resources/list', array() )['json'], true );
			$read_2026   = $this->post_modern_on(
				$http,
				'resources/read',
				array( 'uri' => 'ui://probe/chart.html' ),
				array( 'Mcp-Name' => 'ui://probe/chart.html' )
			);
			$tools_hidden = $this->post_modern_on( $http, 'tools/list', array() );

			$session_id = $this->start_legacy_session_on( $http, Schemas::V2025_11_25 );
			$read_2025  = $this->post_legacy_on( $http, $session_id, 'resources/read', array( 'uri' => 'ui://probe/chart.html' ) );
		} finally {
			remove_filter( 'mcp_adapter_server_capabilities', $withhold );
		}

		// resources/list omits ui://, resources/read returns -32602 (2026) and -32002 (2025).
		$this->assertSame( array( 'wordpress://core/readme' ), array_column( $list_hidden['result']['resources'], 'uri' ) );
		$this->assertSame( 400, $read_2026['status'] );
		$this->assertSame( -32602, json_decode( $read_2026['json'], true )['error']['code'] );
		$this->assertSame( 404, $read_2025['status'] );
		$this->assertSame( -32002, json_decode( $read_2025['json'], true )['error']['code'] );

		// Also verify a resource with no projection for a served schema is rejected atomically.
		$bad_resource = McpResource::fromArray(
			array(
				'uri'        => 'ui://bad/view.html',
				'name'       => 'bad',
				'size'       => 'not-an-int',
				'handler'    => static function (): string {
					return '<p>bad</p>';
				},
				'permission' => '__return_true',
			)
		);
		$this->assertInstanceOf( McpResource::class, $bad_resource );
		$bad_result = $server->register_extension( new TestResourceExtension( 'com.example/bad-res', array( Schemas::V2026_07_28 ), array( $bad_resource ) ) );
		$this->assertWPError( $bad_result );
		$this->assertSame( 'mcp_extension_resource_unavailable', $bad_result->get_error_code() );

		// tools/list omits app-only refresh-chart, strips ui/ui/resourceUri, drops empty _meta, and keeps {} objects.
		$this->assertSame( 200, $tools_hidden['status'] );
		$hidden_tools = json_decode( $tools_hidden['json'], false )->result->tools;
		$this->assertCount( 2, $hidden_tools );
		$this->assertSame( 'show-chart', $hidden_tools[0]->name );
		$this->assertSame( '{"type":"object","properties":{}}', wp_json_encode( $hidden_tools[0]->inputSchema ) );
		$this->assertSame( '{"keep":{}}', wp_json_encode( $hidden_tools[0]->_meta ) );
		$this->assertSame( 'simple-chart', $hidden_tools[1]->name );
		$this->assertFalse( property_exists( $hidden_tools[1], '_meta' ) );
	}

	/**
	 * A faulty unoffered resource extension cannot break tools/list: an invalid modified tool
	 * falls back to the stripped original tool, and a throwing filter omits only that tool.
	 */
	public function test_faulty_unoffered_tool_filter_degrades_or_omits_without_breaking_tools_list(): void {
		$bad_modify_tool = McpTool::fromArray(
			array(
				'name'        => 'bad-modify',
				'description' => 'Triggers invalid tool return',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => new \stdClass(),
				),
				'handler'     => static function (): array {
					return array( 'ok' => true );
				},
				'permission'  => '__return_true',
				'meta'        => array(
					'ui'   => array( 'resourceUri' => 'ui://faulty/view.html' ),
					'keep' => new \stdClass(),
				),
			)
		);
		$throws_tool     = McpTool::fromArray(
			array(
				'name'        => 'throws-filter',
				'description' => 'Triggers exception in filter',
				'inputSchema' => array( 'type' => 'object' ),
				'handler'     => static function (): array {
					return array( 'ok' => true );
				},
				'permission'  => '__return_true',
				'meta'        => array(
					'ui' => array( 'visibility' => array( 'app' ) ),
				),
			)
		);
		$healthy_tool    = McpTool::fromArray(
			array(
				'name'        => 'healthy-tool',
				'description' => 'Unaffected tool',
				'inputSchema' => array( 'type' => 'object' ),
				'handler'     => static function (): array {
					return array( 'ok' => true );
				},
				'permission'  => '__return_true',
			)
		);

		$server = $this->makeServer( array( $bad_modify_tool, $throws_tool, $healthy_tool ) );
		$this->assertTrue(
			$server->register_extension(
				new TestResourceExtension(
					'com.example/faulty-ui',
					array( Schemas::V2026_07_28 ),
					array(),
					array( 'ui' ),
					static function ( array $tool ): ?array {
						if ( 'bad-modify' === $tool['name'] ) {
							return array( 'name' => 123 );
						}
						if ( 'throws-filter' === $tool['name'] ) {
							throw new \RuntimeException( 'broken filter' );
						}

						return $tool;
					},
					static function () {
						return null;
					}
				)
			)
		);

		$http     = new HttpRequestHandler( $server->create_transport_context() );
		$response = $this->post_modern_on( $http, 'tools/list', array() );

		$this->assertSame( 200, $response['status'] );
		$tools = json_decode( $response['json'], false )->result->tools;
		$this->assertCount( 2, $tools );
		$this->assertSame( 'bad-modify', $tools[0]->name );
		$this->assertSame( '{"type":"object","properties":{}}', wp_json_encode( $tools[0]->inputSchema ) );
		$this->assertSame( '{"keep":{}}', wp_json_encode( $tools[0]->_meta ) );
		$this->assertSame( 'healthy-tool', $tools[1]->name );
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
	 * Client extension support helpers require JSON objects, preserve settings across
	 * 2026-07-28 and 2025-11-25 sessions, and return defensive copies.
	 */
	public function test_client_extension_helpers_detect_objects_and_return_defensive_copies(): void {
		$captured = array();
		$record   = static function ( string $label, McpRequestContext $context ) use ( &$captured ): void {
			$ui_settings = $context->client_extension_settings( 'io.modelcontextprotocol/ui' );
			if ( null !== $ui_settings ) {
				$ui_settings->mutated = true;
			}

			$captured[ $label ] = array(
				'tasks'       => $context->client_supports_extension( 'io.modelcontextprotocol/tasks' ),
				'tasks_value' => $context->client_extension_settings( 'io.modelcontextprotocol/tasks' ),
				'ui'          => $context->client_supports_extension( 'io.modelcontextprotocol/ui' ),
				'ui_value'    => $context->client_extension_settings( 'io.modelcontextprotocol/ui' ),
				'bad'         => $context->client_supports_extension( 'com.example/bad' ),
				'bad_value'   => $context->client_extension_settings( 'com.example/bad' ),
				'absent'      => $context->client_supports_extension( 'com.example/absent' ),
			);
		};

		$this->assertTrue(
			$this->server->register_extension(
				new TestExtension(
					'com.example/probe',
					array( Schemas::V2026_07_28, Schemas::V2025_11_25 ),
					static function ( McpRequestContext $context ) use ( $record ): \stdClass {
						$record( $context->protocol_version() . ':settings', $context );

						return new \stdClass();
					},
					array(
						'com.example/check' => static function ( JSONRPCRequest $request, McpRequestContext $context ) use ( $record ): array {
							unset( $request );
							$record( $context->protocol_version() . ':followup', $context );

							return array( 'ok' => true );
						},
					)
				)
			)
		);

		$modern = $this->post_modern(
			'com.example/check',
			array(
				'_meta' => array(
					'io.modelcontextprotocol/clientCapabilities' => (object) array(
						'extensions' => (object) array(
							'io.modelcontextprotocol/tasks' => new \stdClass(),
							'io.modelcontextprotocol/ui'    => (object) array( 'mimeTypes' => array( 'text/html;profile=mcp-app' ) ),
						),
					),
				),
			)
		);
		$this->assertSame( 200, $modern['status'] );

		$init_raw = '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{"extensions":{"io.modelcontextprotocol/tasks":{},"io.modelcontextprotocol/ui":{"mimeTypes":["text/html;profile=mcp-app"]},"com.example/bad":[]}},"clientInfo":{"name":"legacy","version":"1"}}}';
		$init     = $this->http_post_raw( $init_raw );
		$this->assertSame( 200, $init['status'] );
		$session_id = $init['headers']['Mcp-Session-Id'];

		$followup = $this->post_legacy( $session_id, 'com.example/check', array() );
		$this->assertSame( 200, $followup['status'] );

		foreach ( array( '2026-07-28:followup', '2025-11-25:settings', '2025-11-25:followup' ) as $label ) {
			$this->assertTrue( $captured[ $label ]['tasks'], $label );
			$this->assertSame( '{}', wp_json_encode( $captured[ $label ]['tasks_value'] ), $label );
			$this->assertTrue( $captured[ $label ]['ui'], $label );
			$this->assertSame( '{"mimeTypes":["text/html;profile=mcp-app"]}', $this->normalize_json( (string) wp_json_encode( $captured[ $label ]['ui_value'] ) ), $label );
			$this->assertFalse( $captured[ $label ]['bad'], $label );
			$this->assertNull( $captured[ $label ]['bad_value'], $label );
			$this->assertFalse( $captured[ $label ]['absent'], $label );
		}
	}

	/**
	 * Tool-call interception runs on direct and ability-backed tools after permission
	 * checks and pre-filters, returns validated extension results through generic Result,
	 * emits -32021 when required, and skips execution when withheld.
	 */
	public function test_tool_call_interception_on_direct_and_ability_tools_with_extension_result_and_missing_capability(): void {
		$direct_runs      = 0;
		$result_filter_ok = 0;
		$captured_calls   = array();

		$direct_tool = McpTool::fromArray(
			array(
				'name'        => 'sync-or-task',
				'description' => 'Direct tool that can run synchronously or as a task.',
				'inputSchema' => array(
					'type'       => 'object',
					'properties' => array( 'value' => array( 'type' => 'string' ) ),
				),
				'handler'     => static function ( array $args ) use ( &$direct_runs ): array {
					++$direct_runs;

					return array( 'echo' => $args['value'] ?? '' );
				},
				'permission'  => static fn(): bool => true,
			)
		);
		$task_only   = McpTool::fromArray(
			array(
				'name'        => 'task-only',
				'description' => 'Direct tool that requires Tasks extension.',
				'inputSchema' => array( 'type' => 'object' ),
				'handler'     => static function () use ( &$direct_runs ): array {
					++$direct_runs;

					return array( 'unexpected' => true );
				},
				'permission'  => static fn(): bool => true,
			)
		);
		$denied_tool = McpTool::fromArray(
			array(
				'name'        => 'denied-tool',
				'description' => 'Permission-denied tool.',
				'inputSchema' => array( 'type' => 'object' ),
				'handler'     => static fn(): array => array( 'ok' => true ),
				'permission'  => static fn(): bool => false,
			)
		);

		$server = $this->makeServer( array( $direct_tool, $task_only, $denied_tool, 'test/always-allowed' ) );
		$http   = new HttpRequestHandler( $server->create_transport_context() );

		$this->assertTrue(
			$server->register_extension(
				new TestToolCallExtension(
					'io.modelcontextprotocol/tasks',
					array( Schemas::V2026_07_28 ),
					array( 'tools/call' => array( 'task' ) ),
					static function ( McpToolCallInterception $call ) use ( &$captured_calls ) {
						$captured_calls[] = array(
							'name'              => $call->tool_name(),
							'is_ability_backed' => $call->is_ability_backed(),
							'arguments'         => $call->arguments(),
							'request_method'    => $call->request()->getMethod(),
							'supports_tasks'    => $call->context()->client_supports_extension( 'io.modelcontextprotocol/tasks' ),
							'tool_instance'     => $call->tool() instanceof McpTool,
						);

						if ( 'task-only' === $call->tool_name() && ! $call->context()->client_supports_extension( 'io.modelcontextprotocol/tasks' ) ) {
							return McpExtensionError::missing_capability(
								(object) array(
									'extensions' => (object) array(
										'io.modelcontextprotocol/tasks' => new \stdClass(),
									),
								),
								'Tasks extension is required for task-only.'
							);
						}

						if ( ! $call->context()->client_supports_extension( 'io.modelcontextprotocol/tasks' ) ) {
							return null;
						}

						return array(
							'resultType' => 'task',
							'taskId'     => 'task-' . $call->tool_name(),
							'status'     => 'working',
						);
					},
					static function ( string $method, array $result ) {
						if ( 'tools/call' === $method && isset( $result['taskId'], $result['status'] ) ) {
							return true;
						}

						return new WP_Error( 'invalid_task_result', 'Task result missing required fields.' );
					}
				)
			)
		);

		$pre_filter    = static function ( $args, string $tool_name ) {
			if ( 'sync-or-task' === $tool_name && is_array( $args ) ) {
				if ( 'block' === ( $args['value'] ?? null ) ) {
					return new WP_Error( 'blocked', 'Blocked by pre-filter' );
				}
				$args['pre_filtered'] = 'yes';
			}

			return $args;
		};
		$result_filter = static function ( $result ) use ( &$result_filter_ok ) {
			++$result_filter_ok;

			return $result;
		};

		add_filter( 'mcp_adapter_pre_tool_call', $pre_filter, 10, 2 );
		add_filter( 'mcp_adapter_tool_call_result', $result_filter, 10, 1 );
		try {
			$with_tasks_meta = array(
				'io.modelcontextprotocol/clientCapabilities' => (object) array(
					'extensions' => (object) array(
						'io.modelcontextprotocol/tasks' => new \stdClass(),
					),
				),
			);

			// 1. Direct tool intercepted with CreateTaskResult (no content, no ttlMs/cacheScope, serverInfo added).
			$direct_task = $this->post_modern_on(
				$http,
				'tools/call',
				array(
					'name'      => 'sync-or-task',
					'arguments' => array( 'value' => 'hello' ),
					'_meta'     => $with_tasks_meta,
				),
				array( 'Mcp-Name' => 'sync-or-task' )
			);
			$this->assertSame( 200, $direct_task['status'] );
			$this->assertSame(
				'{"jsonrpc":"2.0","id":10,"result":{"resultType":"task","taskId":"task-sync-or-task","status":"working","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Srv","version":"0.0.1"}}}}',
				$this->normalize_json( $direct_task['json'] )
			);
			$this->assertSame( 0, $direct_runs );
			$this->assertSame( 0, $result_filter_ok );

			// 2. Ability-backed tool intercepted with CreateTaskResult.
			$ability_task = $this->post_modern_on(
				$http,
				'tools/call',
				array(
					'name'      => 'test-always-allowed',
					'arguments' => new \stdClass(),
					'_meta'     => $with_tasks_meta,
				),
				array( 'Mcp-Name' => 'test-always-allowed' )
			);
			$this->assertSame( 200, $ability_task['status'] );
			$this->assertSame(
				'{"jsonrpc":"2.0","id":10,"result":{"resultType":"task","taskId":"task-test-always-allowed","status":"working","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Srv","version":"0.0.1"}}}}',
				$this->normalize_json( $ability_task['json'] )
			);

			// 3. Client without Tasks calling task-only tool receives -32021 with HTTP 400.
			$missing_cap = $this->post_modern_on(
				$http,
				'tools/call',
				array(
					'name'      => 'task-only',
					'arguments' => new \stdClass(),
				),
				array( 'Mcp-Name' => 'task-only' )
			);
			$this->assertSame( 400, $missing_cap['status'] );
			$this->assertSame(
				'{"jsonrpc":"2.0","id":10,"error":{"code":-32021,"message":"Tasks extension is required for task-only.","data":{"requiredCapabilities":{"extensions":{"io.modelcontextprotocol/tasks":{}}}}}}',
				$this->normalize_json( $missing_cap['json'] )
			);
			$this->assertSame( 0, $direct_runs );

			// 4. Client without Tasks calling ordinary tool falls back to normal execution.
			$sync_run = $this->post_modern_on(
				$http,
				'tools/call',
				array(
					'name'      => 'sync-or-task',
					'arguments' => array( 'value' => 'sync' ),
				),
				array( 'Mcp-Name' => 'sync-or-task' )
			);
			$this->assertSame( 200, $sync_run['status'] );
			$sync_decoded = json_decode( $sync_run['json'], true, 512, JSON_THROW_ON_ERROR );
			$this->assertSame( 'complete', $sync_decoded['result']['resultType'] );
			$this->assertSame( array( 'echo' => 'sync' ), $sync_decoded['result']['structuredContent'] );
			$this->assertSame( 1, $direct_runs );
			$this->assertSame( 1, $result_filter_ok );

			// 5. Permission denied and pre-filter WP_Error stop before the interceptor runs.
			$calls_before_guards = count( $captured_calls );
			$denied              = $this->post_modern_on(
				$http,
				'tools/call',
				array(
					'name'      => 'denied-tool',
					'arguments' => new \stdClass(),
					'_meta'     => $with_tasks_meta,
				),
				array( 'Mcp-Name' => 'denied-tool' )
			);
			$this->assertSame( 200, $denied['status'] );
			$blocked = $this->post_modern_on(
				$http,
				'tools/call',
				array(
					'name'      => 'sync-or-task',
					'arguments' => array( 'value' => 'block' ),
					'_meta'     => $with_tasks_meta,
				),
				array( 'Mcp-Name' => 'sync-or-task' )
			);
			$this->assertSame( 200, $blocked['status'] );
			$this->assertSame( $calls_before_guards, count( $captured_calls ) );

			// 6. Withholding the extension via mcp_adapter_server_capabilities skips interception entirely.
			$withhold = static function ( array $capabilities ): array {
				unset( $capabilities['extensions']['io.modelcontextprotocol/tasks'] );

				return $capabilities;
			};
			add_filter( 'mcp_adapter_server_capabilities', $withhold );
			try {
				$when_withheld = $this->post_modern_on(
					$http,
					'tools/call',
					array(
						'name'      => 'sync-or-task',
						'arguments' => array( 'value' => 'no-ext' ),
						'_meta'     => $with_tasks_meta,
					),
					array( 'Mcp-Name' => 'sync-or-task' )
				);
			} finally {
				remove_filter( 'mcp_adapter_server_capabilities', $withhold );
			}
			$this->assertSame( 200, $when_withheld['status'] );
			$this->assertSame( 2, $direct_runs );
			$this->assertSame( $calls_before_guards, count( $captured_calls ) );
		} finally {
			remove_filter( 'mcp_adapter_pre_tool_call', $pre_filter, 10 );
			remove_filter( 'mcp_adapter_tool_call_result', $result_filter, 10 );
		}

		// Verify McpToolCallInterception carried distinct tool metadata and post-pre-filter args on both paths.
		$this->assertSame( 'sync-or-task', $captured_calls[0]['name'] );
		$this->assertFalse( $captured_calls[0]['is_ability_backed'] );
		$this->assertSame(
			array(
				'value'        => 'hello',
				'pre_filtered' => 'yes',
			),
			$captured_calls[0]['arguments']
		);
		$this->assertSame( 'tools/call', $captured_calls[0]['request_method'] );
		$this->assertTrue( $captured_calls[0]['supports_tasks'] );
		$this->assertTrue( $captured_calls[0]['tool_instance'] );

		$this->assertSame( 'test-always-allowed', $captured_calls[1]['name'] );
		$this->assertTrue( $captured_calls[1]['is_ability_backed'] );
		$this->assertTrue( $captured_calls[1]['supports_tasks'] );
	}

	/**
	 * Tool-call interception refuses results for undeclared clients, invalid results,
	 * undeclared resultTypes, and non-protocol WP_Errors with -32603 and observability,
	 * and registration rejects invalid, core, or duplicate resultTypes atomically.
	 */
	public function test_tool_call_interception_enforces_client_support_validation_and_declared_result_types(): void {
		$mode = 'undeclared_client';
		$tool = McpTool::fromArray(
			array(
				'name'        => 'guard-tool',
				'description' => 'Tool for interception guard tests.',
				'inputSchema' => array( 'type' => 'object' ),
				'handler'     => static fn(): array => array( 'ok' => true ),
				'permission'  => static fn(): bool => true,
			)
		);

		$server = $this->makeServer( array( $tool ) );
		$http   = new HttpRequestHandler( $server->create_transport_context() );

		// Registration validation: core resultType and invalid shapes fail atomically.
		$core_err = $server->register_extension(
			new TestToolCallExtension(
				'com.example/core-conflict',
				array( Schemas::V2026_07_28 ),
				array( 'tools/call' => array( 'complete' ) )
			)
		);
		$this->assertWPError( $core_err );
		$this->assertSame( 'mcp_extension_core_result_type_conflict', $core_err->get_error_code() );

		$invalid_err = $server->register_extension(
			new TestToolCallExtension(
				'com.example/invalid-types',
				array( Schemas::V2026_07_28 ),
				array( 'tools/call' => array() )
			)
		);
		$this->assertWPError( $invalid_err );
		$this->assertSame( 'mcp_extension_invalid_result_types', $invalid_err->get_error_code() );

		$this->assertTrue(
			$server->register_extension(
				new TestToolCallExtension(
					'io.modelcontextprotocol/tasks',
					array( Schemas::V2026_07_28 ),
					array( 'tools/call' => array( 'task' ) ),
					static function () use ( &$mode ) {
						if ( 'undeclared_client' === $mode ) {
							return array(
								'resultType' => 'task',
								'taskId'     => 't-1',
							);
						}
						if ( 'invalid_result' === $mode ) {
							return array( 'resultType' => 'task' );
						}
						if ( 'undeclared_type' === $mode ) {
							return array(
								'resultType' => 'other',
								'taskId'     => 't-1',
							);
						}

						return new WP_Error( 'plain_failure', 'Unexpected internal failure.' );
					},
					static function ( string $method, array $result ) {
						unset( $method );

						return isset( $result['taskId'] ) ? true : new WP_Error( 'missing_task_id', 'Missing taskId.' );
					}
				)
			)
		);

		// Duplicate resultType on same protocol version and method is rejected atomically.
		$dup_err = $server->register_extension(
			new TestToolCallExtension(
				'com.example/dup-task',
				array( Schemas::V2026_07_28 ),
				array( 'tools/call' => array( 'task' ) )
			)
		);
		$this->assertWPError( $dup_err );
		$this->assertSame( 'mcp_extension_duplicate_result_type', $dup_err->get_error_code() );

		$with_tasks = array(
			'io.modelcontextprotocol/clientCapabilities' => (object) array(
				'extensions' => (object) array(
					'io.modelcontextprotocol/tasks' => new \stdClass(),
				),
			),
		);

		$cases = array(
			array(
				'mode'            => 'undeclared_client',
				'meta'            => array(),
				'expected_reason' => 'client_extension_not_declared',
			),
			array(
				'mode'            => 'invalid_result',
				'meta'            => $with_tasks,
				'expected_reason' => 'missing_task_id',
			),
			array(
				'mode'            => 'undeclared_type',
				'meta'            => $with_tasks,
				'expected_reason' => 'undeclared_result_type',
			),
			array(
				'mode'            => 'plain_error',
				'meta'            => $with_tasks,
				'expected_reason' => 'plain_failure',
			),
		);

		foreach ( $cases as $case ) {
			DummyObservabilityHandler::reset();
			$mode   = $case['mode'];
			$params = array(
				'name'      => 'guard-tool',
				'arguments' => new \stdClass(),
			);
			if ( array() !== $case['meta'] ) {
				$params['_meta'] = $case['meta'];
			}

			$response = $this->post_modern_on( $http, 'tools/call', $params, array( 'Mcp-Name' => 'guard-tool' ) );
			$this->assertSame( 500, $response['status'], $case['mode'] );
			$decoded = json_decode( $response['json'], true, 512, JSON_THROW_ON_ERROR );
			$this->assertSame( -32603, $decoded['error']['code'], $case['mode'] );

			$events = array_values(
				array_filter(
					DummyObservabilityHandler::$events,
					static fn( array $event ): bool => 'mcp.extension.tool_call_interception' === $event['event']
				)
			);
			$this->assertCount( 1, $events, $case['mode'] );
			$this->assertSame( $case['expected_reason'], $events[0]['tags']['failure_reason'], $case['mode'] );
		}
	}

	/**
	 * All three list filters receive McpRequestContext as a fourth argument while
	 * preserving 1-argument and 3-argument callbacks on both revisions.
	 */
	public function test_list_filters_pass_request_context_as_fourth_arg_preserving_legacy_callbacks(): void {
		$tool     = McpTool::fromArray(
			array(
				'name'        => 'ui-tool',
				'description' => 'Tool enriched when client supports Apps.',
				'inputSchema' => array( 'type' => 'object' ),
				'handler'     => static fn(): array => array( 'ok' => true ),
				'permission'  => static fn(): bool => true,
			)
		);
		$resource = McpResource::fromArray(
			array(
				'uri'        => 'docs://readme',
				'name'       => 'Readme',
				'mimeType'   => 'text/plain',
				'handler'    => static fn(): string => 'hi',
				'permission' => static fn(): bool => true,
			)
		);
		$prompt   = McpPrompt::fromArray(
			array(
				'name'        => 'greet',
				'description' => 'Greeting prompt',
				'handler'     => static fn(): array => array( 'text' => 'hello' ),
				'permission'  => static fn(): bool => true,
			)
		);

		$server = $this->makeServer( array( $tool ), array( $resource ), array( $prompt ) );
		$http   = new HttpRequestHandler( $server->create_transport_context() );

		$seen = array(
			'one_arg'   => 0,
			'three_arg' => 0,
			'contexts'  => array(),
		);

		$tools_one = static function ( array $items ) use ( &$seen ): array {
			++$seen['one_arg'];

			return $items;
		};
		$tools_3   = static function ( array $items, McpServer $srv, \WP\McpSchema\Schema $schema ) use ( &$seen ): array {
			unset( $srv, $schema );
			++$seen['three_arg'];

			return $items;
		};
		$tools_4   = static function ( array $items, McpServer $srv, \WP\McpSchema\Schema $schema, McpRequestContext $context ) use ( &$seen ): array {
			unset( $srv );
			$seen['contexts']['tools'][] = $context->protocol_version();
			if ( ! $context->client_supports_extension( 'io.modelcontextprotocol/ui' ) ) {
				return $items;
			}

			return array_map(
				static function ( Tool $record ) use ( $schema ): Tool {
					$raw        = json_decode( (string) wp_json_encode( $record ), false, 512, JSON_THROW_ON_ERROR );
					$raw->_meta = (object) array( 'ui' => (object) array( 'resourceUri' => 'ui://app/panel' ) );

					return $schema->fromValue( Tool::class, $raw );
				},
				$items
			);
		};
		$res_4     = static function ( array $items, McpServer $srv, \WP\McpSchema\Schema $schema, McpRequestContext $context ) use ( &$seen ): array {
			unset( $srv, $schema );
			$seen['contexts']['resources'][] = $context->protocol_version();

			return $items;
		};
		$prompts_4 = static function ( array $items, McpServer $srv, \WP\McpSchema\Schema $schema, McpRequestContext $context ) use ( &$seen ): array {
			unset( $srv, $schema );
			$seen['contexts']['prompts'][] = $context->protocol_version();

			return $items;
		};

		add_filter( 'mcp_adapter_tools_list', $tools_one, 10, 1 );
		add_filter( 'mcp_adapter_tools_list', $tools_3, 10, 3 );
		add_filter( 'mcp_adapter_tools_list', $tools_4, 10, 4 );
		add_filter( 'mcp_adapter_resources_list', $res_4, 10, 4 );
		add_filter( 'mcp_adapter_prompts_list', $prompts_4, 10, 4 );
		try {
			$plain_tools = $this->post_modern_on( $http, 'tools/list', array() );
			$this->assertSame( 200, $plain_tools['status'] );
			$plain_decoded = json_decode( $plain_tools['json'], true, 512, JSON_THROW_ON_ERROR );
			$this->assertArrayNotHasKey( '_meta', $plain_decoded['result']['tools'][0] );

			$ui_tools = $this->post_modern_on(
				$http,
				'tools/list',
				array(
					'_meta' => array(
						'io.modelcontextprotocol/clientCapabilities' => (object) array(
							'extensions' => (object) array(
								'io.modelcontextprotocol/ui' => new \stdClass(),
							),
						),
					),
				)
			);
			$this->assertSame( 200, $ui_tools['status'] );
			$ui_decoded = json_decode( $ui_tools['json'], true, 512, JSON_THROW_ON_ERROR );
			$this->assertSame(
				array( 'ui' => array( 'resourceUri' => 'ui://app/panel' ) ),
				$ui_decoded['result']['tools'][0]['_meta']
			);

			$this->assertSame( 200, $this->post_modern_on( $http, 'resources/list', array() )['status'] );
			$this->assertSame( 200, $this->post_modern_on( $http, 'prompts/list', array() )['status'] );

			$session_id = $this->start_legacy_session_on( $http, Schemas::V2025_11_25 );
			$this->assertSame( 200, $this->post_legacy_on( $http, $session_id, 'tools/list', array() )['status'] );
			$this->assertSame( 200, $this->post_legacy_on( $http, $session_id, 'resources/list', array() )['status'] );
			$this->assertSame( 200, $this->post_legacy_on( $http, $session_id, 'prompts/list', array() )['status'] );
		} finally {
			remove_filter( 'mcp_adapter_tools_list', $tools_one, 10 );
			remove_filter( 'mcp_adapter_tools_list', $tools_3, 10 );
			remove_filter( 'mcp_adapter_tools_list', $tools_4, 10 );
			remove_filter( 'mcp_adapter_resources_list', $res_4, 10 );
			remove_filter( 'mcp_adapter_prompts_list', $prompts_4, 10 );
		}

		$this->assertSame( 3, $seen['one_arg'] );
		$this->assertSame( 3, $seen['three_arg'] );
		$this->assertSame( array( '2026-07-28', '2026-07-28', '2025-11-25' ), $seen['contexts']['tools'] );
		$this->assertSame( array( '2026-07-28', '2025-11-25' ), $seen['contexts']['resources'] );
		$this->assertSame( array( '2026-07-28', '2025-11-25' ), $seen['contexts']['prompts'] );
	}

	/**
	 * Custom methods declaring an Mcp-Name parameter enforce the header on 2026-07-28 HTTP
	 * only when the owning extension is offered, and invalid declarations fail atomically.
	 */
	public function test_name_param_extension_validates_mcp_name_header_on_2026_only(): void {
		$invalid = $this->server->register_extension(
			new TestToolCallExtension(
				'com.example/bad-name-param',
				array( Schemas::V2026_07_28 ),
				array(),
				null,
				null,
				null,
				array(
					'tasks/get' => static fn(): array => array( 'status' => 'working' ),
				),
				array( 'tasks/get' => '' )
			)
		);
		$this->assertWPError( $invalid );
		$this->assertSame( 'mcp_extension_invalid_name_param', $invalid->get_error_code() );

		$this->assertTrue(
			$this->server->register_extension(
				new TestToolCallExtension(
					'io.modelcontextprotocol/tasks',
					array( Schemas::V2026_07_28 ),
					array(),
					null,
					null,
					null,
					array(
						'tasks/get' => static function ( JSONRPCRequest $request ): array {
							$params = $request->getParams();
							$id     = $params instanceof \stdClass ? ( $params->taskId ?? '' ) : '';

							return array(
								'taskId' => $id,
								'status' => 'working',
							);
						},
					),
					array( 'tasks/get' => 'taskId' )
				)
			)
		);

		$missing_header = $this->post_modern( 'tasks/get', array( 'taskId' => 'task-42' ) );
		$this->assertSame( 400, $missing_header['status'] );
		$this->assertSame( -32020, json_decode( $missing_header['json'], true, 512, JSON_THROW_ON_ERROR )['error']['code'] );

		$wrong_header = $this->post_modern( 'tasks/get', array( 'taskId' => 'task-42' ), array( 'Mcp-Name' => 'task-99' ) );
		$this->assertSame( 400, $wrong_header['status'] );
		$this->assertSame( -32020, json_decode( $wrong_header['json'], true, 512, JSON_THROW_ON_ERROR )['error']['code'] );

		$matching_header = $this->post_modern( 'tasks/get', array( 'taskId' => 'task-42' ), array( 'Mcp-Name' => 'task-42' ) );
		$this->assertSame( 200, $matching_header['status'] );
		$this->assertSame(
			'{"jsonrpc":"2.0","id":10,"result":{"taskId":"task-42","status":"working","resultType":"complete","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Srv","version":"0.0.1"}}}}',
			$this->normalize_json( $matching_header['json'] )
		);

		$base64_header = $this->post_modern(
			'tasks/get',
			array( 'taskId' => 'task-42' ),
			array( 'Mcp-Name' => '=?base64?' . base64_encode( 'task-42' ) . '?=' )
		);
		$this->assertSame( 200, $base64_header['status'] );

		// When withheld, return -32601 Method not found rather than leaking via -32020 Header mismatch.
		$withhold = static function ( array $capabilities ): array {
			unset( $capabilities['extensions']['io.modelcontextprotocol/tasks'] );

			return $capabilities;
		};
		add_filter( 'mcp_adapter_server_capabilities', $withhold );
		try {
			$when_withheld = $this->post_modern( 'tasks/get', array( 'taskId' => 'task-42' ) );
		} finally {
			remove_filter( 'mcp_adapter_server_capabilities', $withhold );
		}
		$this->assertSame( 404, $when_withheld['status'] );
		$this->assertSame( -32601, json_decode( $when_withheld['json'], true, 512, JSON_THROW_ON_ERROR )['error']['code'] );
	}

	/**
	 * Send one 2026-07-28 JSON-RPC request to the default test server.
	 *
	 * @param string                $method  Method name.
	 * @param array<string, mixed>  $params  Request parameters.
	 * @param array<string, string> $headers Additional headers.
	 *
	 * @return array{status: int, headers: array<string, string>, json: string}
	 */
	private function post_modern( string $method, array $params, array $headers = array() ): array {
		return $this->post_modern_on( $this->http, $method, $params, $headers );
	}

	/**
	 * Send one 2026-07-28 JSON-RPC request to a specific HTTP handler.
	 *
	 * @param \WP\MCP\Transport\Infrastructure\HttpRequestHandler $http    HTTP handler.
	 * @param string                                              $method  Method name.
	 * @param array<string, mixed>                                $params  Request parameters.
	 * @param array<string, string>                               $headers Additional headers.
	 *
	 * @return array{status: int, headers: array<string, string>, json: string}
	 */
	private function post_modern_on( HttpRequestHandler $http, string $method, array $params, array $headers = array() ): array {
		$params['_meta'] = array_merge(
			array(
				'io.modelcontextprotocol/protocolVersion'    => Schemas::V2026_07_28,
				'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
				'io.modelcontextprotocol/clientInfo'         => array(
					'name'    => 'modern',
					'version' => '1',
				),
			),
			is_array( $params['_meta'] ?? null ) ? $params['_meta'] : array()
		);

		return $this->http_post_raw_on(
			$http,
			(string) wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 10,
					'method'  => $method,
					'params'  => $params,
				)
			),
			array_merge(
				array(
					'MCP-Protocol-Version' => Schemas::V2026_07_28,
					'Mcp-Method'           => $method,
				),
				$headers
			)
		);
	}

	/**
	 * Send one 2026-07-28 JSON-RPC notification to the default test server.
	 *
	 * @param string               $method Notification method name.
	 * @param array<string, mixed> $params Notification parameters.
	 *
	 * @return array{status: int, headers: array<string, string>, json: string}
	 */
	private function post_modern_notification( string $method, array $params ): array {
		$params['_meta'] = array(
			'io.modelcontextprotocol/protocolVersion'    => Schemas::V2026_07_28,
			'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
			'io.modelcontextprotocol/clientInfo'         => array(
				'name'    => 'modern',
				'version' => '1',
			),
		);

		return $this->http_post_raw(
			(string) wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'method'  => $method,
					'params'  => $params,
				)
			),
			array(
				'MCP-Protocol-Version' => Schemas::V2026_07_28,
				'Mcp-Method'           => $method,
			)
		);
	}

	/**
	 * Start a legacy HTTP session and return its Mcp-Session-Id.
	 */
	private function start_legacy_session( string $protocol_version ): string {
		return $this->start_legacy_session_on( $this->http, $protocol_version );
	}

	/**
	 * Start a legacy HTTP session on a specific HTTP handler and return its Mcp-Session-Id.
	 */
	private function start_legacy_session_on( HttpRequestHandler $http, string $protocol_version ): string {
		$response = $this->http_post_raw_on(
			$http,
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

		return $response['headers']['Mcp-Session-Id'];
	}

	/**
	 * Send one legacy 2025-11-25 JSON-RPC request in an established session.
	 *
	 * @param string               $session_id Session ID.
	 * @param string               $method     Method name.
	 * @param array<string, mixed> $params     Request parameters.
	 *
	 * @return array{status: int, headers: array<string, string>, json: string}
	 */
	private function post_legacy( string $session_id, string $method, array $params ): array {
		return $this->post_legacy_on( $this->http, $session_id, $method, $params );
	}

	/**
	 * Send one legacy 2025-11-25 JSON-RPC request on a specific HTTP handler.
	 *
	 * @param \WP\MCP\Transport\Infrastructure\HttpRequestHandler $http       HTTP handler.
	 * @param string                                              $session_id Session ID.
	 * @param string                                              $method     Method name.
	 * @param array<string, mixed>                                $params     Request parameters.
	 *
	 * @return array{status: int, headers: array<string, string>, json: string}
	 */
	private function post_legacy_on( HttpRequestHandler $http, string $session_id, string $method, array $params ): array {
		return $this->http_post_raw_on(
			$http,
			(string) wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => 11,
					'method'  => $method,
					'params'  => array() === $params ? new \stdClass() : $params,
				)
			),
			array(
				'MCP-Protocol-Version' => Schemas::V2025_11_25,
				'Mcp-Session-Id'       => $session_id,
			)
		);
	}

	/** Re-encode JSON without escaped slashes for exact literal assertions. */
	private function normalize_json( string $json ): string {
		return (string) wp_json_encode( json_decode( $json, false, 512, JSON_THROW_ON_ERROR ), JSON_UNESCAPED_SLASHES );
	}

	/**
	 * @param array<string, string> $headers Request headers.
	 *
	 * @return array{status: int, headers: array<string, string>, json: string}
	 */
	private function http_post_raw( string $raw, array $headers = array() ): array {
		return $this->http_post_raw_on( $this->http, $raw, $headers );
	}

	/**
	 * @param \WP\MCP\Transport\Infrastructure\HttpRequestHandler $http    HTTP handler.
	 * @param string                                              $raw     Raw JSON body.
	 * @param array<string, string>                               $headers Request headers.
	 *
	 * @return array{status: int, headers: array<string, string>, json: string}
	 */
	private function http_post_raw_on( HttpRequestHandler $http, string $raw, array $headers = array() ): array {
		$request = new WP_REST_Request( 'POST', '/mcp' );
		$request->set_body( $raw );
		$request->set_header( 'Content-Type', 'application/json' );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}

		$response = $http->handle_request( new HttpRequestContext( $request ) );

		return array(
			'status'  => $response->get_status(),
			'headers' => $response->get_headers(),
			'json'    => (string) wp_json_encode( $response->get_data() ),
		);
	}
}
