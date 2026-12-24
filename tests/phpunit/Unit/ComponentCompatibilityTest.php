<?php
/**
 * Adapter-owned component compatibility contracts.
 *
 * @package WP\MCP\Tests
 */

declare( strict_types=1 );

namespace WP\MCP\Tests\Unit;

use WP\MCP\Domain\Prompts\McpPrompt;
use WP\MCP\Domain\Prompts\McpPromptBuilder;
use WP\MCP\Domain\Prompts\Contracts\McpPromptBuilderInterface;
use WP\MCP\Domain\Resources\McpResource;
use WP\MCP\Domain\Tools\McpTool;
use WP\MCP\Tests\Fixtures\DummyErrorHandler;
use WP\MCP\Tests\TestCase;
use WP\McpSchema\Schemas;
use WP_Error;

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused compatibility fixture for this test class.
final class CompatibilityPromptBuilder extends McpPromptBuilder {

	public static int $configure_count = 0;

	protected function configure(): void {
		++self::$configure_count;
		$this->name        = 'builder-compatibility';
		$this->title       = 'Builder compatibility';
		$this->description = 'Exercises the deprecated but supported builder extension point.';
		$this->add_argument( 'code', 'Code to inspect', true );
		$this->set_meta( array( 'fixture' => true ) );
	}

	public function handle( array $arguments ): array {
		return array( 'text' => 'handled:' . ( $arguments['code'] ?? '' ) );
	}

	public function has_permission( array $arguments ): bool {
		return true === ( $arguments['allow'] ?? false );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused failing builder fixture for registry containment.
final class ThrowingCompatibilityPromptBuilder extends McpPromptBuilder {

	protected function configure(): void {
		throw new \RuntimeException( 'Builder configuration failed' );
	}

	public function handle( array $arguments ): array {
		return $arguments;
	}
}

/** Protects component behavior that remains independent of schema representation. */
final class ComponentCompatibilityTest extends TestCase {

	public function resource_input_schemas(): array {
		return array(
			'object'                => array( array( 'type' => 'object' ), array() ),
			'nullable'              => array( array( 'type' => array( 'object', 'null' ) ), null ),
			'no schema'             => array( array(), null ),
			'default'               => array(
				array(
					'type'    => 'object',
					'default' => array(),
				),
				array(),
			),
			'oneOf nullable object' => array(
				array(
					'oneOf' => array(
						array( 'type' => 'null' ),
						array( 'type' => 'object' ),
					),
				),
				null,
			),
		);
	}

	/** @dataProvider resource_input_schemas */
	public function test_ability_backed_resource_with_object_input_schema_executes( array $input_schema, $expected_input ): void {
		$this->register_ability_in_hook(
			'test/resource-object-schema',
			array(
				'label'               => 'Resource Object Schema',
				'description'         => 'Ability-backed resource with an object input schema',
				'category'            => 'test',
				'input_schema'        => $input_schema,
				'execute_callback'    => static function ( $input = null ) use ( $expected_input ) {
					return $expected_input === $input ? 'object schema content' : 'unexpected input';
				},
				'permission_callback' => static function ( $input = null ) use ( $expected_input, $input_schema ) {
					// Core applies defaults on execution, after the direct permission check.
					return $expected_input === $input || ( array_key_exists( 'default', $input_schema ) && null === $input );
				},
				'meta'                => array(
					'mcp' => array(
						'public' => true,
						'type'   => 'resource',
						'uri'    => 'WordPress://local/resource-object-schema',
					),
				),
			)
		);

		try {
			$ability = wp_get_ability( 'test/resource-object-schema' );
			$this->assertNotNull( $ability );

			$mcp_resource = McpResource::fromAbility( $ability );
			$this->assertNotWPError( $mcp_resource );

			// The uri is protocol-level; only the schema determines ability input.
			$permission = $mcp_resource->check_permission( array( 'uri' => 'WordPress://local/resource-object-schema' ) );
			$this->assertTrue( $permission );

			$result = $mcp_resource->execute( array( 'uri' => 'WordPress://local/resource-object-schema' ) );
			$this->assertNotWPError( $result );
			$this->assertSame( 'object schema content', $result );
		} finally {
			wp_unregister_ability( 'test/resource-object-schema' );
		}
	}

	/** Core 7.1–7.2 hands wp_ability_normalize_input null for omitted resource input. */
	public function test_ability_backed_resource_lets_normalize_input_filter_fill_omitted_input(): void {
		$wp_version = (string) preg_replace( '/-.*$/', '', get_bloginfo( 'version' ) );
		if ( version_compare( $wp_version, '7.1', '<' ) || version_compare( $wp_version, '7.3', '>=' ) ) {
			$this->markTestSkipped( 'Requires the wp_ability_normalize_input filter to receive null for omitted input (WordPress 7.1–7.2).' );
		}

		$this->register_ability_in_hook(
			'test/resource-filtered-input',
			array(
				'label'               => 'Resource Filtered Input',
				'description'         => 'Ability-backed resource whose input is filled by a filter',
				'category'            => 'test',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array( 'mode' => array( 'type' => 'string' ) ),
					'required'   => array( 'mode' ),
				),
				'execute_callback'    => static function ( $input = null ) {
					return is_array( $input ) && isset( $input['mode'] ) ? $input['mode'] : 'unexpected input';
				},
				'permission_callback' => '__return_true',
				'meta'                => array(
					'mcp' => array(
						'public' => true,
						'type'   => 'resource',
						'uri'    => 'WordPress://local/resource-filtered-input',
					),
				),
			)
		);

		$filled_input = static function ( $input, $ability_name ) {
			return null === $input && 'test/resource-filtered-input' === $ability_name ? array( 'mode' => 'filled' ) : $input;
		};
		add_filter( 'wp_ability_normalize_input', $filled_input, 10, 2 );

		try {
			$ability = wp_get_ability( 'test/resource-filtered-input' );
			$this->assertNotNull( $ability );

			$mcp_resource = McpResource::fromAbility( $ability );
			$this->assertNotWPError( $mcp_resource );

			$result = $mcp_resource->execute( array( 'uri' => 'WordPress://local/resource-filtered-input' ) );
			$this->assertNotWPError( $result );
			$this->assertSame( 'filled', $result );
		} finally {
			remove_filter( 'wp_ability_normalize_input', $filled_input, 10 );
			wp_unregister_ability( 'test/resource-filtered-input' );
		}
	}

	public function resource_schemas_without_array_retry(): array {
		return array(
			'nullable type'         => array( array( 'type' => array( 'object', 'null' ) ) ),
			'oneOf nullable object' => array(
				array(
					'oneOf' => array(
						array( 'type' => 'null' ),
						array( 'type' => 'object' ),
					),
				),
			),
			'invalid default'       => array(
				array(
					'type'    => 'object',
					'default' => 'not an object',
				),
			),
		);
	}

	/**
	 * An invalid-input error is not retried with an empty array when the schema allows null or has a default.
	 *
	 * @dataProvider resource_schemas_without_array_retry
	 */
	public function test_ability_backed_resource_does_not_retry_with_empty_array( array $input_schema ): void {
		if ( version_compare( (string) preg_replace( '/-.*$/', '', get_bloginfo( 'version' ) ), '7.1', '<' ) ) {
			$this->markTestSkipped( 'Requires the wp_ability_normalize_input filter (WordPress 7.1+).' );
		}

		$this->register_ability_in_hook(
			'test/resource-without-retry',
			array(
				'label'               => 'Resource Without Retry',
				'description'         => 'Ability-backed resource whose invalid input is not retried',
				'category'            => 'test',
				'input_schema'        => $input_schema,
				'execute_callback'    => static function () {
					return 'content';
				},
				'permission_callback' => '__return_false',
				'meta'                => array(
					'mcp' => array(
						'public' => true,
						'type'   => 'resource',
						'uri'    => 'WordPress://local/resource-without-retry',
					),
				),
			)
		);

		$calls     = 0;
		$reject_it = static function ( $input ) use ( &$calls ) {
			++$calls;
			return null === $input ? 'not an object' : $input;
		};
		add_filter( 'wp_ability_normalize_input', $reject_it );

		try {
			$ability = wp_get_ability( 'test/resource-without-retry' );
			$this->assertNotNull( $ability );

			$mcp_resource = McpResource::fromAbility( $ability );
			$this->assertNotWPError( $mcp_resource );

			$result = $mcp_resource->execute( array() );
			$this->assertWPError( $result );
			$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
			$this->assertSame( 1, $calls, 'The ability should be called once, with null.' );

			$this->assertFalse( $mcp_resource->check_permission( array() ) );
		} finally {
			remove_filter( 'wp_ability_normalize_input', $reject_it );
			wp_unregister_ability( 'test/resource-without-retry' );
		}
	}

	/** All converters reject malformed adapter metadata before indexing it. */
	public function test_ability_mcp_meta_must_be_an_array(): void {
		foreach ( array( new \stdClass(), 'bad', 42 ) as $meta ) {
			$ability = $this->validation_ability( array( 'mcp' => $meta ) );
			foreach ( array( McpTool::class, McpResource::class, McpPrompt::class ) as $class ) {
				$result = $class::fromAbility( $ability );
				$this->assertWPError( $result );
				$this->assertSame( 'mcp_ability_invalid_meta', $result->get_error_code() );
			}
		}
	}

	/** Labels and descriptions retain whitespace through every converter and revision. */
	public function test_ability_labels_are_projected_as_given(): void {
		$ability = $this->validation_ability( array( 'mcp' => array( 'uri' => 'fixture://labels' ) ) );
		foreach ( array( McpTool::class, McpResource::class, McpPrompt::class ) as $class ) {
			$component = $class::fromAbility( $ability );
			$this->assertInstanceOf( $class, $component );
			foreach ( array( Schemas::V2025_11_25, Schemas::V2026_07_28 ) as $revision ) {
				$data = $this->record_array( $component->get_protocol_record( $this->schema( $revision ) ) );
				$this->assertSame( ' Label ', $data['title'] );
				$this->assertSame( ' Description ', $data['description'] );
			}
		}
	}

	/** Resource names may be empty or padded; missing names use the URI. */
	public function test_resource_name_and_filter_preserve_schema_valid_strings(): void {
		foreach ( array( '', ' name ', null ) as $name ) {
			$resource = McpResource::fromArray( array( 'uri' => 'fixture:', 'name' => $name, 'handler' => '__return_empty_array' ) );
			foreach ( array( Schemas::V2025_11_25, Schemas::V2026_07_28 ) as $revision ) {
				$this->assertSame( $name ?? 'fixture:', $resource->get_protocol_record( $this->schema( $revision ) )->getName() );
			}
		}
		$ability = $this->validation_ability( array( 'mcp' => array( 'uri' => 'fixture://filtered' ) ) );
		foreach ( array( '', array() ) as $name ) {
			$filter = static fn() => $name;
			add_filter( 'mcp_adapter_resource_name', $filter );
			try {
				$resource = McpResource::fromAbility( $ability );
			} finally {
				remove_filter( 'mcp_adapter_resource_name', $filter );
			}
			if ( is_array( $name ) ) {
				$this->assertWPError( $resource );
				$this->assertSame( 'mcp_resource_name_filter_invalid', $resource->get_error_code() );
				continue;
			}
			$this->assertSame( '', $resource->get_protocol_record( $this->schema() )->getName() );
		}
	}

	/** Core resource annotations are supported; an empty MCP override suppresses them. */
	public function test_resource_annotation_override_and_last_modified_rejection(): void {
		foreach ( array( false, true ) as $override ) {
			$meta = array( 'annotations' => array( 'audience' => array( 'user' ) ), 'mcp' => array( 'uri' => 'fixture://annotations' ) );
			if ( $override ) {
				$meta['mcp']['annotations'] = array();
			}
			$resource = McpResource::fromAbility( $this->validation_ability( $meta ) );
			$data     = $this->record_array( $resource->get_protocol_record( $this->schema() ) );
			if ( $override ) {
				$this->assertArrayNotHasKey( 'annotations', $data );
				continue;
			}
			$this->assertSame( array( 'user' ), $data['annotations']['audience'] );
		}
		$annotations = array( 'lastModified' => '2026-09-09' );
		$direct      = McpResource::fromArray( array( 'uri' => 'fixture://date', 'annotations' => $annotations, 'handler' => '__return_empty_array' ) );
		$converted   = McpResource::fromAbility( $this->validation_ability( array( 'mcp' => array( 'uri' => 'fixture://date', 'annotations' => $annotations ) ) ) );
		$this->assertSame( 'mcp_resource_invalid_annotations', $direct->get_error_code() );
		$this->assertSame( 'resource_annotations_invalid', $converted->get_error_code() );
	}

	/** Fallback arguments retain boolean properties and empty titles without type repair. */
	public function test_prompt_arguments_preserve_supplied_values(): void {
		$schema = array(
			'type'       => 'object',
			'properties' => array( 'q' => array( 'type' => 'string', 'title' => '', 'description' => '' ), 'flag' => true ),
			'required'   => array( 'q' ),
		);
		$prompt = McpPrompt::fromAbility( $this->validation_ability( array(), $schema ) );
		foreach ( array( Schemas::V2025_11_25, Schemas::V2026_07_28 ) as $revision ) {
			$data = $this->record_array( $prompt->get_protocol_record( $this->schema( $revision ) ) );
			$this->assertSame( array( array( 'name' => 'q', 'title' => '', 'description' => '', 'required' => true ), array( 'name' => 'flag' ) ), $data['arguments'] );
		}
		foreach ( array(
			array( 'mcp' => array( 'arguments' => array( array( 'name' => 'q', 'required' => 'yes' ) ) ) ),
			array(),
		) as $meta ) {
			$schema['properties']['q']['title'] = 42;
			$prompt = McpPrompt::fromAbility( $this->validation_ability( $meta, $schema ) );
			$this->assertInstanceOf( McpPrompt::class, $prompt );
			foreach ( array( Schemas::V2025_11_25, Schemas::V2026_07_28 ) as $revision ) {
				$this->assertFalse( $prompt->is_available_for( $this->schema( $revision ) ) );
				$this->assertStringContainsString( '/arguments/0/', $prompt->get_projection_error( $revision )->getMessage() );
			}
		}
		$prompt = McpPrompt::fromAbility( $this->validation_ability( array( 'mcp' => array( 'arguments' => 'bad' ) ) ) );
		$this->assertSame( 'mcp_prompt_invalid_arguments', $prompt->get_error_code() );
	}

	/** Create a local ability without mutating the global ability registry. */
	private function validation_ability( array $meta, array $schema = array() ): \WP_Ability {
		return new \WP_Ability(
			'test/validation-cleanup',
			array(
				'label'               => ' Label ',
				'description'         => ' Description ',
				'category'            => 'test',
				'input_schema'        => $schema,
				'meta'                => $meta,
				'execute_callback'    => '__return_empty_array',
				'permission_callback' => '__return_true',
			)
		);
	}


	public function set_up(): void {
		parent::set_up();
		CompatibilityPromptBuilder::$configure_count = 0;
	}

	/** Builder prompts remain registered, executable, permission-aware, and idempotent. */
	public function test_builder_prompt_extension_point_remains_compatible(): void {
		$builder = new CompatibilityPromptBuilder();
		$first   = $builder->build();
		$second  = $builder->build();

		$this->assertSame( 1, CompatibilityPromptBuilder::$configure_count );
		$this->assertSame( $first, $second );
		$this->assertCount( 1, $first['arguments'] );
		$this->assertTrue( $first['_meta']['fixture'] );

		$server     = $this->makeServer( array(), array(), array( $builder ) );
		$registered = $server->get_mcp_prompt( 'builder-compatibility' );
		$this->assertNotNull( $registered );
		$this->assertSame( $builder, $server->get_prompt_builder( 'builder-compatibility' ) );
		$this->assertFalse( $registered->check_permission( array( 'allow' => false ) ) );
		$this->assertTrue( $registered->check_permission( array( 'allow' => true ) ) );
		$this->assertSame( array( 'text' => 'handled:echo 1;' ), $registered->execute( array( 'code' => 'echo 1;' ) ) );

		$record = $server->get_prompt( 'builder-compatibility', $this->schema( Schemas::V2026_07_28 ) );
		$this->assertNotNull( $record );
		$this->assertSame( 'builder-compatibility', $record->getName() );
	}

	/** Direct components deny by default and contain callback exceptions as WP_Error. */
	public function test_direct_components_default_deny_and_contain_exceptions(): void {
		$tool = McpTool::fromArray(
			array(
				'name'    => 'throwing-tool',
				'handler' => static function (): void {
					throw new \RuntimeException( 'tool failed' );
				},
			)
		);
		$this->assertInstanceOf( McpTool::class, $tool );
		$this->assertInstanceOf( WP_Error::class, $tool->check_permission( array() ) );
		$this->assertSame( 'mcp_execution_failed', $tool->execute( array() )->get_error_code() );
		$this->assertSame( 'array', $tool->get_observability_context()['source'] );

		$resource = McpResource::fromArray(
			array(
				'uri'     => 'fixture://resource',
				'handler' => static function (): void {
					throw new \RuntimeException( 'resource failed' );
				},
			)
		);
		$this->assertInstanceOf( McpResource::class, $resource );
		$this->assertInstanceOf( WP_Error::class, $resource->check_permission( array() ) );
		$this->assertSame( 'mcp_execution_failed', $resource->execute( array() )->get_error_code() );
		$this->assertSame( 'resource', $resource->get_observability_context()['component_type'] );

		$prompt = McpPrompt::fromArray(
			array(
				'name'    => 'throwing-prompt',
				'handler' => static function (): void {
					throw new \RuntimeException( 'prompt failed' );
				},
			)
		);
		$this->assertInstanceOf( McpPrompt::class, $prompt );
		$this->assertInstanceOf( WP_Error::class, $prompt->check_permission( array() ) );
		$this->assertSame( 'mcp_execution_failed', $prompt->execute( array() )->get_error_code() );
		$this->assertSame( 'prompt', $prompt->get_observability_context()['component_type'] );
	}

	/** Direct component optional fields survive neutral storage and exact projection. */
	public function test_direct_components_preserve_optional_protocol_fields(): void {
		$icon = array(
			'src'      => 'https://example.com/icon.png',
			'mimeType' => 'image/png',
			'sizes'    => array( '32x32' ),
			'theme'    => 'light',
		);
		$tool = McpTool::fromArray(
			array(
				'name'         => 'complete-tool',
				'title'        => 'Complete Tool',
				'description'  => 'All optional fields',
				'inputSchema'  => array( 'type' => 'object' ),
				'outputSchema' => array( 'type' => 'object' ),
				'icons'        => array( $icon ),
				'meta'         => array( 'vendor' => true ),
				'annotations'  => array( 'readOnlyHint' => true ),
				'execution'    => array( 'taskSupport' => 'forbidden' ),
				'handler'      => static fn(): array => array( 'ok' => true ),
				'permission'   => '__return_true',
			)
		);
		$this->assertInstanceOf( McpTool::class, $tool );
		$this->assertTrue( $tool->check_permission( array() ) );
		$tool_data = $this->record_array( $tool->get_protocol_record( $this->schema( Schemas::V2025_11_25 ) ) );
		$this->assertSame( 'Complete Tool', $tool_data['title'] );
		$this->assertTrue( $tool_data['_meta']['vendor'] );
		$this->assertTrue( $tool_data['annotations']['readOnlyHint'] );
		$this->assertSame( 'forbidden', $tool_data['execution']['taskSupport'] );

		$resource = McpResource::fromArray(
			array(
				'name'        => 'complete-resource',
				'uri'         => 'fixture://complete-resource',
				'title'       => 'Complete Resource',
				'description' => 'All optional fields',
				'mimeType'    => 'text/plain; charset=utf-8',
				'size'        => 42,
				'icons'       => array( $icon ),
				'meta'        => array( 'vendor' => true ),
				'annotations' => array( 'audience' => array( 'user' ) ),
				'handler'     => static fn(): string => 'content',
				'permission'  => '__return_true',
			)
		);
		$this->assertInstanceOf( McpResource::class, $resource );
		$this->assertTrue( $resource->check_permission( array() ) );
		$resource_data = $this->record_array( $resource->get_protocol_record( $this->schema( Schemas::V2026_07_28 ) ) );
		$this->assertSame( 42, $resource_data['size'] );
		$this->assertSame( 'text/plain; charset=utf-8', $resource_data['mimeType'] );
		$this->assertTrue( $resource_data['_meta']['vendor'] );

		$prompt = McpPrompt::fromArray(
			array(
				'name'        => 'complete-prompt',
				'title'       => 'Complete Prompt',
				'description' => 'All optional fields',
				'arguments'   => array(
					array( 'name' => 'value', 'description' => 'Input', 'required' => true ),
				),
				'icons'       => array( $icon ),
				'meta'        => array( 'vendor' => true ),
				'handler'     => static fn(): array => array( 'text' => 'prompt' ),
				'permission'  => '__return_true',
			)
		);
		$this->assertInstanceOf( McpPrompt::class, $prompt );
		$this->assertTrue( $prompt->check_permission( array() ) );
		$prompt_data = $this->record_array( $prompt->get_protocol_record( $this->schema( Schemas::V2026_07_28 ) ) );
		$this->assertSame( 'Complete Prompt', $prompt_data['title'] );
		$this->assertTrue( $prompt_data['arguments'][0]['required'] );
		$this->assertTrue( $prompt_data['_meta']['vendor'] );
	}

	/** Invalid entries are isolated and duplicate resources remain first-wins. */
	public function test_registry_isolates_invalid_entries_and_keeps_first_duplicate(): void {
		$first = McpResource::fromArray(
			array(
				'uri'        => 'Fixture://resource',
				'handler'    => static fn(): string => 'first',
				'permission' => '__return_true',
			)
		);
		$second = McpResource::fromArray(
			array(
				'uri'        => 'Fixture://resource',
				'handler'    => static fn(): string => 'second',
				'permission' => '__return_true',
			)
		);
		$this->assertInstanceOf( McpResource::class, $first );
		$this->assertInstanceOf( McpResource::class, $second );

		$server = $this->makeServer( array(), array( 42, $first, $second ) );
		$this->assertSame( 1, $server->count_resources() );
		$this->assertCount( 2, DummyErrorHandler::$logs );

		$stored = $server->get_mcp_resource( 'fixture://resource' );
		$this->assertNotNull( $stored );
		$this->assertSame( 'first', $stored->execute( array() ) );
	}

	/** Ability naming and URI filters remain effective at the translation boundary. */
	public function test_ability_component_filters_remain_effective(): void {
		$tool_filter = static fn(): string => 'filtered-tool';
		$uri_filter  = static fn(): string => 'filtered://resource';
		add_filter( 'mcp_adapter_tool_name', $tool_filter );
		add_filter( 'mcp_adapter_resource_uri', $uri_filter );

		try {
			$server = $this->makeServer( array( 'test/always-allowed' ), array( 'test/resource' ) );
		} finally {
			remove_filter( 'mcp_adapter_tool_name', $tool_filter );
			remove_filter( 'mcp_adapter_resource_uri', $uri_filter );
		}

		$this->assertNotNull( $server->get_mcp_tool( 'filtered-tool' ) );
		$this->assertNotNull( $server->get_mcp_resource( 'filtered://resource' ) );
		$this->assertCount( 1, $server->get_tools( $this->schema( Schemas::V2025_11_25 ) ) );
		$this->assertCount( 1, $server->get_resources( $this->schema( Schemas::V2026_07_28 ) ) );
	}

	/** Prompt and resource name filters apply, and invalid filter results fail the translation. */
	public function test_ability_name_and_uri_filters_validate_their_results(): void {
		$prompt_ability   = wp_get_ability( 'test/prompt' );
		$resource_ability = wp_get_ability( 'test/resource' );
		$tool_ability     = wp_get_ability( 'test/always-allowed' );
		$this->assertNotNull( $prompt_ability );
		$this->assertNotNull( $resource_ability );
		$this->assertNotNull( $tool_ability );

		$prompt_filter   = static fn(): string => 'custom-prompt-name';
		$resource_filter = static fn( string $name ): string => 'filtered-' . $name;
		add_filter( 'mcp_adapter_prompt_name', $prompt_filter );
		add_filter( 'mcp_adapter_resource_name', $resource_filter );
		try {
			$prompt = McpPrompt::fromAbility( $prompt_ability );
			$this->assertInstanceOf( McpPrompt::class, $prompt );
			$this->assertSame( 'custom-prompt-name', $prompt->get_name() );

			$resource = McpResource::fromAbility( $resource_ability );
			$this->assertInstanceOf( McpResource::class, $resource );
			$this->assertSame( 'filtered-test/resource', $resource->get_protocol_record( $this->schema() )->getName() );
		} finally {
			remove_filter( 'mcp_adapter_prompt_name', $prompt_filter );
			remove_filter( 'mcp_adapter_resource_name', $resource_filter );
		}

		$invalid_name = static fn(): string => 'invalid name with spaces';
		$invalid_uri  = static fn(): string => 'invalid-no-scheme';
		add_filter( 'mcp_adapter_prompt_name', $invalid_name );
		add_filter( 'mcp_adapter_tool_name', $invalid_name );
		add_filter( 'mcp_adapter_resource_uri', $invalid_uri );
		try {
			$prompt_error = McpPrompt::fromAbility( $prompt_ability );
			$this->assertInstanceOf( WP_Error::class, $prompt_error );
			$this->assertSame( 'mcp_prompt_name_filter_invalid', $prompt_error->get_error_code() );

			$tool_error = McpTool::fromAbility( $tool_ability );
			$this->assertInstanceOf( WP_Error::class, $tool_error );
			$this->assertSame( 'mcp_tool_name_filter_invalid', $tool_error->get_error_code() );

			$resource_error = McpResource::fromAbility( $resource_ability );
			$this->assertInstanceOf( WP_Error::class, $resource_error );
			$this->assertSame( 'mcp_resource_uri_filter_invalid', $resource_error->get_error_code() );
		} finally {
			remove_filter( 'mcp_adapter_prompt_name', $invalid_name );
			remove_filter( 'mcp_adapter_tool_name', $invalid_name );
			remove_filter( 'mcp_adapter_resource_uri', $invalid_uri );
		}
	}

	/** Flattened ability schemas record their wrapper, unwrap tool input, and wrap tool output. */
	public function test_ability_schema_wrappers_unwrap_input_and_wrap_output(): void {
		$this->register_ability_in_hook(
			'test/wrapped-string-tool',
			array(
				'label'               => 'Wrapped string tool',
				'description'         => 'Flat string input and output',
				'category'            => 'test',
				'input_schema'        => array( 'type' => 'string' ),
				'output_schema'       => array( 'type' => 'string' ),
				'execute_callback'    => static fn( $input ) => $input,
				'permission_callback' => static fn( $input ): bool => 'allowed' === $input,
				'meta'                => array( 'mcp' => array( 'public' => true ) ),
			)
		);
		$this->register_ability_in_hook(
			'test/object-in-string-out-tool',
			array(
				'label'               => 'Object in, string out',
				'description'         => 'Object input keeps its shape; string output is wrapped',
				'category'            => 'test',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array( 'value' => array( 'type' => 'string' ) ),
				),
				'output_schema'       => array( 'type' => 'string' ),
				'execute_callback'    => static fn( array $input ): string => (string) ( $input['value'] ?? '' ),
				'permission_callback' => '__return_true',
				'meta'                => array( 'mcp' => array( 'public' => true ) ),
			)
		);

		try {
			$wrapped_ability = wp_get_ability( 'test/wrapped-string-tool' );
			$object_ability  = wp_get_ability( 'test/object-in-string-out-tool' );
			$prompt_ability  = wp_get_ability( 'test/prompt-flattened-string' );
			$this->assertNotNull( $wrapped_ability );
			$this->assertNotNull( $object_ability );
			$this->assertNotNull( $prompt_ability );

			$wrapped = McpTool::fromAbility( $wrapped_ability );
			$this->assertInstanceOf( McpTool::class, $wrapped );
			$this->assertSame(
				array(
					'ability'                   => 'test/wrapped-string-tool',
					'input_schema_transformed'  => true,
					'input_schema_wrapper'      => 'input',
					'output_schema_transformed' => true,
					'output_schema_wrapper'     => 'result',
				),
				$wrapped->get_adapter_meta()
			);
			$this->assertSame( array( 'result' => 'allowed' ), $wrapped->execute( array( 'input' => 'allowed' ) ) );
			$this->assertTrue( $wrapped->check_permission( array( 'input' => 'allowed' ) ) );
			$this->assertFalse( $wrapped->check_permission( array( 'input' => 'denied' ) ) );

			$object = McpTool::fromAbility( $object_ability );
			$this->assertInstanceOf( McpTool::class, $object );
			$this->assertSame(
				array(
					'ability'                   => 'test/object-in-string-out-tool',
					'output_schema_transformed' => true,
					'output_schema_wrapper'     => 'result',
				),
				$object->get_adapter_meta()
			);
			$this->assertSame( array( 'result' => 'plain' ), $object->execute( array( 'value' => 'plain' ) ) );

			$prompt = McpPrompt::fromAbility( $prompt_ability );
			$this->assertInstanceOf( McpPrompt::class, $prompt );
			$this->assertTrue( $prompt->get_adapter_meta()['input_schema_transformed'] );
			$this->assertSame( 'input', $prompt->get_adapter_meta()['input_schema_wrapper'] );
		} finally {
			wp_unregister_ability( 'test/wrapped-string-tool' );
			wp_unregister_ability( 'test/object-in-string-out-tool' );
		}
	}

	/** Registry failures are isolated, logged, and emitted through opt-in observability. */
	public function test_registry_failure_containment_and_observability(): void {
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );
		$tool = McpTool::fromArray(
			array(
				'name'        => 'registry-tool',
				'inputSchema' => array( 'type' => 'object' ),
				'handler'     => static fn(): array => array( 'first' => true ),
				'permission'  => '__return_true',
			)
		);
		$this->assertInstanceOf( McpTool::class, $tool );
		$record = '__return_true';
		add_filter( 'mcp_adapter_observability_record_component_registration', $record );

		try {
			$server = $this->makeServer(
				array( 'missing/tool', 42, $tool, $tool ),
				array( 'missing/resource', 42 ),
				array( ThrowingCompatibilityPromptBuilder::class, 'missing/prompt', 42, CompatibilityPromptBuilder::class )
			);
		} finally {
			remove_filter( 'mcp_adapter_observability_record_component_registration', $record );
		}

		$this->assertSame( 1, $server->count_tools() );
		$this->assertSame( 0, $server->count_resources() );
		$this->assertSame( 1, $server->count_prompts() );
		$this->assertNotNull( $server->get_mcp_tool( 'registry-tool' ) );
		$this->assertNotNull( $server->get_mcp_prompt( 'builder-compatibility' ) );
		$this->assertGreaterThanOrEqual( 7, count( DummyErrorHandler::$logs ) );

		$statuses = array_column( array_column( \WP\MCP\Tests\Fixtures\DummyObservabilityHandler::$events, 'tags' ), 'status' );
		$this->assertContains( 'success', $statuses );
		$this->assertContains( 'failed', $statuses );
		$this->assertContains( 'mcp.component.registration', array_column( \WP\MCP\Tests\Fixtures\DummyObservabilityHandler::$events, 'event' ) );
	}

	/** Factory validation and callback exceptions remain contained at component boundaries. */
	public function test_factory_validation_and_callback_exception_boundaries(): void {
		$this->assertSame( 'mcp_tool_missing_name', McpTool::fromArray( array( 'handler' => '__return_true' ) )->get_error_code() );
		$this->assertSame( 'mcp_tool_missing_handler', McpTool::fromArray( array( 'name' => 'missing-handler' ) )->get_error_code() );
		$this->assertSame( 'mcp_resource_missing_uri', McpResource::fromArray( array( 'handler' => '__return_true' ) )->get_error_code() );
		$this->assertSame( 'mcp_resource_missing_handler', McpResource::fromArray( array( 'uri' => 'fixture://missing-handler' ) )->get_error_code() );
		$this->assertSame( 'mcp_resource_invalid_uri', McpResource::fromArray( array( 'uri' => 'invalid', 'handler' => '__return_true' ) )->get_error_code() );
		$this->assertSame( 'mcp_prompt_missing_name', McpPrompt::fromArray( array( 'handler' => '__return_true' ) )->get_error_code() );
		$this->assertSame( 'mcp_prompt_missing_handler', McpPrompt::fromArray( array( 'name' => 'missing-handler' ) )->get_error_code() );

		$throwing_permission = static function (): bool {
			throw new \RuntimeException( 'permission failed' );
		};
		$tool = McpTool::fromArray(
			array(
				'name'       => 'permission-tool',
				'handler'    => static fn(): string => 'scalar tool result',
				'permission' => $throwing_permission,
			)
		);
		$resource = McpResource::fromArray(
			array(
				'uri'        => 'fixture://permission-resource',
				'handler'    => static fn(): string => 'resource result',
				'permission' => $throwing_permission,
			)
		);
		$prompt = McpPrompt::fromArray(
			array(
				'name'       => 'permission-prompt',
				'handler'    => static fn(): string => 'scalar prompt result',
				'permission' => $throwing_permission,
			)
		);
		$this->assertInstanceOf( McpTool::class, $tool );
		$this->assertInstanceOf( McpResource::class, $resource );
		$this->assertInstanceOf( McpPrompt::class, $prompt );
		$this->assertSame( 'mcp_permission_check_failed', $tool->check_permission( array() )->get_error_code() );
		$this->assertSame( 'mcp_permission_check_failed', $resource->check_permission( array() )->get_error_code() );
		$this->assertSame( 'mcp_permission_check_failed', $prompt->check_permission( array() )->get_error_code() );
		$this->assertSame( array( 'result' => 'scalar tool result' ), $tool->execute( array() ) );
		$this->assertSame( array( 'result' => 'scalar prompt result' ), $prompt->execute( array() ) );
	}

	/** Builder construction, execution, and permission exceptions become inspectable WP_Error values. */
	public function test_builder_exceptions_are_contained(): void {
		$build_failure = new class() implements McpPromptBuilderInterface {
			public function build(): array {
				throw new \RuntimeException( 'build failed' );
			}

			public function get_name(): string {
				return 'build-failure';
			}

			public function get_title(): ?string {
				return null;
			}

			public function get_description(): ?string {
				return null;
			}

			public function get_arguments(): array {
				return array();
			}

			public function handle( array $arguments ): array {
				return $arguments;
			}

			public function has_permission( array $arguments ): bool {
				return true;
			}
		};
		$build_error = McpPrompt::fromBuilder( $build_failure );
		$this->assertInstanceOf( WP_Error::class, $build_error );
		$this->assertSame( 'mcp_prompt_builder_failed', $build_error->get_error_code() );

		DummyErrorHandler::reset();
		$this->makeServer( array(), array(), array( $build_failure ) );
		$this->assertSame( 'The callback threw an exception.', DummyErrorHandler::$logs[0]['message'] );
		$this->assertSame( 'build failed', DummyErrorHandler::$logs[0]['context']['error_data']['exception_message'] );

		$callback_failure = new class() implements McpPromptBuilderInterface {
			public function build(): array {
				return array( 'name' => 'callback-failure' );
			}

			public function get_name(): string {
				return 'callback-failure';
			}

			public function get_title(): ?string {
				return null;
			}

			public function get_description(): ?string {
				return null;
			}

			public function get_arguments(): array {
				return array();
			}

			public function handle( array $arguments ): array {
				throw new \RuntimeException( 'handle failed' );
			}

			public function has_permission( array $arguments ): bool {
				throw new \RuntimeException( 'builder permission failed' );
			}
		};
		$prompt = McpPrompt::fromBuilder( $callback_failure );
		$this->assertInstanceOf( McpPrompt::class, $prompt );
		$this->assertSame( 'mcp_execution_failed', $prompt->execute( array() )->get_error_code() );
		$this->assertSame( 'mcp_permission_check_failed', $prompt->check_permission( array() )->get_error_code() );
		$this->assertSame( 'builder', $prompt->get_adapter_meta()['source'] );
	}

	/** Ability callback exceptions and adapter metadata remain available on translated tools. */
	public function test_ability_tool_exceptions_and_metadata_remain_available(): void {
		$execute_ability    = wp_get_ability( 'test/execute-exception' );
		$permission_ability = wp_get_ability( 'test/permission-exception' );
		$this->assertNotNull( $execute_ability );
		$this->assertNotNull( $permission_ability );

		$execute_tool    = McpTool::fromAbility( $execute_ability );
		$permission_tool = McpTool::fromAbility( $permission_ability );
		$this->assertInstanceOf( McpTool::class, $execute_tool );
		$this->assertInstanceOf( McpTool::class, $permission_tool );

		$execution_error  = $execute_tool->execute( array() );
		$permission_error = $permission_tool->check_permission( array() );
		$this->assertInstanceOf( WP_Error::class, $execution_error );
		$this->assertInstanceOf( WP_Error::class, $permission_error );
		$this->assertSame( 'The callback threw an exception.', $execution_error->get_error_message() );
		$this->assertSame( 'The callback threw an exception.', $permission_error->get_error_message() );
		$this->assertStringContainsString( 'boom', $execution_error->get_error_data()['exception_message'] );
		$this->assertStringContainsString( 'nope', $permission_error->get_error_data()['exception_message'] );
		$this->assertSame( 'test/execute-exception', $execute_tool->get_adapter_meta()['ability'] );
	}
}
