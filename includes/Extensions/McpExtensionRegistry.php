<?php
/**
 * Per-server registry of MCP protocol extensions.
 *
 * @package McpAdapter
 */

declare( strict_types=1 );

namespace WP\MCP\Extensions;

use WP\MCP\Core\McpComponentRegistry;
use WP\MCP\Core\McpRequestContext;
use WP\MCP\Core\McpServer;
use WP\MCP\Core\McpServerCapabilities;
use WP\MCP\Core\McpVersionNegotiator;
use WP\MCP\Domain\Resources\McpResource;
use WP\MCP\Domain\Utils\McpValidator;
use WP\MCP\Extensions\Contracts\McpExtensionInterface;
use WP\MCP\Extensions\Contracts\McpNameParamExtensionInterface;
use WP\MCP\Extensions\Contracts\McpResourceExtensionInterface;
use WP\MCP\Extensions\Contracts\McpToolCallExtensionInterface;
use WP_Error;

/**
 * Holds the extensions registered on one server and decides which ones the
 * server offers on a request.
 *
 * @internal
 * @since n.e.x.t
 */
final class McpExtensionRegistry {

	/**
	 * Extension identifier rule: `_meta` key rules with a mandatory prefix and a
	 * non-empty name.
	 *
	 * @see https://modelcontextprotocol.io/specification/2026-07-28/basic/index#_meta
	 */
	private const ID_PATTERN = '#^[A-Za-z](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\.[A-Za-z](?:[A-Za-z0-9-]*[A-Za-z0-9])?)*/[A-Za-z0-9](?:[A-Za-z0-9._-]*[A-Za-z0-9])?$#D';

	/**
	 * Core MCP `resultType` values that extensions cannot claim.
	 *
	 * @var list<string>
	 */
	// phpcs:ignore SlevomatCodingStandard.Classes.DisallowMultiConstantDefinition -- False positive on array() commas.
	private const CORE_RESULT_TYPES = array( 'complete', 'input_required' );

	/**
	 * The server that owns this registry.
	 *
	 * @var \WP\MCP\Core\McpServer
	 */
	private McpServer $server;

	/**
	 * Component registry used to register extension-owned resources.
	 *
	 * @var \WP\MCP\Core\McpComponentRegistry|null
	 */
	private ?McpComponentRegistry $component_registry;

	/**
	 * Registered extensions with the protocol versions read at registration.
	 *
	 * @var array<string, array{extension: \WP\MCP\Extensions\Contracts\McpExtensionInterface, protocol_versions: list<string>}>
	 */
	private array $extensions = array();

	/**
	 * Registered custom request handlers keyed by negotiated protocol version and method name.
	 *
	 * @var array<string, array<string, array{extension_id: string, handler: callable}>>
	 */
	private array $request_handlers = array();

	/**
	 * Registered custom notification handlers keyed by negotiated protocol version and method name.
	 *
	 * @var array<string, array<string, array{extension_id: string, handler: callable}>>
	 */
	private array $notification_handlers = array();

	/**
	 * Scheme-folded resource URI to owning extension identifier.
	 *
	 * @var array<string, string>
	 */
	private array $resource_owners = array();

	/**
	 * Top-level tool `_meta` key to owning extension identifier.
	 *
	 * @var array<string, string>
	 */
	private array $tool_meta_key_owners = array();

	/**
	 * Registered resource extensions and their owned tool `_meta` keys, in registration order.
	 *
	 * @var array<string, array{extension: \WP\MCP\Extensions\Contracts\McpResourceExtensionInterface, tool_meta_keys: list<string>}>
	 */
	private array $resource_extensions = array();

	/**
	 * Registered tool-call extensions and their declared result types per method, in registration order.
	 *
	 * @var array<string, array{extension: \WP\MCP\Extensions\Contracts\McpToolCallExtensionInterface, result_types: array<string, list<string>>}>
	 */
	private array $tool_call_extensions = array();

	/**
	 * Result-type owner map keyed by negotiated protocol version, method name, and resultType.
	 *
	 * @var array<string, array<string, array<string, string>>>
	 */
	private array $result_type_owners = array();

	/**
	 * Declared `Mcp-Name` parameter names keyed by negotiated protocol version and custom request method.
	 *
	 * @var array<string, array<string, array{extension_id: string, param: string}>>
	 */
	private array $request_name_params = array();

	/**
	 * Request context of the cached capabilities.
	 *
	 * @var \WP\MCP\Core\McpRequestContext|null
	 */
	private ?McpRequestContext $cached_context = null;

	/**
	 * Capabilities built for the cached request context.
	 *
	 * @var array<string, mixed>
	 */
	private array $cached_capabilities = array();

	/**
	 * Constructor.
	 *
	 * @param \WP\MCP\Core\McpServer                 $server             The server that owns this registry.
	 * @param \WP\MCP\Core\McpComponentRegistry|null $component_registry Component registry for extension resources.
	 */
	public function __construct( McpServer $server, ?McpComponentRegistry $component_registry = null ) {
		$this->server             = $server;
		$this->component_registry = $component_registry;
	}

	/**
	 * Validate and register one extension.
	 *
	 * Registration is atomic: an extension that fails validation adds nothing.
	 * Each attempt is recorded through the server's observability handler.
	 *
	 * @param \WP\MCP\Extensions\Contracts\McpExtensionInterface $extension Extension to register.
	 *
	 * @return true|\WP_Error True on success, WP_Error when validation fails.
	 */
	public function register( McpExtensionInterface $extension ) {
		$id        = get_class( $extension );
		$validated = null;
		try {
			$id        = $extension->get_id();
			$validated = $this->validate( $extension, $id, $extension->get_protocol_versions() );
		} catch ( \Throwable $throwable ) {
			$validated = new WP_Error(
				'mcp_extension_exception',
				sprintf( 'Extension "%s" threw during registration: %s', $id, $throwable->getMessage() )
			);
		}

		if ( $validated instanceof WP_Error ) {
			$this->record( $id, 'failed', array( 'failure_reason' => $validated->get_error_code() ) );

			return $validated;
		}

		if ( array() !== $validated['resources'] && null !== $this->component_registry ) {
			$this->component_registry->register_resources( $validated['resources'] );
		}

		$this->extensions[ $id ] = array(
			'extension'         => $extension,
			'protocol_versions' => $validated['protocol_versions'],
		);

		foreach ( $validated['request_handlers'] as $protocol_version => $handlers ) {
			foreach ( $handlers as $method => $handler ) {
				$this->request_handlers[ $protocol_version ][ $method ] = array(
					'extension_id' => $id,
					'handler'      => $handler,
				);
			}
		}

		if ( $extension instanceof McpResourceExtensionInterface ) {
			foreach ( $validated['folded_resource_uris'] as $folded_uri ) {
				$this->resource_owners[ $folded_uri ] = $id;
			}
			foreach ( $validated['tool_meta_keys'] as $meta_key ) {
				$this->tool_meta_key_owners[ $meta_key ] = $id;
			}
			$this->resource_extensions[ $id ] = array(
				'extension'      => $extension,
				'tool_meta_keys' => $validated['tool_meta_keys'],
			);
		}

		if ( $extension instanceof McpToolCallExtensionInterface ) {
			$this->tool_call_extensions[ $id ] = array(
				'extension'    => $extension,
				'result_types' => $validated['result_types'],
			);
			foreach ( $validated['protocol_versions'] as $protocol_version ) {
				foreach ( $validated['result_types'] as $method => $types ) {
					foreach ( $types as $result_type ) {
						$this->result_type_owners[ $protocol_version ][ $method ][ $result_type ] = $id;
					}
				}
			}
		}

		foreach ( $validated['request_name_params'] as $protocol_version => $methods ) {
			foreach ( $methods as $method => $param_name ) {
				$this->request_name_params[ $protocol_version ][ $method ] = array(
					'extension_id' => $id,
					'param'        => $param_name,
				);
			}
		}

		$this->cached_context = null;
		$this->record( $id, 'success' );

		return true;
	}

	/**
	 * Register custom notification handlers for an already-registered extension.
	 *
	 * Rejects core notification names of the schema serving `$protocol_version`
	 * and duplicate claims on the same server and protocol version.
	 *
	 * @internal
	 * @since n.e.x.t
	 *
	 * @param string                  $extension_id     Registered extension identifier.
	 * @param string                  $protocol_version Negotiated protocol version.
	 * @param array<string, callable> $handlers         Notification method name to handler.
	 *
	 * @return true|\WP_Error True on success, WP_Error when validation fails.
	 */
	public function register_notification_handlers( string $extension_id, string $protocol_version, array $handlers ) {
		if ( ! isset( $this->extensions[ $extension_id ] ) ) {
			return new WP_Error(
				'mcp_extension_not_registered',
				sprintf( 'Extension "%s" is not registered on server "%s".', $extension_id, $this->server->get_server_id() )
			);
		}

		if ( ! in_array( $protocol_version, $this->extensions[ $extension_id ]['protocol_versions'], true ) ) {
			return new WP_Error(
				'mcp_extension_invalid_protocol_versions',
				sprintf( 'Extension "%s" is not registered for protocol version "%s".', $extension_id, $protocol_version )
			);
		}

		$schema = $this->schema_for_protocol_version( $protocol_version );
		foreach ( $handlers as $method => $handler ) {
			if ( ! is_string( $method ) || '' === $method || ! is_callable( $handler ) ) {
				return new WP_Error(
					'mcp_extension_invalid_notification_handlers',
					sprintf( 'Extension "%s" must map non-empty notification method names to callables for "%s".', $extension_id, $protocol_version )
				);
			}

			if ( null !== $schema && $schema->allowsClientNotification( $method ) ) {
				return new WP_Error(
					'mcp_extension_core_notification_conflict',
					sprintf( 'Extension "%s" cannot register core MCP notification "%s" for protocol version "%s".', $extension_id, $method, $protocol_version )
				);
			}

			if ( isset( $this->notification_handlers[ $protocol_version ][ $method ] ) ) {
				return new WP_Error(
					'mcp_extension_duplicate_notification',
					sprintf(
						'Notification "%s" for protocol version "%s" is already registered by extension "%s".',
						$method,
						$protocol_version,
						$this->notification_handlers[ $protocol_version ][ $method ]['extension_id']
					)
				);
			}
		}

		foreach ( $handlers as $method => $handler ) {
			$this->notification_handlers[ $protocol_version ][ $method ] = array(
				'extension_id' => $extension_id,
				'handler'      => $handler,
			);
		}

		return true;
	}

	/**
	 * Get the server capabilities for one request, built once per request.
	 *
	 * @param \WP\MCP\Core\McpRequestContext $context Exact request context.
	 *
	 * @return array<string, mixed> Logical `ServerCapabilities` data.
	 */
	public function capabilities( McpRequestContext $context ): array {
		if ( $this->cached_context === $context ) {
			return $this->cached_capabilities;
		}

		$settings                  = $this->settings_for( $context );
		$withheld                  = array_values( array_diff( array_keys( $this->extensions ), array_keys( $settings ) ) );
		$capabilities              = McpServerCapabilities::build( $this->server, $context, $settings, $withheld );
		$this->cached_context      = $context;
		$this->cached_capabilities = $capabilities;

		return $capabilities;
	}

	/**
	 * Get the registered extensions the server offers on one request.
	 *
	 * An extension is offered when it is defined for the negotiated protocol
	 * version, its settings are not null, and its entry is still in the
	 * filtered `capabilities.extensions`. The capabilities builder removes a
	 * filter entry for any other registered extension, so this is the same set
	 * the capabilities advertise.
	 *
	 * @param \WP\MCP\Core\McpRequestContext $context Exact request context.
	 *
	 * @return array<string, \stdClass> Extension identifier to advertised settings.
	 */
	public function offered( McpRequestContext $context ): array {
		$advertised = $this->capabilities( $context )['extensions'] ?? array();
		$advertised = $advertised instanceof \stdClass ? get_object_vars( $advertised ) : $advertised;
		$offered    = array();
		foreach ( array_keys( $this->extensions ) as $id ) {
			if ( ! is_array( $advertised ) || ! isset( $advertised[ $id ] ) || ! $advertised[ $id ] instanceof \stdClass ) {
				continue;
			}

			$offered[ $id ] = $advertised[ $id ];
		}

		return $offered;
	}

	/**
	 * Resolve a custom request handler when its owning extension is offered on this request.
	 *
	 * @since n.e.x.t
	 *
	 * @param string                         $method  Requested method name.
	 * @param \WP\MCP\Core\McpRequestContext $context Exact request context.
	 *
	 * @return array{extension_id: string, handler: callable}|null Handler entry, or null when not registered or not offered.
	 */
	public function resolve_request_handler( string $method, McpRequestContext $context ): ?array {
		$entry = $this->request_handlers[ $context->protocol_version() ][ $method ] ?? null;
		if ( null === $entry ) {
			return null;
		}

		$offered = $this->offered( $context );

		return isset( $offered[ $entry['extension_id'] ] ) ? $entry : null;
	}

	/**
	 * Resolve a custom notification handler when its owning extension is offered on this request.
	 *
	 * @since n.e.x.t
	 *
	 * @param string                         $method  Notification method name.
	 * @param \WP\MCP\Core\McpRequestContext $context Exact request context.
	 *
	 * @return array{extension_id: string, handler: callable}|null Handler entry, or null when not registered or not offered.
	 */
	public function resolve_notification_handler( string $method, McpRequestContext $context ): ?array {
		$entry = $this->notification_handlers[ $context->protocol_version() ][ $method ] ?? null;
		if ( null === $entry ) {
			return null;
		}

		$offered = $this->offered( $context );

		return isset( $offered[ $entry['extension_id'] ] ) ? $entry : null;
	}

	/**
	 * Whether any registered extension owns server resources.
	 *
	 * @since n.e.x.t
	 */
	public function has_resource_owners(): bool {
		return array() !== $this->resource_owners;
	}

	/**
	 * Get the extension identifier that owns a resource URI, or null for core resources.
	 *
	 * @since n.e.x.t
	 *
	 * @param string $uri Resource URI.
	 *
	 * @return string|null Owning extension identifier, or null when not extension-owned.
	 */
	public function resource_owner( string $uri ): ?string {
		return $this->resource_owners[ McpValidator::fold_uri_scheme( $uri ) ] ?? null;
	}

	/**
	 * Get registered resource extensions that are not offered on this request.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP\MCP\Core\McpRequestContext $context Exact request context.
	 *
	 * @return list<array{extension: \WP\MCP\Extensions\Contracts\McpResourceExtensionInterface, tool_meta_keys: list<string>}>
	 */
	public function unoffered_resource_extensions( McpRequestContext $context ): array {
		if ( array() === $this->resource_extensions ) {
			return array();
		}

		$offered   = $this->offered( $context );
		$unoffered = array();
		foreach ( $this->resource_extensions as $id => $entry ) {
			if ( isset( $offered[ $id ] ) ) {
				continue;
			}

			$unoffered[] = $entry;
		}

		return $unoffered;
	}

	/**
	 * Get registered tool-call extensions offered on this request, in registration order.
	 *
	 * @since n.e.x.t
	 *
	 * @param \WP\MCP\Core\McpRequestContext $context Exact request context.
	 *
	 * @return list<array{extension_id: string, extension: \WP\MCP\Extensions\Contracts\McpToolCallExtensionInterface, result_types: list<string>}>
	 */
	public function offered_tool_call_extensions( McpRequestContext $context ): array {
		if ( array() === $this->tool_call_extensions ) {
			return array();
		}

		$offered    = $this->offered( $context );
		$extensions = array();
		foreach ( $this->tool_call_extensions as $id => $entry ) {
			if ( ! isset( $offered[ $id ] ) ) {
				continue;
			}

			$extensions[] = array(
				'extension_id' => $id,
				'extension'    => $entry['extension'],
				'result_types' => $entry['result_types']['tools/call'] ?? array(),
			);
		}

		return $extensions;
	}

	/**
	 * Resolve the offered extension that owns a custom `resultType` for a method on this request.
	 *
	 * @since n.e.x.t
	 *
	 * @param string                         $method      MCP method name (for example `'tools/call'`).
	 * @param string                         $result_type Result type discriminator value.
	 * @param \WP\MCP\Core\McpRequestContext $context     Exact request context.
	 *
	 * @return string|null Owning extension identifier when offered on this request, or null otherwise.
	 */
	public function resolve_offered_result_type_owner( string $method, string $result_type, McpRequestContext $context ): ?string {
		$owner = $this->result_type_owners[ $context->protocol_version() ][ $method ][ $result_type ] ?? null;
		if ( null === $owner ) {
			return null;
		}

		$offered = $this->offered( $context );

		return isset( $offered[ $owner ] ) ? $owner : null;
	}

	/**
	 * Resolve the declared `Mcp-Name` parameter name for a custom request method when its owner is offered.
	 *
	 * @since n.e.x.t
	 *
	 * @param string                         $method  Custom request method name.
	 * @param \WP\MCP\Core\McpRequestContext $context Exact request context.
	 *
	 * @return string|null Top-level parameter name mirrored in `Mcp-Name`, or null when none applies.
	 */
	public function resolve_request_name_param( string $method, McpRequestContext $context ): ?string {
		$entry = $this->request_name_params[ $context->protocol_version() ][ $method ] ?? null;
		if ( null === $entry ) {
			return null;
		}

		$offered = $this->offered( $context );

		return isset( $offered[ $entry['extension_id'] ] ) ? $entry['param'] : null;
	}

	/**
	 * Collect the settings of each extension defined for the negotiated version.
	 *
	 * @param \WP\MCP\Core\McpRequestContext $context Exact request context.
	 *
	 * @return array<string, \stdClass> Extension identifier to settings, in registration order.
	 */
	private function settings_for( McpRequestContext $context ): array {
		$settings = array();
		foreach ( $this->extensions as $id => $entry ) {
			if ( ! in_array( $context->protocol_version(), $entry['protocol_versions'], true ) ) {
				continue;
			}

			try {
				$value = $entry['extension']->get_settings( $context );
			} catch ( \Throwable $throwable ) {
				$this->server->get_error_handler()->log(
					'Extension settings threw, extension not advertised for this request',
					array(
						'extension_id' => $id,
						'error'        => $throwable->getMessage(),
					),
					'warning'
				);
				continue;
			}

			if ( null === $value ) {
				continue;
			}

			$settings[ $id ] = $value;
		}

		return $settings;
	}

	/**
	 * Validate one extension before mutating registry state.
	 *
	 * @param \WP\MCP\Extensions\Contracts\McpExtensionInterface $extension         Extension to validate.
	 * @param string                                              $id                Extension identifier.
	 * @param mixed                                               $protocol_versions Declared protocol versions.
	 *
	 * @return array{
	 *   protocol_versions: list<string>,
	 *   request_handlers: array<string, array<string, callable>>,
	 *   resources: list<\WP\MCP\Domain\Resources\McpResource>,
	 *   folded_resource_uris: list<string>,
	 *   tool_meta_keys: list<string>,
	 *   result_types: array<string, list<string>>,
	 *   request_name_params: array<string, array<string, string>>
	 * }|\WP_Error Validated registration data, or WP_Error when validation fails.
	 */
	private function validate( McpExtensionInterface $extension, string $id, $protocol_versions ) {
		if ( 1 !== preg_match( self::ID_PATTERN, $id ) ) {
			return new WP_Error(
				'mcp_extension_invalid_id',
				sprintf( 'Extension identifier "%s" must be "{vendor-prefix}/{extension-name}", for example "com.example/my-extension".', $id )
			);
		}

		if ( isset( $this->extensions[ $id ] ) ) {
			return new WP_Error(
				'mcp_extension_duplicate_id',
				sprintf( 'Extension "%s" is already registered on server "%s".', $id, $this->server->get_server_id() )
			);
		}

		if ( ! is_array( $protocol_versions ) || array() === $protocol_versions || array_values( $protocol_versions ) !== $protocol_versions ) {
			return new WP_Error(
				'mcp_extension_invalid_protocol_versions',
				sprintf( 'Extension "%s" must list at least one protocol version.', $id )
			);
		}

		$unique_versions = array();
		foreach ( $protocol_versions as $protocol_version ) {
			if ( ! is_string( $protocol_version ) || '' === $protocol_version ) {
				return new WP_Error(
					'mcp_extension_invalid_protocol_versions',
					sprintf( 'Extension "%s" must list protocol versions as non-empty strings.', $id )
				);
			}
			if ( in_array( $protocol_version, $unique_versions, true ) ) {
				continue;
			}

			$unique_versions[] = $protocol_version;
		}

		$request_handlers = $this->validate_request_handlers( $extension, $id, $unique_versions );
		if ( $request_handlers instanceof WP_Error ) {
			return $request_handlers;
		}

		$resources            = array();
		$folded_resource_uris = array();
		$tool_meta_keys       = array();

		if ( $extension instanceof McpResourceExtensionInterface ) {
			$validated_resources = $this->validate_resource_extension( $extension, $id, $unique_versions );
			if ( $validated_resources instanceof WP_Error ) {
				return $validated_resources;
			}

			$resources            = $validated_resources['resources'];
			$folded_resource_uris = $validated_resources['folded_resource_uris'];
			$tool_meta_keys       = $validated_resources['tool_meta_keys'];
		}

		$result_types = array();
		if ( $extension instanceof McpToolCallExtensionInterface ) {
			$validated_result_types = $this->validate_result_types( $id, $unique_versions, $extension->get_result_types() );
			if ( $validated_result_types instanceof WP_Error ) {
				return $validated_result_types;
			}

			$result_types = $validated_result_types;
		}

		$request_name_params = array();
		if ( $extension instanceof McpNameParamExtensionInterface ) {
			$validated_name_params = $this->validate_name_params( $extension, $id, $request_handlers );
			if ( $validated_name_params instanceof WP_Error ) {
				return $validated_name_params;
			}

			$request_name_params = $validated_name_params;
		}

		return array(
			'protocol_versions'    => $unique_versions,
			'request_handlers'     => $request_handlers,
			'resources'            => $resources,
			'folded_resource_uris' => $folded_resource_uris,
			'tool_meta_keys'       => $tool_meta_keys,
			'result_types'         => $result_types,
			'request_name_params'  => $request_name_params,
		);
	}

	/**
	 * Validate an extension's custom request handlers per served revision.
	 *
	 * @param \WP\MCP\Extensions\Contracts\McpExtensionInterface $extension         Extension to validate.
	 * @param string                                              $id                Extension identifier.
	 * @param list<string>                                        $protocol_versions Unique protocol versions.
	 *
	 * @return array<string, array<string, callable>>|\WP_Error
	 */
	private function validate_request_handlers( McpExtensionInterface $extension, string $id, array $protocol_versions ) {
		$validated = array();
		foreach ( $protocol_versions as $protocol_version ) {
			$handlers = $extension->get_request_handlers( $protocol_version );
			$schema   = $this->schema_for_protocol_version( $protocol_version );
			foreach ( $handlers as $method => $handler ) {
				if ( ! is_string( $method ) || '' === $method || ! is_callable( $handler ) ) {
					return new WP_Error(
						'mcp_extension_invalid_request_handlers',
						sprintf( 'Extension "%s" must map non-empty request method names to callables for "%s".', $id, $protocol_version )
					);
				}

				if ( null !== $schema && $schema->allowsClientRequest( $method ) ) {
					return new WP_Error(
						'mcp_extension_core_method_conflict',
						sprintf( 'Extension "%s" cannot register core MCP request method "%s" for protocol version "%s".', $id, $method, $protocol_version )
					);
				}

				if ( isset( $this->request_handlers[ $protocol_version ][ $method ] ) ) {
					return new WP_Error(
						'mcp_extension_duplicate_method',
						sprintf(
							'Method "%s" for protocol version "%s" is already registered by extension "%s".',
							$method,
							$protocol_version,
							$this->request_handlers[ $protocol_version ][ $method ]['extension_id']
						)
					);
				}

				$validated[ $protocol_version ][ $method ] = $handler;
			}
		}

		return $validated;
	}

	/**
	 * Validate an extension's resources and owned tool `_meta` keys.
	 *
	 * @param \WP\MCP\Extensions\Contracts\McpResourceExtensionInterface $extension         Resource extension to validate.
	 * @param string                                                      $id                Extension identifier.
	 * @param list<string>                                                $protocol_versions Unique protocol versions.
	 *
	 * @return array{
	 *   resources: list<\WP\MCP\Domain\Resources\McpResource>,
	 *   folded_resource_uris: list<string>,
	 *   tool_meta_keys: list<string>
	 * }|\WP_Error
	 */
	private function validate_resource_extension( McpResourceExtensionInterface $extension, string $id, array $protocol_versions ) {
		return $this->validate_resource_payloads(
			$id,
			$protocol_versions,
			$extension->get_resources(),
			$extension->get_tool_meta_keys()
		);
	}

	/**
	 * Validate raw resources and tool `_meta` keys returned by a resource extension.
	 *
	 * Accepts mixed values so defensive runtime checks run against third-party
	 * implementations that do not match the PHPDoc contract.
	 *
	 * @param string       $id                Extension identifier.
	 * @param list<string> $protocol_versions Unique protocol versions.
	 * @param mixed        $resources         Resources returned by `get_resources()`.
	 * @param mixed        $tool_meta_keys    Keys returned by `get_tool_meta_keys()`.
	 *
	 * @return array{
	 *   resources: list<\WP\MCP\Domain\Resources\McpResource>,
	 *   folded_resource_uris: list<string>,
	 *   tool_meta_keys: list<string>
	 * }|\WP_Error
	 */
	private function validate_resource_payloads( string $id, array $protocol_versions, $resources, $tool_meta_keys ) {
		if ( ! is_array( $resources ) || array_values( $resources ) !== $resources ) {
			return new WP_Error(
				'mcp_extension_invalid_resources',
				sprintf( 'Extension "%s" must return a list of McpResource instances.', $id )
			);
		}

		if ( array() !== $resources && null === $this->component_registry ) {
			return new WP_Error(
				'mcp_extension_component_registry_unavailable',
				sprintf( 'Extension "%s" cannot register resources because the server component registry is unavailable.', $id )
			);
		}

		$required_schemas = array();
		foreach ( $protocol_versions as $protocol_version ) {
			$schema = $this->schema_for_protocol_version( $protocol_version );
			if ( null === $schema ) {
				continue;
			}

			$required_schemas[ $schema->version() ] = $schema;
		}

		$seen_uris            = array();
		$folded_resource_uris = array();
		$validated_resources  = array();
		foreach ( $resources as $resource ) {
			if ( ! $resource instanceof McpResource ) {
				return new WP_Error(
					'mcp_extension_invalid_resources',
					sprintf( 'Extension "%s" must return only McpResource instances from get_resources().', $id )
				);
			}

			$uri    = $resource->get_uri();
			$folded = McpValidator::fold_uri_scheme( $uri );
			if ( isset( $seen_uris[ $folded ] ) ) {
				return new WP_Error(
					'mcp_extension_duplicate_resource_uri',
					sprintf( 'Extension "%s" declares duplicate resource URI "%s".', $id, $uri )
				);
			}
			$seen_uris[ $folded ] = true;

			if ( null !== $this->server->get_mcp_resource( $uri ) ) {
				return new WP_Error(
					'mcp_extension_resource_uri_conflict',
					sprintf( 'Resource URI "%s" from extension "%s" is already registered on server "%s".', $uri, $id, $this->server->get_server_id() )
				);
			}

			if ( array() !== $required_schemas ) {
				foreach ( $required_schemas as $schema_version => $schema ) {
					if ( ! $resource->is_available_for( $schema ) ) {
						return new WP_Error(
							'mcp_extension_resource_unavailable',
							sprintf( 'Resource "%s" from extension "%s" has no valid projection for schema "%s".', $uri, $id, $schema_version )
						);
					}
				}
			} else {
				$has_any = false;
				foreach ( McpVersionNegotiator::SUPPORTED_PROTOCOL_VERSIONS as $revision ) {
					if ( $resource->is_available_for( $this->server->get_schemas()->forVersion( $revision ) ) ) {
						$has_any = true;
						break;
					}
				}
				if ( ! $has_any ) {
					return new WP_Error(
						'mcp_extension_resource_unavailable',
						sprintf( 'Resource "%s" from extension "%s" has no valid projection for any supported schema.', $uri, $id )
					);
				}
			}

			$validated_resources[]  = $resource;
			$folded_resource_uris[] = $folded;
		}

		if ( ! is_array( $tool_meta_keys ) || array_values( $tool_meta_keys ) !== $tool_meta_keys ) {
			return new WP_Error(
				'mcp_extension_invalid_tool_meta_keys',
				sprintf( 'Extension "%s" must return a list of non-empty string tool _meta keys.', $id )
			);
		}

		$unique_keys = array();
		foreach ( $tool_meta_keys as $key ) {
			if ( ! is_string( $key ) || '' === $key ) {
				return new WP_Error(
					'mcp_extension_invalid_tool_meta_keys',
					sprintf( 'Extension "%s" must return non-empty strings from get_tool_meta_keys().', $id )
				);
			}
			if ( isset( $this->tool_meta_key_owners[ $key ] ) ) {
				return new WP_Error(
					'mcp_extension_tool_meta_key_conflict',
					sprintf(
						'Tool _meta key "%s" from extension "%s" is already owned by extension "%s".',
						$key,
						$id,
						$this->tool_meta_key_owners[ $key ]
					)
				);
			}
			if ( in_array( $key, $unique_keys, true ) ) {
				continue;
			}

			$unique_keys[] = $key;
		}

		return array(
			'resources'            => $validated_resources,
			'folded_resource_uris' => $folded_resource_uris,
			'tool_meta_keys'       => $unique_keys,
		);
	}

	/**
	 * Validate result types declared by a tool-call extension.
	 *
	 * Accepts mixed input so defensive runtime checks run against third-party
	 * implementations that do not match the PHPDoc contract.
	 *
	 * @param string       $id                Extension identifier.
	 * @param list<string> $protocol_versions Unique protocol versions.
	 * @param mixed        $result_types      Raw map returned by `get_result_types()`.
	 *
	 * @return array<string, list<string>>|\WP_Error
	 */
	private function validate_result_types( string $id, array $protocol_versions, $result_types ) {
		if ( ! is_array( $result_types ) ) {
			return new WP_Error(
				'mcp_extension_invalid_result_types',
				sprintf( 'Extension "%s" must return an array mapping method names to lists of resultType strings.', $id )
			);
		}

		$validated = array();
		foreach ( $result_types as $method => $types ) {
			if ( ! is_string( $method ) || '' === $method || ! is_array( $types ) || array() === $types || array_values( $types ) !== $types ) {
				return new WP_Error(
					'mcp_extension_invalid_result_types',
					sprintf( 'Extension "%s" must map non-empty method names to non-empty lists of resultType strings.', $id )
				);
			}

			$unique_types = array();
			foreach ( $types as $result_type ) {
				if ( ! is_string( $result_type ) || '' === $result_type ) {
					return new WP_Error(
						'mcp_extension_invalid_result_types',
						sprintf( 'Extension "%s" must list non-empty string resultType values for "%s".', $id, $method )
					);
				}

				if ( in_array( $result_type, self::CORE_RESULT_TYPES, true ) ) {
					return new WP_Error(
						'mcp_extension_core_result_type_conflict',
						sprintf( 'Extension "%s" cannot declare core resultType "%s" for "%s".', $id, $result_type, $method )
					);
				}

				foreach ( $protocol_versions as $protocol_version ) {
					if ( isset( $this->result_type_owners[ $protocol_version ][ $method ][ $result_type ] ) ) {
						return new WP_Error(
							'mcp_extension_duplicate_result_type',
							sprintf(
								'Result type "%s" for "%s" on protocol version "%s" is already declared by extension "%s".',
								$result_type,
								$method,
								$protocol_version,
								$this->result_type_owners[ $protocol_version ][ $method ][ $result_type ]
							)
						);
					}
				}

				if ( in_array( $result_type, $unique_types, true ) ) {
					continue;
				}

				$unique_types[] = $result_type;
			}

			$validated[ $method ] = $unique_types;
		}

		return $validated;
	}

	/**
	 * Validate optional `Mcp-Name` parameter declarations for an extension's custom request methods.
	 *
	 * @param \WP\MCP\Extensions\Contracts\McpNameParamExtensionInterface $extension        Extension declaring name params.
	 * @param string                                                       $id               Extension identifier.
	 * @param array<string, array<string, callable>>                       $request_handlers Validated handlers keyed by protocol version and method.
	 *
	 * @return array<string, array<string, string>>|\WP_Error
	 */
	private function validate_name_params( McpNameParamExtensionInterface $extension, string $id, array $request_handlers ) {
		$validated = array();
		$resolved  = array();
		foreach ( $request_handlers as $protocol_version => $handlers ) {
			foreach ( array_keys( $handlers ) as $method ) {
				if ( ! array_key_exists( $method, $resolved ) ) {
					$param = $extension->get_name_param( $method );
					if ( '' === $param ) {
						return new WP_Error(
							'mcp_extension_invalid_name_param',
							sprintf( 'Extension "%s" must return a non-empty parameter name or null from get_name_param() for "%s".', $id, $method )
						);
					}
					$resolved[ $method ] = $param;
				}

				if ( null === $resolved[ $method ] ) {
					continue;
				}

				$validated[ $protocol_version ][ $method ] = $resolved[ $method ];
			}
		}

		return $validated;
	}

	/**
	 * Resolve the schema catalog that serves one negotiated protocol version, if supported.
	 *
	 * @param string $protocol_version Negotiated protocol version.
	 *
	 * @return \WP\McpSchema\Schema|null Schema catalog, or null for an unsupported version.
	 */
	private function schema_for_protocol_version( string $protocol_version ): ?\WP\McpSchema\Schema {
		$schema_version = McpVersionNegotiator::schema_version_for( $protocol_version );
		if ( ! McpVersionNegotiator::is_supported( $schema_version ) ) {
			return null;
		}

		return $this->server->get_schemas()->forVersion( $schema_version );
	}

	/**
	 * Record one registration attempt.
	 *
	 * @param string               $id     Extension identifier.
	 * @param string               $status Registration status ('success' or 'failed').
	 * @param array<string, mixed> $extra  Extra event data.
	 */
	private function record( string $id, string $status, array $extra = array() ): void {
		$this->server->get_observability_handler()->record_event(
			'mcp.extension.registration',
			array_merge(
				array(
					'status'       => $status,
					'extension_id' => $id,
					'server_id'    => $this->server->get_server_id(),
				),
				$extra
			)
		);
	}
}
