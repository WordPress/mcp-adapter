<?php
/**
 * Per-server registry of MCP protocol extensions.
 *
 * @package McpAdapter
 */

declare( strict_types=1 );

namespace WP\MCP\Extensions;

use WP\MCP\Core\McpRequestContext;
use WP\MCP\Core\McpServer;
use WP\MCP\Core\McpServerCapabilities;
use WP\MCP\Extensions\Contracts\McpExtensionInterface;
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
	 * The server that owns this registry.
	 *
	 * @var \WP\MCP\Core\McpServer
	 */
	private McpServer $server;

	/**
	 * Registered extensions with the protocol versions read at registration.
	 *
	 * @var array<string, array{extension: \WP\MCP\Extensions\Contracts\McpExtensionInterface, protocol_versions: list<string>}>
	 */
	private array $extensions = array();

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
	 * @param \WP\MCP\Core\McpServer $server The server that owns this registry.
	 */
	public function __construct( McpServer $server ) {
		$this->server = $server;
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
		$id                = get_class( $extension );
		$protocol_versions = array();
		try {
			$id                = $extension->get_id();
			$protocol_versions = $extension->get_protocol_versions();
			$error             = $this->validate( $extension, $id, $protocol_versions );
		} catch ( \Throwable $throwable ) {
			$error = new WP_Error(
				'mcp_extension_exception',
				sprintf( 'Extension "%s" threw during registration: %s', $id, $throwable->getMessage() )
			);
		}

		if ( $error instanceof WP_Error ) {
			$this->record( $id, 'failed', array( 'failure_reason' => $error->get_error_code() ) );

			return $error;
		}

		/** @var list<string> $protocol_versions */
		$this->extensions[ $id ] = array(
			'extension'         => $extension,
			'protocol_versions' => $protocol_versions,
		);
		$this->cached_context    = null;
		$this->record( $id, 'success' );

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
	 * Validate one extension before registration.
	 *
	 * @param \WP\MCP\Extensions\Contracts\McpExtensionInterface $extension         Extension to validate.
	 * @param string                                              $id                Extension identifier.
	 * @param mixed                                               $protocol_versions Declared protocol versions.
	 *
	 * @return \WP_Error|null Error, or null when the extension is valid.
	 */
	private function validate( McpExtensionInterface $extension, string $id, $protocol_versions ): ?WP_Error {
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

		foreach ( $protocol_versions as $protocol_version ) {
			if ( ! is_string( $protocol_version ) || '' === $protocol_version ) {
				return new WP_Error(
					'mcp_extension_invalid_protocol_versions',
					sprintf( 'Extension "%s" must list protocol versions as non-empty strings.', $id )
				);
			}

			// Capability-only extensions for now: the adapter does not route extension methods yet.
			if ( array() !== $extension->get_request_handlers( $protocol_version ) ) {
				return new WP_Error(
					'mcp_extension_request_handlers_unsupported',
					sprintf( 'Extension "%s" returns request handlers for "%s". Extension request routing is not available yet.', $id, $protocol_version )
				);
			}
		}

		return null;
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
