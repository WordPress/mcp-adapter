<?php
/**
 * Protocol error helper for MCP extension handlers.
 *
 * @package McpAdapter
 */

declare( strict_types=1 );

namespace WP\MCP\Extensions;

use WP\MCP\Infrastructure\ErrorHandling\McpErrorFactory;
use WP_Error;

/**
 * Builds `WP_Error` values that map to explicit JSON-RPC protocol errors.
 *
 * Extension handlers return `WP_Error` on failure. Errors built with this
 * helper are mapped through {@see McpErrorFactory::create_error_response()}
 * with their exact integer code and optional `data`. Any other `WP_Error`
 * returned by extension code becomes an internal error (`-32603`).
 *
 * The adapter passes the integer code through without policing it. Per the MCP
 * specification, codes `-32020` through `-32099` are reserved for codes defined
 * in the negotiated core schema (for example `-32020`, `-32021`, `-32022`), and
 * third-party extensions should use codes outside `-32768..-32000`.
 *
 * @experimental This class may change or be removed in a minor release.
 *               See "Experimental APIs" in CONTRIBUTING.md.
 * @since n.e.x.t
 */
final class McpExtensionError {

	/**
	 * `WP_Error` code identifying an explicit extension protocol error.
	 *
	 * @experimental
	 * @since n.e.x.t
	 *
	 * @var string
	 */
	public const ERROR_CODE = 'mcp_extension_protocol_error';

	/**
	 * Build a `WP_Error` representing a JSON-RPC protocol error.
	 *
	 * @experimental
	 * @since n.e.x.t
	 *
	 * @param int    $code    JSON-RPC or MCP protocol error code.
	 * @param string $message Human-readable error message.
	 * @param mixed  $data    Optional error data; omitted when null.
	 *
	 * @return \WP_Error Error mapped to an explicit protocol error response.
	 */
	public static function protocol_error( int $code, string $message, $data = null ): WP_Error {
		return new WP_Error(
			self::ERROR_CODE,
			$message,
			array(
				'code' => $code,
				'data' => $data,
			)
		);
	}

	/**
	 * Build a `-32021` `MissingRequiredClientCapabilityError` error.
	 *
	 * @experimental
	 * @since n.e.x.t
	 *
	 * @param \stdClass $required Capabilities object the client must declare.
	 * @param string    $message  Optional human-readable error message.
	 *
	 * @return \WP_Error Error mapped to `-32021` with `data.requiredCapabilities`.
	 */
	public static function missing_capability( \stdClass $required, string $message = 'Missing required client capability' ): WP_Error {
		return self::protocol_error(
			McpErrorFactory::MISSING_CAPABILITY,
			'' === $message ? 'Missing required client capability' : $message,
			array( 'requiredCapabilities' => $required )
		);
	}

	/**
	 * Map a `WP_Error` created by this helper to a logical JSON-RPC error envelope.
	 *
	 * @internal
	 * @since n.e.x.t
	 *
	 * @param string|int|float|null $request_id Request identifier.
	 * @param \WP_Error             $error      Error returned by extension code.
	 *
	 * @return array<string, mixed>|null Logical JSON-RPC error envelope, or null for non-protocol errors.
	 */
	public static function to_error_response( $request_id, WP_Error $error ): ?array {
		if ( self::ERROR_CODE !== $error->get_error_code() ) {
			return null;
		}

		$error_data = $error->get_error_data();
		if ( ! is_array( $error_data ) || ! array_key_exists( 'code', $error_data ) || ! is_int( $error_data['code'] ) ) {
			return null;
		}

		return McpErrorFactory::create_error_response(
			$request_id,
			$error_data['code'],
			$error->get_error_message(),
			$error_data['data'] ?? null
		);
	}
}
