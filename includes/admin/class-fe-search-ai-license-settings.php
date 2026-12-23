<?php
/**
 * Handles the "License" tab for the FE AI Search settings page.
 *
 * This class is responsible for adding the license activation tab,
 * rendering its content, and registering the necessary settings fields
 * with the WordPress Settings API. This is the central UI for managing
 * the Pro license from within the Free version.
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

/**
 * Manages the UI and registration for the main license settings tab.
 *
 * @since 0.9.0
 * @package    fe-search-ai
 * @subpackage Admin
 * @author     FirstElement K.K. <info@firstelement.co.jp>
 * @license    GPL-2.0-or-later
 */
class FE_Search_AI_License_Settings {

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
	 * License alert icon HTML.
	 *
	 * @var string
	 */
	private $license_alert_icon = '';

	/**
	 * Constructor.
	 *
	 * Registers all necessary hooks for the license settings UI.
	 *
	 * @since 0.9.0
	 */
	public function __construct() {

		// Retrieve all configuration data
		$this->options = get_option( 'fe_search_ai_settings', [] );

		// Use the centralized license check
		$this->is_license_active = \FESearchAI\Core\FE_Search_AI_License::is_pro_active();

		if ( ! $this->is_license_active ) {
			$this->license_alert_icon = '<a href="' . admin_url( 'admin.php' )
			. '?page=fe-search-ai#tab_license">'
			. '<span class="dashicons dashicons-warning"></span></a>';
		}

		add_action( 'admin_init', [ $this, 'register_settings' ] );
		add_action( 'fe_search_ai_settings_tabs', [ $this, 'add_tab' ] );
		add_action( 'fe_search_ai_settings_tabs_content', [ $this, 'render_content' ] );
	}

	/**
	 * Adds the "License" tab to the settings navigation bar.
	 *
	 * Also displays a warning icon if the license is not active.
	 *
	 * @since 0.9.0
	 */
	public function add_tab() {
		$icon = '';
		if ( class_exists( '\\FESearchAI\\Pro\\Admin\\FE_Search_AI_Pro_Settings' ) && ! $this->is_license_active ) {
			$icon = '<span class="dashicons dashicons-warning" style="color: #f59e0b;"></span>';
		}
		echo '<a href="#tab_license" class="nav-tab">' . esc_html__( 'License', 'fe-search-ai' ) . ' ' . wp_kses_post( $icon ) . '</a>';
	}

	/**
	 * Renders the HTML content wrapper for the "License" tab.
	 *
	 * @since 0.9.0
	 */
	public function render_content() {
		?>
		<div id="tab_license" class="tab-content">
			<table class="form-table">
				<?php
				do_settings_fields( 'fe-search-ai', 'fe_search_ai_license_section' );
				?>
			</table>
			<?php if ( ! class_exists( '\\FESearchAI\\Pro\\Admin\\FE_Search_AI_Pro_Settings' ) || ! $this->is_license_active ) : ?>
				<div class="fe-search-ai-pro-promo">
					<hr>
					<h3>
						<?php esc_html_e( 'Unlock more with FE Search AI Pro', 'fe-search-ai' ); ?>
					</h3>
					<p>
						<?php esc_html_e( 'With a Pro license, you can:', 'fe-search-ai' ); ?>
					</p>
					<ul>
						<li>
							<h4><?php esc_html_e( 'Providers', 'fe-search-ai' ); ?></h4>
							<ul>
								<li>
									<?php esc_html_e( 'Custom OpenAI-compatible chat and embedding endpoints', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Connect to self-hosted or compatible services such as Ollama and LocalAI, with optional credentials and connection tests', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
								<li>
									<?php esc_html_e( 'Custom Cohere-compatible rerank endpoints', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Use rerank services such as Jina AI with a configurable endpoint, API key, and model', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
								<li>
									<?php esc_html_e( 'Additional decision-model providers', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Choose from multiple decision providers or use a custom System One-compatible endpoint for query routing and reranking', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
							</ul>
						</li>

						<li>
							<h4><?php esc_html_e( 'Models', 'fe-search-ai' ); ?></h4>
							<ul>
								<li><?php esc_html_e( 'Configure models for each processing role', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Choose from recommended chat and rerank models or enter custom model names', 'fe-search-ai' ); ?></li>
										<li><?php esc_html_e( 'Set separate models for custom chat, embedding, and rerank endpoints, AI Query Correction, and decision providers', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
							</ul>
						</li>

						<li>
							<h4><?php esc_html_e( 'Search', 'fe-search-ai' ); ?></h4>
							<ul>
								<li>
									<?php esc_html_e( 'AI Query Correction', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Rewrite vague follow-up questions with an LLM, optionally using a dedicated endpoint, API key, and model', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
								<li>
									<?php esc_html_e( 'AI-powered Query Router', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Use a decision model to choose whether to search, answer directly, or ask for clarification', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
								<li>
									<?php esc_html_e( 'Additional providers for decision-model reranking', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Rerank retrieval candidates with the selected Pro decision provider', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
								<li>
									<?php esc_html_e( 'Custom excluded keywords', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Exclude site-specific noise terms from search data, search terms, and term extraction from conversation history', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
							</ul>
						</li>

						<li>
							<h4><?php esc_html_e( 'Data', 'fe-search-ai' ); ?></h4>
							<ul>
								<li><?php esc_html_e( 'Include custom fields in search data', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Add selected post meta values to content snippets for each post type', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
							</ul>
						</li>

						<li>
							<h4><?php esc_html_e( 'Prompts', 'fe-search-ai' ); ?></h4>
							<ul>
								<li><?php esc_html_e( 'Override system prompts per chat provider', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Use different instructions for OpenAI, Anthropic, Google, and custom OpenAI-compatible chat providers', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
							</ul>
						</li>

						<li>
							<h4><?php esc_html_e( 'Display', 'fe-search-ai' ); ?></h4>
							<ul>
								<li><?php esc_html_e( 'Configure a dedicated fullscreen chat page', 'fe-search-ai' ); ?></li>
							</ul>
						</li>

						<li>
							<h4><?php esc_html_e( 'Privacy', 'fe-search-ai' ); ?></h4>
							<ul>
								<li>
									<?php esc_html_e( 'Versioned visitor consent', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Require consent to the Terms of Service and Privacy Policy, offer optional analytics opt-in, and support withdrawal and re-consent', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
								<li>
									<?php esc_html_e( 'Conversation data controls', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Use text-free diagnostic summaries or consent-based masked analytics with configurable retention and deletion controls', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
							</ul>
						</li>

						<li>
							<h4><?php esc_html_e( 'Security', 'fe-search-ai' ); ?></h4>
							<ul>
								<li>
									<?php esc_html_e( 'Custom forbidden words', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Mask configured terms in user input, AI output, and logs; the list is encrypted at rest', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
								<li>
									<?php esc_html_e( 'Configurable API rate limits', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Adjust per-IP hourly and site-wide daily limits, the notification threshold, and the notification email address', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
							</ul>
						</li>

						<li>
							<h4><?php esc_html_e( 'Advanced settings', 'fe-search-ai' ); ?></h4>
							<ul>
								<li>
									<?php esc_html_e( 'MCP server integration', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Expose the site_search tool to AI agents through Streamable HTTP with Bearer token authentication', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
								<li>
									<?php esc_html_e( 'External API access', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Generate and revoke API tokens, store only their hashes, and use the /query endpoint from headless CMSs or external applications', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
								<li>
									<?php esc_html_e( 'Logs and feedback analysis', 'fe-search-ai' ); ?>
									<ul>
										<li><?php esc_html_e( 'Search, filter, and export system and conversation logs as CSV, including good/bad feedback ratings when conversation logging is enabled', 'fe-search-ai' ); ?></li>
									</ul>
								</li>
							</ul>
						</li>
					</ul>
					<?php
					$current_locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
					$is_japanese    = is_string( $current_locale ) && 0 === strpos( strtolower( $current_locale ), 'ja' );
					$pro_url        = $is_japanese
						? 'https://www.firstelement.co.jp/products/fe-search-ai-plugin/'
						: 'https://www.firstelement.co.jp/en/products/fe-search-ai-plugin/';
					?>
					<a href="<?php echo esc_url( $pro_url ); ?>" target="_blank" class="button button-primary button-hero">
						<?php esc_html_e( 'View FE Search AI Pro Details', 'fe-search-ai' ); ?>
					</a>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Register license settings.
	 */
	public function register_settings() {
		$settings_group = 'fe-search-ai-settings-group';

		add_settings_section(
			'fe_search_ai_license_section',
			__( 'License Activation', 'fe-search-ai' ),
			null,
			'fe-search-ai'
		);

		add_settings_field(
			'fe_search_ai_license_key',
			__( 'Pro License Key', 'fe-search-ai' ),
			[ $this, 'field_html' ],
			'fe-search-ai',
			'fe_search_ai_license_section'
		);
	}

	/**
	 * Renders the HTML for the license key input field and action buttons.
	 *
	 * @since 0.9.0
	 */
	public function field_html() {
		$license_data = get_option( 'fe_search_ai_license', [] );
		$paid_entry   = \FESearchAI\Core\FE_Search_AI_License::get_paid_product_entry();

		// Get and decrypt the Pro license key.
		$license_key = '';
		if ( ! empty( $paid_entry['key'] ) ) {
			$license_key = \FESearchAI\Core\FE_Search_AI_Encryption_Helper::decrypt( $paid_entry['key'] );
		}

		$license_status = \FESearchAI\Core\FE_Search_AI_License::is_pro_active() ? 'active' : 'inactive';
		?>
		<input
			type="password"
			autocomplete="off"
			id="fe_search_ai_license_key_input"
			name="fe_search_ai_license_key_input"
			value="<?php echo esc_attr( $license_key ); ?>"
			class="regular-text"
			style="max-width: 300px;"
		>
		<button
			type="button"
			id="fe_search_ai_license_toggle_visibility"
			class="button button-secondary"
			style="margin-left: 8px;"
		>
			<?php esc_html_e( 'Show', 'fe-search-ai' ); ?>
		</button>

		<?php if ( 'active' === $license_status ) : ?>

			<button type="button" id="fe_search_ai_license_deactivate" class="button button-secondary"><?php esc_html_e( 'Deactivate', 'fe-search-ai' ); ?></button>
			<p class="description" style="color: green; font-weight: bold;">
				<?php esc_html_e( 'The license is valid.', 'fe-search-ai' ); ?>
			</p>
			<?php
				$pro_data = $paid_entry['data'] ?? [];

				$expires_at          = $pro_data['expiresAt'] ?? '';
				$times_activated     = $pro_data['timesActivated'] ?? null;
				$has_activation_max  = array_key_exists( 'timesActivatedMax', $pro_data );
				$times_activated_max = $has_activation_max ? $pro_data['timesActivatedMax'] : null;
				$remaining_days      = '';
				$is_non_production   = ! empty( $pro_data['non_production'] );

			if ( ! empty( $expires_at ) ) {
				try {
					$expires_ts     = strtotime( $expires_at );
					$today_midnight = strtotime( 'today midnight' );
					if ( $expires_ts ) {
						$diff_days      = (int) floor( ( $expires_ts - $today_midnight ) / DAY_IN_SECONDS );
						$remaining_days = $diff_days;
					}
				} catch ( \Throwable $e ) {
					$remaining_days = '';
				}
			}

				$expires_text = '';
			if ( ! empty( $expires_at ) ) {
				// Format as Y-m-d for display.
				$expires_text = sprintf(
					/* translators: 1: expiration date, 2: remaining days */
					__( 'License expiration date: %1$s (remaining %2$s days)', 'fe-search-ai' ),
					esc_html( date_i18n( 'Y-m-d', strtotime( $expires_at ) ) ),
					'' !== $remaining_days ? esc_html( (string) $remaining_days ) : '600'
				);
			}

			if ( $has_activation_max ) {
				$max_text = is_null( $times_activated_max ) ? __( 'Unlimited', 'fe-search-ai' ) : (string) (int) $times_activated_max;
			} else {
				$max_text = __( 'Unknown', 'fe-search-ai' );
			}
			?>
			<?php if ( ! empty( $expires_text ) ) : ?>
				<p class="description">
					<?php echo esc_html( $expires_text ); ?>
				</p>
			<?php endif; ?>
			<p class="description">
				<?php
				printf(
					/* translators: 1: times activated, 2: max activations */
					esc_html__( 'Activation count: %1$s / %2$s', 'fe-search-ai' ),
					esc_html( (string) ( $times_activated ?? 0 ) ),
					esc_html( $max_text )
				);
				?>
			</p>
			<?php if ( $is_non_production ) : ?>
				<p class="description" style="color: green; font-weight: bold;">
					<?php esc_html_e( 'This site is detected as a non-production environment and does not count toward your activation limit.', 'fe-search-ai' ); ?>
				</p>
			<?php endif; ?>

		<?php else : ?>

			<button type="button" id="fe_search_ai_license_activate" class="button button-primary"><?php esc_html_e( 'Activate', 'fe-search-ai' ); ?></button>
			<p class="description">
				<?php esc_html_e( 'Enter the license key you received at the time of purchase and press the "Activate" button.', 'fe-search-ai' ); ?>
			</p>

			<?php
			$error = get_transient( 'fe_search_ai_license_error' );
			if ( $error ) :
				?>
				<p style="color: red;"><?php echo esc_html( $error ); ?></p>
				<?php
				delete_transient( 'fe_search_ai_license_error' );
			endif;
			?>

		<?php endif; ?>

		<span class="spinner" style="float: none; vertical-align: middle;"></span>
		<?php
	}
}
