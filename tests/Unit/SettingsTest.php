<?php
/**
 * Unit tests for FE Search AI Settings
 *
 * @package FE_Search_AI\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

/**
 * Settings functionality tests
 *
 * @since 1.0.0
 */
class SettingsTest extends TestCase {

	/**
	 * Set up test environment before each test
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		// Clear any existing settings
		delete_option( 'fe_search_ai_settings' );
	}

	/**
	 * Clean up after each test
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function tearDown(): void {
		parent::tearDown();
		// Clear settings after each test
		delete_option( 'fe_search_ai_settings' );
	}

	/**
	 * Test that settings class exists
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_settings_class_exists() {
		$this->assertTrue( class_exists( 'FESearchAI\Admin\FE_Search_AI_Settings' ), 'Settings class should exist' );
	}

	/**
	 * Test sanitize_numeric_string with half-width numbers
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_sanitize_numeric_string_half_width() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();
		$result   = $settings->sanitize_numeric_string( '123,456,789' );

		$this->assertEquals( '123,456,789', $result, 'Half-width numbers should remain unchanged' );
	}

	/**
	 * Test sanitize_numeric_string with full-width numbers
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_sanitize_numeric_string_full_width() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();
		$result   = $settings->sanitize_numeric_string( '１２３，４５６，７８９' );

		$this->assertEquals( '123,456,789', $result, 'Full-width numbers should be converted to half-width' );
	}

	/**
	 * Test sanitize_numeric_string with mixed characters
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_sanitize_numeric_string_mixed() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();
		$result   = $settings->sanitize_numeric_string( 'abc123def' );

		$this->assertEquals( '123', $result, 'Non-numeric characters should be removed' );
	}

	/**
	 * Test sanitize_numeric_string with empty string
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_sanitize_numeric_string_empty() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();
		$result   = $settings->sanitize_numeric_string( '' );

		$this->assertEquals( '', $result, 'Empty string should remain empty' );
	}

	/**
	 * Test sanitize_numeric_string with spaces
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_sanitize_numeric_string_spaces() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();
		$result   = $settings->sanitize_numeric_string( '1 2 3' );

		$this->assertEquals( '123', $result, 'Spaces should be removed' );
	}

	/**
	 * Test sanitize_sync_options structure
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_sanitize_sync_options_structure() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();

		$input = [
			'post_types' => [
				'post' => [
					'enabled'          => '1',
					'include_title'    => '1',
					'include_content'  => '1',
					'include_date'     => '0',
					'include_author'   => '0',
					'taxonomies'       => [ 'category', 'post_tag' ],
					'custom_fields'    => 'field1,field2',
				],
			],
		];

		$result = $settings->sanitize_sync_options( $input );

		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertArrayHasKey( 'post_types', $result, 'Result should have post_types key' );
		$this->assertArrayHasKey( 'post', $result['post_types'], 'Result should have post type' );
	}

	/**
	 * Test sanitize_sync_options checkbox conversion
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_sanitize_sync_options_checkbox_conversion() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();

		$input = [
			'post_types' => [
				'post' => [
					'enabled'          => '1',
					'include_title'    => '1',
					'include_content'  => '0',
					'include_date'     => '',
					'include_author'   => '1',
					'taxonomies'       => [],
				],
			],
		];

		$result = $settings->sanitize_sync_options( $input );

		$this->assertEquals( 1, $result['post_types']['post']['enabled'], 'Checked checkbox should convert to 1' );
		$this->assertEquals( 1, $result['post_types']['post']['include_title'], 'Checked checkbox should convert to 1' );
		$this->assertEquals( 0, $result['post_types']['post']['include_content'], 'Unchecked checkbox should convert to 0' );
		$this->assertEquals( 0, $result['post_types']['post']['include_date'], 'Empty checkbox should convert to 0' );
	}

	/**
	 * Test sanitize_sync_options custom fields sanitization
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_sanitize_sync_options_custom_fields() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();

		$input = [
			'post_types' => [
				'post' => [
					'enabled'       => '1',
					'custom_fields' => 'field1,field2<script>alert(1)</script>',
				],
			],
		];

		$result = $settings->sanitize_sync_options( $input );

		$this->assertArrayHasKey( 'custom_fields', $result['post_types']['post'], 'Custom fields should be preserved' );
		$this->assertStringNotContainsString( '<script>', $result['post_types']['post']['custom_fields'], 'Script tags should be sanitized' );
	}

	/**
	 * Test sanitize_display_options structure
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_sanitize_display_options_structure() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();

		$input = [
			'display_rules' => [
				'include_ids' => '123,456',
				'exclude_ids' => '789',
			],
		];

		$result = $settings->sanitize_display_options( $input );

		$this->assertIsArray( $result, 'Result should be an array' );
		$this->assertArrayHasKey( 'display_rules', $result, 'Result should have display_rules key' );
	}

	/**
	 * Test sanitize_display_options full-width number conversion
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_sanitize_display_options_full_width_conversion() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();

		$input = [
			'display_rules' => [
				'include_ids' => '１２３，４５６',
			],
		];

		$result = $settings->sanitize_display_options( $input );

		// Note: sanitize_display_options only converts full-width numbers using 'n' option
		// Full-width commas are not converted by this method
		$this->assertEquals( '123，456', $result['display_rules']['include_ids'], 'Full-width numbers should be converted' );
	}

	/**
	 * Test sanitize_main_settings preserves the rerank provider when its disabled select is not submitted.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function test_sanitize_main_settings_preserves_unsubmitted_rerank_provider() {
		update_option(
			'fe_search_ai_settings',
			[
				'provider' => [
					'rerank' => 'openai_decision',
				],
			]
		);

		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();
		$result   = $settings->sanitize_main_settings(
			[
				'provider' => [],
				'rerank'   => [],
				'sync'     => [],
				'vector'   => [],
				'display'  => [],
			]
		);

		$this->assertSame( 'openai_decision', $result['provider']['rerank'], 'Rerank provider should be preserved when the disabled select is not submitted' );
	}

	/**
	 * Test retrieval-related settings are rendered in the dedicated Search tab.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function test_search_tab_contains_retrieval_settings() {
		if ( ! function_exists( 'submit_button' ) ) {
			require_once ABSPATH . 'wp-admin/includes/template.php';
		}

		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();
		$settings->settings_init();

		ob_start();
		\FESearchAI\Admin\FE_Search_AI_Settings::render_page();
		$html = ob_get_clean();

		// register_setting() adds sanitize callbacks that would otherwise leak into
		// later tests and rewrite directly updated options.
		remove_filter( 'sanitize_option_fe_search_ai_settings', [ $settings, 'sanitize_main_settings' ] );
		remove_filter( 'sanitize_option_fe_search_ai_site_info', [ $settings, 'sanitize_site_info' ] );
		remove_filter( 'sanitize_option_fe_search_ai_custom_prompts', [ $settings, 'sanitize_custom_prompts' ] );

		$this->assertStringContainsString( 'id="tab_search"', $html, 'Search tab should be rendered' );

		$search_start = strpos( $html, '<div id="tab_search" class="tab-content">' );
		$display_start = strpos( $html, '<div id="tab_display" class="tab-content">' );
		$this->assertNotFalse( $search_start, 'Search tab content should exist' );
		$this->assertNotFalse( $display_start, 'Display tab content should exist' );
		$search_html = substr( $html, $search_start, $display_start - $search_start );

		$this->assertStringContainsString( 'fe_search_ai_settings[advanced][contextual_query]', $search_html, 'Contextual query expansion should be in Search tab' );
		$this->assertStringContainsString( 'fe_search_ai_settings[vector][hybrid_search]', $search_html, 'Hybrid search should be in Search tab' );
		$this->assertStringContainsString( 'fe_search_ai_settings[rerank][top_n]', $search_html, 'Reranker tuning should be in Search tab' );
		$this->assertLessThan(
			strpos( $search_html, 'fe_search_ai_settings[advanced][contextual_query]' ),
			strpos( $search_html, 'fe_search_ai_settings[vector][hybrid_search]' ),
			'Hybrid search should appear before contextual query expansion'
		);

		$data_start = strpos( $html, '<div id="tab_sync" class="tab-content">' );
		$this->assertNotFalse( $data_start, 'Data tab content should exist' );
		$data_html = substr( $html, $data_start, $search_start - $data_start );
		$this->assertStringNotContainsString( 'fe_search_ai_settings[vector][qdrant][endpoint]', $data_html, 'Qdrant settings should not remain in Data tab' );
		$this->assertStringContainsString( 'fe_search_ai_settings[sync][post_id_filter][behavior]', $data_html, 'Unified post ID filter should be in Data tab' );
		$this->assertStringNotContainsString( 'fe_search_ai_settings[sync][include][ids]', $data_html, 'Separate include IDs field should not be rendered' );
		$this->assertStringNotContainsString( 'fe_search_ai_settings[sync][exclude][ids]', $data_html, 'Separate exclude IDs field should not be rendered' );

		$provider_start = strpos( $html, '<div id="tab_provider" class="tab-content">' );
		$this->assertNotFalse( $provider_start, 'Providers tab content should exist' );
		$provider_html = substr( $html, $provider_start, $data_start - $provider_start );
		$this->assertStringNotContainsString( 'External Service Connections', $provider_html, 'External service heading should not be rendered' );
		$this->assertStringContainsString( 'fe_search_ai_settings[vector][qdrant][endpoint]', $provider_html, 'Qdrant settings should be in Providers tab' );

		$advanced_start = strpos( $html, '<div id="tab_advanced" class="tab-content">' );
		$this->assertNotFalse( $advanced_start, 'Advanced tab content should exist' );
		$advanced_html = substr( $html, $advanced_start );
		$this->assertStringNotContainsString( 'fe_search_ai_settings[rerank][top_n]', $advanced_html, 'Reranker tuning should not remain in Advanced tab' );
		$this->assertStringNotContainsString( 'fe_search_ai_settings[vector][qdrant][endpoint]', $advanced_html, 'Qdrant settings should not remain in Advanced tab' );
	}

	/**
	 * Test external service connection fields are rendered in the Providers tab.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function test_external_service_connections_are_in_providers_tab() {
		if ( ! function_exists( 'submit_button' ) ) {
			require_once ABSPATH . 'wp-admin/includes/template.php';
		}

		$locale_filter = static function () {
			return 'ja_JP';
		};
		add_filter( 'locale', $locale_filter );

		// Reset Settings API globals so repeated test registrations do not affect field order.
		global $wp_settings_fields, $wp_settings_sections;
		$wp_settings_fields   = [];
		$wp_settings_sections = [];

		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();
		$settings->settings_init();

		ob_start();
		\FESearchAI\Admin\FE_Search_AI_Settings::render_page();
		$html = ob_get_clean();

		remove_filter( 'locale', $locale_filter );
		remove_filter( 'sanitize_option_fe_search_ai_settings', [ $settings, 'sanitize_main_settings' ] );
		remove_filter( 'sanitize_option_fe_search_ai_site_info', [ $settings, 'sanitize_site_info' ] );
		remove_filter( 'sanitize_option_fe_search_ai_custom_prompts', [ $settings, 'sanitize_custom_prompts' ] );

		$provider_start = strpos( $html, '<div id="tab_provider" class="tab-content">' );
		$data_start     = strpos( $html, '<div id="tab_sync" class="tab-content">' );
		$search_start   = strpos( $html, '<div id="tab_search" class="tab-content">' );
		$display_start  = strpos( $html, '<div id="tab_display" class="tab-content">' );
		$this->assertNotFalse( $provider_start, 'Providers tab content should exist' );
		$this->assertNotFalse( $data_start, 'Data tab content should exist' );
		$this->assertNotFalse( $search_start, 'Search tab content should exist' );
		$this->assertNotFalse( $display_start, 'Display tab content should exist' );

		$provider_html = substr( $html, $provider_start, $data_start - $provider_start );
		$data_html     = substr( $html, $data_start, $search_start - $data_start );
		$search_html   = substr( $html, $search_start, $display_start - $search_start );

		$this->assertStringContainsString( 'fe_search_ai_settings[tokenizer][ja][engine]', $provider_html, 'Japanese tokenizer should be rendered in Providers tab' );
		$this->assertStringContainsString( 'fe_search_ai_settings[vector][qdrant][endpoint]', $provider_html, 'Qdrant endpoint should be rendered in Providers tab' );
		$this->assertStringContainsString( 'fe_search_ai_settings[vector][qdrant][api_key]', $provider_html, 'Qdrant API key should be rendered in Providers tab' );
		$this->assertStringContainsString( 'fe_search_ai_settings[vector][qdrant][collection]', $provider_html, 'Qdrant collection should be rendered in Providers tab' );
		$this->assertStringNotContainsString( 'External Service Connections', $provider_html, 'External service heading should not be rendered' );
		$rerank_provider_pos = strpos( $provider_html, 'id="fe_search_ai_rerank_provider"' );
		$this->assertNotFalse( $rerank_provider_pos, 'Rerank provider should be rendered in Providers tab' );
		$this->assertGreaterThan(
			$rerank_provider_pos,
			strpos( $provider_html, 'fe_search_ai_settings[tokenizer][ja][engine]' ),
			'Japanese tokenizer should appear after the rerank provider'
		);
		$this->assertGreaterThan(
			$rerank_provider_pos,
			strpos( $provider_html, 'fe_search_ai_settings[vector][qdrant][endpoint]' ),
			'Qdrant settings should appear after the rerank provider'
		);
		$this->assertStringNotContainsString( 'fe_search_ai_settings[tokenizer][ja][engine]', $data_html, 'Japanese tokenizer should not remain in Data tab' );
		$this->assertStringNotContainsString( 'fe_search_ai_settings[vector][qdrant][endpoint]', $data_html, 'Qdrant settings should not remain in Data tab' );
		$this->assertStringNotContainsString( 'fe_search_ai_settings[tokenizer][ja][engine]', $search_html, 'Japanese tokenizer should not remain in Search tab' );
		$this->assertLessThan(
			strpos( $provider_html, 'fe_search_ai_settings[vector][qdrant][endpoint]' ),
			strpos( $provider_html, 'fe_search_ai_settings[tokenizer][ja][engine]' ),
			'Japanese tokenizer should appear before Qdrant settings'
		);
		$this->assertStringNotContainsString( 'Japanese Tokenizer Status', $data_html, 'Built-in tokenizer status should not duplicate the setting' );
	}

	/**
	 * Test the pre-rerank settings hook renders before the rerank provider field.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function test_before_rerank_settings_fields_hook_position() {
		if ( ! function_exists( 'submit_button' ) ) {
			require_once ABSPATH . 'wp-admin/includes/template.php';
		}

		// Reset Settings API globals so repeated test registrations do not affect field order.
		global $wp_settings_fields, $wp_settings_sections;
		$wp_settings_fields   = [];
		$wp_settings_sections = [];

		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();
		$settings->settings_init();

		$marker_callback = static function ( $is_pro ) {
			unset( $is_pro );
			echo '<div id="fe-search-ai-test-before-rerank"></div>';
		};
		add_action( 'fe_search_ai_before_rerank_settings_fields', $marker_callback );

		ob_start();
		\FESearchAI\Admin\FE_Search_AI_Settings::render_page();
		$html = ob_get_clean();

		remove_action( 'fe_search_ai_before_rerank_settings_fields', $marker_callback );
		remove_filter( 'sanitize_option_fe_search_ai_settings', [ $settings, 'sanitize_main_settings' ] );
		remove_filter( 'sanitize_option_fe_search_ai_site_info', [ $settings, 'sanitize_site_info' ] );
		remove_filter( 'sanitize_option_fe_search_ai_custom_prompts', [ $settings, 'sanitize_custom_prompts' ] );

		$provider_start = strpos( $html, '<div id="tab_provider" class="tab-content">' );
		$data_start     = strpos( $html, '<div id="tab_sync" class="tab-content">' );
		$this->assertNotFalse( $provider_start, 'Providers tab content should exist' );
		$this->assertNotFalse( $data_start, 'Data tab content should exist' );
		$provider_html = substr( $html, $provider_start, $data_start - $provider_start );

		$marker_pos = strpos( $provider_html, 'fe-search-ai-test-before-rerank' );
		$rerank_pos = strpos( $provider_html, 'id="fe_search_ai_rerank_provider"' );
		$this->assertNotFalse( $marker_pos, 'Pre-rerank hook output should be rendered' );
		$this->assertNotFalse( $rerank_pos, 'Rerank provider field should be rendered' );
		$this->assertLessThan( $rerank_pos, $marker_pos, 'Pre-rerank hook output should appear before the rerank provider field' );
	}

	/**
	 * Test sanitize_main_settings stores hybrid candidate limit.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_sanitize_main_settings_hybrid_candidate_limit() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();

		$result = $settings->sanitize_main_settings(
			[
				'provider' => [],
				'rerank'   => [
					'enabled'                => '1',
					'top_n'                  => '5',
					'initial_k'              => '50',
					'hybrid_candidate_limit' => '75',
					'timeout_sec'            => '15',
				],
				'sync'     => [],
				'vector'   => [],
				'display'  => [],
			]
		);

		$this->assertSame( 75, $result['rerank']['hybrid_candidate_limit'], 'Hybrid candidate limit should be saved' );
	}

	/**
	 * Test sanitize_main_settings clamps hybrid candidate limit.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_sanitize_main_settings_clamps_hybrid_candidate_limit() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();

		$result = $settings->sanitize_main_settings(
			[
				'provider' => [],
				'rerank'   => [
					'hybrid_candidate_limit' => '999',
				],
				'sync'     => [],
				'vector'   => [],
				'display'  => [],
			]
		);

		$this->assertSame( 200, $result['rerank']['hybrid_candidate_limit'], 'Hybrid candidate limit should be capped at 200' );
	}

	/**
	 * Test sanitize_main_settings stores rerank candidate limit.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function test_sanitize_main_settings_rerank_candidate_limit() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();

		$result = $settings->sanitize_main_settings(
			[
				'provider' => [],
				'rerank'   => [
					'candidate_limit' => '50',
				],
				'sync'     => [],
				'vector'   => [],
				'display'  => [],
			]
		);

		$this->assertSame( 50, $result['rerank']['candidate_limit'], 'Rerank candidate limit should be saved' );
	}

	/**
	 * Test sanitize_main_settings clamps rerank candidate limit.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function test_sanitize_main_settings_clamps_rerank_candidate_limit() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();

		$high = $settings->sanitize_main_settings(
			[
				'provider' => [],
				'rerank'   => [
					'candidate_limit' => '999',
				],
				'sync'     => [],
				'vector'   => [],
				'display'  => [],
			]
		);
		$low  = $settings->sanitize_main_settings(
			[
				'provider' => [],
				'rerank'   => [
					'candidate_limit' => '1',
				],
				'sync'     => [],
				'vector'   => [],
				'display'  => [],
			]
		);

		$this->assertSame( 200, $high['rerank']['candidate_limit'], 'Rerank candidate limit should be capped at 200' );
		$this->assertSame( 10, $low['rerank']['candidate_limit'], 'Rerank candidate limit should have a minimum of 10' );
	}

	/**
	 * Test sanitize_main_settings clamps the advanced retention settings.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public function test_sanitize_main_settings_clamps_retention_settings() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();

		$result = $settings->sanitize_main_settings(
			[
				'provider' => [],
				'sync'     => [],
				'vector'   => [],
				'display'  => [],
				'advanced' => [
					'log_retention_days'              => '0',
					'retrieval_trace_retention_days'  => '9999',
					// retrieval_trace_persistence checkbox missing -> false.
				],
			]
		);

		$this->assertSame( 1, $result['advanced']['log_retention_days'], 'Log retention should be clamped to a minimum of 1' );
		$this->assertSame( 365, $result['advanced']['retrieval_trace_retention_days'], 'Trace retention should be capped at 365' );
		$this->assertFalse( $result['advanced']['retrieval_trace_persistence'], 'Missing trace persistence checkbox should be false' );

		$result_enabled = $settings->sanitize_main_settings(
			[
				'provider' => [],
				'sync'     => [],
				'vector'   => [],
				'display'  => [],
				'advanced' => [
					'log_retention_days'              => '30',
					'retrieval_trace_persistence'     => '1',
					'retrieval_trace_retention_days'  => '7',
				],
			]
		);

		$this->assertSame( 30, $result_enabled['advanced']['log_retention_days'], 'Log retention should be saved' );
		$this->assertTrue( $result_enabled['advanced']['retrieval_trace_persistence'], 'Trace persistence checkbox should be true' );
		$this->assertSame( 7, $result_enabled['advanced']['retrieval_trace_retention_days'], 'Trace retention should be saved' );
	}

	/**
	 * Test the unified post ID filter stores include IDs in the legacy format.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function test_sanitize_main_settings_post_id_filter_include() {
		update_option(
			'fe_search_ai_settings',
			[
				'sync' => [
					'include' => [ 'ids' => '111' ],
					'exclude' => [ 'ids' => '222' ],
				],
			]
		);

		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();
		$result   = $settings->sanitize_main_settings(
			[
				'provider' => [],
				'rerank'   => [],
				'sync'     => [
					'post_id_filter' => [
						'behavior' => 'include',
						'ids'      => '１２３，４５６',
					],
				],
				'vector'   => [],
				'display'  => [],
			]
		);

		$this->assertSame( '123,456', $result['sync']['include']['ids'], 'Include IDs should be sanitized and stored' );
		$this->assertSame( '', $result['sync']['exclude']['ids'], 'Exclude IDs should be cleared when include is selected' );
	}

	/**
	 * Test the unified post ID filter stores exclude IDs in the legacy format.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function test_sanitize_main_settings_post_id_filter_exclude() {
		update_option(
			'fe_search_ai_settings',
			[
				'sync' => [
					'include' => [ 'ids' => '111' ],
					'exclude' => [ 'ids' => '' ],
				],
			]
		);

		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();
		$result   = $settings->sanitize_main_settings(
			[
				'provider' => [],
				'rerank'   => [],
				'sync'     => [
					'post_id_filter' => [
						'behavior' => 'exclude',
						'ids'      => '15, 30',
					],
				],
				'vector'   => [],
				'display'  => [],
			]
		);

		$this->assertSame( '', $result['sync']['include']['ids'], 'Include IDs should be cleared when exclude is selected' );
		$this->assertSame( '15,30', $result['sync']['exclude']['ids'], 'Exclude IDs should be sanitized and stored' );
	}

	/**
	 * Test legacy separate include and exclude submissions remain supported.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function test_sanitize_main_settings_legacy_post_id_fields() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();
		$result   = $settings->sanitize_main_settings(
			[
				'provider' => [],
				'rerank'   => [],
				'sync'     => [
					'include' => [ 'ids' => '10,25' ],
					'exclude' => [ 'ids' => '30' ],
				],
				'vector'   => [],
				'display'  => [],
			]
		);

		$this->assertSame( '10,25', $result['sync']['include']['ids'], 'Legacy include IDs should still be accepted' );
		$this->assertSame( '30', $result['sync']['exclude']['ids'], 'Legacy exclude IDs should still be accepted' );
	}

	/**
	 * Test saved exclude IDs select the exclude behavior in the unified control.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function test_post_id_filter_field_uses_saved_exclude_ids() {
		update_option(
			'fe_search_ai_settings',
			[
				'sync' => [
					'include' => [ 'ids' => '' ],
					'exclude' => [ 'ids' => '15,30' ],
				],
			]
		);

		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();
		ob_start();
		$settings->post_id_filter_field_html();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'name="fe_search_ai_settings[sync][post_id_filter][ids]"', $html, 'Unified ID input should be rendered' );
		$this->assertStringContainsString( 'value="15,30"', $html, 'Saved exclude IDs should populate the unified input' );
		$this->assertMatchesRegularExpression( "/value=\"exclude\"\\s+checked='checked'/", $html, 'Exclude radio should be checked' );
	}

	/**
	 * Test that key sanitization methods exist
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_sanitization_methods_exist() {
		$settings = new \FESearchAI\Admin\FE_Search_AI_Settings();

		$this->assertTrue( method_exists( $settings, 'sanitize_sync_options' ), 'sanitize_sync_options should exist' );
		$this->assertTrue( method_exists( $settings, 'sanitize_numeric_string' ), 'sanitize_numeric_string should exist' );
		$this->assertTrue( method_exists( $settings, 'sanitize_display_options' ), 'sanitize_display_options should exist' );
	}
}
