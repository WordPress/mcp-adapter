<?php
/**
 * Throwable guard for component execution and permission callbacks.
 *
 * @package McpAdapter
 */

declare( strict_types=1 );

namespace WP\MCP\Domain\Utils;

use WP_Error;

/**
 * Converts a throwable raised by a callback into a WP_Error.
 *
 * Components run ability, builder, and direct callbacks through this guard so a
 * failure inside user code becomes a recoverable WP_Error at the component
 * boundary instead of escaping into the handler.
 *
 * The WP_Error message is fixed text, because handlers return it to the client
 * and exception text is written for the site's developers. The exception text
 * is kept under `exception_message` in the error data for the error handler. A
 * callback that has a message for the client returns its own WP_Error.
 *
 * @internal
 *
 * @since 0.7.0
 */
trait ThrowableGuardTrait {

	/**
	 * Run a callback and turn any throwable into a WP_Error.
	 *
	 * WordPress 7.1 and later catch a throwing ability callback first and return
	 * an `ability_callback_exception` WP_Error whose message holds the exception
	 * text. That error gets the same fixed message, so the result does not depend
	 * on the WordPress version.
	 *
	 * @since 0.7.0
	 * @since n.e.x.t The WP_Error message is fixed text; the exception text moved to the `exception_message` error data.
	 *
	 * @template T
	 * @param string        $error_code Error code for the WP_Error when the callback throws.
	 * @param callable(): T $callback   Callback to run.
	 * @return T|\WP_Error The callback result, or a WP_Error with fixed text that carries the exception text in its data.
	 */
	private static function guard( string $error_code, callable $callback ) {
		try {
			$result = $callback();
		} catch ( \Throwable $throwable ) {
			return self::callback_exception_error(
				$error_code,
				array(
					'error_type'        => get_class( $throwable ),
					'exception_message' => $throwable->getMessage(),
				)
			);
		}

		if ( $result instanceof WP_Error && 'ability_callback_exception' === $result->get_error_code() ) {
			return self::callback_exception_error(
				'ability_callback_exception',
				array( 'exception_message' => $result->get_error_message() )
			);
		}

		return $result;
	}

	/**
	 * Build the WP_Error for a callback that threw.
	 *
	 * @since n.e.x.t
	 *
	 * @param string               $error_code Error code.
	 * @param array<string, mixed> $data       Detail for the error handler, never sent to the client.
	 * @return \WP_Error Error whose message is safe to return to the client.
	 */
	private static function callback_exception_error( string $error_code, array $data ): WP_Error {
		return new WP_Error( $error_code, 'The callback threw an exception.', $data );
	}
}
