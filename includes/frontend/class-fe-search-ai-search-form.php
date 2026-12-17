<?php
/**
 * Integrates AI search mode with the WordPress search form.
 *
 * This file defines the FE_Search_AI_Search_Form class, which adds an
 * "AI mode" toggle to standard WordPress search forms and provides a
 * shortcode that outputs a self-contained AI-enabled search form.
 *
 * @package    fe-search-ai
 * @subpackage Frontend
 * @since 1.6.0
 * @author     FirstElement K.K. <info@firstelement.co.jp>
 * @license    GPL-2.0-or-later
 */

namespace FESearchAI\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The AI search form integration handler.
 *
 * When the AI search mode display setting is enabled, this class marks
 * search forms rendered through get_search_form() so the frontend script
 * can enhance them with an AI mode toggle, and registers the
 * [fe-search-ai-search] shortcode for manual placement.
 *
 * @since 1.6.0
 * @package    fe-search-ai
 * @subpackage Frontend
 * @author     FirstElement K.K. <info@firstelement.co.jp>
 * @license    GPL-2.0-or-later
 */
class FE_Search_AI_Search_Form {

	/**
	 * Cached plugin settings.
	 *
	 * @since 1.6.0
	 * @var array
	 */
	private $options = [];

	/**
	 * Constructor: hooks the search form filter and shortcode registration.
	 *
	 * @since 1.6.0
	 */
	public function __construct() {
		$this->options = get_option( 'fe_search_ai_settings', [] );

		add_filter( 'get_search_form', [ $this, 'mark_search_form' ], 20 );
		add_action( 'init', [ $this, 'register_shortcode' ] );
	}

	/**
	 * Whether the AI search mode feature is enabled in the settings.
	 *
	 * @since 1.6.0
	 * @return bool True when enabled.
	 */
	private function is_enabled() {
		return ! empty( $this->options['display']['search_form']['enable'] );
	}

	/**
	 * Marks search forms produced by get_search_form() for AI mode enhancement.
	 *
	 * The frontend script uses the data attribute as the enhancement target
	 * marker. Themes that output their own search form markup without
	 * get_search_form() are covered by the script's input[name="s"] fallback
	 * detection instead.
	 *
	 * @since 1.6.0
	 * @param string $form The search form HTML.
	 * @return string The filtered form HTML.
	 */
	public function mark_search_form( $form ) {
		if ( ! $this->is_enabled() ) {
			return $form;
		}
		if ( empty( $this->options['display']['search_form']['inject_standard'] ) ) {
			return $form;
		}
		if ( false === strpos( (string) $form, '<form' ) || false !== strpos( (string) $form, 'data-fe-search-ai-search' ) ) {
			return $form;
		}

		return preg_replace( '/<form\b/', '<form data-fe-search-ai-search="1"', (string) $form, 1 );
	}

	/**
	 * Registers the [fe-search-ai-search] shortcode.
	 *
	 * The legacy-style [fe_search_ai_search] tag is registered as an alias.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public function register_shortcode() {
		add_shortcode( 'fe-search-ai-search', [ $this, 'render_search_shortcode' ] );
		add_shortcode( 'fe_search_ai_search', [ $this, 'render_search_shortcode' ] );
	}

	/**
	 * Renders a self-contained search form with the AI mode enhancement marker.
	 *
	 * The form falls back to the standard WordPress search (GET request to
	 * the home URL) when JavaScript is unavailable.
	 *
	 * @since 1.6.0
	 * @param array|string $atts Shortcode attributes.
	 * @return string The search form HTML, or an empty string when disabled.
	 */
	public function render_search_shortcode( $atts = [] ) {
		if ( ! $this->is_enabled() ) {
			return '';
		}

		$atts = shortcode_atts(
			[
				'placeholder' => __( 'Search…', 'fe-search-ai' ),
			],
			$atts,
			'fe-search-ai-search'
		);

		ob_start();
		?>
		<form role="search" method="get" class="fe-search-ai-search-form" action="<?php echo esc_url( home_url( '/' ) ); ?>" data-fe-search-ai-search="1">
			<label class="fe-search-ai-search-form-label screen-reader-text" for="fe-search-ai-search-field"><?php esc_html_e( 'Search for:', 'fe-search-ai' ); ?></label>
			<input type="search" id="fe-search-ai-search-field" class="fe-search-ai-search-form-field" placeholder="<?php echo esc_attr( $atts['placeholder'] ); ?>" value="" name="s">
			<button type="submit" class="fe-search-ai-search-form-submit"><?php esc_html_e( 'Search', 'fe-search-ai' ); ?></button>
		</form>
		<?php
		return ob_get_clean();
	}
}
