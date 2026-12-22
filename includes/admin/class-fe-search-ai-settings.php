<?php
/**
 * Manage the settings page (UI) of the plugin.
 *
 * Responsible for registering all setting sections
 * and fields using the WordPress Settings API and rendering their HTML.
 *
 * @package    fe-search-ai
 * @subpackage Admin
 * @since 0.9.0
 * @author     FirstElement K.K. <info@firstelement.co.jp>
 * @license    GPL-2.0-or-later
 */

namespace FESearchAI\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use FESearchAI\Core\FE_Search_AI_Encryption_Helper;
use FESearchAI\Core\FE_Search_AI_License;

/**
 * The main settings page UI controller for the plugin.
 *
 * This class encapsulates all the logic for initializing and displaying the
 * various settings sections and fields, including API keys, synchronization options,
 * and display preferences.
 *
 * @since 0.9.0
 * @package    fe-search-ai
 * @subpackage Admin
 * @author     FirstElement K.K. <info@firstelement.co.jp>
 * @license    GPL-2.0-or-later
 */
class FE_Search_AI_Settings {

	/**
	 * Plugin options.
	 *
	 * @var array
	 */
	private $options = [];

	/**
	 * Whether the license is active.
	 *
	 * @var bool
	 */
	private $is_license_active = false;

	/**
	 * License alert icon.
	 *
	 * @var string
	 */
	private $license_alert_icon = '';

	/**
	 * Singleton instance for access from static render contexts.
	 *
	 * @since 1.6.0
	 * @var FE_Search_AI_Settings|null
	 */
	private static $instance = null;

	/**
	 * Constructor.
	 *
	 * Initializes the settings class and hooks into WordPress.
	 */
	public function __construct() {

		// Retrieve all configuration data
		$this->options = get_option( 'fe_search_ai_settings', [] );

		$this->is_license_active = FE_Search_AI_License::is_pro_active();

		if ( class_exists( '\\FESearchAI\\Pro\\Admin\\FE_Search_AI_Pro_Settings' ) && ! $this->is_license_active ) {
			$this->license_alert_icon = '<a href="' . admin_url( 'admin.php' )
			. '?page=fe-search-ai#tab_license">'
			. '<span class="dashicons dashicons-warning"></span></a>';
		}

		self::$instance = $this;

		add_action( 'admin_init', [ $this, 'settings_init' ] );
		add_action( 'wp_ajax_fe_search_ai_delete_system_logs', [ $this, 'ajax_delete_system_logs' ] );
		add_action( 'wp_ajax_fe_search_ai_delete_retrieval_traces', [ $this, 'ajax_delete_retrieval_traces' ] );
	}

	/**
	 * Returns the singleton settings instance.
	 *
	 * Falls back to constructing a new instance when the admin bootstrap has
	 * not created one yet, so static render contexts can access instance state.
	 *
	 * @since 1.6.0
	 * @return FE_Search_AI_Settings Settings instance.
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Renders the HTML for the main settings page wrapper and tabs.
	 *
	 * This static method outputs the <form> tag and the tab navigation.
	 * It uses do_settings_sections() and do_settings_fields() to render the
	 * content for each tab, which is defined in the settings_init() method.
	 *
	 * @since 0.9.0
	 */
	public static function render_page() {
		// Determine if the Pro license is active and the Pro add-on is installed.
		$has_pro_class = class_exists( '\\FESearchAI\\Pro\\Admin\\FE_Search_AI_Pro_Settings' );
		$is_pro        = ( FE_Search_AI_License::is_pro_active() && $has_pro_class );
		?>
		<div class="wrap">

			<?php
			// Display any settings errors
			settings_errors();

			// Get user locale
			$locale = get_user_locale();
			?>

			<?php \FESearchAI\Admin\FE_Search_AI_Admin::render_plugin_header( $is_pro ); ?>

			<div class="nav-tab-wrapper">
				<a href="#tab_provider" class="nav-tab"><?php esc_html_e( 'Providers', 'fe-search-ai' ); ?></a>
				<?php if ( class_exists( '\\FESearchAI\\Pro\\Admin\\FE_Search_AI_Pro_Settings' ) ) : ?>
					<a href="#tab_models" class="nav-tab"><?php esc_html_e( 'Models', 'fe-search-ai' ); ?></a>
				<?php endif; ?>
				<a href="#tab_prompt" class="nav-tab"><?php esc_html_e( 'Prompts', 'fe-search-ai' ); ?></a>
				<a href="#tab_search" class="nav-tab"><?php esc_html_e( 'Search', 'fe-search-ai' ); ?></a>
				<a href="#tab_sync" class="nav-tab"><?php esc_html_e( 'Data', 'fe-search-ai' ); ?></a>
				<a href="#tab_display" class="nav-tab"><?php esc_html_e( 'Display', 'fe-search-ai' ); ?></a>
				<a href="#tab_privacy" class="nav-tab"><?php esc_html_e( 'Privacy', 'fe-search-ai' ); ?></a>
				<?php if ( class_exists( '\\FESearchAI\\Pro\\Admin\\FE_Search_AI_Pro_Settings' ) ) : ?>
					<a href="#tab_security" class="nav-tab"><?php esc_html_e( 'Security', 'fe-search-ai' ); ?></a>
				<?php endif; ?>
				<a href="#tab_advanced" class="nav-tab"><?php esc_html_e( 'Advanced settings', 'fe-search-ai' ); ?></a>
				<?php
				/**
				 * Fires within the settings page's tab wrapper to add custom navigation tabs.
				 *
				 * This action is now primarily used for the License tab (and other
				 * non-Pro add-ons), as Pro-specific tabs are pre-defined above and
				 * only shown when the license is active.
				 *
				 * @since 0.9.0
				 */
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				// Hook name is properly prefixed with fe_search_ai_.
				do_action( 'fe_search_ai_settings_tabs' );
				?>
			</div>

			<form action="options.php" method="post">
				<div id="fe_search_ai_settings_inner">
					<?php
					// Use the correct settings group name defined in settings_init()
					settings_fields( 'fe-search-ai-settings-group' );
					?>

					<div id="tab_provider" class="tab-content">
						<?php do_settings_sections( 'fe_search_ai_chat_provider_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_chat_provider_section' ); ?>
						</table>

						<?php do_settings_sections( 'fe_search_ai_embedding_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_embedding_section' ); ?>
						</table>

						<?php
						/**
						 * Fires before the rerank provider fields in the Providers tab.
						 *
						 * Allows add-ons to insert provider-selection controls for retrieval
						 * pipeline features that run before reranking.
						 *
						 * @since 1.6.0
						 *
						 * @param bool $is_pro Whether the Pro plugin is active.
						 */
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
						// Hook name is properly prefixed with fe_search_ai_.
						do_action( 'fe_search_ai_before_rerank_settings_fields', $is_pro );
						?>

						<?php do_settings_sections( 'fe_search_ai_rerank_provider_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_rerank_provider_section' ); ?>
						</table>

						<?php do_settings_sections( 'fe_search_ai_api_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_api_section' ); ?>
						</table>

						<?php
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
						// Hook name is properly prefixed with fe_search_ai_.
						do_action( 'fe_search_ai_after_api_settings_fields' );
						?>

						<table class="form-table">
							<tr>
								<th scope="row"><?php esc_html_e( 'External Services', 'fe-search-ai' ); ?></th>
								<td>
									<p class="description"><?php esc_html_e( 'Configure connections to external services such as vector databases and tokenizers.', 'fe-search-ai' ); ?></p>
									<div class="fe-search-ai-provider-list">
										<?php $settings_instance = self::get_instance(); ?>
										<?php $settings_instance->japanese_tokenizer_field_html(); ?>
										<?php $settings_instance->qdrant_settings_field_html(); ?>
										<?php
										/**
										 * Fires inside the external services provider list.
										 *
										 * Allows add-ons to append expandable rows for additional
										 * external services such as other vector databases.
										 *
										 * @since 1.6.0
										 *
										 * @param object $settings Settings page instance.
										 */
										// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
										// Hook name is properly prefixed with fe_search_ai_.
										do_action( 'fe_search_ai_external_service_rows', $settings_instance );
										?>
									</div>
								</td>
							</tr>
						</table>
					</div>

					<div id="tab_sync" class="tab-content">
						<?php do_settings_sections( 'fe_search_ai_sync_options_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_sync_options_section' ); ?>
						</table>
						<?php do_settings_sections( 'fe_search_ai_sync_ui_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_sync_ui_section' ); ?>
						</table>

						<?php do_settings_sections( 'fe_search_ai_auto_sync_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_auto_sync_section' ); ?>
						</table>

						<?php do_settings_sections( 'fe_search_ai_sync_advanced_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_sync_advanced_section' ); ?>
						</table>

						<?php do_settings_sections( 'fe_search_ai_vector_store_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_vector_store_section' ); ?>
						</table>

						<?php
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
						// Hook name is properly prefixed with fe_search_ai_.
						do_action( 'fe_search_ai_after_vector_store_settings_fields', $is_pro );
						?>
					</div>

					<div id="tab_search" class="tab-content">
						<?php do_settings_sections( 'fe_search_ai_search_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_search_section' ); ?>
						</table>
						<?php
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
						// Hook name is properly prefixed with fe_search_ai_.
						do_action( 'fe_search_ai_after_search_settings_fields', $is_pro );
						?>

						<?php do_settings_sections( 'fe_search_ai_rerank_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_rerank_section' ); ?>
						</table>
					</div>

					<div id="tab_display" class="tab-content">
						<?php do_settings_sections( 'fe_search_ai_display_floating_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_display_floating_section' ); ?>
						</table>

						<?php do_settings_sections( 'fe_search_ai_display_embed_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_display_embed_section' ); ?>
						</table>

						<?php
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
						// Hook name is properly prefixed with fe_search_ai_.
						do_action( 'fe_search_ai_after_display_embed_settings_fields' );
						?>

						<?php do_settings_sections( 'fe_search_ai_display_appearance_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_display_appearance_section' ); ?>
						</table>
						<?php
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
						// Hook name is properly prefixed with fe_search_ai_.
						do_action( 'fe_search_ai_after_display_settings_fields', $is_pro );
						?>
					</div>

					<div id="tab_privacy" class="tab-content">
						<?php do_settings_sections( 'fe_search_ai_privacy_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_privacy_section' ); ?>
						</table>
						<?php
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
						// Hook name is properly prefixed with fe_search_ai_.
						do_action( 'fe_search_ai_after_privacy_settings_fields', $is_pro );
						?>
					</div>

					<div id="tab_prompt" class="tab-content">
						<?php do_settings_sections( 'fe_search_ai_prompt_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_prompt_section' ); ?>
						</table>
						<?php
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
						// Hook name is properly prefixed with fe_search_ai_.
						do_action( 'fe_search_ai_after_prompt_settings_fields' );
						?>
					</div>

					<div id="tab_advanced" class="tab-content">
						<?php do_settings_sections( 'fe_search_ai_advanced_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_advanced_section' ); ?>
						</table>
						<?php if ( $is_pro ) : ?>
						<?php endif; ?>
						<?php // Data management (previously in its own "Data" tab). ?>
						<?php do_settings_sections( 'fe_search_ai_data_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_data_section' ); ?>
						</table>
						<?php
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
						// Hook name is properly prefixed with fe_search_ai_.
						do_action( 'fe_search_ai_after_data_management_settings_fields', $is_pro );
						?>
						<?php do_settings_sections( 'fe_search_ai_uninstall_section' ); ?>
						<table class="form-table">
							<?php do_settings_fields( 'fe-search-ai', 'fe_search_ai_uninstall_section' ); ?>
						</table>
						<?php
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
						// Hook name is properly prefixed with fe_search_ai_.
						do_action( 'fe_search_ai_after_advanced_settings_fields', $is_pro );
						?>
					</div>

					<?php
					/**
					 * Fires within the main settings form to add custom tab content panels.
					 *
					 * This action is intended to be used in conjunction with the
					 * 'fe_search_ai_settings_tabs' action. It allows other plugins to render the
					 * content (the <div id="tab_...">) for the custom tabs they have added.
					 *
					 * @since 0.9.0
					 */
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
					// Hook name is properly prefixed with fe_search_ai_.
					do_action( 'fe_search_ai_settings_tabs_content' );
					?>
				</div>

				<div id="fe_search_ai_settings_footer">
					<?php submit_button( __( 'Save Settings', 'fe-search-ai' ) ); ?>
					<?php if ( 'ja' === $locale || 'ja_JP' === $locale ) : ?>
						<!-- Begin Yahoo! JAPAN Web Services Attribution Snippet -->
						<span style="margin:15px 15px 15px 15px"><a href="https://developer.yahoo.co.jp/sitemap/">Webサービス by Yahoo! JAPAN</a></span>
						<!-- End Yahoo! JAPAN Web Services Attribution Snippet -->
					<?php endif; ?>
				</div>
			</form>
		</div>
		<?php
	}

	/**
	 * Renders the checkbox to control whether embeddings are generated from summaries.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function use_summary_for_embedding_field_html() {
		$sync_options = $this->options['sync'] ?? [];
		$is_enabled   = $sync_options['use_summary_for_embedding'] ?? true;
		?>
		<input type="hidden" name="fe_search_ai_settings[sync][use_summary_for_embedding]" value="0">
		<label>
			<input type="checkbox" name="fe_search_ai_settings[sync][use_summary_for_embedding]" value="1" <?php checked( $is_enabled ); ?>>
			<?php esc_html_e( 'Use AI to extract key points from chunks and generate vector data (recommended)', 'fe-search-ai' ); ?>
		</label>
		<p class="description">
			<?php esc_html_e( 'Improves search result matching for broad questions. Additional API costs apply.', 'fe-search-ai' ); ?>
			<?php
			self::render_help_icon(
				__( 'Summary generation uses the chat AI API once per chunk during synchronization, incurring usage-based API costs proportional to the number of chunks. Generated summaries are cached, so later rebuilds only process changed content. If generation fails for a chunk, the original chunk text is embedded instead as a fallback. The structured summary is generated by extracting topics, facts, entities, and keywords from each chunk, and replaces the raw chunk as the embedding input.', 'fe-search-ai' ),
				'https://firstelementjp.github.io/fe-search-ai/#/'
			);
			?>
		</p>
		<?php
	}

	/**
	 * Renders the checkboxes controlling automatic index updates.
	 *
	 * Both triggers are opt-in because indexing calls paid AI provider APIs.
	 * Removing deleted or unpublished posts from the index always runs,
	 * regardless of these settings.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public function auto_sync_field_html() {
		$sync_options  = $this->options['sync'] ?? [];
		$realtime_sync = $sync_options['realtime_sync'] ?? true;
		$import_sync   = ! empty( $sync_options['import_sync'] );
		?>
		<input type="hidden" name="fe_search_ai_settings[sync][realtime_sync]" value="0">
		<label>
			<input type="checkbox" name="fe_search_ai_settings[sync][realtime_sync]" value="1" <?php checked( $realtime_sync ); ?>>
			<?php esc_html_e( 'Register search data in the background when posts are created or updated', 'fe-search-ai' ); ?>
		</label>
		<p class="description">
			<?php esc_html_e( 'Deleting or unpublishing a post always removes it from the index regardless of this setting. When disabled, use the Search Data Management controls above to update the index manually.', 'fe-search-ai' ); ?>
			<?php self::render_help_icon( __( 'When enabled, saving a post queues it for background indexing via WP-Cron.', 'fe-search-ai' ) ); ?>
		</p>
		<input type="hidden" name="fe_search_ai_settings[sync][import_sync]" value="0">
		<label>
			<input type="checkbox" name="fe_search_ai_settings[sync][import_sync]" value="1" <?php checked( $import_sync ); ?>>
			<?php esc_html_e( 'Register search data in the background after a bulk CSV import', 'fe-search-ai' ); ?>
		</label>
		<p class="description">
			<?php
			$fe_csv_locale = get_locale();
			$fe_csv_url    = ( 'ja' === $fe_csv_locale || 'ja_JP' === $fe_csv_locale )
				? 'https://www.firstelement.co.jp/products/fe-csv-import-export-plugin/'
				: 'https://www.firstelement.co.jp/en/products/fe-csv-import-export-plugin/';
			echo wp_kses(
				sprintf(
					/* translators: %s: Link to the FE CSV Import & Export plugin product page. */
					__( 'When enabled, posts created or updated by %s are queued for background indexing. Large imports can generate many embedding API requests and may incur significant API costs.', 'fe-search-ai' ),
					'<a href="' . esc_url( $fe_csv_url ) . '" target="_blank" rel="noopener noreferrer">FE CSV Import &amp; Export</a>'
				),
				[ 'a' => [ 'href' => true, 'target' => true, 'rel' => true ] ]
			);
			?>
		</p>
		<?php
	}

	/**
	 * Initialize the Settings API: Register the master setting and define sections/fields.
	 *
	 * This method registers the main settings group and defines all sections
	 * and fields for the settings page, including provider configuration,
	 * sync options, display settings, prompts, and advanced options.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function settings_init() {
		$settings_group = 'fe-search-ai-settings-group';
		$page_slug      = 'fe-search-ai';

		register_setting(
			$settings_group,
			'fe_search_ai_settings',
			[ 'sanitize_callback' => [ $this, 'sanitize_main_settings' ] ]
		);

		register_setting(
			$settings_group,
			'fe_search_ai_site_info',
			[ 'sanitize_callback' => [ $this, 'sanitize_site_info' ] ]
		);

		register_setting(
			$settings_group,
			'fe_search_ai_custom_prompts',
			[ 'sanitize_callback' => [ $this, 'sanitize_custom_prompts' ] ]
		);

		// ===================================================
		// Define all sections and their corresponding fields.
		// ===================================================

		// ------------------
		// Provider Tab
		// ------------------
		// API Keys Section
		add_settings_section( 'fe_search_ai_api_section', __( 'API Keys', 'fe-search-ai' ), null, $page_slug );
		add_settings_field( 'fe_search_ai_api_keys', __( 'API Keys', 'fe-search-ai' ), [ $this, 'api_keys_field_html' ], $page_slug, 'fe_search_ai_api_section' );

		// External service connection settings that are not AI model providers.
		add_settings_section( 'fe_search_ai_external_service_section', null, null, $page_slug );
		$locale = get_locale();
		if ( 'ja' === $locale || 'ja_JP' === $locale ) {
			add_settings_field( 'fe_search_ai_japanese_tokenizer', __( 'Japanese Tokenizer', 'fe-search-ai' ), [ $this, 'japanese_tokenizer_field_html' ], $page_slug, 'fe_search_ai_external_service_section' );
		}
		add_settings_field( 'fe_search_ai_qdrant_settings', __( 'Qdrant Settings', 'fe-search-ai' ), [ $this, 'qdrant_settings_field_html' ], $page_slug, 'fe_search_ai_external_service_section' );

		// Chat Model Section
		add_settings_section( 'fe_search_ai_chat_provider_section', __( 'Chat Model', 'fe-search-ai' ), null, $page_slug );
		add_settings_field( 'fe_search_ai_chat_provider', __( 'Chat AI', 'fe-search-ai' ), [ $this, 'chat_provider_field_html' ], $page_slug, 'fe_search_ai_chat_provider_section' );

		// Embedding Model Section
		add_settings_section( 'fe_search_ai_embedding_section', __( 'Vectorization Model', 'fe-search-ai' ), null, $page_slug );
		add_settings_field( 'fe_search_ai_embedding_provider', __( 'Vectorization AI', 'fe-search-ai' ), [ $this, 'embedding_provider_field_html' ], $page_slug, 'fe_search_ai_embedding_section' );

		// Rerank Model Section
		add_settings_section( 'fe_search_ai_rerank_provider_section', __( 'Rerank Model', 'fe-search-ai' ), null, $page_slug );
		add_settings_field( 'fe_search_ai_rerank_provider', __( 'Rerank AI', 'fe-search-ai' ), [ $this, 'rerank_provider_field_html' ], $page_slug, 'fe_search_ai_rerank_provider_section' );

		// ------------------
		// Data Tab
		// ------------------
		// Sync Controls Section
		add_settings_section( 'fe_search_ai_sync_ui_section', __( 'Synchronization', 'fe-search-ai' ), null, $page_slug );
		add_settings_field( 'fe_search_ai_sync_ui', __( 'Search Data Management', 'fe-search-ai' ), [ $this, 'sync_ui_field_html' ], $page_slug, 'fe_search_ai_sync_ui_section' );

		// Automatic Sync Section
		add_settings_section( 'fe_search_ai_auto_sync_section', __( 'Automatic Sync', 'fe-search-ai' ), null, $page_slug );
		add_settings_field( 'fe_search_ai_auto_sync', __( 'Automatic Search Data Registration', 'fe-search-ai' ), [ $this, 'auto_sync_field_html' ], $page_slug, 'fe_search_ai_auto_sync_section' );

		// Sync Targets Section
		add_settings_section( 'fe_search_ai_sync_options_section', __( 'Content to Sync', 'fe-search-ai' ), null, $page_slug );
		add_settings_field( 'fe_search_ai_sync_options', __( 'Search Targets', 'fe-search-ai' ), [ $this, 'sync_options_field_html' ], $page_slug, 'fe_search_ai_sync_options_section' );
		add_settings_field( 'fe_search_ai_post_id_filter', __( 'Specific Post IDs', 'fe-search-ai' ), [ $this, 'post_id_filter_field_html' ], $page_slug, 'fe_search_ai_sync_options_section' );
		add_settings_field( 'fe_search_ai_vector_store', __( 'Data Storage', 'fe-search-ai' ), [ $this, 'vector_store_field_html' ], $page_slug, 'fe_search_ai_sync_options_section' );
		add_settings_field( 'fe_search_ai_use_summary_for_embedding', __( 'Improved Question Matching', 'fe-search-ai' ), [ $this, 'use_summary_for_embedding_field_html' ], $page_slug, 'fe_search_ai_sync_options_section' );
		add_settings_field( 'fe_search_ai_sync_limit', __( 'Search Data Limit', 'fe-search-ai' ), [ $this, 'sync_limit_field_html' ], $page_slug, 'fe_search_ai_sync_options_section' );
		add_settings_field( 'fe_search_ai_batch_size', __( 'Batch Size', 'fe-search-ai' ), [ $this, 'batch_size_field_html' ], $page_slug, 'fe_search_ai_sync_options_section' );

		// Advanced Sync Section
		add_settings_section( 'fe_search_ai_sync_advanced_section', __( 'Advanced Sync Settings', 'fe-search-ai' ), null, $page_slug );

		// ------------------
		// Display Tab
		// ------------------
		// Appearance Section
		add_settings_section( 'fe_search_ai_display_appearance_section', __( 'Chat UI Appearance', 'fe-search-ai' ), null, $page_slug );
		add_settings_field( 'fe_search_ai_display_chat_text', __( 'Text & Colors', 'fe-search-ai' ), [ $this, 'display_text_color_field_html' ], $page_slug, 'fe_search_ai_display_appearance_section' );
		add_settings_field( 'fe_search_ai_display_interaction', __( 'Interaction', 'fe-search-ai' ), [ $this, 'display_interaction_field_html' ], $page_slug, 'fe_search_ai_display_appearance_section' );
		add_settings_field( 'fe_search_ai_display_footer_notice', __( 'Footer Notice', 'fe-search-ai' ), [ $this, 'display_footer_notice_field_html' ], $page_slug, 'fe_search_ai_display_appearance_section' );
		add_settings_field( 'fe_search_ai_display_page_context', __( 'Page Context', 'fe-search-ai' ), [ $this, 'display_page_context_field_html' ], $page_slug, 'fe_search_ai_display_appearance_section' );

		// Floating Mode Section
		add_settings_section( 'fe_search_ai_display_floating_section', __( 'Floating Mode Settings', 'fe-search-ai' ), null, $page_slug );
		add_settings_field( 'fe_search_ai_display_floating', __( 'Display Rules', 'fe-search-ai' ), [ $this, 'display_floating_field_html' ], $page_slug, 'fe_search_ai_display_floating_section' );

		// Embed Mode Section
		add_settings_section( 'fe_search_ai_display_embed_section', __( 'Embed Mode', 'fe-search-ai' ), null, $page_slug );
		add_settings_field( 'fe_search_ai_display_embed', __( 'Shortcode', 'fe-search-ai' ), [ $this, 'display_embed_field_html' ], $page_slug, 'fe_search_ai_display_embed_section' );

		// ------------------
		// Prompt Tab
		// ------------------
		add_settings_section( 'fe_search_ai_prompt_section', __( 'Prompt Settings', 'fe-search-ai' ), null, $page_slug );
		add_settings_field( 'fe_search_ai_site_name', __( 'Site Name (AI)', 'fe-search-ai' ), [ $this, 'site_name_field_html' ], $page_slug, 'fe_search_ai_prompt_section' );
		add_settings_field( 'fe_search_ai_site_purpose', __( 'Site Purpose (AI)', 'fe-search-ai' ), [ $this, 'site_purpose_field_html' ], $page_slug, 'fe_search_ai_prompt_section' );
		add_settings_field( 'fe_search_ai_system_prompt', __( 'Base System Prompt', 'fe-search-ai' ), [ $this, 'system_prompt_field_html' ], $page_slug, 'fe_search_ai_prompt_section' );
		add_settings_field( 'fe_search_ai_structured_output', __( 'Structured Output', 'fe-search-ai' ), [ $this, 'structured_output_field_html' ], $page_slug, 'fe_search_ai_prompt_section' );

		// ------------------
		// Privacy Tab
		// ------------------
		add_settings_section( 'fe_search_ai_privacy_section', __( 'Privacy and Data Handling', 'fe-search-ai' ), null, $page_slug );
		add_settings_field( 'fe_search_ai_privacy_summary', __( 'Current Data Handling', 'fe-search-ai' ), [ $this, 'privacy_summary_field_html' ], $page_slug, 'fe_search_ai_privacy_section' );
		add_settings_field( 'fe_search_ai_display_links', __( 'Legal Documents', 'fe-search-ai' ), [ $this, 'display_links_field_html' ], $page_slug, 'fe_search_ai_privacy_section' );

		// ------------------
		// Search Tab
		// ------------------
		add_settings_section( 'fe_search_ai_search_section', __( 'Search Behavior', 'fe-search-ai' ), null, $page_slug );
		add_settings_field( 'fe_search_ai_hybrid_search', __( 'Hybrid Search', 'fe-search-ai' ), [ $this, 'hybrid_search_field_html' ], $page_slug, 'fe_search_ai_search_section' );
		add_settings_field( 'fe_search_ai_contextual_query', __( 'Search Term Expansion', 'fe-search-ai' ), [ $this, 'contextual_query_field_html' ], $page_slug, 'fe_search_ai_search_section' );

		// Reranker Tuning Section
		add_settings_section( 'fe_search_ai_rerank_section', __( 'Reranker Tuning', 'fe-search-ai' ), null, $page_slug );
		add_settings_field( 'fe_search_ai_rerank_settings', __( 'Reranker Tuning', 'fe-search-ai' ), [ $this, 'rerank_settings_field_html' ], $page_slug, 'fe_search_ai_rerank_section' );

		// ------------------
		// Advanced Tab
		// ------------------
		// Advanced settings
		add_settings_section( 'fe_search_ai_advanced_section', __( 'Advanced Settings', 'fe-search-ai' ), null, $page_slug );
		add_settings_field( 'fe_search_ai_display_advanced', __( 'Assets Loading', 'fe-search-ai' ), [ $this, 'display_advanced_field_html' ], $page_slug, 'fe_search_ai_advanced_section' );
		add_settings_field( 'fe_search_ai_debug_mode_enabled', __( 'Debug Mode', 'fe-search-ai' ), [ $this, 'debug_mode_field_html' ], $page_slug, 'fe_search_ai_advanced_section' );
		add_settings_field( 'fe_search_ai_log_retention_days', __( 'Log Retention (days)', 'fe-search-ai' ), [ $this, 'log_retention_days_field_html' ], $page_slug, 'fe_search_ai_advanced_section' );
		add_settings_field( 'fe_search_ai_retrieval_trace', __( 'Retrieval Trace Persistence', 'fe-search-ai' ), [ $this, 'retrieval_trace_field_html' ], $page_slug, 'fe_search_ai_advanced_section' );

		// Data delete
		add_settings_section( 'fe_search_ai_data_section', __( 'Data Management', 'fe-search-ai' ), null, $page_slug );
		add_settings_field( 'fe_search_ai_delete_vectors_ui', __( 'Delete Synced Data', 'fe-search-ai' ), [ $this, 'delete_vectors_ui_field_html' ], $page_slug, 'fe_search_ai_data_section' );
		add_settings_field( 'fe_search_ai_delete_system_logs_ui', __( 'Delete System Logs', 'fe-search-ai' ), [ $this, 'delete_system_logs_ui_field_html' ], $page_slug, 'fe_search_ai_data_section' );
		add_settings_field( 'fe_search_ai_delete_retrieval_traces_ui', __( 'Delete Retrieval Traces', 'fe-search-ai' ), [ $this, 'delete_retrieval_traces_ui_field_html' ], $page_slug, 'fe_search_ai_data_section' );

		// Uninstall behavior is rendered after all delete actions, including Pro-injected rows.
		add_settings_section( 'fe_search_ai_uninstall_section', null, null, $page_slug );
		add_settings_field( 'fe_search_ai_delete_on_uninstall', __( 'Delete Data on Uninstall', 'fe-search-ai' ), [ $this, 'delete_on_uninstall_field_html' ], $page_slug, 'fe_search_ai_uninstall_section' );
	}

	/**
	 * Renders the HTML for the reranker settings section.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function rerank_settings_field_html() {
		$rerank                 = $this->options['rerank'] ?? [];
		$top_n                  = isset( $rerank['top_n'] ) ? (int) $rerank['top_n'] : 5;
		$initial_k              = isset( $rerank['initial_k'] ) ? (int) $rerank['initial_k'] : 50;
		$keyword_initial_k      = isset( $rerank['keyword_initial_k'] ) ? min( max( (int) $rerank['keyword_initial_k'], 5 ), 200 ) : 100;
		$hybrid_candidate_limit = isset( $rerank['hybrid_candidate_limit'] ) ? min( max( (int) $rerank['hybrid_candidate_limit'], 5 ), 200 ) : 50;
		$candidate_limit        = isset( $rerank['candidate_limit'] ) ? min( max( (int) $rerank['candidate_limit'], 10 ), 200 ) : 50;
		$timeout_sec            = isset( $rerank['timeout_sec'] ) ? (int) $rerank['timeout_sec'] : 15;
		?>
		<div class="fe-search-ai-boxed-option">
			<p class="description">
				<?php esc_html_e( 'Reranking improves answer quality and reduces the amount of context sent to the LLM by selecting the most relevant chunks.', 'fe-search-ai' ); ?>
			</p>
			<p class="description">
				<?php esc_html_e( 'Adjust how retrieval candidates are sent to the selected rerank provider. Enable the reranker and select its provider in the Providers tab.', 'fe-search-ai' ); ?>
			</p>
			<table class="form-table">
				<tr>
					<th scope="row"><label for="fe_search_ai_rerank_top_n"><?php esc_html_e( 'Top N chunks for LLM', 'fe-search-ai' ); ?></label></th>
					<td>
						<input type="number" min="1" max="20" step="1" id="fe_search_ai_rerank_top_n" name="fe_search_ai_settings[rerank][top_n]" value="<?php echo esc_attr( $top_n ); ?>" class="small-text">
						<p class="description"><?php esc_html_e( 'Only the top N reranked chunks will be sent to the LLM.', 'fe-search-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fe_search_ai_rerank_initial_k"><?php esc_html_e( 'Initial candidates (vector search)', 'fe-search-ai' ); ?></label></th>
					<td>
						<input type="number" min="5" max="200" step="1" id="fe_search_ai_rerank_initial_k" name="fe_search_ai_settings[rerank][initial_k]" value="<?php echo esc_attr( $initial_k ); ?>" class="small-text">
						<p class="description"><?php esc_html_e( 'How many candidates to retrieve from the vector search before reranking.', 'fe-search-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fe_search_ai_keyword_initial_k"><?php esc_html_e( 'Initial candidates (keyword search)', 'fe-search-ai' ); ?></label></th>
					<td>
						<input type="number" min="5" max="200" step="1" id="fe_search_ai_keyword_initial_k" name="fe_search_ai_settings[rerank][keyword_initial_k]" value="<?php echo esc_attr( $keyword_initial_k ); ?>" class="small-text">
						<p class="description"><?php esc_html_e( 'How many candidates to retrieve from the keyword index before reranking. Applies when vector search via Qdrant is not in use.', 'fe-search-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fe_search_ai_hybrid_candidate_limit"><?php esc_html_e( 'Hybrid candidate limit', 'fe-search-ai' ); ?></label></th>
					<td>
						<input type="number" min="5" max="200" step="1" id="fe_search_ai_hybrid_candidate_limit" name="fe_search_ai_settings[rerank][hybrid_candidate_limit]" value="<?php echo esc_attr( $hybrid_candidate_limit ); ?>" class="small-text">
						<p class="description"><?php esc_html_e( 'When hybrid search is enabled, retrieve this many candidates from each of vector and keyword search before RRF. The merged candidate pool can be larger.', 'fe-search-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fe_search_ai_rerank_candidate_limit"><?php esc_html_e( 'Rerank candidate limit', 'fe-search-ai' ); ?></label></th>
					<td>
						<input type="number" min="10" max="200" step="1" id="fe_search_ai_rerank_candidate_limit" name="fe_search_ai_settings[rerank][candidate_limit]" value="<?php echo esc_attr( $candidate_limit ); ?>" class="small-text">
						<p class="description"><?php esc_html_e( 'Maximum number of merged candidates sent to the selected rerank provider. Higher values can recover lower-ranked matches but increase API cost and latency.', 'fe-search-ai' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fe_search_ai_rerank_timeout"><?php esc_html_e( 'Rerank timeout (sec)', 'fe-search-ai' ); ?></label></th>
					<td>
						<input type="number" min="1" max="60" step="1" id="fe_search_ai_rerank_timeout" name="fe_search_ai_settings[rerank][timeout_sec]" value="<?php echo esc_attr( $timeout_sec ); ?>" class="small-text">
					</td>
				</tr>
			</table>
		</div>
		<?php
	}

	/**
	 * Renders the HTML for the vector storage configuration section.
	 *
	 * This method outputs checkboxes for selecting MariaDB/MySQL and/or Qdrant
	 * as storage backends for chunk data and vector embeddings.
	 * It displays database engine information and configuration guidance.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function vector_store_field_html() {
		$vector     = $this->options['vector'] ?? [];
		$current    = $vector['store'] ?? 'mariadb';
		$stores     = isset( $vector['stores'] ) && is_array( $vector['stores'] ) ? $vector['stores'] : [];
		$mariadb_on = isset( $stores['mariadb'] ) ? ! empty( $stores['mariadb'] ) : ( 'mariadb' === $current );
		$qdrant_on  = isset( $stores['qdrant'] ) ? ! empty( $stores['qdrant'] ) : true;
		$hybrid_on  = ! empty( $vector['hybrid_search'] );
		if ( $hybrid_on ) {
			$mariadb_on = true;
			$qdrant_on  = true;
		}
		$endpoint          = $vector['qdrant']['endpoint'] ?? '';
		$collection        = $vector['qdrant']['collection'] ?? '';
		$encrypted_key     = $vector['qdrant']['api_key'] ?? '';
		$api_key           = FE_Search_AI_Encryption_Helper::decrypt( $encrypted_key );
		$qdrant_configured = ! empty( $endpoint ) && ! empty( $collection ) && ! empty( $api_key );
		global $wpdb;
		$db_version = method_exists( $wpdb, 'db_version' ) ? (string) $wpdb->db_version() : '';
		$db_engine  = '';
		if ( false !== stripos( $db_version, 'mariadb' ) ) {
			$db_engine = 'MariaDB';
		} elseif ( false !== stripos( $db_version, 'mysql' ) ) {
			$db_engine = 'MySQL';
		}
		$base_label   = __( 'WordPress database', 'fe-search-ai' );
		$engine_label = $db_engine ? sprintf( '%s (%s)', $db_engine, $base_label ) : $base_label;
		?>
		<div class="fe-search-ai-boxed-option">
			<p>
				<?php esc_html_e( 'Choose where chunk data (and, when applicable, vector data) are stored.', 'fe-search-ai' ); ?>
			</p>
			<fieldset>
				<label>
					<input type="hidden" name="fe_search_ai_settings[vector][stores][mariadb]" value="0">
					<input
						type="checkbox"
						name="fe_search_ai_settings[vector][stores][mariadb]"
						value="mariadb"
						class="fe-search-ai-vector-store-checkbox"
						data-store="mariadb"
						<?php checked( $mariadb_on ); ?>
					>
					<?php echo esc_html( $engine_label ); ?>
					<br>
					<span style="display:inline-block; margin-left:24px; color:#666; font-size:11px;">
						<?php esc_html_e( 'Performs simple and fast keyword search. No vector database required, easy to deploy and operate.', 'fe-search-ai' ); ?>
					</span>
				</label>
				<label>
					<input type="hidden" name="fe_search_ai_settings[vector][stores][qdrant]" value="0">
					<input
						type="checkbox"
						name="fe_search_ai_settings[vector][stores][qdrant]"
						value="qdrant"
						class="fe-search-ai-vector-store-checkbox"
						data-store="qdrant"
						<?php checked( $qdrant_on ); ?>
					>
					<?php esc_html_e( 'Qdrant (external vector database)', 'fe-search-ai' ); ?>
				</label>
			</fieldset>
			<p id="fe_search_ai_hybrid_storage_notice" class="description" <?php echo esc_attr( $hybrid_on ? '' : 'hidden' ); ?>>
				<?php
				printf(
					/* translators: 1: opening link tag, 2: closing link tag */
					esc_html__( 'Hybrid Search is enabled in the %1$sSearch tab%2$s, so both databases are required.', 'fe-search-ai' ),
					'<a href="#tab_search" class="fe-search-ai-tab-link">',
					'</a>'
				);
				?>
			</p>
			<?php if ( $qdrant_on && ! $qdrant_configured ) : ?>
				<p class="fe-search-ai-warning" style="color: #d63638; margin-top: 5px;">
					<?php
					printf(
						/* translators: 1: opening link tag, 2: closing link tag */
						esc_html__( 'Please configure the Qdrant endpoint, API key, and collection in the %1$sProviders tab%2$s.', 'fe-search-ai' ),
						'<a href="#tab_provider" class="fe-search-ai-tab-link">',
						'</a>'
					);
					?>
				</p>
			<?php endif; ?>
			<p class="description">
				<?php
				if ( ! empty( $endpoint ) && ! empty( $collection ) ) {
					printf(
						/* translators: 1: opening link tag, 2: closing link tag */
						esc_html__( 'Qdrant connection settings are managed in the %1$sProviders tab%2$s.', 'fe-search-ai' ),
						'<a href="#tab_provider" class="fe-search-ai-tab-link">',
						'</a>'
					);
				} else {
					printf(
						/* translators: 1: opening link tag, 2: closing link tag */
						esc_html__( 'To use Qdrant, configure the endpoint, API key, and collection in the %1$sProviders tab%2$s.', 'fe-search-ai' ),
						'<a href="#tab_provider" class="fe-search-ai-tab-link">',
						'</a>'
					);
				}
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Renders the HTML for the hybrid search setting.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function hybrid_search_field_html() {
		$vector     = $this->options['vector'] ?? [];
		$is_enabled = isset( $vector['hybrid_search'] ) ? ! empty( $vector['hybrid_search'] ) : true;
		?>
		<div class="fe-search-ai-boxed-option">
			<p>
				<input type="hidden" name="fe_search_ai_settings[vector][hybrid_search]" value="0">
				<label>
					<input
						type="checkbox"
						id="fe_search_ai_hybrid_search"
						name="fe_search_ai_settings[vector][hybrid_search]"
						value="1"
						<?php checked( $is_enabled ); ?>
					>
					<?php esc_html_e( 'Enable hybrid search', 'fe-search-ai' ); ?>
				</label>
			</p>
			<p class="description">
				<?php esc_html_e( 'Hybrid search uses both the WordPress keyword index and Qdrant vector search. When enabled, both data storage options are required.', 'fe-search-ai' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Renders the HTML for the Qdrant vector database settings section.
	 *
	 * This method outputs input fields for Qdrant endpoint URL, API key,
	 * and collection name configuration. It provides descriptions for
	 * each field and handles secure API key management.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function qdrant_settings_field_html() {
		$vector        = $this->options['vector'] ?? [];
		$endpoint      = $vector['qdrant']['endpoint'] ?? '';
		$collection    = $vector['qdrant']['collection'] ?? '';
		$encrypted_key = $vector['qdrant']['api_key'] ?? '';
		$api_key       = FE_Search_AI_Encryption_Helper::decrypt( $encrypted_key );

		$stores    = isset( $vector['stores'] ) && is_array( $vector['stores'] ) ? $vector['stores'] : [];
		$qdrant_on = isset( $stores['qdrant'] ) ? ! empty( $stores['qdrant'] ) : true;
		if ( ! empty( $vector['hybrid_search'] ) ) {
			$qdrant_on = true;
		}
		$configured = ( '' !== trim( (string) $endpoint ) && '' !== trim( (string) $collection ) && '' !== trim( (string) $api_key ) );

		$badges = [];
		if ( $qdrant_on && $configured ) {
			$badges[] = [
				'type'  => 'inuse',
				'label' => __( 'In use: Data storage', 'fe-search-ai' ),
			];
		}
		$badges[] = $configured
			? [
				'type'  => 'set',
				'label' => __( 'Configured', 'fe-search-ai' ),
			]
			: [
				'type'  => 'unset',
				'label' => __( 'Not configured', 'fe-search-ai' ),
			];

		self::render_provider_row_start(
			[
				'id'     => 'qdrant',
				'name'   => 'Qdrant',
				'model'  => '' !== trim( (string) $collection ) ? $collection : '',
				'badges' => $badges,
				'open'   => false,
			]
		);
		?>
		<p class="description">
			<?php esc_html_e( 'Connect to Qdrant Cloud or a self-hosted Qdrant instance.', 'fe-search-ai' ); ?>
			<?php
			self::render_help_icon(
				__( 'With Qdrant Cloud free accounts, collections may be deleted after a period of inactivity. The collection name should match the collection used during synchronization.', 'fe-search-ai' ),
				'https://firstelementjp.github.io/fe-search-ai/#/'
			);
			?>
		</p>

		<div class="fe-search-ai-field-row">
			<label for="fe_search_ai_qdrant_endpoint"><?php esc_html_e( 'Endpoint URL', 'fe-search-ai' ); ?></label>
			<input
				type="url"
				id="fe_search_ai_qdrant_endpoint"
				name="fe_search_ai_settings[vector][qdrant][endpoint]"
				value="<?php echo esc_attr( $endpoint ); ?>"
				class="regular-text"
				placeholder="https://your-instance.qdrant.io:6333"
			>
			<p class="description"><?php esc_html_e( 'The base URL of your Qdrant HTTP API, including the port.', 'fe-search-ai' ); ?></p>
		</div>

		<div class="fe-search-ai-field-row">
			<label for="fe_search_ai_qdrant_api_key"><?php esc_html_e( 'API Key', 'fe-search-ai' ); ?></label>
			<input
				type="password"
				id="fe_search_ai_qdrant_api_key"
				name="fe_search_ai_settings[vector][qdrant][api_key]"
				value="<?php echo esc_attr( $api_key ); ?>"
				class="regular-text"
			>
			<p class="description"><?php esc_html_e( 'If you leave this field empty, the previously saved API key will be kept.', 'fe-search-ai' ); ?></p>
		</div>

		<div class="fe-search-ai-field-row">
			<label for="fe_search_ai_qdrant_collection"><?php esc_html_e( 'Collection Name', 'fe-search-ai' ); ?></label>
			<input
				type="text"
				id="fe_search_ai_qdrant_collection"
				name="fe_search_ai_settings[vector][qdrant][collection]"
				value="<?php echo esc_attr( $collection ); ?>"
				class="regular-text"
				placeholder="collection-1"
			>
		</div>
		<?php
		self::render_provider_row_end();
	}

	/**
	 * Renders the HTML for the chat provider selection section.
	 *
	 * This method outputs a dropdown menu for selecting the AI chat provider
	 * (OpenAI, Google, Anthropic, etc.) with support for provider filtering
	 * via hooks. It displays the current selection and provider descriptions.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function chat_provider_field_html() {
		$provider = $this->options['provider']['chat'] ?? 'openai';

		$providers = [
			'openai'    => __( 'OpenAI（GPT）', 'fe-search-ai' ),
			'anthropic' => __( 'Anthropic (Claude)', 'fe-search-ai' ),
			'google'    => __( 'Google (Gemini)', 'fe-search-ai' ),
		];

		/**
		 * Filters the array of available AI chat providers.
		 *
		 * This hook allows other plugins or themes to add, remove, or modify
		 * the AI models available for selection in the settings.
		 *
		 * @since 0.9.0
		 *
		 * @param array $providers An associative array of AI providers,
		 * where the key is the provider slug (e.g., 'openai')
		 * and the value is the display name (e.g., 'OpenAI (GPT-4o)').
		 */
		// Hook name is properly prefixed with fe_search_ai_.
		$providers = apply_filters( 'fe_search_ai_chat_providers', $providers );

		?>
		<p class="description">
			<?php esc_html_e( 'Select the AI that generates answers for the user.', 'fe-search-ai' ); ?>
		</p>
		<select name="fe_search_ai_settings[provider][chat]">
			<?php foreach ( $providers as $key => $name ) : ?>
				<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $provider, $key ); ?>>
					<?php echo esc_html( $name ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * Renders the HTML for the rerank provider selection section.
	 *
	 * This method outputs the reranker activation control and a dropdown menu
	 * for selecting the AI rerank provider used for reranking search results.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function rerank_provider_field_html() {
		$provider = $this->options['provider']['rerank'] ?? 'cohere';
		$rerank   = $this->options['rerank'] ?? [];
		$enabled  = isset( $rerank['enabled'] ) ? ! empty( $rerank['enabled'] ) : false;

		// Check whether the API key required by the selected rerank provider is configured.
		// Keys for Pro or custom providers are managed outside the free settings.
		if ( 'openai_decision' === $provider ) {
			$encrypted_key = $this->options['provider']['openai_key'] ?? '';
			$api_key       = FE_Search_AI_Encryption_Helper::decrypt( $encrypted_key );
			$has_api_key   = ! empty( $api_key );
		} elseif ( 'cohere' === $provider ) {
			$encrypted_key = $this->options['provider']['cohere_key'] ?? '';
			if ( '' === $encrypted_key ) {
				$encrypted_key = $rerank['cohere_api_key'] ?? '';
			}
			$api_key     = FE_Search_AI_Encryption_Helper::decrypt( $encrypted_key );
			$has_api_key = ! empty( $api_key );
		} else {
			$has_api_key = true;
		}

		$providers = [
			'openai_decision' => 'OpenAI Decisions (GPT-6 Luna)',
			'cohere'          => 'Cohere (Rerank)',
		];

		/**
		 * Filters the array of available AI rerank providers.
		 *
		 * This hook allows other plugins or themes to add, remove, or modify
		 * the AI models available for selection for the reranking process.
		 *
		 * @since 0.9.0
		 *
		 * @param array $providers An associative array of AI rerank providers,
		 * where the key is the provider slug (e.g., 'cohere')
		 * and the value is the display name (e.g., 'Cohere (Rerank)').
		 */
		// Hook name is properly prefixed with fe_search_ai_.
		$providers = apply_filters( 'fe_search_ai_rerank_providers', $providers );

		?>
		<p class="description">
			<?php esc_html_e( 'Select the AI model that reorders search results by relevance to the question intent.', 'fe-search-ai' ); ?>
			<?php
			self::render_help_icon(
				__( 'Reranking sends the query and retrieved content to the selected API and incurs usage-based API costs. The reranker re-scores the initial candidates and only the most relevant chunks are passed to the chat AI, which improves answer quality but adds latency and API usage per search.', 'fe-search-ai' ),
				'https://firstelementjp.github.io/fe-search-ai/#/'
			);
			?>
		</p>
		<input type="hidden" name="fe_search_ai_settings[rerank][enabled]" value="0">
		<p>
			<label>
				<input type="checkbox" id="fe_search_ai_rerank_enabled" name="fe_search_ai_settings[rerank][enabled]" value="1" <?php checked( $enabled ); ?>>
				<?php esc_html_e( 'Enable reranker (recommended)', 'fe-search-ai' ); ?>
			</label>
		</p>
		<select id="fe_search_ai_rerank_provider" name="fe_search_ai_settings[provider][rerank]" <?php disabled( ! $enabled ); ?>>
			<?php foreach ( $providers as $key => $name ) : ?>
				<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $provider, $key ); ?>>
					<?php echo esc_html( $name ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<div id="fe_search_ai_cohere_rerank_note" <?php echo 'cohere' === $provider ? '' : 'hidden'; ?>>
			<p class="description">
				<?php
					echo wp_kses(
						sprintf(
							/* translators: %s: Cohere Rerank API keys URL */
							__( '<a href="%s" target="_blank" rel="noopener">Cohere Rerank</a> free account Trial keys can be used for free but have rate limits and are not licensed for commercial use. Please obtain a Production key for commercial purposes.', 'fe-search-ai' ),
							'https://dashboard.cohere.com/welcome/login?redirect_uri=%2Fapi-keys'
						),
						[
							'a' => [
								'href'   => [],
								'target' => [],
								'rel'    => [],
							],
						]
					);
				?>
			</p>
		</div>
		<?php if ( $enabled && ! $has_api_key ) : ?>
			<p class="fe-search-ai-warning" style="color: #d63638; margin-top: 5px;">
				<?php
				if ( 'openai_decision' === $provider ) {
					printf(
						/* translators: 1: opening link tag, 2: closing link tag */
						esc_html__( 'Please configure the OpenAI API key in the %1$sAPI Keys section%2$s.', 'fe-search-ai' ),
						'<a href="#tab_provider" class="fe-search-ai-tab-link">',
						'</a>'
					);
				} else {
					printf(
						/* translators: 1: opening link tag, 2: closing link tag */
						esc_html__( 'Please configure the API key for the selected rerank provider in the %1$sAPI Keys section%2$s.', 'fe-search-ai' ),
						'<a href="#tab_provider" class="fe-search-ai-tab-link">',
						'</a>'
					);
				}
				?>
			</p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Renders the HTML for the embedding provider selection section.
	 *
	 * This method outputs a dropdown menu for selecting the AI embedding
	 * provider used for vectorization. It supports provider filtering via
	 * hooks and includes descriptions for each available provider.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function embedding_provider_field_html() {
		$provider = $this->options['provider']['embedding'] ?? 'openai';

		$providers = [
			'openai' => 'OpenAI (text-embedding-3)',
			'google' => 'Google (text-embedding-004)',
		];

		/**
		 * Filters the array of available AI embedding providers.
		 *
		 * This hook allows other plugins or themes to add, remove, or modify
		 * the AI models available for selection for the vectorization process.
		 *
		 * @since 0.9.0
		 *
		 * @param array $providers An associative array of AI embedding providers,
		 * where the key is the provider slug (e.g., 'google')
		 * and the value is the display name (e.g., 'Google (text-embedding-004)').
		 */
		// Hook name is properly prefixed with fe_search_ai_.
		$providers = apply_filters( 'fe_search_ai_embedding_providers', $providers );

		?>
		<p class="description">
			<?php esc_html_e( 'Select the embedding AI model used for content search.', 'fe-search-ai' ); ?>
			<?php
			self::render_help_icon(
				__( 'The embedding model generates vector data from content and user questions, which is used to determine the relevance between user questions and content. Changing the model requires a full index rebuild.', 'fe-search-ai' ),
				'https://firstelementjp.github.io/fe-search-ai/#/'
			);
			?>
		</p>
		<select name="fe_search_ai_settings[provider][embedding]">
			<?php foreach ( $providers as $key => $name ) : ?>
				<option
					value="<?php echo esc_attr( $key ); ?>" <?php selected( $provider, $key ); ?>
					<?php
					if ( 'anthropic' === $key ) {
						echo 'disabled="disabled"';}
					?>
				>
					<?php echo esc_html( $name ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * Renders the opening markup of an expandable provider row.
	 *
	 * Outputs a <details> element whose summary line carries the provider name,
	 * the active model text, and status badges. Callers render the row body
	 * themselves and close the row with render_provider_row_end().
	 *
	 * Badges are arrays with a `type` key (inuse, set, unset, role) and a
	 * `label` key. This helper is shared with the Pro plugin so that injected
	 * provider rows keep the same markup and styling.
	 *
	 * @since 1.6.0
	 * @param array $args {
	 *     Row configuration.
	 *
	 *     @type string $id         Unique row identifier used for the element id attribute.
	 *     @type string $name       Provider display name.
	 *     @type string $model      Model or secondary text shown next to the name.
	 *     @type array  $badges     List of badges, each with `type` and `label` keys.
	 *     @type bool   $open       Whether the row starts expanded.
	 *     @type string $class      Additional CSS class for the details element.
	 * }
	 * @return void
	 */
	public static function render_provider_row_start( $args ) {
		$defaults = [
			'id'     => '',
			'name'   => '',
			'model'  => '',
			'badges' => [],
			'open'   => false,
			'class'  => '',
		];
		$args     = array_merge( $defaults, is_array( $args ) ? $args : [] );
		$id_attr  = '' !== $args['id'] ? ' id="fe-search-ai-provider-' . esc_attr( $args['id'] ) . '"' : '';
		$classes  = 'fe-search-ai-provider-row' . ( '' !== $args['class'] ? ' ' . esc_attr( $args['class'] ) : '' );
		?>
		<details class="<?php echo esc_attr( $classes ); ?>"<?php echo wp_kses_post( $id_attr ); ?><?php echo $args['open'] ? ' open' : ''; ?>>
			<summary>
				<span class="fe-search-ai-pr-name"><?php echo esc_html( $args['name'] ); ?></span>
				<?php if ( '' !== $args['model'] ) : ?>
					<span class="fe-search-ai-pr-model"><?php echo esc_html( $args['model'] ); ?></span>
				<?php endif; ?>
				<?php foreach ( (array) $args['badges'] as $badge ) : ?>
					<?php
					if ( ! is_array( $badge ) || empty( $badge['label'] ) ) {
						continue;
					}
					$type = isset( $badge['type'] ) ? sanitize_html_class( $badge['type'] ) : 'role';
					?>
					<span class="fe-search-ai-badge fe-search-ai-badge-<?php echo esc_attr( $type ); ?>"><?php echo esc_html( $badge['label'] ); ?></span>
				<?php endforeach; ?>
			</summary>
			<div class="fe-search-ai-pr-body">
		<?php
	}

	/**
	 * Renders the closing markup of an expandable provider row.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public static function render_provider_row_end() {
		?>
			</div>
		</details>
		<?php
	}

	/**
	 * Renders a help icon with a hover/focus tooltip and an optional docs link.
	 *
	 * Long technical explanations belong in the tooltip or the manual so that
	 * the settings UI stays compact. The tooltip is pure CSS and opens on
	 * hover or keyboard focus.
	 *
	 * @since 1.6.0
	 * @param string $text     Tooltip text (plain text, escaped on output).
	 * @param string $docs_url Optional documentation URL appended as a "Learn more" link.
	 * @return void
	 */
	public static function render_help_icon( $text, $docs_url = '' ) {
		if ( '' === trim( (string) $text ) ) {
			return;
		}
		?>
		<span class="fe-search-ai-help" tabindex="0">
			<span class="fe-search-ai-help-icon" aria-hidden="true">?</span>
			<span class="screen-reader-text"><?php esc_html_e( 'Help', 'fe-search-ai' ); ?></span>
			<span class="fe-search-ai-help-bubble" role="tooltip">
				<?php echo esc_html( $text ); ?>
				<?php if ( '' !== $docs_url ) : ?>
					<a href="<?php echo esc_url( $docs_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more', 'fe-search-ai' ); ?> &raquo;</a>
				<?php endif; ?>
			</span>
		</span>
		<?php
	}

	/**
	 * Determines which retrieval roles each core provider currently serves.
	 *
	 * Used to compute the "in use" badges and the initial expansion state of
	 * the provider rows.
	 *
	 * @since 1.6.0
	 * @return array Map of provider key to a list of role labels.
	 */
	private function get_provider_role_usage() {
		$chat_provider      = $this->options['provider']['chat'] ?? 'openai';
		$embedding_provider = $this->options['provider']['embedding'] ?? 'openai';
		$rerank_provider    = $this->options['provider']['rerank'] ?? 'cohere';
		$rerank_enabled     = ! empty( $this->options['rerank']['enabled'] );

		$usage = [
			'openai'    => [],
			'anthropic' => [],
			'google'    => [],
			'cohere'    => [],
		];

		if ( isset( $usage[ $chat_provider ] ) ) {
			$usage[ $chat_provider ][] = __( 'Chat', 'fe-search-ai' );
		}
		if ( isset( $usage[ $embedding_provider ] ) ) {
			$usage[ $embedding_provider ][] = __( 'Vectorization', 'fe-search-ai' );
		}
		if ( $rerank_enabled ) {
			if ( 'openai_decision' === $rerank_provider ) {
				$usage['openai'][] = __( 'Rerank', 'fe-search-ai' );
			} elseif ( 'cohere' === $rerank_provider ) {
				$usage['cohere'][] = __( 'Rerank', 'fe-search-ai' );
			}
		}

		/**
		 * Filters the provider-to-role usage map used for status badges.
		 *
		 * Add-ons can mark additional providers as in use, or add roles for
		 * pipeline features such as query routing.
		 *
		 * @since 1.6.0
		 *
		 * @param array $usage Map of provider key to a list of role labels.
		 */
		// Hook name is properly prefixed with fe_search_ai_.
		return apply_filters( 'fe_search_ai_provider_role_usage', $usage );
	}

	/**
	 * Builds the status badges for a provider row.
	 *
	 * @since 1.6.0
	 * @param array $roles         Role labels the provider currently serves.
	 * @param bool  $has_key       Whether a usable API key is stored.
	 * @param bool  $key_relevant  Whether an API key is meaningful for this row.
	 * @return array Badge definitions for render_provider_row_start().
	 */
	public static function build_provider_badges( $roles, $has_key, $key_relevant = true ) {
		$badges = [];
		$in_use = ! empty( $roles );
		if ( $in_use ) {
			$badges[] = [
				'type'  => 'inuse',
				/* translators: %s: slash-separated list of roles such as "Chat / Rerank". */
				'label' => sprintf( __( 'In use: %s', 'fe-search-ai' ), implode( ' / ', $roles ) ),
			];
		}
		if ( $key_relevant ) {
			if ( $has_key ) {
				$badges[] = [
					'type'  => 'set',
					'label' => __( 'Key configured', 'fe-search-ai' ),
				];
			} elseif ( $in_use ) {
				// A provider selected for a role but missing its API key is
				// a misconfiguration, so warn in red instead of neutral gray.
				$badges[] = [
					'type'  => 'missing',
					'label' => __( 'Key missing', 'fe-search-ai' ),
				];
			} else {
				$badges[] = [
					'type'  => 'unset',
					'label' => __( 'Not configured', 'fe-search-ai' ),
				];
			}
		}
		return $badges;
	}

	/**
	 * Renders the API keys table for all providers.
	 *
	 * This method displays all API providers in a table format with
	 * columns for API key creation, API key input, connection test, and model.
	 *
	 * @since 0.9.0
	 */
	public function api_keys_field_html() {
		// Define provider data
		$providers = [
			'openai'    => [
				'name'          => 'OpenAI (GPT)',
				'api_url'       => 'https://platform.openai.com/api-keys',
				'description'   => __( 'Enter your OpenAI API key.', 'fe-search-ai' ),
				'default_model' => 'gpt-6-luna',
			],
			'anthropic' => [
				'name'          => 'Anthropic (Claude)',
				'api_url'       => 'https://console.anthropic.com/',
				'description'   => __( 'Enter your Anthropic API key.', 'fe-search-ai' ),
				'default_model' => 'claude-sonnet-5-5',
			],
			'google'    => [
				'name'          => 'Google (Gemini)',
				'api_url'       => 'https://console.cloud.google.com/apis/credentials',
				'description'   => __( 'Enter your Google Cloud API key.', 'fe-search-ai' ),
				'default_model' => 'gemini-3.5-flash-lite',
			],
			'cohere'    => [
				'name'          => 'Cohere (Rerank)',
				'api_url'       => 'https://dashboard.cohere.com/api-keys',
				'description'   => __( 'Enter your Cohere API key.', 'fe-search-ai' ),
				'default_model' => 'rerank-v3.5',
			],
		];
		?>
		<p class="description">
			<?php esc_html_e( 'Enter your API keys for the AI providers you want to use.', 'fe-search-ai' ); ?>
		</p>
		
		<details id="fe_search_ai_api_usage_limits">
			<summary>
				<?php esc_html_e( 'API usage limits and costs', 'fe-search-ai' ); ?>
			</summary>
			<div>
				<p>
					<?php esc_html_e( 'Generate an API key in the dashboard of each AI provider you plan to use and enter it in the fields below. These APIs are billed based on usage. Before enabling the chat, please review each provider\'s pricing. To help prevent unexpected token usage due to misconfiguration or abuse, this plugin applies built-in rate limits.', 'fe-search-ai' ); ?>
				</p>
				<p class="fe-ai-subheading"><?php esc_html_e( 'Default API usage limits', 'fe-search-ai' ); ?></p>
				<ul>
					<li><?php esc_html_e( 'Per IP address: 50 requests per hour', 'fe-search-ai' ); ?></li>
					<li><?php esc_html_e( 'Per site (total): 1,000 requests per day', 'fe-search-ai' ); ?></li>
				</ul>
				<p>
					<?php
						printf(
							/* translators: 1: opening code tag, 2: closing code tag, 3: opening link tag, 4: closing link tag. */
							esc_html__( 'You can change these limits from your theme or another plugin using the %1$sfe_search_ai_rate_limit_settings%2$s filter hook. For full sample code, please refer to the %3$sdocumentation%4$s.', 'fe-search-ai' ),
							'<code>',
							'</code>',
							'<a href="https://firstelementjp.github.io/fe-search-ai/#/" target="_blank" rel="noopener noreferrer">',
							'</a>'
						);
					?>
				</p>
			</div>
		</details>

		<?php
		$encryption_key_source = '';
		if ( defined( 'FE_SEARCH_AI_ENCRYPTION_KEY' ) && ! empty( FE_SEARCH_AI_ENCRYPTION_KEY ) ) {
			$encryption_key_source = 'FE_SEARCH_AI_ENCRYPTION_KEY';
		} elseif ( defined( 'FE_AI_SEARCH_ENCRYPTION_KEY' ) && ! empty( FE_AI_SEARCH_ENCRYPTION_KEY ) ) {
			$encryption_key_source = 'FE_AI_SEARCH_ENCRYPTION_KEY';
		}
		?>
		<details id="fe_search_ai_api_key_encryption">
			<summary>
				<?php esc_html_e( 'API key encryption and rotation', 'fe-search-ai' ); ?>
			</summary>
			<div>
				<?php if ( '' !== $encryption_key_source ) : ?>
					<p>
						<?php
						printf(
							/* translators: %s: The wp-config.php constant name wrapped in code tags. */
							wp_kses_post( __( 'API keys are encrypted using the %s constant and stored in the database.', 'fe-search-ai' ) ),
							'<code>' . esc_html( $encryption_key_source ) . '</code>'
						);
						?>
					</p>
				<?php else : ?>
					<p>
						<?php
						printf(
							/* translators: %s: The wp-config.php constant name wrapped in code tags. */
							wp_kses_post( __( 'API keys are encrypted using WordPress\'s AUTH_KEY and stored in the database. Please re-save your API keys if WordPress salts are rotated.', 'fe-search-ai' ) ),
							'<code>AUTH_KEY</code>'
						);
						?>
					</p>
					<p>
						<?php
						printf(
							/* translators: %s: The wp-config.php constant name wrapped in code tags. */
							wp_kses_post( __( 'Define the %s constant in wp-config.php to take priority and stay unaffected by salt rotation.', 'fe-search-ai' ) ),
							'<code>FE_SEARCH_AI_ENCRYPTION_KEY</code>'
						);
						?>
					</p>
				<?php endif; ?>
			</div>
		</details>
		
		<div class="fe-search-ai-provider-list">
			<?php
			$role_usage = $this->get_provider_role_usage();
			foreach ( $providers as $provider_key => $provider_data ) :
				$encrypted_key = $this->options['provider'][ $provider_key . '_key' ] ?? '';
				if ( 'cohere' === $provider_key && '' === $encrypted_key ) {
					$encrypted_key = $this->options['rerank']['cohere_api_key'] ?? '';
				}
				$api_key = FE_Search_AI_Encryption_Helper::decrypt( $encrypted_key );

				$model_to_display = $provider_data['default_model'];
				if ( $this->is_license_active && class_exists( '\\FESearchAI\\Pro\\Admin\\FE_Search_AI_Pro_Settings' ) ) {
					$pro_options    = get_option( 'fe_search_ai_pro_settings', [] );
					$model_settings = $pro_options['model'][ $provider_key . '_model' ] ?? [];
					$model_type     = $model_settings['type'] ?? '';
					$custom_model   = $model_settings['custom'] ?? '';
					if ( 'custom' === $model_type && '' !== trim( (string) $custom_model ) ) {
						$model_to_display = $custom_model;
					} elseif ( '' !== trim( (string) $model_type ) ) {
						$model_to_display = $model_type;
					}
				}

				$roles   = isset( $role_usage[ $provider_key ] ) ? (array) $role_usage[ $provider_key ] : [];
				$has_key = '' !== trim( (string) $api_key );
				$badges  = self::build_provider_badges( $roles, $has_key );
				self::render_provider_row_start(
					[
						'id'     => $provider_key,
						'name'   => $provider_data['name'],
						'model'  => $model_to_display,
						'badges' => $badges,
						'open'   => false,
					]
				);
				?>
				<div class="fe-search-ai-field-row">
					<label for="fe_search_ai_<?php echo esc_attr( $provider_key ); ?>_api_key"><?php esc_html_e( 'API Key', 'fe-search-ai' ); ?></label>
					<div class="fe-search-ai-key-row">
						<input
							type="password"
							id="fe_search_ai_<?php echo esc_attr( $provider_key ); ?>_api_key"
							name="fe_search_ai_settings[provider][<?php echo esc_attr( $provider_key ); ?>_key]"
							value="<?php echo esc_attr( $api_key ); ?>"
							class="regular-text"
						>
						<button type="button" class="button button-secondary fe-search-ai-test-api" data-provider="<?php echo esc_attr( $provider_key ); ?>">
							<?php esc_html_e( 'Test', 'fe-search-ai' ); ?>
						</button>
						<span class="spinner"></span>
						<span class="fe-search-ai-api-status"></span>
						<a class="fe-search-ai-key-link" href="<?php echo esc_url( $provider_data['api_url'] ); ?>" target="_blank" rel="noopener noreferrer">
							<?php esc_html_e( 'Create API Key', 'fe-search-ai' ); ?> &raquo;
						</a>
					</div>
					<?php if ( class_exists( '\\FESearchAI\\Pro\\Admin\\FE_Search_AI_Pro_Settings' ) ) : ?>
						<p class="description fe-search-ai-model-note">
							<?php
							// HTML is generated internally with proper escaping.
							// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
							echo $this->license_alert_icon;
							?>
							<a href="#tab_models" class="fe-search-ai-change-model-link">
								<?php esc_html_e( 'Change Model', 'fe-search-ai' ); ?> &raquo;
							</a>
						</p>
					<?php endif; ?>
					<?php if ( 'cohere' === $provider_key ) : ?>
						<p class="description">
							<?php esc_html_e( 'Trial keys are free but rate-limited and not licensed for commercial use.', 'fe-search-ai' ); ?>
							<?php
							self::render_help_icon(
								__( 'Cohere Trial keys can be used for evaluation at no cost, but they have rate limits and are not licensed for commercial use. Please obtain a Production key for commercial purposes.', 'fe-search-ai' ),
								'https://dashboard.cohere.com/welcome/login?redirect_uri=%2Fapi-keys'
							);
							?>
						</p>
					<?php endif; ?>
				</div>
				<?php
				self::render_provider_row_end();
			endforeach;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			// Hook name is properly prefixed with fe_search_ai_.
			do_action( 'fe_search_ai_api_keys_table_rows', $this );
			?>
		</div>
		
		<?php if ( ! class_exists( '\\FESearchAI\\Pro\\Admin\\FE_Search_AI_Pro_Settings' ) ) : ?>
			<p class="description" style="text-align: left; margin-top: 10px;">
				<?php
				printf(
					/* translators: %s: Link to the Pro version. */
					wp_kses_post( __( 'Model selection available in %s version.', 'fe-search-ai' ) ),
					sprintf(
						'<a href="%s" class="%s">%s</a>',
						'#tab_license',
						'fe-search-ai-change-model-link',
						esc_html__( 'Pro', 'fe-search-ai' )
					)
				);
				?>
			</p>
		<?php endif; ?>
		
		<?php
		// Hook name is properly prefixed with fe_search_ai_.
		// Allow Pro version to add additional provider rows
		do_action( 'fe_search_ai_after_api_key_fields', $this );
	}

	/**
	 * Renders the HTML for the sync options configuration section.
	 *
	 * This method outputs a comprehensive accordion interface for configuring
	 * synchronization targets per post type, including metadata selection
	 * (title, content, date, author), taxonomy configuration with include/exclude
	 * term IDs, and custom field integration for Pro users.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function sync_options_field_html() {
		// New sync schema: per-post-type options are stored under sync['targets'][post_type].
		$sync_targets = $this->options['sync']['targets'] ?? [];
		$is_pro       = ( $this->is_license_active && class_exists( '\\FESearchAI\\Pro\\Admin\\FE_Search_AI_Pro_Settings' ) );

		$post_types          = get_post_types( [ 'public' => true ], 'objects' );
		$excluded_post_types = [ 'attachment' ];

		$string = __( 'Select the post types to target for AI search and the related data to include in the post fragments (chunk data) passed to AI. If no items are checked under "include in Chunk Data" for a post type, that post type will be skipped during synchronization.', 'fe-search-ai' );
		echo '<p class="description">' . wp_kses_post( $string ) . '</p>';
		echo '<div id="fe_search_ai_sync_options_accordion" class="fe-search-ai-accordion-wrapper">';

		foreach ( $post_types as $post_type ) {
			if ( in_array( $post_type->name, $excluded_post_types, true ) ) {
				continue;
			}

			// Get saved options for this post type from sync['targets'][post_type].
			$pt_options         = $sync_targets[ $post_type->name ] ?? [];
			$is_enabled         = $pt_options['enabled'] ?? in_array( $post_type->name, [ 'post', 'page' ], true );
			$snippet_title      = $pt_options['snippet_include_title'] ?? true;
			$snippet_content    = $pt_options['snippet_include_content'] ?? true;
			$snippet_date       = $pt_options['snippet_include_date'] ?? false;
			$snippet_author     = $pt_options['snippet_include_author'] ?? false;
			$snippet_taxonomies = isset( $pt_options['snippet_taxonomies'] ) && is_array( $pt_options['snippet_taxonomies'] ) ? $pt_options['snippet_taxonomies'] : [];
			?>
			<div class="post-type-accordion-item">
				<h4 class="accordion-title">
					<label>
						<input
							type="checkbox"
							name="fe_search_ai_settings[sync][targets][<?php echo esc_attr( $post_type->name ); ?>][enabled]"
							value="1"
							<?php checked( $is_enabled ); ?>
						>
						<?php echo esc_html( $post_type->label ); ?> (<?php echo esc_html( $post_type->name ); ?>)
					</label>
				</h4>
				<div class="accordion-content">
					<div class="accordion-inner">
						<fieldset>
							<table class="widefat striped fe-search-ai-sync-targets-table">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Post Data', 'fe-search-ai' ); ?></th>
										<th><?php esc_html_e( 'Include in Chunk Data', 'fe-search-ai' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<tr>
										<td>
										<?php
											/* translators: 1: field label, 2: field name */
											printf( esc_html__( '%1$s (%2$s)', 'fe-search-ai' ), esc_html__( 'Post Title', 'fe-search-ai' ), 'post_title' );
										?>
										</td>
										<td>
											<label>
												<input type="checkbox" name="fe_search_ai_settings[sync][targets][<?php echo esc_attr( $post_type->name ); ?>][snippet_include_title]" value="1" <?php checked( $snippet_title ); ?>>
											</label>
										</td>
									</tr>
									<tr>
										<td>
										<?php
											/* translators: 1: field label, 2: field name */
											printf( esc_html__( '%1$s (%2$s)', 'fe-search-ai' ), esc_html__( 'Post Content', 'fe-search-ai' ), 'post_content' );
										?>
										</td>
										<td>
											<label>
												<input type="checkbox" name="fe_search_ai_settings[sync][targets][<?php echo esc_attr( $post_type->name ); ?>][snippet_include_content]" value="1" <?php checked( $snippet_content ); ?>>
											</label>
										</td>
									</tr>
									<tr>
										<td>
										<?php
											/* translators: 1: field label, 2: field name */
											printf( esc_html__( '%1$s (%2$s)', 'fe-search-ai' ), esc_html__( 'Post Date', 'fe-search-ai' ), 'post_date' );
										?>
										</td>
										<td>
											<label>
												<input type="checkbox" name="fe_search_ai_settings[sync][targets][<?php echo esc_attr( $post_type->name ); ?>][snippet_include_date]" value="1" <?php checked( $snippet_date ); ?>>
											</label>
										</td>
									</tr>
									<tr>
										<td>
										<?php
											/* translators: 1: field label, 2: field name */
											printf( esc_html__( '%1$s (%2$s)', 'fe-search-ai' ), esc_html__( 'Post Author', 'fe-search-ai' ), 'usermeta > nickname' );
										?>
										</td>
										<td>
											<label>
												<input type="checkbox" name="fe_search_ai_settings[sync][targets][<?php echo esc_attr( $post_type->name ); ?>][snippet_include_author]" value="1" <?php checked( $snippet_author ); ?>>
											</label>
										</td>
									</tr>
									<?php
									$taxonomies = get_object_taxonomies( $post_type->name, 'objects' );
									if ( ! empty( $taxonomies ) ) {
										foreach ( $taxonomies as $tax ) {
											if ( ! $tax->public ) {
												continue;
											}
											$snippet_tax_behavior     = $pt_options['snippet_taxonomies'][ $tax->name ]['behavior'] ?? 'include_terms';
											$snippet_tax_term_ids     = $pt_options['snippet_taxonomies'][ $tax->name ]['term_ids'] ?? '';
											$snippet_tax_enabled      = ! empty( $pt_options['snippet_taxonomies'][ $tax->name ]['enabled'] );
											$tax_enabled_checkbox_id  = sanitize_html_class( 'fe-search-ai-snippet-tax-enabled-' . $post_type->name . '-' . $tax->name );
											$tax_behavior_radio_name  = "fe_search_ai_settings[sync][targets][{$post_type->name}][snippet_taxonomies][{$tax->name}][behavior]";
											$tax_term_ids_name        = "fe_search_ai_settings[sync][targets][{$post_type->name}][snippet_taxonomies][{$tax->name}][term_ids]";
											$tax_config_wrapper_class = sanitize_html_class( 'fe-search-ai-tax-config-wrapper-' . $post_type->name . '-' . $tax->name );
											?>
											<tr>
												<td>
												<?php
													/* translators: 1: taxonomy label, 2: taxonomy name */
													printf( esc_html__( '%1$s (%2$s)', 'fe-search-ai' ), esc_html( $tax->label ), esc_html( $tax->name ) );
												?>
												</td>
												<td>
													<div>
														<label>
															<input
																type="checkbox"
																id="<?php echo esc_attr( $tax_enabled_checkbox_id ); ?>"
																class="fe-search-ai-snippet-tax-enabled"
																data-target-wrapper-class="<?php echo esc_attr( $tax_config_wrapper_class ); ?>"
																name="fe_search_ai_settings[sync][targets][<?php echo esc_attr( $post_type->name ); ?>][snippet_taxonomies][<?php echo esc_attr( $tax->name ); ?>][enabled]"
																value="1"
																<?php checked( $snippet_tax_enabled ); ?>
															>
														</label>
													</div>
													<div class="<?php echo esc_attr( $tax_config_wrapper_class ); ?> fe-search-ai-tax-config-wrapper" style="<?php echo $snippet_tax_enabled ? '' : 'display: none;'; ?>">
														<div style="margin-bottom: 0.5em;">
															<label style="margin-right: 1em;">
																<input type="radio" name="<?php echo esc_attr( $tax_behavior_radio_name ); ?>" value="include_terms" <?php checked( $snippet_tax_behavior, 'include_terms' ); ?>>
																<?php esc_html_e( 'Include only specified term IDs', 'fe-search-ai' ); ?>
															</label>
															<label>
																<input type="radio" name="<?php echo esc_attr( $tax_behavior_radio_name ); ?>" value="exclude_terms" <?php checked( $snippet_tax_behavior, 'exclude_terms' ); ?>>
																<?php esc_html_e( 'Exclude specified term IDs', 'fe-search-ai' ); ?>
															</label>
														</div>
														<input type="text" name="<?php echo esc_attr( $tax_term_ids_name ); ?>" value="<?php echo esc_attr( $snippet_tax_term_ids ); ?>" placeholder="<?php esc_attr_e( 'e.g.', 'fe-search-ai' ); ?> 3,7,12" class="regular-text">
														<p class="description">
															<?php esc_html_e( 'Comma-separated term IDs. Leave empty to include all terms.', 'fe-search-ai' ); ?>
														</p>
													</div>
												</td>
											</tr>
											<?php
										}
									}
									?>

									<?php
									// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
									// Hook name is properly prefixed with fe_search_ai_.
									do_action( 'fe_search_ai_sync_target_rows', $post_type, $pt_options );
									?>
								</tbody>
							</table>

						</fieldset>
					</div>
				</div>
			</div>
			<?php
		}
		echo '</div>';
	}


	/**
	 * Renders the HTML for the synchronization UI.
	 *
	 * This includes the status of the Japanese tokenizer (if applicable),
	 * the last sync time, and the buttons to trigger a sync.
	 *
	 * @since 0.9.0
	 */
	public function sync_ui_field_html() {
		global $wpdb;
		$vectors_table       = $wpdb->prefix . 'fe_search_ai_vectors';
		$keyword_index_table = $wpdb->prefix . 'fe_search_ai_keyword_index';

		// Check if the table exists *before* querying it to prevent errors.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
		// Direct query required for custom table check.
		$table_exists            = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $vectors_table ) ) === $vectors_table;
		$keyword_index_exists    = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $keyword_index_table ) ) === $keyword_index_table;
		$indexed_post_count      = 0;
		$total_vectors           = 0;
		$zero_token_vectors      = 0;
		$avg_keyword_token_count = 0.0;
		$keyword_index_row_count = 0;
		if ( $table_exists ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
			// Table name is interpolated but controlled internally.
			$indexed_post_count = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT post_id) FROM `{$vectors_table}`" );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
			// Table name is interpolated but controlled internally.
			$index_health = $wpdb->get_row( "SELECT COUNT(*) AS total_vectors, SUM(keyword_token_count = 0) AS zero_token_vectors, AVG(NULLIF(keyword_token_count, 0)) AS avg_keyword_token_count FROM `{$vectors_table}`", ARRAY_A );
			if ( is_array( $index_health ) ) {
				$total_vectors           = (int) ( $index_health['total_vectors'] ?? 0 );
				$zero_token_vectors      = (int) ( $index_health['zero_token_vectors'] ?? 0 );
				$avg_keyword_token_count = isset( $index_health['avg_keyword_token_count'] ) ? (float) $index_health['avg_keyword_token_count'] : 0.0;
			}
		}
		if ( $keyword_index_exists ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching
			// Table name is interpolated but controlled internally.
			$keyword_index_row_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$keyword_index_table}`" );
		}

		// Get sync status from the dedicated runtime state option so that it is
		// not affected by settings sanitization.
		$sync_state         = get_option( 'fe_search_ai_sync_state', [] );
		$sync_status        = $sync_state['status'] ?? [];
		$last_sync          = $sync_status['last_sync_timestamp'] ?? 0;
		$last_realtime_sync = $sync_status['last_realtime_sync_timestamp'] ?? 0;
		?>
		<div>
			<p class="sync-status">
				<?php
				if ( $last_sync ) {
					printf(
						'<strong>%s:</strong> %s<br>',
						esc_html__( 'Last Rebuilt', 'fe-search-ai' ),
						esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last_sync ) )
					);
				}
				if ( $last_realtime_sync ) {
					printf(
						'<strong>%s:</strong> %s<br>',
						esc_html__( 'Last Realtime Update', 'fe-search-ai' ),
						esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last_realtime_sync ) )
					);
				}
				printf(
					'<strong>%s:</strong> %s %s<br>',
					esc_html__( 'Stored Posts', 'fe-search-ai' ),
					esc_html( $indexed_post_count ),
					esc_html__( 'posts', 'fe-search-ai' )
				);
				printf(
					'<strong>%s:</strong> %s<br>',
					esc_html__( 'Vector Data Count', 'fe-search-ai' ),
					esc_html( $total_vectors )
				);
				printf(
					'<strong>%s:</strong> %s<br>',
					esc_html__( 'Keyword Token Count Missing', 'fe-search-ai' ),
					esc_html( $zero_token_vectors )
				);
				printf(
					'<strong>%s:</strong> %s<br>',
					esc_html__( 'Average Keyword Tokens', 'fe-search-ai' ),
					esc_html( number_format_i18n( $avg_keyword_token_count, 2 ) )
				);
				printf(
					'<strong>%s:</strong> %s',
					esc_html__( 'Keyword Index Rows', 'fe-search-ai' ),
					esc_html( $keyword_index_row_count )
				);
				?>
			</p>

			<div id="fe_search_ai_sync_wrapper">
				<?php
				$vector        = $this->options['vector'] ?? [];
				$vector_store  = $vector['store'] ?? 'mariadb';
				$stores        = isset( $vector['stores'] ) && is_array( $vector['stores'] ) ? $vector['stores'] : [];
				$mariadb_store = isset( $stores['mariadb'] ) ? ! empty( $stores['mariadb'] ) : ( 'mariadb' === $vector_store );
				if ( $mariadb_store ) {
					/**
					 * Filters the array of status messages to display on the Sync tab.
					 *
					 * This allows the Sync_Handler (for MeCab) or add-ons (for other languages)
					 * to add their own tokenizer status UI.
					 *
					 * @since 0.9.0
					 * @param array $statuses An array of HTML strings, each representing a status line.
					 */
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
					// Hook name is properly prefixed with fe_search_ai_.
					$tokenizer_statuses = apply_filters( 'fe_search_ai_tokenizer_status', [] );

					if ( ! empty( $tokenizer_statuses ) ) :
						?>
						<div id="fe_search_ai_tokenizer_status">
							<?php
							foreach ( $tokenizer_statuses as $status_html ) {
								echo '<p>' . wp_kses_post( $status_html ) . '</p>';
							}
							?>
						</div>
						<?php
					endif;
				}
				?>

				<div class="fe-search-ai-wrapper">
					<button type="button" id="fe_search_ai_smart_sync" class="button button-secondary">
						<?php esc_html_e( 'Apply Changes (Recommended)', 'fe-search-ai' ); ?>
					</button>
					<button type="button" id="fe_search_ai_start_sync" class="button button-primary">
						<?php esc_html_e( 'Rebuild Search Data', 'fe-search-ai' ); ?>
					</button>
					<button type="button" id="fe_search_ai_cancel_sync" class="button" style="display:none;">
						<?php esc_html_e( 'Cancel Sync', 'fe-search-ai' ); ?>
					</button>
					<span id="fe_search_ai_unsaved_notice" class="description" style="display:none; color:#d63638;">
						<?php esc_html_e( 'Settings have unsaved changes. Save before syncing.', 'fe-search-ai' ); ?>
					</span>
				</div>

				<div id="fe_search_ai_progress_container">
					<div id="fe_search_ai_progress_bar_wrapper">
						<div id="fe_search_ai_progress_bar">0%</div>
					</div>
					<div id="fe_search_ai_sync_status">
						<span class="dashicons dashicons-update-alt spin"></span>
						<span class="status-text"></span>
					</div>
				</div>
			</div>

			<p class="description">
				<?php esc_html_e( '"Apply Changes" processes only new, updated, or deleted posts. "Rebuild Search Data" rebuilds everything from scratch.', 'fe-search-ai' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Renders the UI for deleting all synced vector and keyword index data.
	 *
	 * This displays a button that triggers an AJAX-based delete process and
	 * a status area for feedback messages.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function delete_vectors_ui_field_html() {
		?>
		<p class="description">
			<?php esc_html_e( 'This will delete all synced vector data and keyword indexes. AI search will no longer work until you sync again.', 'fe-search-ai' ); ?>
		</p>
		<button type="button" id="fe_search_ai_delete_vectors_button" class="button button-secondary">
			<?php esc_html_e( 'Delete all synced data', 'fe-search-ai' ); ?>
		</button>
		<span class="spinner"></span>
		<p id="fe_search_ai_delete_status"></p>
		<?php
	}

	/**
	 * Renders the UI for deleting all system logs.
	 *
	 * Placed under the "Delete Synced Data" control in the Advanced tab so that
	 * all destructive maintenance actions are grouped together.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function delete_system_logs_ui_field_html() {
		?>
		<p class="description">
			<?php esc_html_e( 'This will delete all system logs stored in the `{prefix}fe_search_ai_system_logs` table. Use this if logs have grown unexpectedly large or contain information you no longer wish to keep.', 'fe-search-ai' ); ?>
		</p>
		<button type="button" id="fe_search_ai_delete_system_logs_button" class="button button-secondary">
			<?php esc_html_e( 'Delete all system logs', 'fe-search-ai' ); ?>
		</button>
		<span class="spinner"></span>
		<p id="fe_search_ai_delete_logs_status"></p>
		<?php
	}

	/**
	 * Handles the AJAX request to delete all system logs.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function ajax_delete_system_logs() {
		check_ajax_referer( 'fe_search_ai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have sufficient permissions to perform this action.', 'fe-search-ai' ) );
		}

		\FESearchAI\Core\FE_Search_AI_Logger::clear_logs();

		wp_send_json_success( __( 'All system logs have been deleted.', 'fe-search-ai' ) );
	}

	/**
	 * Renders the UI for deleting all retrieval traces.
	 *
	 * Placed under the "Delete System Logs" control in the Data Management
	 * section so that all destructive maintenance actions are grouped together.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public function delete_retrieval_traces_ui_field_html() {
		?>
		<p class="description">
			<?php esc_html_e( 'This will delete all retrieval trace records stored in the `{prefix}fe_search_ai_retrieval_traces` and `{prefix}fe_search_ai_retrieval_trace_items` tables.', 'fe-search-ai' ); ?>
		</p>
		<button type="button" id="fe_search_ai_delete_retrieval_traces_button" class="button button-secondary">
			<?php esc_html_e( 'Delete all retrieval traces', 'fe-search-ai' ); ?>
		</button>
		<span class="spinner"></span>
		<p id="fe_search_ai_delete_traces_status"></p>
		<?php
	}

	/**
	 * Handles the AJAX request to delete all retrieval traces.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public function ajax_delete_retrieval_traces() {
		check_ajax_referer( 'fe_search_ai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have sufficient permissions to perform this action.', 'fe-search-ai' ) );
		}

		\FESearchAI\Core\FE_Search_AI_Retrieval_Trace_Recorder::clear();

		wp_send_json_success( __( 'All retrieval traces have been deleted.', 'fe-search-ai' ) );
	}

	/**
	 * Renders the settings for the floating chat widget display rules.
	 *
	 * Controls login status visibility, device targeting, and per-template
	 * display conditions including include/exclude post ID rules.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function display_floating_field_html() {
		$floating_options = $this->options['display']['floating'] ?? [];

		$defaults         = [
			'enable_floating_mode'    => true,
			'display_on_pc'           => true,
			'display_on_mobile'       => true,
			'show_to_logged_in_users' => true,
			'show_to_guests'          => true,
			'display_rules'           => [
				'show_on_front_page' => true,
				'show_on_archives'   => true,
				'show_on_search'     => true,
				'show_on_404'        => true,
				'show_on_singular'   => true,
				'include_ids'        => '',
				'exclude_ids'        => '',
			],
		];
		$floating_options = wp_parse_args( $floating_options, $defaults );
		?>
		<fieldset id="fe_search_ai_settings_display_floating">
			<div id="fe_search_ai_floating_display_accordion" class="fe-search-ai-accordion-wrapper">
				<div class="post-type-accordion-item">
					<h4 class="accordion-title">
						<label>
							<input
								type="checkbox"
								name="fe_search_ai_settings[display][floating][enable_floating_mode]"
								value="1" <?php checked( $floating_options['enable_floating_mode'] ); ?>
							>
							<strong><?php esc_html_e( 'Enable floating chat', 'fe-search-ai' ); ?></strong>
						</label>
					</h4>

					<div class="accordion-content">
						<div class="accordion-inner">

							<div class="fe-search-ai-floating-login-status">
								<div class="option-header"><?php esc_html_e( 'Login status', 'fe-search-ai' ); ?>:</div>
								<p>
									<label>
										<input
											type="checkbox"
											name="fe_search_ai_settings[display][floating][show_to_logged_in_users]"
											value="1" <?php checked( ! empty( $floating_options['show_to_logged_in_users'] ) ); ?>
										>
										<?php esc_html_e( 'Show to logged-in users', 'fe-search-ai' ); ?>
									</label>
									<label>
										<input
											type="checkbox"
											name="fe_search_ai_settings[display][floating][show_to_guests]"
											value="1" <?php checked( ! empty( $floating_options['show_to_guests'] ) ); ?>
										>
										<?php esc_html_e( 'Show to non-logged-in users', 'fe-search-ai' ); ?>
									</label>
								</p>
							</div>

							<div class="fe-search-ai-floating-devices">
								<div class="option-header"><?php esc_html_e( 'Display device', 'fe-search-ai' ); ?>:</div>
								<p>
									<label>
										<input
											type="checkbox"
											name="fe_search_ai_settings[display][floating][display_on_pc]"
											value="1" <?php checked( $floating_options['display_on_pc'] ); ?>
										> <?php esc_html_e( 'Show on PC', 'fe-search-ai' ); ?>
									</label>
									<label>
										<input
											type="checkbox"
											name="fe_search_ai_settings[display][floating][display_on_mobile]"
											value="1" <?php checked( $floating_options['display_on_mobile'] ); ?>
										> <?php esc_html_e( 'Show on Mobile', 'fe-search-ai' ); ?>
									</label>
								</p>
							</div>

							<div id="fe_search_ai_condition_for_displaying_the_chat">
								<div class="option-header">
									<?php esc_html_e( 'Conditions for Displaying the Chat', 'fe-search-ai' ); ?>:
								</div>
								<p>
									<label>
										<input
											type="checkbox"
											name="fe_search_ai_settings[display][floating][display_rules][show_on_front_page]"
											value="1" <?php checked( $floating_options['display_rules']['show_on_front_page'] ); ?>
										>
										<?php esc_html_e( 'Home', 'fe-search-ai' ); ?>
									</label>
									<label>
										<input
											type="checkbox"
											name="fe_search_ai_settings[display][floating][display_rules][show_on_archives]"
											value="1" <?php checked( $floating_options['display_rules']['show_on_archives'] ); ?>
										>
										<?php esc_html_e( 'Archive', 'fe-search-ai' ); ?>
									</label>
									<label>
										<input
											type="checkbox"
											name="fe_search_ai_settings[display][floating][display_rules][show_on_search]"
											value="1" <?php checked( $floating_options['display_rules']['show_on_search'] ); ?>
										>
										<?php esc_html_e( 'Search result page', 'fe-search-ai' ); ?>
									</label>
									<label>
										<input
											type="checkbox"
											name="fe_search_ai_settings[display][floating][display_rules][show_on_404]"
											value="1" <?php checked( ! empty( $floating_options['display_rules']['show_on_404'] ) ); ?>
										>
										<?php esc_html_e( '404 page', 'fe-search-ai' ); ?>
									</label>
									<label>
										<input
											type="checkbox"
											name="fe_search_ai_settings[display][floating][display_rules][show_on_singular]"
											value="1" <?php checked( ! empty( $floating_options['display_rules']['show_on_singular'] ) ); ?>
										>
										<?php esc_html_e( 'Single pages', 'fe-search-ai' ); ?>
									</label>
								</p>

								<div class="option-header">
									<?php esc_html_e( 'Overwrite rules by individual ID', 'fe-search-ai' ); ?>:
								</div>
								<p>
									<label for="fe_search_ai_include_ids">
										<?php esc_html_e( 'Display only with these post IDs', 'fe-search-ai' ); ?>:
									</label>
									<input
										type="text"
										id="fe_search_ai_include_ids"
										name="fe_search_ai_settings[display][floating][display_rules][include_ids]"
										value="<?php echo esc_attr( $floating_options['display_rules']['include_ids'] ); ?>"
										class="regular-text"
										placeholder="<?php esc_attr_e( 'e.g.', 'fe-search-ai' ); ?> 10, 25, 103"
									>
									<span class="description">
										<?php esc_html_e( 'If you enter the ID here, other display rules will be ignored.', 'fe-search-ai' ); ?>
									</span>
								</p>

								<p>
									<label for="fe_search_ai_exclude_ids">
										<?php esc_html_e( 'Do not display with these post IDs.', 'fe-search-ai' ); ?>:
									</label>
									<input
										type="text"
										id="fe_search_ai_exclude_ids"
										name="fe_search_ai_settings[display][floating][display_rules][exclude_ids]"
										value="<?php echo esc_attr( $floating_options['display_rules']['exclude_ids'] ); ?>"
										class="regular-text"
										placeholder="<?php esc_attr_e( 'e.g.', 'fe-search-ai' ); ?> 15, 30"
									>
								</p>
							</div><!-- #fe_search_ai_condition_for_displaying_the_chat -->

						</div><!-- .accordion-inner -->
					</div><!-- .accordion-content -->
				</div><!-- .post-type-accordion-item -->
			</div><!-- #fe-search-ai-floating-display-accordion -->
		</fieldset>
		<?php
	}

	/**
	 * Renders the numeric input for log retention days.
	 *
	 * Controls how many days system diagnostic logs are kept before being
	 * automatically deleted by the daily log rotation cron.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function log_retention_days_field_html() {
		$advanced_options = $this->options['advanced'] ?? [];
		$days             = isset( $advanced_options['log_retention_days'] ) ? (int) $advanced_options['log_retention_days'] : 30;
		$days             = min( 365, max( 1, $days ) );
		?>
		<input
			type="number"
			name="fe_search_ai_settings[advanced][log_retention_days]"
			value="<?php echo esc_attr( $days ); ?>"
			class="small-text"
			min="1"
			max="365"
		/>
		<?php esc_html_e( 'days', 'fe-search-ai' ); ?>
		<p class="description">
			<?php
			esc_html_e(
				'Number of days to keep system diagnostic logs. Older entries are deleted automatically by the daily rotation. Conversation log retention is configured separately in the Pro Privacy settings.',
				'fe-search-ai'
			);
			?>
		</p>
		<?php
	}

	/**
	 * Renders the retrieval trace persistence controls.
	 *
	 * Provides a checkbox to enable trace persistence and a numeric input for
	 * how many days traces are kept before the daily rotation deletes them.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public function retrieval_trace_field_html() {
		$advanced_options = $this->options['advanced'] ?? [];
		$is_enabled       = ! empty( $advanced_options['retrieval_trace_persistence'] );
		$days             = isset( $advanced_options['retrieval_trace_retention_days'] ) ? (int) $advanced_options['retrieval_trace_retention_days'] : 30;
		$days             = min( 365, max( 1, $days ) );
		?>
		<fieldset>
			<label>
				<input type="checkbox" name="fe_search_ai_settings[advanced][retrieval_trace_persistence]" value="1" <?php checked( $is_enabled ); ?>>
				<?php esc_html_e( 'Store retrieval trace records in the database', 'fe-search-ai' ); ?>
			</label>
			<p>
				<label for="fe_search_ai_retrieval_trace_retention_days">
					<?php esc_html_e( 'Retention:', 'fe-search-ai' ); ?>
				</label>
				<input
					type="number"
					id="fe_search_ai_retrieval_trace_retention_days"
					name="fe_search_ai_settings[advanced][retrieval_trace_retention_days]"
					value="<?php echo esc_attr( $days ); ?>"
					class="small-text"
					min="1"
					max="365"
				/>
				<?php esc_html_e( 'days', 'fe-search-ai' ); ?>
			</p>
			<p class="description">
				<?php esc_html_e( 'Traces store hashed queries, post IDs, and ranking scores for search quality analysis — never question or answer text. Disabled by default.', 'fe-search-ai' ); ?>
			</p>
		</fieldset>
		<?php
	}

	/**
	 * Renders the HTML for the contextual query expansion setting.
	 *
	 * Provides a checkbox to enable or disable deterministic entity expansion
	 * of retrieval queries from recent conversation history. Enabled by
	 * default so context-dependent follow-up questions retrieve relevant
	 * content even when they omit the subject.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public function contextual_query_field_html() {
		$advanced_options = $this->options['advanced'] ?? [];
		$is_enabled       = ! isset( $advanced_options['contextual_query'] ) || ! empty( $advanced_options['contextual_query'] );
		?>
		<fieldset>
			<label>
				<input type="checkbox" name="fe_search_ai_settings[advanced][contextual_query]" value="1" <?php checked( $is_enabled ); ?>>
				<?php esc_html_e( 'Expand search terms based on conversation history', 'fe-search-ai' ); ?>
			</label>
			<p class="description">
				<?php esc_html_e( 'For follow-up questions that omit the subject, such as "Is there a cheaper plan?", terms extracted from recent conversation history are added to the search criteria. Enabled by default.', 'fe-search-ai' ); ?>
				<?php self::render_help_icon( __( 'The expanded search terms are used only for retrieval; the AI still receives the original question. When "AI Query Correction" (Pro) is enabled, this setting serves as the fallback.', 'fe-search-ai' ) ); ?>
			</p>
		</fieldset>
		<?php
	}

	/**
	 * Renders the HTML for the Japanese tokenizer settings section.
	 *
	 * This method outputs form fields for selecting the Japanese tokenization
	 * engine (TinySegmenter or Yahoo! Japanese MA API) and configuring the
	 * Yahoo! App ID. It only displays for Japanese locale sites and includes
	 * information about wp-config.php constant overrides.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function japanese_tokenizer_field_html() {
		$locale = get_locale();
		if ( 'ja' !== $locale && 'ja_JP' !== $locale ) {
			return;
		}
		$tokenizer_options  = $this->options['tokenizer']['ja'] ?? [];
		$engine             = $tokenizer_options['engine'] ?? 'tinysegmenter';
		$encrypted_yahoo_id = $tokenizer_options['yahoo_id'] ?? '';
		$yahoo_id           = FE_Search_AI_Encryption_Helper::decrypt( $encrypted_yahoo_id );

		// Force Yahoo! MA API if PHP < 8.0 (TinySegmenter requires PHP >= 8.0).
		$php_version    = PHP_VERSION;
		$is_php_below_8 = version_compare( $php_version, '8.0.0', '<' );
		if ( $is_php_below_8 ) {
			$engine = 'yahoo_ma';
		}

		$engines = [
			'tinysegmenter' => __( 'Built-in (TinySegmenter)', 'fe-search-ai' ),
			'yahoo_ma'      => __( 'Yahoo! Japanese MA API', 'fe-search-ai' ),
		];

		$has_constant = defined( 'FE_SEARCH_AI_YAHOO_APP_ID' );
		$const_id     = $has_constant ? FE_SEARCH_AI_YAHOO_APP_ID : '';

		$uses_external = ( 'yahoo_ma' === $engine );
		$badges        = [];
		if ( $uses_external ) {
			$badges[] = [
				'type'  => 'inuse',
				'label' => __( 'External API in use', 'fe-search-ai' ),
			];
		} else {
			$badges[] = [
				'type'  => 'role',
				'label' => __( 'Built-in', 'fe-search-ai' ),
			];
		}

		self::render_provider_row_start(
			[
				'id'     => 'japanese-tokenizer',
				'name'   => __( 'Japanese Tokenizer', 'fe-search-ai' ),
				'model'  => $engines[ $engine ] ?? $engine,
				'badges' => $badges,
				'open'   => false,
			]
		);
		?>
		<?php if ( $is_php_below_8 ) : ?>
			<div class="notice notice-warning inline" style="margin-bottom: 1em;">
				<p>
					<strong><?php esc_html_e( 'PHP Version Notice', 'fe-search-ai' ); ?></strong><br>
					<?php
						printf(
							/* translators: 1: current PHP version, 2: required PHP version */
							esc_html__( 'Your server is running PHP %1$s. The built-in TinySegmenter requires PHP %2$s or higher. Please configure the Yahoo! Japanese MA API below for Japanese tokenization.', 'fe-search-ai' ),
							esc_html( $php_version ),
							'8.0'
						);
					?>
				</p>
			</div>
		<?php endif; ?>

		<div class="fe-search-ai-field-row">
			<label for="fe_search_ai_japanese_tokenizer_engine"><?php esc_html_e( 'Tokenizer engine', 'fe-search-ai' ); ?></label>
			<select id="fe_search_ai_japanese_tokenizer_engine" name="fe_search_ai_settings[tokenizer][ja][engine]" <?php disabled( $is_php_below_8 ); ?>>
				<?php foreach ( $engines as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $engine, $key ); ?> <?php disabled( $is_php_below_8 && 'tinysegmenter' === $key ); ?>>
						<?php echo esc_html( $label ); ?>
						<?php if ( 'tinysegmenter' === $key && $is_php_below_8 ) : ?>
							(<?php esc_html_e( 'Requires PHP 8.0+', 'fe-search-ai' ); ?>)
						<?php endif; ?>
					</option>
				<?php endforeach; ?>
			</select>
			<p class="description">
				<?php esc_html_e( 'Not used when a vector database is active.', 'fe-search-ai' ); ?>
				<?php
				self::render_help_icon(
					__( 'The tokenizer is used for Japanese keyword extraction in indexing and search. The Yahoo! Japanese MA API improves accuracy but sends content text to an external API. Rebuild the index in the Data tab after changing this setting.', 'fe-search-ai' ),
					'https://firstelementjp.github.io/fe-search-ai/#/'
				);
				?>
			</p>
		</div>

		<div class="fe-search-ai-field-row">
			<label for="fe_search_ai_yahoo_app_id">
				<?php esc_html_e( 'Yahoo! App ID (optional)', 'fe-search-ai' ); ?>
			</label>
			<input
				id="fe_search_ai_yahoo_app_id"
				type="password"
				name="fe_search_ai_settings[tokenizer][ja][yahoo_id]"
				value="<?php echo esc_attr( $yahoo_id ); ?>"
				class="regular-text"
			>
			<p class="description">
				<?php esc_html_e( 'Required only when the Yahoo! Japanese MA API is selected.', 'fe-search-ai' ); ?>
				<a href="https://developer.yahoo.co.jp/sitemap/" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Get your App ID', 'fe-search-ai' ); ?> &raquo;
				</a>
				<?php
				if ( $has_constant ) {
					self::render_help_icon(
						sprintf(
							/* translators: 1: constant name, 2: first characters of the constant value */
							__( '%1$s is defined in wp-config.php and will be used with priority over this field. (Current constant starts with: %2$s)', 'fe-search-ai' ),
							'FE_SEARCH_AI_YAHOO_APP_ID',
							mb_substr( $const_id, 0, 8 )
						)
					);
				} else {
					self::render_help_icon(
						__( 'If you define FE_SEARCH_AI_YAHOO_APP_ID in wp-config.php, that constant overrides this field.', 'fe-search-ai' )
					);
				}
				?>
			</p>
		</div>
		<?php
		self::render_provider_row_end();
	}

	/**
	 * Renders the UI for the embed mode shortcode.
	 *
	 * Outputs a simple description and the shortcode that can be pasted into
	 * a fixed page or post to embed the chat UI.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function display_embed_field_html() {
		?>
		<p class="description">
			<?php
			esc_html_e(
				'Instead of automatically displaying the floating chat window based on the conditions above, you can also embed the chat anywhere on your site using the shortcode. To do so, paste the following shortcode into the content of the page where you want to display the chat.',
				'fe-search-ai'
			);
			?>
		</p>
		<code>[fe-search-ai]</code>
		<?php
	}

	/**
	 * Renders the HTML for the "Chat Text & Colors" settings section.
	 *
	 * This method outputs input fields for chat UI customization including
	 * window title, greeting message, placeholder text, submit button text,
	 * and color pickers for bubble color, background color, and text color.
	 * It also includes the gradient toggle option for visual styling.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function display_text_color_field_html() {
		$display_options = $this->options['display']['text'] ?? [];
		$ui_options      = $this->options['display']['ui'] ?? [];

		// Shared defaults for chat text (used by both settings placeholders and frontend UI).
		$defaults = \FESearchAI\Core\FE_Search_AI_Defaults::get_display_text_defaults();
		// Add legacy color defaults for this settings section.
		$defaults += [
			'key_color'        => '#E9E9E9',
			'background_color' => '#FFFFFF',
			'text_color'       => '#333333',
		];

		$window_title       = $display_options['window_title'] ?? $defaults['window_title'];
		$greeting_message   = $display_options['greeting_message'] ?? $defaults['greeting_message'];
		$placeholder_text   = $display_options['placeholder_text'] ?? $defaults['placeholder_text'];
		$submit_button_text = $display_options['submit_button_text'] ?? $defaults['submit_button_text'];

		$key_color             = $ui_options['key_color'] ?? $defaults['key_color'];
		$background_color      = $ui_options['background_color'] ?? $defaults['background_color'];
		$text_color            = $ui_options['text_color'] ?? $defaults['text_color'];
		$bubble_gradient       = $ui_options['bubble_gradient'] ?? true;
		$bubble_gradient_start = $ui_options['bubble_gradient_start'] ?? '#00AFFE';
		$bubble_gradient_end   = $ui_options['bubble_gradient_end'] ?? '#973CFF';
		$bubble_gradient_angle = $ui_options['bubble_gradient_angle'] ?? 135;
		$bubble_animation      = $ui_options['bubble_animation'] ?? true;
		?>
		<p>
			<label for="fe_search_ai_window_title"><?php esc_html_e( 'Chat window title', 'fe-search-ai' ); ?></label>
			<input
				type="text"
				id="fe_search_ai_window_title"
				name="fe_search_ai_settings[display][text][window_title]"
				value="<?php echo esc_attr( $window_title ); ?>"
				placeholder="<?php echo esc_attr( $defaults['window_title'] ); ?>"
				class="regular-text"
			>
		</p>
		<p>
			<label for="fe_search_ai_greeting_message"><?php esc_html_e( 'First greeting', 'fe-search-ai' ); ?></label>
			<textarea
				id="fe_search_ai_greeting_message"
				name="fe_search_ai_settings[display][text][greeting_message]"
				rows="3"
				class="large-text"
				placeholder="<?php echo esc_attr( $defaults['greeting_message'] ); ?>"
			><?php echo esc_textarea( $greeting_message ); ?></textarea>
		</p>
		<p>
			<label for="fe_search_ai_placeholder_text"><?php esc_html_e( 'Input field placeholders', 'fe-search-ai' ); ?></label>
			<input
				type="text"
				id="fe_search_ai_placeholder_text"
				name="fe_search_ai_settings[display][text][placeholder_text]"
				value="<?php echo esc_attr( $placeholder_text ); ?>"
				placeholder="<?php echo esc_attr( $defaults['placeholder_text'] ); ?>"
				class="regular-text"
			>
		</p>
		<p>
			<label for="fe_search_ai_submit_button_text"><?php esc_html_e( 'Submit button text', 'fe-search-ai' ); ?></label>
			<input
				type="text"
				id="fe_search_ai_submit_button_text"
				name="fe_search_ai_settings[display][text][submit_button_text]"
				value="<?php echo esc_attr( $submit_button_text ); ?>"
				placeholder="<?php echo esc_attr( $defaults['submit_button_text'] ); ?>"
				class="regular-text"
			>
		</p>

		<div id="fe_search_ai_color_picker">
			<div class="color-picker-box">
				<div class="color-picker-box-left">
					<input
						type="hidden"
						id="fe_search_ai_key_color"
						name="fe_search_ai_settings[display][ui][key_color]"
						value="<?php echo esc_attr( $key_color ); ?>"
					>
					<div
						class="fe-search-ai-color-picker"
						data-target-input="fe_search_ai_key_color"
						data-default-color="<?php echo esc_attr( $key_color ); ?>"
					></div>
				</div>
				<div class="color-picker-box-right">
					<label for="fe_search_ai_key_color"><?php esc_html_e( 'Bubble / Send Button Color', 'fe-search-ai' ); ?></label>
					<span class="description"><?php esc_html_e( 'Base color applied to the floating chat bubble and the send button.', 'fe-search-ai' ); ?></span>
				</div>
			</div>

			<div class="color-picker-text">
				<label>
					<input
						type="checkbox"
						id="fe_search_ai_bubble_gradient"
						name="fe_search_ai_settings[display][ui][bubble_gradient]"
						value="1"
						<?php checked( (bool) $bubble_gradient ); ?>
					>
					<?php esc_html_e( 'Use a gradient for the bubble color', 'fe-search-ai' ); ?>
				</label>
				<span class="description"><?php esc_html_e( 'When enabled, the bubble color is rendered as a gradient between the start and end colors below.', 'fe-search-ai' ); ?></span>
			</div>

			<div id="fe_search_ai_bubble_gradient_options"<?php echo $bubble_gradient ? '' : ' style="display:none;"'; ?>>
				<div class="color-picker-box">
					<div class="color-picker-box-left">
						<input
							type="hidden"
							id="fe_search_ai_bubble_gradient_start"
							name="fe_search_ai_settings[display][ui][bubble_gradient_start]"
							value="<?php echo esc_attr( $bubble_gradient_start ); ?>"
						>
						<div
							class="fe-search-ai-color-picker"
							data-target-input="fe_search_ai_bubble_gradient_start"
							data-default-color="<?php echo esc_attr( $bubble_gradient_start ); ?>"
						></div>
					</div>
					<div class="color-picker-box-right">
						<label for="fe_search_ai_bubble_gradient_start"><?php esc_html_e( 'Gradient start color', 'fe-search-ai' ); ?></label>
					</div>
				</div>

				<div class="color-picker-box">
					<div class="color-picker-box-left">
						<input
							type="hidden"
							id="fe_search_ai_bubble_gradient_end"
							name="fe_search_ai_settings[display][ui][bubble_gradient_end]"
							value="<?php echo esc_attr( $bubble_gradient_end ); ?>"
						>
						<div
							class="fe-search-ai-color-picker"
							data-target-input="fe_search_ai_bubble_gradient_end"
							data-default-color="<?php echo esc_attr( $bubble_gradient_end ); ?>"
						></div>
					</div>
					<div class="color-picker-box-right">
						<label for="fe_search_ai_bubble_gradient_end"><?php esc_html_e( 'Gradient end color', 'fe-search-ai' ); ?></label>
					</div>
				</div>

				<div class="color-picker-text">
					<label for="fe_search_ai_bubble_gradient_angle"><?php esc_html_e( 'Gradient angle (degrees)', 'fe-search-ai' ); ?></label>
					<input
						type="number"
						id="fe_search_ai_bubble_gradient_angle"
						name="fe_search_ai_settings[display][ui][bubble_gradient_angle]"
						value="<?php echo esc_attr( (string) (int) $bubble_gradient_angle ); ?>"
						min="0"
						max="360"
						step="1"
						class="small-text"
					>
				</div>
			</div>

			<div class="color-picker-text">
				<label>
					<input
						type="checkbox"
						id="fe_search_ai_bubble_animation"
						name="fe_search_ai_settings[display][ui][bubble_animation]"
						value="1"
						<?php checked( (bool) $bubble_animation ); ?>
					>
					<?php esc_html_e( 'Animate the bubble', 'fe-search-ai' ); ?>
				</label>
				<span class="description"><?php esc_html_e( 'Slowly animates the bubble gradient to add subtle motion. The animation style is fixed.', 'fe-search-ai' ); ?></span>
			</div>

			<hr>

			<div class="color-picker-box">
				<div class="color-picker-box-left">
					<input
						type="hidden"
						id="fe_search_ai_background_color"
						name="fe_search_ai_settings[display][ui][background_color]"
						value="<?php echo esc_attr( $background_color ); ?>"
					>
					<div
						class="fe-search-ai-color-picker"
						data-target-input="fe_search_ai_background_color"
						data-default-color="<?php echo esc_attr( $background_color ); ?>"
					></div>
				</div>
				<div class="color-picker-box-right">
					<label for="fe_search_ai_background_color"><?php esc_html_e( 'Chat window background color', 'fe-search-ai' ); ?></label>
					<span class="description"><?php esc_html_e( 'Background color for the chat window and message area.', 'fe-search-ai' ); ?></span>
				</div>
			</div>

			<hr>

			<div class="color-picker-box">
				<div class="color-picker-box-left">
					<input
						type="hidden"
						id="fe_search_ai_text_color"
						name="fe_search_ai_settings[display][ui][text_color]"
						value="<?php echo esc_attr( $text_color ); ?>"
					>
					<div
						class="fe-search-ai-color-picker"
						data-target-input="fe_search_ai_text_color"
						data-default-color="<?php echo esc_attr( $text_color ); ?>"
					></div>
				</div>
				<div class="color-picker-box-right">
					<label for="fe_search_ai_text_color"><?php esc_html_e( 'Base text color', 'fe-search-ai' ); ?></label>
					<span class="description"><?php esc_html_e( 'Default text color used for chat content and labels.', 'fe-search-ai' ); ?></span>
				</div>
			</div>

		</div>

		<?php
	}

	/**
	 * Renders the HTML for the Advanced Display settings section.
	 *
	 * This method outputs checkboxes for enabling/disabling default plugin
	 * CSS and JavaScript assets. It allows developers to replace default
	 * assets with custom implementations for full control over the chat UI.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function display_advanced_field_html() {
		$ui_options = $this->options['display']['ui'] ?? [];

		$enable_css = $ui_options['enable_css'] ?? true;
		$enable_js  = $ui_options['enable_js'] ?? true;
		?>
		<fieldset>
			<label>
				<input
					type="checkbox"
					name="fe_search_ai_settings[display][ui][enable_css]"
					value="1"
					<?php checked( $enable_css, true ); ?>
				/>
				<?php esc_html_e( 'Load default plugin CSS', 'fe-search-ai' ); ?>
			</label>
			<p class="description">
				<?php esc_html_e( 'Uncheck this if you want to style the chat UI entirely with your own theme\'s CSS.', 'fe-search-ai' ); ?>
			</p>

			<label>
				<input
					type="checkbox"
					name="fe_search_ai_settings[display][ui][enable_js]"
					value="1"
					<?php checked( $enable_js, true ); ?>
				/>
				<?php esc_html_e( 'Load default plugin JavaScript', 'fe-search-ai' ); ?>
			</label>
			<p class="description">
				<?php esc_html_e( 'Uncheck this only if you are completely replacing the chat UI HTML and handling the API communication with your own JavaScript.', 'fe-search-ai' ); ?>
			</p>
		</fieldset>
		<?php
	}

	/**
	 * Renders the include/exclude filter for specific post IDs.
	 *
	 * The unified control stores values in the legacy include/exclude keys so
	 * existing sync logic and integrations continue to read the same format.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function post_id_filter_field_html() {
		$sync_options = $this->options['sync'] ?? [];
		$raw_include  = $sync_options['include'] ?? [];
		$raw_exclude  = $sync_options['exclude'] ?? [];

		if ( ! is_array( $raw_include ) ) {
			$raw_include = [ 'ids' => $raw_include ];
		}
		if ( ! is_array( $raw_exclude ) ) {
			$raw_exclude = [ 'ids' => $raw_exclude ];
		}

		$include_ids = (string) ( $raw_include['ids'] ?? '' );
		$exclude_ids = (string) ( $raw_exclude['ids'] ?? '' );
		$behavior    = '' !== trim( $include_ids ) ? 'include' : 'exclude';
		if ( '' === trim( $include_ids ) && '' === trim( $exclude_ids ) ) {
			$behavior = 'include';
		}
		$ids = 'include' === $behavior ? $include_ids : $exclude_ids;
		?>
		<fieldset>
			<div style="margin-bottom: 0.5em;">
				<label style="margin-right: 1em;">
					<input type="radio" name="fe_search_ai_settings[sync][post_id_filter][behavior]" value="include" <?php checked( $behavior, 'include' ); ?>>
					<?php esc_html_e( 'Include only specified post IDs', 'fe-search-ai' ); ?>
				</label>
				<label>
					<input type="radio" name="fe_search_ai_settings[sync][post_id_filter][behavior]" value="exclude" <?php checked( $behavior, 'exclude' ); ?>>
					<?php esc_html_e( 'Exclude specified post IDs', 'fe-search-ai' ); ?>
				</label>
			</div>
			<input
				type="text"
				name="fe_search_ai_settings[sync][post_id_filter][ids]"
				value="<?php echo esc_attr( $ids ); ?>"
				class="regular-text"
				placeholder="<?php esc_attr_e( 'e.g.', 'fe-search-ai' ); ?> 10,25,103"
			>
			<p class="description">
				<?php esc_html_e( 'Comma-separated post IDs. Leave empty to disable this filter.', 'fe-search-ai' ); ?>
				<?php esc_html_e( 'When including posts, only those posts are synchronized; the per-post-type Search Targets settings still control which metadata is included.', 'fe-search-ai' ); ?>
			</p>
		</fieldset>
		<?php
	}

	/**
	 * Renders the numeric input for limiting the total number of posts to sync.
	 *
	 * A positive value limits synchronization to the most recent N posts,
	 * while -1 indicates that all eligible posts should be synchronized.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function sync_limit_field_html() {
		$sync_options = $this->options['sync'] ?? [];
		$limit        = $sync_options['limit'] ?? 100;
		?>
		<input
			type="number"
			name="fe_search_ai_settings[sync][limit]"
			value="<?php echo esc_attr( $limit ); ?>"
			class="small-text"
			min="-1"
		>
		<?php esc_html_e( 'posts', 'fe-search-ai' ); ?>
		<p class="description">
			<?php
			$string1 = __( 'Limits the number of posts included in the search data to the specified number, starting from the most recent.', 'fe-search-ai' );
			$string2 = __( 'Set this when testing generation or to reduce API costs.<br><strong>-1</strong> will include all eligible posts.', 'fe-search-ai' );
			echo wp_kses_post( $string1 . $string2 );
			?>
		</p>
		<?php
	}

	/**
	 * Renders the checkbox that controls data deletion on plugin uninstall.
	 *
	 * When enabled, all plugin-related tables and options are removed during
	 * uninstallation; otherwise data is preserved for potential re-use.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function delete_on_uninstall_field_html() {
		$advanced_options    = $this->options['advanced'] ?? [];
		$delete_on_uninstall = $advanced_options['delete_on_uninstall'] ?? false;
		?>
		<fieldset>
			<legend class="screen-reader-text">
				<span><?php esc_html_e( 'Uninstallation settings', 'fe-search-ai' ); ?></span>
			</legend>
			<label>
				<input
					type="checkbox"
					name="fe_search_ai_settings[advanced][delete_on_uninstall]"
					value="1"
					<?php checked( $delete_on_uninstall, true ); ?>
				/>
				<?php esc_html_e( 'Completely remove all database tables and settings when removing (uninstalling) a plugin.', 'fe-search-ai' ); ?>
			</label>
			<p class="description">
				<?php
				$string1 = __( 'Check this box if you want to stop using this plugin completely, rather than just temporarily disabling it.', 'fe-search-ai' );
				$string2 = __( 'If you leave this box unchecked, your previous settings and sync data will be restored when you reinstall the plugin.', 'fe-search-ai' );
				echo wp_kses_post( $string1 . '<br>' . $string2 );
				?>
			</p>
		</fieldset>
		<?php
	}

	/**
	 * Renders the legacy UI for selecting post types to sync.
	 *
	 * This method is retained for backward compatibility and provides a
	 * simple post-type checkbox list used by older sync configurations.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function sync_post_types_field_html() {
		$post_types          = get_post_types( [ 'public' => true ], 'objects' );
		$excluded_post_types = [ 'attachment' ];

		$saved_post_types = $this->options['sync']['targets']['post_types'];
		if ( ! is_array( $saved_post_types ) ) {
			$saved_post_types = [ 'post', 'page' ];
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		// Static HTML string, no user input.
		echo '<fieldset>';
		foreach ( $post_types as $post_type ) {
			if ( in_array( $post_type->name, $excluded_post_types, true ) ) {
				continue;
			}
			?>
			<label>
				<input
					type="checkbox"
					name="fe_search_ai_settings[sync][targets][post_types][]"
					value="<?php echo esc_attr( $post_type->name ); ?>"
					<?php checked( in_array( $post_type->name, $saved_post_types, true ) ); ?>
				/>
				<?php echo esc_html( $post_type->label ); ?> (<code><?php echo esc_html( $post_type->name ); ?></code>)
			</label><br>
			<?php
		}
		echo '</fieldset>';
		echo '<p class="description">' . esc_html__( 'Select the post types you want to include in AI search.', 'fe-search-ai' ) . '</p>';
	}

	/**
	 * Sanitizes the sync options before saving to the database.
	 *
	 * @param array $input The raw input from the settings form.
	 * @return array The sanitized array.
	 */
	public function sanitize_sync_options( $input ) {
		$new_input  = [];
		$post_types = get_post_types( [ 'public' => true ], 'objects' );

		foreach ( $post_types as $post_type ) {
			$pt_name = $post_type->name;
			if ( 'attachment' === $pt_name ) {
				continue;
			}

			// 'enabled' checkbox
			$new_input['post_types'][ $pt_name ]['enabled'] = ! empty( $input['post_types'][ $pt_name ]['enabled'] ) ? 1 : 0;

			// Other checkboxes
			$checkboxes = [ 'include_title', 'include_content', 'include_date', 'include_author' ];
			foreach ( $checkboxes as $key ) {
				$new_input['post_types'][ $pt_name ][ $key ] = ! empty( $input['post_types'][ $pt_name ][ $key ] ) ? 1 : 0;
			}

			// Taxonomies
			$new_input['post_types'][ $pt_name ]['taxonomies'] = $input['post_types'][ $pt_name ]['taxonomies'] ?? [];

			// Custom Fields (Pro)
			if ( isset( $input['post_types'][ $pt_name ]['custom_fields'] ) ) {
				$new_input['post_types'][ $pt_name ]['custom_fields'] = sanitize_text_field( $input['post_types'][ $pt_name ]['custom_fields'] );
			}
		}

		// Sanitize batch_size.
		if ( isset( $input['batch_size'] ) ) {
			$batch_size = absint( $input['batch_size'] );
			// Ensure batch_size is between 1 and 100.
			$new_input['batch_size'] = ( $batch_size > 0 && $batch_size <= 100 ) ? $batch_size : 10;
		} else {
			$new_input['batch_size'] = 10;
		}

		return $new_input;
	}

	/**
	 * Normalizes a numeric string by converting full-width characters and stripping non-digits.
	 *
	 * Converts full-width numerals, spaces, and commas to their half-width
	 * equivalents, then removes any character that is not a digit or comma.
	 *
	 * @since 0.9.0
	 *
	 * @param string $input Value before being saved.
	 * @return string Value after sanitization.
	 */
	public function sanitize_numeric_string( $input ) {
		// Convert full-width numbers, spaces, and commas to half-width.
		$sanitized_input = mb_convert_kana( $input, 'ns' );
		$sanitized_input = str_replace( '，', ',', $sanitized_input );
		$sanitized_input = preg_replace( '/[^0-9,]/', '', $sanitized_input );

		return $sanitized_input;
	}

	/**
	 * Sanitizes the display options array before saving.
	 *
	 * Currently normalizes the include/exclude ID lists by converting
	 * full-width numbers to half-width, while preserving the rest of the
	 * structure as-is.
	 *
	 * @since 0.9.0
	 *
	 * @param array $input Option array before being saved.
	 * @return array Option array after sanitization.
	 */
	public function sanitize_display_options( $input ) {
		$new_input = $input;

		// Convert full-width numbers to half-width.
		if ( isset( $new_input['display_rules']['include_ids'] ) ) {
			// 'n' option converts numbers to half-width.
			$new_input['display_rules']['include_ids'] = mb_convert_kana( $new_input['display_rules']['include_ids'], 'n' );
		}
		if ( isset( $new_input['display_rules']['exclude_ids'] ) ) {
			$new_input['display_rules']['exclude_ids'] = mb_convert_kana( $new_input['display_rules']['exclude_ids'], 'n' );
		}

		return $new_input;
	}

	/**
	 * Renders the main system prompt editor field.
	 *
	 * If no custom prompt is saved, it falls back to the shared default
	 * system prompt from the chat handler class.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function system_prompt_field_html() {
		$prompt        = get_option( 'fe_search_ai_custom_prompts', [] );
		$system_prompt = $prompt['system_prompt'] ?? '';

		if ( empty( $system_prompt ) ) {
			$system_prompt = \FESearchAI\Ajax\FE_Search_AI_Chat_Handler::get_default_system_prompt();
		}
		?>
		<textarea
			name="fe_search_ai_custom_prompts[system_prompt]"
			rows="100"
			class="fe-search-ai-prompt-editor large-text"
		><?php echo esc_textarea( $system_prompt ); ?></textarea>
		<p class="description">
			<?php esc_html_e( 'Customize the instructions (system prompts) for the AI assistant. If left blank, the standard prompt will be used.', 'fe-search-ai' ); ?>
		</p>
		<p class="description">
			<?php esc_html_e( 'The {answer_language} placeholder in the Language Rule section is replaced with the resolved answer language code. Keep the section to let the plugin choose the language, or rewrite/remove it to control the answer language yourself.', 'fe-search-ai' ); ?>
		</p>
		<?php
	}

	/**
	 * Renders the structured output option field.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function structured_output_field_html() {
		$prompt     = get_option( 'fe_search_ai_custom_prompts', [] );
		$is_enabled = isset( $prompt['structured_output'] ) ? ! empty( $prompt['structured_output'] ) : false;
		?>
		<input type="hidden" name="fe_search_ai_custom_prompts[structured_output]" value="0">
		<label>
			<input
				type="checkbox"
				name="fe_search_ai_custom_prompts[structured_output]"
				value="1"
				<?php checked( $is_enabled ); ?>
			>
			<?php esc_html_e( 'Enable structured output when supported by the selected AI provider.', 'fe-search-ai' ); ?>
		</label>
		<p class="description">
			<?php esc_html_e( 'When enabled, the plugin requests structured data (JSON format) from providers that support Structured Output. Unsupported providers or models will be requested to respond in standard text format.', 'fe-search-ai' ); ?>
		</p>
		<?php
	}

	/**
	 * Renders the numeric input for the sync batch size.
	 *
	 * Controls how many posts are processed per batch during synchronization
	 * to balance performance and timeout risk on shared hosting.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function batch_size_field_html() {
		$options    = $this->options['sync'] ?? [];
		$batch_size = $options['batch_size'] ?? 10;
		if ( ! is_numeric( $batch_size ) || 1 > (int) $batch_size || 100 < (int) $batch_size ) {
			$batch_size = 10;
		}
		?>
		<input
			type="number"
			name="fe_search_ai_settings[sync][batch_size]"
			value="<?php echo esc_attr( $batch_size ); ?>"
			class="small-text"
			min="1"
			max="100"
		>
		<?php esc_html_e( 'posts', 'fe-search-ai' ); ?>
		<p class="description">
			<?php esc_html_e( 'Enter the number of posts to process in one batch during synchronization. A smaller number is less likely to cause timeouts on shared servers. (Default: 10, Recommended: 10-100)', 'fe-search-ai' ); ?>
		</p>
		<?php
	}

	/**
	 * Renders the HTML for the Debug Mode checkbox.
	 *
	 * @since 0.9.0
	 */
	public function debug_mode_field_html() {
		$advanced_options = $this->options['advanced'] ?? [];
		$is_enabled       = $advanced_options['debug_mode'] ?? false;
		?>
		<?php if ( $is_enabled ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Debug Mode is active. Operational system logs are being stored. Review Privacy > Current Data Handling and delete logs when troubleshooting is complete.', 'fe-search-ai' ); ?></p></div>
		<?php endif; ?>
		<fieldset>
			<label>
				<input type="checkbox" name="fe_search_ai_settings[advanced][debug_mode]" value="1" <?php checked( $is_enabled ); ?>>
				<?php esc_html_e( 'Enable Debug Mode', 'fe-search-ai' ); ?>
				<?php
				// HTML is generated internally with proper escaping.
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo $this->license_alert_icon;
				?>
			</label>
			<p class="description">
				<?php esc_html_e( 'When enabled, detailed operational logs will be saved to the `{prefix}fe_search_ai_system_logs` table (e.g. wp_fe_search_ai_system_logs if your table prefix is wp_). Only enable this when troubleshooting issues, as it can impact performance.', 'fe-search-ai' ); ?>
			</p>
		</fieldset>
		<?php
	}

	/**
	 * Renders the input field for the AI-visible site name.
	 *
	 * This value is injected into the system prompt in place of the
	 * {site_name} placeholder; defaults to the WordPress site title.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function site_name_field_html() {
		$site_info = get_option( 'fe_search_ai_site_info', [] );
		$site_name = $site_info['site_name'] ?? get_bloginfo( 'name' );
		?>
		<input type="text" name="fe_search_ai_site_info[site_name]" value="<?php echo esc_attr( $site_name ); ?>" class="regular-text">
		<p class="description"><?php esc_html_e( 'The name of the site you want the AI to recognize. If left blank, the site title will be used.', 'fe-search-ai' ); ?></p>
		<?php
	}

	/**
	 * Renders the textarea input for the AI-visible site purpose.
	 *
	 * This value is injected into the system prompt in place of the
	 * {site_purpose} placeholder; defaults to the site tagline.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function site_purpose_field_html() {
		$site_info    = get_option( 'fe_search_ai_site_info', [] );
		$site_purpose = $site_info['site_purpose'] ?? '';
		$placeholder  = implode(
			"\n",
			[
				__( 'Example:', 'fe-search-ai' ),
				__( 'This website provides [type of content or service].', 'fe-search-ai' ),
				__( 'The main content consists of [articles, products, job listings, FAQs, documentation, etc.].', 'fe-search-ai' ),
				'',
				__( 'Each item may include metadata such as:', 'fe-search-ai' ),
				__( '- [Metadata field 1]', 'fe-search-ai' ),
				__( '- [Metadata field 2]', 'fe-search-ai' ),
				__( '- [Metadata field 3]', 'fe-search-ai' ),
				'',
				__( 'Users typically ask questions to [main user intent].', 'fe-search-ai' ),
				__( 'When relevant, use the metadata to filter, compare, and summarize the results.', 'fe-search-ai' ),
			]
		);

		?>
		<textarea name="fe_search_ai_site_info[site_purpose]" rows="8" class="large-text" placeholder="<?php echo esc_attr( $placeholder ); ?>"><?php echo esc_textarea( $site_purpose ); ?></textarea>
		<p class="description"><?php esc_html_e( 'Describe what this site provides, what kind of content is searchable, which metadata fields are important, and what users are usually trying to find. If left blank, the site tagline will be used.', 'fe-search-ai' ); ?></p>
		<?php
	}

	/**
	 * Sanitizes the main settings array before saving to the database.
	 *
	 * This method is the single callback for our master 'fe_search_ai_settings' option.
	 * It receives the raw input from the form, validates/cleans each part,
	 * and merges it with the existing settings to ensure no data is lost.
	 *
	 * @since 0.9.0
	 * @param array $input The raw array of settings data from the $_POST request.
	 * @return array The fully sanitized and merged array to be saved.
	 */
	public function sanitize_main_settings( $input ) {
		// Start with the existing, saved options.
		$new_input = get_option( 'fe_search_ai_settings', [] );

		// Provider Tab - Encrypt API keys before saving.
		$new_input['provider']['openai_key']    = $this->sanitize_encrypted_secret( $input['provider']['openai_key'] ?? '', $new_input['provider']['openai_key'] ?? '' );
		$new_input['provider']['google_key']    = $this->sanitize_encrypted_secret( $input['provider']['google_key'] ?? '', $new_input['provider']['google_key'] ?? '' );
		$new_input['provider']['anthropic_key'] = $this->sanitize_encrypted_secret( $input['provider']['anthropic_key'] ?? '', $new_input['provider']['anthropic_key'] ?? '' );
		$new_input['provider']['cohere_key']    = $this->sanitize_encrypted_secret( $input['provider']['cohere_key'] ?? '', $new_input['provider']['cohere_key'] ?? '' );
		$new_input['provider']['embedding']     = sanitize_key( $input['provider']['embedding'] ?? 'openai' );
		$new_input['provider']['chat']          = sanitize_key( $input['provider']['chat'] ?? 'openai' );
		$new_input['provider']['rerank']        = sanitize_key( $input['provider']['rerank'] ?? ( $new_input['provider']['rerank'] ?? 'cohere' ) );

		// OpenAI-Compatible key (stored in Free version settings).
		$new_input['provider']['openai_compatible_key'] = $this->sanitize_encrypted_secret( $input['provider']['openai_compatible_key'] ?? '', $new_input['provider']['openai_compatible_key'] ?? '' );

		// Reranker (Free)
		$existing_rerank = $new_input['rerank'] ?? [];
		if ( ! is_array( $existing_rerank ) ) {
			$existing_rerank = [];
		}
		$rerank_input = $input['rerank'] ?? [];
		if ( ! is_array( $rerank_input ) ) {
			$rerank_input = [];
		}
		$hybrid_candidate_limit = absint( $rerank_input['hybrid_candidate_limit'] ?? ( $existing_rerank['hybrid_candidate_limit'] ?? 50 ) );
		if ( $hybrid_candidate_limit < 5 ) {
			$hybrid_candidate_limit = 5;
		} elseif ( $hybrid_candidate_limit > 200 ) {
			$hybrid_candidate_limit = 200;
		}

		$candidate_limit = absint( $rerank_input['candidate_limit'] ?? ( $existing_rerank['candidate_limit'] ?? 50 ) );
		if ( $candidate_limit < 10 ) {
			$candidate_limit = 10;
		} elseif ( $candidate_limit > 200 ) {
			$candidate_limit = 200;
		}

		$keyword_initial_k = absint( $rerank_input['keyword_initial_k'] ?? ( $existing_rerank['keyword_initial_k'] ?? 100 ) );
		if ( $keyword_initial_k < 5 ) {
			$keyword_initial_k = 5;
		} elseif ( $keyword_initial_k > 200 ) {
			$keyword_initial_k = 200;
		}

		$new_input['rerank']['enabled']                = ! empty( $rerank_input['enabled'] );
		$new_input['rerank']['top_n']                  = absint( $rerank_input['top_n'] ?? ( $existing_rerank['top_n'] ?? 5 ) );
		$new_input['rerank']['initial_k']              = absint( $rerank_input['initial_k'] ?? ( $existing_rerank['initial_k'] ?? 50 ) );
		$new_input['rerank']['keyword_initial_k']      = $keyword_initial_k;
		$new_input['rerank']['hybrid_candidate_limit'] = $hybrid_candidate_limit;
		$new_input['rerank']['candidate_limit']        = $candidate_limit;
		$new_input['rerank']['timeout_sec']            = absint( $rerank_input['timeout_sec'] ?? ( $existing_rerank['timeout_sec'] ?? 15 ) );
		$new_input['rerank']['model']                  = 'rerank-v3.5';

		// Prompt Tab - site_name and site_purpose are now saved separately in fe_search_ai_site_info option

		// Sync Tab
		// Normalize existing sync options to an array to avoid writing offsets on a string.
		$existing_sync = $new_input['sync'] ?? [];
		if ( ! is_array( $existing_sync ) ) {
			$existing_sync = [];
		}
		// Also normalize existing include/exclude to arrays so that nested ['ids'] writes are safe
		if ( isset( $existing_sync['include'] ) && ! is_array( $existing_sync['include'] ) ) {
			$existing_sync['include'] = [ 'ids' => $existing_sync['include'] ];
		}
		if ( isset( $existing_sync['exclude'] ) && ! is_array( $existing_sync['exclude'] ) ) {
			$existing_sync['exclude'] = [ 'ids' => $existing_sync['exclude'] ];
		}
		$new_input['sync'] = $existing_sync;

		// Normalize raw sync input to an array first to avoid accessing offsets on a string.
		$sync_input = $input['sync'] ?? [];
		if ( ! is_array( $sync_input ) ) {
			$sync_input = [];
		}
		$new_input['sync']['limit']      = intval( $sync_input['limit'] ?? -1 );
		$batch_size                      = absint( $sync_input['batch_size'] ?? 10 );
		$new_input['sync']['batch_size'] = ( $batch_size > 0 && $batch_size <= 100 ) ? $batch_size : 10;
		if ( array_key_exists( 'use_summary_for_embedding', $sync_input ) ) {
			$new_input['sync']['use_summary_for_embedding'] = ! empty( $sync_input['use_summary_for_embedding'] );
		} else {
			$new_input['sync']['use_summary_for_embedding'] = true;
		}
		// Automatic indexing triggers are opt-in because they incur API costs.
		$new_input['sync']['realtime_sync'] = ! empty( $sync_input['realtime_sync'] );
		$new_input['sync']['import_sync']   = ! empty( $sync_input['import_sync'] );
		// Per-post-type targets (post types, taxonomies, custom fields).
		$new_input['sync']['targets'] = $this->sanitize_sync_targets( $sync_input['targets'] ?? [] );
		// The settings UI submits a unified post ID filter. Keep writing the legacy
		// include/exclude keys because sync logic and external integrations read them.
		$raw_post_id_filter = $sync_input['post_id_filter'] ?? null;
		if ( is_array( $raw_post_id_filter ) ) {
			$post_id_behavior = in_array( $raw_post_id_filter['behavior'] ?? '', [ 'include', 'exclude' ], true ) ? $raw_post_id_filter['behavior'] : 'include';
			$post_ids         = $this->sanitize_numeric_string( $raw_post_id_filter['ids'] ?? '' );

			if ( 'exclude' === $post_id_behavior ) {
				$new_input['sync']['include']['ids'] = '';
				$new_input['sync']['exclude']['ids'] = $post_ids;
			} else {
				$new_input['sync']['include']['ids'] = $post_ids;
				$new_input['sync']['exclude']['ids'] = '';
			}
		} else {
			// Preserve support for legacy form submissions that still send separate fields.
			$raw_include = $sync_input['include'] ?? [];
			if ( ! is_array( $raw_include ) ) {
				$raw_include = [ 'ids' => $raw_include ];
			}
			$raw_exclude = $sync_input['exclude'] ?? [];
			if ( ! is_array( $raw_exclude ) ) {
				$raw_exclude = [ 'ids' => $raw_exclude ];
			}
			$new_input['sync']['include']['ids'] = $this->sanitize_numeric_string( $raw_include['ids'] ?? '' );
			$new_input['sync']['exclude']['ids'] = $this->sanitize_numeric_string( $raw_exclude['ids'] ?? '' );
		}

		// Vector Store / Qdrant (Free)
		$existing_vector = $new_input['vector'] ?? [];
		if ( ! is_array( $existing_vector ) ) {
			$existing_vector = [];
		}
		$vector_input = $input['vector'] ?? [];
		if ( ! is_array( $vector_input ) ) {
			$vector_input = [];
		}
		$stores_input = isset( $vector_input['stores'] ) && is_array( $vector_input['stores'] ) ? $vector_input['stores'] : [];
		$mariadb_on   = ! empty( $stores_input['mariadb'] );
		$qdrant_on    = ! empty( $stores_input['qdrant'] );
		if ( empty( $stores_input ) && isset( $vector_input['store'] ) ) {
			$mariadb_on = 'mariadb' === $vector_input['store'];
			$qdrant_on  = 'qdrant' === $vector_input['store'];
		}
		$hybrid_search = ! empty( $vector_input['hybrid_search'] );
		if ( $hybrid_search ) {
			$mariadb_on = true;
			$qdrant_on  = true;
		}
		if ( ! $mariadb_on && ! $qdrant_on ) {
			$mariadb_on = true;
		}
		$new_input['vector']['stores']['mariadb'] = $mariadb_on;
		$new_input['vector']['stores']['qdrant']  = $qdrant_on;
		$new_input['vector']['hybrid_search']     = $hybrid_search;
		$new_input['vector']['store']             = $qdrant_on && ! $mariadb_on ? 'qdrant' : 'mariadb';

		$qdrant_existing = $existing_vector['qdrant'] ?? [];
		if ( ! is_array( $qdrant_existing ) ) {
			$qdrant_existing = [];
		}
		$qdrant_input = $vector_input['qdrant'] ?? [];
		if ( ! is_array( $qdrant_input ) ) {
			$qdrant_input = [];
		}
		$new_input['vector']['qdrant']['endpoint']   = esc_url_raw( $qdrant_input['endpoint'] ?? ( $qdrant_existing['endpoint'] ?? '' ) );
		$new_input['vector']['qdrant']['collection'] = sanitize_text_field( $qdrant_input['collection'] ?? ( $qdrant_existing['collection'] ?? '' ) );
		$existing_api_key                            = $qdrant_existing['api_key'] ?? '';
		$new_api_key                                 = $qdrant_input['api_key'] ?? '';
		if ( '' === trim( (string) $new_api_key ) && '' !== $existing_api_key ) {
			$new_input['vector']['qdrant']['api_key'] = $existing_api_key;
		} else {
			$new_input['vector']['qdrant']['api_key'] = FE_Search_AI_Encryption_Helper::encrypt( sanitize_text_field( $new_api_key ) );
		}

		// Display Tab
		$new_input['display']['ui']       = $this->sanitize_display_ui( $input['display']['ui'] ?? [] );
		$new_input['display']['text']     = $this->sanitize_display_text( $input['display']['text'] ?? [] );
		$new_input['display']['links']    = $this->sanitize_display_links( $input['display']['links'] ?? [] );
		$new_input['display']['floating'] = $this->sanitize_display_floating( $input['display']['floating'] ?? [] );

		// Tokenizer (Japanese)
		$tokenizer_input = $input['tokenizer']['ja'] ?? [];
		if ( ! is_array( $tokenizer_input ) ) {
			$tokenizer_input = [];
		}
		$engine = sanitize_key( $tokenizer_input['engine'] ?? 'tinysegmenter' );
		if ( ! in_array( $engine, [ 'tinysegmenter', 'yahoo_ma' ], true ) ) {
			$engine = 'tinysegmenter';
		}
		$new_input['tokenizer']['ja']['engine']   = $engine;
		$new_input['tokenizer']['ja']['yahoo_id'] = FE_Search_AI_Encryption_Helper::encrypt( sanitize_text_field( $tokenizer_input['yahoo_id'] ?? '' ) );

		// Data Tab
		$new_input['advanced']['delete_on_uninstall']            = ! empty( $input['advanced']['delete_on_uninstall'] );
		$new_input['advanced']['debug_mode']                     = ! empty( $input['advanced']['debug_mode'] );
		$new_input['advanced']['log_retention_days']             = min( 365, max( 1, absint( $input['advanced']['log_retention_days'] ?? 30 ) ) );
		$new_input['advanced']['retrieval_trace_persistence']    = ! empty( $input['advanced']['retrieval_trace_persistence'] );
		$new_input['advanced']['retrieval_trace_retention_days'] = min( 365, max( 1, absint( $input['advanced']['retrieval_trace_retention_days'] ?? 30 ) ) );
		$new_input['advanced']['contextual_query']               = ! empty( $input['advanced']['contextual_query'] );

		// License data is managed by a dedicated option (fe_search_ai_license).
		// DB version is handled by the activator, not here.
		$new_input['advanced']['db_version'] = $this->options['advanced']['db_version'] ?? '1.0';

		// Preserve sync status/settings
		// Ajax handlers (Rebuild / Smart Sync) update sync['status'] and sync['settings']
		// directly via update_option(). Those runtime fields are not part of the settings
		// form submission, so they would be dropped if we didn't explicitly carry them
		// over from the existing saved options.
		$existing_options = get_option( 'fe_search_ai_settings', [] );

		$existing_sync = $existing_options['sync'] ?? [];
		if ( is_array( $existing_sync ) ) {
			if ( isset( $existing_sync['status'] ) && is_array( $existing_sync['status'] ) ) {
				$new_input['sync']['status'] = $existing_sync['status'];
			}
			if ( isset( $existing_sync['settings'] ) && is_array( $existing_sync['settings'] ) ) {
				// If sanitize_main_settings already created a settings array (e.g. in a
				// future version), merge, preferring the more recent values in $new_input.
				$merged_settings = $existing_sync['settings'];
				if ( isset( $new_input['sync']['settings'] ) && is_array( $new_input['sync']['settings'] ) ) {
					$merged_settings = array_merge( $merged_settings, $new_input['sync']['settings'] );
				}
				$new_input['sync']['settings'] = $merged_settings;
			}
		}

		// Remove prompt as it's now saved separately
		unset( $new_input['prompt'] );

		return $new_input;
	}

	/**
	 * Sanitizes the site info settings before saving to the database.
	 *
	 * @since 0.9.0
	 * @param array $input The raw array of site info data from the $_POST request.
	 * @return array The sanitized array to be saved.
	 */
	public function sanitize_site_info( $input ) {
		$sanitized                 = [];
		$sanitized['site_name']    = sanitize_text_field( $input['site_name'] ?? '' );
		$sanitized['site_purpose'] = sanitize_textarea_field( $input['site_purpose'] ?? '' );
		return $sanitized;
	}

	/**
	 * Sanitizes and encrypts a secret setting value.
	 *
	 * @since 0.9.0
	 * @param string $new_value The submitted secret value.
	 * @param string $existing_value The currently saved encrypted value.
	 * @return string The encrypted secret value.
	 */
	private function sanitize_encrypted_secret( $new_value, $existing_value = '' ) {
		$new_value = sanitize_text_field( $new_value );

		if ( '' === trim( (string) $new_value ) && '' !== $existing_value ) {
			return $existing_value;
		}

		if ( '' === trim( (string) $new_value ) ) {
			return '';
		}

		$existing_plain = FE_Search_AI_Encryption_Helper::decrypt( $existing_value );
		if ( '' !== $existing_value && FE_Search_AI_Encryption_Helper::is_v2_format( $existing_value ) && hash_equals( (string) $existing_plain, (string) $new_value ) ) {
			return $existing_value;
		}

		return FE_Search_AI_Encryption_Helper::encrypt( $new_value );
	}

	/**
	 * Sanitizes the custom prompts array.
	 *
	 * @since 0.9.0
	 * @param array $input The raw array of custom prompts data from the $_POST request.
	 * @return array The sanitized array to be saved.
	 */
	public function sanitize_custom_prompts( $input ) {
		$existing = get_option( 'fe_search_ai_custom_prompts', [] );
		if ( ! is_array( $existing ) ) {
			$existing = [];
		}

		$sanitized = $existing;

		// Base (shared) system prompt.
		$sanitized['system_prompt'] = sanitize_textarea_field( $input['system_prompt'] ?? ( $existing['system_prompt'] ?? '' ) );

		// Structured output option.
		if ( array_key_exists( 'structured_output', $input ) ) {
			$sanitized['structured_output'] = ! empty( $input['structured_output'] );
		}

		// Model-specific prompts (used by Pro). Keep them if present.
		if ( isset( $input['custom_prompts'] ) && is_array( $input['custom_prompts'] ) ) {
			$allowed_keys                = [
				'openai',
				'anthropic',
				'google',
				'deepseek',
				'openai_compatible',
			];
			$sanitized['custom_prompts'] = $sanitized['custom_prompts'] ?? [];
			if ( ! is_array( $sanitized['custom_prompts'] ) ) {
				$sanitized['custom_prompts'] = [];
			}
			foreach ( $allowed_keys as $key ) {
				if ( array_key_exists( $key, $input['custom_prompts'] ) ) {
					$sanitized['custom_prompts'][ $key ] = sanitize_textarea_field( $input['custom_prompts'][ $key ] );
				}
			}
		}

		return $sanitized;
	}

	/**
	 * Sanitizes the 'sync[targets]' array.
	 *
	 * @param array $input Raw input.
	 * @return array Sanitized array.
	 */
	private function sanitize_sync_targets( $input ) {
		$new_input  = [];
		$post_types = get_post_types( [ 'public' => true ], 'objects' );

		foreach ( $post_types as $post_type ) {
			$pt_name = $post_type->name;
			if ( 'attachment' === $pt_name ) {
				continue;
			}

			if ( ! isset( $input[ $pt_name ] ) ) {
				continue;
			}

			$new_input[ $pt_name ]['enabled'] = ! empty( $input[ $pt_name ]['enabled'] );

			// Snippet flags control which metadata is embedded into each chunk.
			$new_input[ $pt_name ]['snippet_include_title']   = ! empty( $input[ $pt_name ]['snippet_include_title'] );
			$new_input[ $pt_name ]['snippet_include_content'] = ! empty( $input[ $pt_name ]['snippet_include_content'] );
			$new_input[ $pt_name ]['snippet_include_date']    = ! empty( $input[ $pt_name ]['snippet_include_date'] );
			$new_input[ $pt_name ]['snippet_include_author']  = ! empty( $input[ $pt_name ]['snippet_include_author'] );

			// Taxonomies: new per-taxonomy enabled/behavior/term_ids structure
			if ( isset( $input[ $pt_name ]['snippet_taxonomies'] ) && is_array( $input[ $pt_name ]['snippet_taxonomies'] ) ) {
				$new_input[ $pt_name ]['snippet_taxonomies'] = [];
				foreach ( $input[ $pt_name ]['snippet_taxonomies'] as $tax_name => $tax_config ) {
					if ( ! is_array( $tax_config ) ) {
						continue;
					}
					$enabled  = ! empty( $tax_config['enabled'] );
					$behavior = in_array( $tax_config['behavior'] ?? '', [ 'include_terms', 'exclude_terms' ], true ) ? $tax_config['behavior'] : 'include_terms';
					$term_ids = sanitize_text_field( $tax_config['term_ids'] ?? '' );
					$new_input[ $pt_name ]['snippet_taxonomies'][ $tax_name ] = [
						'enabled'  => $enabled,
						'behavior' => $behavior,
						'term_ids' => $term_ids,
					];
				}
			} else {
				$new_input[ $pt_name ]['snippet_taxonomies'] = [];
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			// Hook name is properly prefixed with fe_search_ai_.
			$new_input[ $pt_name ] = apply_filters( 'fe_search_ai_sanitize_sync_target', $new_input[ $pt_name ], $input[ $pt_name ], $pt_name );
		}
		return $new_input;
	}

	/**
	 * Sanitizes the 'display[ui]' array.
	 *
	 * @param array $input Raw input.
	 * @return array Sanitized array.
	 */
	private function sanitize_display_ui( $input ) {
		$new_input                     = [];
		$new_input['key_color']        = sanitize_hex_color( $input['key_color'] ?? '#E9E9E9' );
		$new_input['background_color'] = sanitize_hex_color( $input['background_color'] ?? '#FFFFFF' );
		$new_input['text_color']       = sanitize_hex_color( $input['text_color'] ?? '#333333' );
		$new_input['animation_speed']  = absint( $input['animation_speed'] ?? 3 );
		// Validate send_mode string (enter / shift_enter / cmd_enter).
		$send_mode = $input['send_mode'] ?? 'enter';
		if ( ! in_array( $send_mode, [ 'enter', 'shift_enter', 'cmd_enter' ], true ) ) {
			$send_mode = 'enter';
		}
		$new_input['send_mode']             = $send_mode;
		$new_input['enable_css']            = ! empty( $input['enable_css'] );
		$new_input['enable_js']             = ! empty( $input['enable_js'] );
		$new_input['use_gradient']          = ! empty( $input['use_gradient'] );
		$new_input['bubble_gradient']       = ! empty( $input['bubble_gradient'] );
		$new_input['bubble_gradient_start'] = sanitize_hex_color( $input['bubble_gradient_start'] ?? '#00AFFE' );
		$new_input['bubble_gradient_end']   = sanitize_hex_color( $input['bubble_gradient_end'] ?? '#973CFF' );
		$new_input['bubble_gradient_angle'] = min( 360, max( 0, absint( $input['bubble_gradient_angle'] ?? 135 ) ) );
		$new_input['bubble_animation']      = ! empty( $input['bubble_animation'] );
		$new_input['page_context']          = ! empty( $input['page_context'] );

		return $new_input;
	}

	/**
	 * Sanitizes the 'display[text]' array.
	 *
	 * @param array $input Raw input.
	 * @return array Sanitized array.
	 */
	private function sanitize_display_text( $input ) {
		$new_input                       = [];
		$new_input['window_title']       = sanitize_text_field( $input['window_title'] ?? '' );
		$new_input['greeting_message']   = sanitize_textarea_field( $input['greeting_message'] ?? '' );
		$new_input['placeholder_text']   = sanitize_text_field( $input['placeholder_text'] ?? '' );
		$new_input['submit_button_text'] = sanitize_text_field( $input['submit_button_text'] ?? '' );
		$new_input['footer_notice']      = sanitize_textarea_field( $input['footer_notice'] ?? '' );
		return $new_input;
	}

	/**
	 * Sanitizes the 'display[links]' array.
	 *
	 * @param array $input Raw input.
	 * @return array Sanitized array.
	 */
	private function sanitize_display_links( $input ) {
		$new_input                    = [];
		$new_input['terms_page_id']   = absint( $input['terms_page_id'] ?? 0 );
		$new_input['privacy_page_id'] = absint( $input['privacy_page_id'] ?? 0 );
		return $new_input;
	}

	/**
	 * Sanitizes the 'display[floating]' array.
	 *
	 * @param array $input Raw input.
	 * @return array Sanitized array.
	 */
	private function sanitize_display_floating( $input ) {
		$new_input                         = [];
		$new_input['enable_floating_mode'] = ! empty( $input['enable_floating_mode'] );
		$new_input['require_login']        = ! empty( $input['require_login'] );
		$new_input['display_on_pc']        = ! empty( $input['display_on_pc'] );
		$new_input['display_on_mobile']    = ! empty( $input['display_on_mobile'] );
		// Login status visibility flags.
		$new_input['show_to_logged_in_users'] = ! empty( $input['show_to_logged_in_users'] );
		$new_input['show_to_guests']          = ! empty( $input['show_to_guests'] );

		// Rules
		$rules = $input['display_rules'] ?? [];
		$new_input['display_rules']['show_on_front_page'] = ! empty( $rules['show_on_front_page'] );
		$new_input['display_rules']['show_on_archives']   = ! empty( $rules['show_on_archives'] );
		$new_input['display_rules']['show_on_search']     = ! empty( $rules['show_on_search'] );
		$new_input['display_rules']['show_on_404']        = ! empty( $rules['show_on_404'] );
		$new_input['display_rules']['show_on_singular']   = ! empty( $rules['show_on_singular'] );
		$new_input['display_rules']['include_ids']        = $this->sanitize_numeric_string( $rules['include_ids'] ?? '' );
		$new_input['display_rules']['exclude_ids']        = $this->sanitize_numeric_string( $rules['exclude_ids'] ?? '' );

		// Hook name is properly prefixed with fe_search_ai_.
		$new_input = apply_filters( 'fe_search_ai_sanitize_display_floating', $new_input, $input );

		return $new_input;
	}

	/**
	 * Renders the HTML for the "Interaction" settings section.
	 *
	 * This method outputs the form fields for animation speed control and
	 * send key configuration. It includes a range slider for animation speed
	 * (1-10) and a dropdown for send key behavior (Enter/Shift+Enter/Cmd+Enter).
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function display_interaction_field_html() {
		$ui_options      = $this->options['display']['ui'] ?? [];
		$animation_speed = $ui_options['animation_speed'] ?? 7;
		$send_mode       = $ui_options['send_mode'] ?? 'enter';
		?>
		<div>
			<label><?php esc_html_e( 'Typing Animation Speed', 'fe-search-ai' ); ?></label>
			<div class="fe-search-ai-wrapper slider">
				<span><?php esc_html_e( 'Smooth', 'fe-search-ai' ); ?></span>
				<input
					type="range"
					id="fe_search_ai_animation_speed_slider"
					name="fe_search_ai_settings[display][ui][animation_speed]"
					min="1" max="10" step="1"
					value="<?php echo esc_attr( $animation_speed ); ?>"
				>
				<span><?php esc_html_e( 'Fast', 'fe-search-ai' ); ?></span>
				<span id="fe_search_ai_animation_speed_value">
					<?php echo esc_html( $animation_speed ); ?>
				</span>
			</div>
			<br />
			<span class="description">
				<?php esc_html_e( 'Adjust the typing animation speed of the AI\'s response.', 'fe-search-ai' ); ?>
			</span>
		</div>

		<div>
			<label for="fe_search_ai_send_mode"><?php esc_html_e( 'Send Key Settings (Default)', 'fe-search-ai' ); ?></label>
			<select name="fe_search_ai_settings[display][ui][send_mode]" id="fe_search_ai_send_mode">
				<option value="enter" <?php selected( $send_mode, 'enter' ); ?>>
					<?php esc_html_e( 'Enter (Shift+Enter for newline)', 'fe-search-ai' ); ?>
				</option>
				<option value="shift_enter" <?php selected( $send_mode, 'shift_enter' ); ?>>
					<?php esc_html_e( 'Shift+Enter (Enter for newline)', 'fe-search-ai' ); ?>
				</option>
				<option value="cmd_enter" <?php selected( $send_mode, 'cmd_enter' ); ?>>
					<?php esc_html_e( 'Cmd/Ctrl+Enter (Enter for newline)', 'fe-search-ai' ); ?>
				</option>
			</select>
		</div>
		<?php
	}

	/**
	 * Renders the HTML for the chat footer notice setting.
	 *
	 * This method outputs a textarea for customizing the notice displayed at
	 * the bottom of the chat window, to the left of the settings (gear) icon.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	public function display_footer_notice_field_html() {
		$display_options = $this->options['display']['text'] ?? [];
		$defaults        = \FESearchAI\Core\FE_Search_AI_Defaults::get_display_text_defaults();
		$footer_notice   = $display_options['footer_notice'] ?? '';
		?>
		<textarea
			id="fe_search_ai_footer_notice_input"
			name="fe_search_ai_settings[display][text][footer_notice]"
			rows="3"
			class="large-text"
			placeholder="<?php echo esc_attr( $defaults['footer_notice'] ); ?>"
		><?php echo esc_textarea( $footer_notice ); ?></textarea>
		<p class="description">
			<?php esc_html_e( 'Text shown at the bottom of the chat window, next to the settings icon. Leave blank to use the default text.', 'fe-search-ai' ); ?>
		</p>
		<?php
	}

	/**
	 * Renders the HTML for the Page Context setting.
	 *
	 * When enabled, the chat window shows a removable "viewing" chip on
	 * singular posts and pages, and the currently viewed page is sent with
	 * each question so that demonstratives such as "this" resolve to that
	 * page during retrieval and answer generation.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	public function display_page_context_field_html() {
		$ui_options   = $this->options['display']['ui'] ?? [];
		$page_context = $ui_options['page_context'] ?? true;
		?>
		<fieldset>
			<label>
				<input
					type="checkbox"
					id="fe_search_ai_page_context"
					name="fe_search_ai_settings[display][ui][page_context]"
					value="1"
					<?php checked( (bool) $page_context ); ?>
				>
				<?php esc_html_e( 'Use the current page as chat context', 'fe-search-ai' ); ?>
			</label>
			<p class="description">
				<?php esc_html_e( 'When enabled, a "viewing" chip appears in the chat window on single posts and pages. Visitors can remove the chip to exclude the page from context.', 'fe-search-ai' ); ?>
				<?php self::render_help_icon( __( 'The page content is prioritized as context so questions like "how much is this?" are answered for the page being viewed.', 'fe-search-ai' ) ); ?>
			</p>
		</fieldset>
		<?php
	}

	/**
	 * Renders the current privacy and data handling summary.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public function privacy_summary_field_html() {
		$pro_settings = get_option( 'fe_search_ai_pro_settings', [] );
		$recipients   = \FESearchAI\Core\FE_Search_AI_Privacy::get_active_recipients( $this->options, is_array( $pro_settings ) ? $pro_settings : [] );
		$advanced     = isset( $this->options['advanced'] ) && is_array( $this->options['advanced'] ) ? $this->options['advanced'] : [];
		?>
		<div class="fe-search-ai-privacy-summary">
			<p><?php esc_html_e( 'Chat input and recent conversation history are sent to the configured AI services to generate responses. Conversation history is also stored temporarily in the visitor’s browser session.', 'fe-search-ai' ); ?></p>
			<?php if ( ! empty( $recipients ) ) : ?>
				<ul>
					<?php foreach ( $recipients as $recipient ) : ?>
						<li>
							<strong><?php echo esc_html( $recipient['label'] ?? '' ); ?></strong>
							— <?php echo esc_html( str_replace( '_', ' ', (string) ( $recipient['purpose'] ?? '' ) ) ); ?>
							<?php if ( ! empty( $recipient['user_content'] ) ) : ?>
								— <?php esc_html_e( 'receives visitor input', 'fe-search-ai' ); ?>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php
			$privacy_pro          = is_array( $pro_settings ) && isset( $pro_settings['privacy'] ) && is_array( $pro_settings['privacy'] ) ? $pro_settings['privacy'] : null;
			$pro_logs_enabled     = null !== $privacy_pro && ( ! empty( $privacy_pro['enable_conversation_analytics'] ) || ! empty( $privacy_pro['enable_diagnostic_conversation_summary'] ) );
			$system_log_retention = isset( $advanced['log_retention_days'] ) ? (int) $advanced['log_retention_days'] : 30;
			$trace_enabled        = ! empty( $advanced['retrieval_trace_persistence'] );
			$trace_retention      = isset( $advanced['retrieval_trace_retention_days'] ) ? (int) $advanced['retrieval_trace_retention_days'] : 30;
			$conv_log_retention   = null !== $privacy_pro && isset( $privacy_pro['conversation_log_retention_days'] ) ? (int) $privacy_pro['conversation_log_retention_days'] : 7;
			$consent_retention    = null !== $privacy_pro && isset( $privacy_pro['consent_record_retention_days'] ) ? (int) $privacy_pro['consent_record_retention_days'] : 180;
			?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Server-side retention', 'fe-search-ai' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Period', 'fe-search-ai' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<tr>
						<td><?php esc_html_e( 'System diagnostic logs', 'fe-search-ai' ); ?></td>
						<td>
							<?php
							if ( ! empty( $advanced['debug_mode'] ) ) {
								/* translators: %d: number of days */
								echo esc_html( sprintf( __( '%d days', 'fe-search-ai' ), $system_log_retention ) );
							} else {
								esc_html_e( 'Disabled', 'fe-search-ai' );
							}
							?>
						</td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Retrieval traces', 'fe-search-ai' ); ?></td>
						<td>
							<?php
							if ( $trace_enabled ) {
								/* translators: %d: number of days */
								echo esc_html( sprintf( __( '%d days', 'fe-search-ai' ), $trace_retention ) );
							} else {
								esc_html_e( 'Disabled', 'fe-search-ai' );
							}
							?>
						</td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Conversation logs (Pro)', 'fe-search-ai' ); ?></td>
						<td>
							<?php
							if ( null === $privacy_pro ) {
								esc_html_e( 'Not available (Pro)', 'fe-search-ai' );
							} elseif ( $pro_logs_enabled ) {
								/* translators: %d: number of days */
								echo esc_html( sprintf( __( '%d days', 'fe-search-ai' ), $conv_log_retention ) );
							} else {
								esc_html_e( 'Disabled', 'fe-search-ai' );
							}
							?>
						</td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Consent records (Pro)', 'fe-search-ai' ); ?></td>
						<td>
							<?php
							if ( null === $privacy_pro ) {
								esc_html_e( 'Not available (Pro)', 'fe-search-ai' );
							} else {
								/* translators: %d: number of days */
								echo esc_html( sprintf( __( '%d days after revocation/obsolescence', 'fe-search-ai' ), $consent_retention ) );
							}
							?>
						</td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Rate-limit counters', 'fe-search-ai' ); ?></td>
						<td><?php esc_html_e( 'Keyed IP hash, 1 hour', 'fe-search-ai' ); ?></td>
					</tr>
				</tbody>
			</table>
			<p>
				<strong><?php esc_html_e( 'System diagnostic logging:', 'fe-search-ai' ); ?></strong>
				<?php echo ! empty( $advanced['debug_mode'] ) ? esc_html__( 'Enabled', 'fe-search-ai' ) : esc_html__( 'Disabled', 'fe-search-ai' ); ?>
			</p>
			<?php if ( is_array( $pro_settings ) && ! empty( $pro_settings ) ) : ?>
				<?php $privacy = isset( $pro_settings['privacy'] ) && is_array( $pro_settings['privacy'] ) ? $pro_settings['privacy'] : []; ?>
				<p><strong><?php esc_html_e( 'Optional conversation analytics:', 'fe-search-ai' ); ?></strong> <?php echo ! empty( $privacy['enable_conversation_analytics'] ) ? esc_html__( 'Available by visitor opt-in', 'fe-search-ai' ) : esc_html__( 'Disabled', 'fe-search-ai' ); ?></p>
				<p><strong><?php esc_html_e( 'Diagnostic conversation summaries:', 'fe-search-ai' ); ?></strong> <?php echo ! empty( $privacy['enable_diagnostic_conversation_summary'] ) ? esc_html__( 'Enabled when Debug Mode is active', 'fe-search-ai' ) : esc_html__( 'Disabled', 'fe-search-ai' ); ?></p>
			<?php endif; ?>
			<p class="description"><?php esc_html_e( 'Review each provider’s terms, privacy policy, retention, and international transfer practices before enabling it. This summary is informational and does not replace a site-specific legal review.', 'fe-search-ai' ); ?></p>
			<p><a href="#tab_advanced" class="fe-search-ai-tab-link"><?php esc_html_e( 'Open the Advanced settings tab to delete stored plugin data.', 'fe-search-ai' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * Renders the HTML for the "Legal Links" settings section.
	 *
	 * This method outputs the form fields for selecting Terms of Service
	 * and Privacy Policy pages using WordPress page dropdowns. It includes
	 * descriptions for each field and fallback behavior for privacy settings.
	 *
	 * @since 0.9.0
	 * @return void
	 */
	public function display_links_field_html() {
		$links_options = $this->options['display']['links'] ?? [];
		?>
		<div>
			<label for="fe_search_ai_terms_page_id"><?php esc_html_e( 'Terms of Service Page', 'fe-search-ai' ); ?></label>
			<?php
			wp_dropdown_pages(
				[
					'name'              => 'fe_search_ai_settings[display][links][terms_page_id]',
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					// Value is an integer from options, handled by wp_dropdown_pages.
					'selected'          => (int) ( $links_options['terms_page_id'] ?? 0 ),
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					// Translation string is handled by wp_dropdown_pages.
					'show_option_none'  => '— ' . esc_html__( 'Not selected', 'fe-search-ai' ) . ' —',
					'option_none_value' => '0',
				]
			);
			?>
		</div>

		<div>
			<label for="fe_search_ai_privacy_page_id"><?php esc_html_e( 'Privacy Policy Page', 'fe-search-ai' ); ?></label>
			<?php
			wp_dropdown_pages(
				[
					'name'              => 'fe_search_ai_settings[display][links][privacy_page_id]',
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					// Value is an integer from options, handled by wp_dropdown_pages.
					'selected'          => (int) ( $links_options['privacy_page_id'] ?? 0 ),
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					// Translation string is handled by wp_dropdown_pages.
					'show_option_none'  => '— ' . esc_html__( 'Not selected', 'fe-search-ai' ) . ' —',
					'option_none_value' => '0',
				]
			);
			?>
			<br />
			<span class="description">
				<?php esc_html_e( 'If not selected, the page set in WordPress\'s standard privacy settings will be used.', 'fe-search-ai' ); ?>
			</span>
		</div>
		<?php
	}
}
