<?php
/**
 * Registers all plugin assets (CSS and JavaScript).
 *
 * This file defines the fe_search_ai_Assets class, which is responsible for
 * enqueuing all styles and scripts for both the public-facing chat UI
 * and the admin settings pages.
 *
 * @package    fe-search-ai
 * @subpackage Core
 * @since 0.9.0
 * @author     FirstElement K.K. <info@firstelement.co.jp>
 * @license    GPL-2.0-or-later
 */

namespace FESearchAI\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The assets handler class.
 *
 * This class is responsible for registering and enqueueing all the
 * assets, styles, and scripts that the plugin uses.
 *
 * @since 0.9.0
 * @package    fe-search-ai
 * @subpackage Core
 * @author     FirstElement K.K. <info@firstelement.co.jp>
 * @license    GPL-2.0-or-later
 */
class FE_Search_AI_Assets {

	/**
	 * Plugin options.
	 *
	 * @var array
	 */
	private $options = [];

	/**
	 * Constructor.
	 *
	 * Initializes the assets class and hooks into WordPress.
	 */
	public function __construct() {
		$this->options = get_option( 'fe_search_ai_settings', [] );

		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
	}

	/**
	 * Load scripts and styles for the front end.
	 */
	public function enqueue_assets() {
		$is_license_active = FE_Search_AI_License::is_pro_active();

		// Pro settings (used for rate limiting and privacy configuration).
		$pro_options = [];
		if ( $is_license_active && class_exists( '\\FESearchAI\\Pro\\Admin\\FE_Search_AI_Pro_Settings' ) ) {
			$pro_options = get_option( 'fe_search_ai_pro_settings', [] );
		}

		// UI settings values
		$ui_options                  = $this->options['display']['ui'] ?? [];
		$enable_css                  = $ui_options['enable_css'] ?? true;
		$enable_js                   = $ui_options['enable_js'] ?? true;
		$animation_speed             = $ui_options['animation_speed'] ?? 3;
		$send_mode                   = $ui_options['send_mode'] ?? 'enter';
		$key_color                   = $ui_options['key_color'] ?? '#cee8ff';
		$background_color            = $ui_options['background_color'] ?? '#FFFFFF';
		$text_color                  = $ui_options['text_color'] ?? '#333333';
		$use_gradient                = isset( $ui_options['use_gradient'] ) ? (bool) $ui_options['use_gradient'] : false;
		$bubble_gradient             = isset( $ui_options['bubble_gradient'] ) ? (bool) $ui_options['bubble_gradient'] : true;
		$bubble_animation            = isset( $ui_options['bubble_animation'] ) ? (bool) $ui_options['bubble_animation'] : true;
		$bubble_grad_start           = $ui_options['bubble_gradient_start'] ?? '#00AFFE';
		$bubble_grad_end             = $ui_options['bubble_gradient_end'] ?? '#973CFF';
		$bubble_grad_angle           = isset( $ui_options['bubble_gradient_angle'] ) ? (int) $ui_options['bubble_gradient_angle'] : 135;
		$bubble_grad_start_sanitized = sanitize_hex_color( $bubble_grad_start );
		$bubble_grad_start           = ! empty( $bubble_grad_start_sanitized ) ? $bubble_grad_start_sanitized : '#00AFFE';
		$bubble_grad_end_sanitized   = sanitize_hex_color( $bubble_grad_end );
		$bubble_grad_end             = ! empty( $bubble_grad_end_sanitized ) ? $bubble_grad_end_sanitized : '#973CFF';
		$bubble_grad_angle           = min( 360, max( 0, $bubble_grad_angle ) );
		$key_color_sanitized         = sanitize_hex_color( $key_color );
		$key_color                   = ! empty( $key_color_sanitized ) ? $key_color_sanitized : '#0073aa';
		$background_color_sanitized  = sanitize_hex_color( $background_color );
		$background_color            = ! empty( $background_color_sanitized ) ? $background_color_sanitized : '#FFFFFF';
		$text_color_sanitized        = sanitize_hex_color( $text_color );
		$text_color                  = ! empty( $text_color_sanitized ) ? $text_color_sanitized : '#333333';
		$colors                      = $this->compute_chat_colors( $key_color, $background_color, $text_color, $use_gradient );
		$border_color                = $colors['border'];
		$input_bg_hex                = $colors['input_bg'];
		$user_bubble_hex             = $colors['user_bubble'];
		$bg_top_hex                  = $colors['bg_top'];
		$bg_bottom_hex               = $colors['bg_bottom'];
		$accent_top_hex              = $colors['accent_top'];
		$accent_bottom_hex           = $colors['accent_bottom'];
		$bubble_styles               = $this->compute_bubble_accent_styles(
			$key_color,
			$bubble_gradient,
			$bubble_grad_start,
			$bubble_grad_end,
			$bubble_grad_angle,
			$bubble_animation
		);

		$privacy_config = FE_Search_AI_Privacy::get_frontend_config( $this->options, is_array( $pro_options ) ? $pro_options : [] );

		// Rate limit settings values (base defaults).
		$ip_limit_count     = 50;  // Default: 50 requests per IP address per hour.
		$global_limit_count = 1000; // Default: 1000 requests globally per hour.
		$notify_threshold   = 80;   // Default: notify when 80% of the limit is reached.

		if ( ! empty( $pro_options ) ) {
			$rate_limit_options = $pro_options['security']['rate_limit'] ?? [];
			$ip_limit_count     = $rate_limit_options['ip_limit_count'] ?? $ip_limit_count;
			$global_limit_count = $rate_limit_options['global_limit_count'] ?? $global_limit_count;
			$notify_threshold   = $rate_limit_options['notify_threshold'] ?? $notify_threshold;
		}

		$default_limits = [
			'ip_limit_count'     => (int) $ip_limit_count,
			'global_limit_count' => (int) $global_limit_count,
			'notify_threshold'   => (int) $notify_threshold,
			'notify_email'       => get_option( 'admin_email' ),
		];

		/**
		 * Filter the final rate limit configuration.
		 *
		 * Allows external code (themes/plugins) to adjust the rate limit settings
		 * using $default_limits as the base configuration.
		 */
		// Hook name is properly prefixed with fe_search_ai_.
		$rate_limit_config = apply_filters( 'fe_search_ai_rate_limit_settings', $default_limits );

		// Ensure any missing keys are filled with defaults to avoid notices/warnings.
		$rate_limit_config  = wp_parse_args( $rate_limit_config, $default_limits );
		$ip_limit_count     = (int) $rate_limit_config['ip_limit_count'];
		$global_limit_count = (int) $rate_limit_config['global_limit_count'];
		$notify_threshold   = (int) $rate_limit_config['notify_threshold'];

		// Enqueue frontend styles and scripts for the chat UI.
		$use_unminified = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG && ! defined( 'FE_SEARCH_AI_FORCE_MINIFY' );
		$frontend_css   = $use_unminified ? 'assets/css/frontend-styles.css' : 'assets/css/frontend-styles.min.css';
		$frontend_js    = $use_unminified ? 'assets/js/frontend-scripts.js' : 'assets/js/frontend-scripts.min.js';

		if ( $enable_css ) {
			wp_enqueue_style(
				'fe-search-ai-frontend-styles',
				plugin_dir_url( FE_SEARCH_AI_PLUGIN_FILE ) . $frontend_css,
				[],
				FE_SEARCH_AI_VERSION
			);

			$color_css = sprintf(
				':root{' .
				'--feais-accent:%1$s;' .
				'--feais-bg:%2$s;' .
				'--feais-text:%3$s;' .
				'--feais-border:%4$s;' .
				'--feais-bg-top:%5$s;' .
				'--feais-bg-bottom:%6$s;' .
				'--feais-accent-top:%7$s;' .
				'--feais-accent-bottom:%8$s;' .
				'--feais-input-bg:%9$s;' .
				'--feais-user-bubble-bg:%10$s;' .
				'--feais-accent-bg:%11$s;' .
				'--feais-accent-bg-size:%12$s;' .
				'--feais-bubble-animation:%13$s;' .
				'--feais-button-animation:%14$s;' .
				'--feais-on-accent:%15$s;' .
				'--fe-search-ai-key-color:var(--feais-accent);' .
				'}',
				$key_color,
				$background_color,
				$text_color,
				$border_color,
				$bg_top_hex,
				$bg_bottom_hex,
				$accent_top_hex,
				$accent_bottom_hex,
				$input_bg_hex,
				$user_bubble_hex,
				$bubble_styles['accent_bg'],
				$bubble_styles['accent_bg_size'],
				$bubble_styles['bubble_animation'],
				$bubble_styles['button_animation'],
				$bubble_styles['on_accent']
			);

			/**
			 * Filters the inline CSS that defines the core chat color variables.
			 *
			 * This allows advanced customization of the base CSS variables used by
			 * the frontend chat UI (e.g. for light/dark theme switching).
			 *
			 * @since 0.9.0
			 *
			 * @param string $color_css The generated inline CSS string.
			 * @param array  $colors    Array of normalized hex colors and derived
			 *                          accent style values.
			 */
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			// Hook name is properly prefixed with fe_search_ai_.
			$color_css = apply_filters(
				'fe_search_ai_frontend_color_css',
				$color_css,
				[
					'accent'         => $key_color,
					'background'     => $background_color,
					'text'           => $text_color,
					'border'         => $border_color,
					'bg_top'         => $bg_top_hex,
					'bg_bottom'      => $bg_bottom_hex,
					'accent_top'     => $accent_top_hex,
					'accent_bottom'  => $accent_bottom_hex,
					'input_bg'       => $input_bg_hex,
					'user_bubble_bg' => $user_bubble_hex,
					'accent_bg'      => $bubble_styles['accent_bg'],
					'on_accent'      => $bubble_styles['on_accent'],
				]
			);

			if ( ! empty( $color_css ) ) {
				wp_add_inline_style( 'fe-search-ai-frontend-styles', $color_css );
			}
		}

		// If default plugin JavaScript is disabled, do not enqueue any frontend script.
		if ( ! $enable_js ) {
			return;
		}

		wp_enqueue_script(
			'fe-search-ai-marked',
			plugin_dir_url( FE_SEARCH_AI_PLUGIN_FILE ) . 'assets/vendor/marked.min.js',
			[],
			FE_SEARCH_AI_VERSION,
			true
		);

		wp_enqueue_script(
			'fe-search-ai-dompurify',
			plugin_dir_url( FE_SEARCH_AI_PLUGIN_FILE ) . 'assets/vendor/dompurify.min.js',
			[],
			'3.4.13',
			true
		);

		wp_enqueue_script(
			'fe-search-ai-frontend-scripts',
			plugin_dir_url( FE_SEARCH_AI_PLUGIN_FILE ) . $frontend_js,
			[ 'wp-i18n', 'fe-search-ai-marked', 'fe-search-ai-dompurify' ],
			FE_SEARCH_AI_VERSION,
			true
		);

		wp_add_inline_script(
			'fe-search-ai-frontend-scripts',
			"document.addEventListener('DOMContentLoaded', function () { var container = document.getElementById('fe_search_ai_chat_container'); if (typeof initFEAIChat === 'function' && container && !container.dataset.initialized) { initFEAIChat(); } });",
			'after'
		);

		wp_set_script_translations(
			'fe-search-ai-frontend-scripts',
			'fe-search-ai',
			plugin_dir_path( FE_SEARCH_AI_PLUGIN_FILE ) . 'languages'
		);

		// Pass data to JavaScript.
		// Hook name is properly prefixed with fe_search_ai_.
		$rate_limit_message = apply_filters(
			'fe_search_ai_rate_limit_message',
			__( '(You have reached the request limit. Please wait a while before trying again.)', 'fe-search-ai' )
		);

		// Expose configuration and runtime data to the frontend chat script.
		wp_localize_script(
			'fe-search-ai-frontend-scripts',
			'fe_search_ai_ajax_obj',
			[
				'ajax_url'                 => admin_url( 'admin-ajax.php' ),
				'rest_url'                 => rest_url( 'fe-search-ai/v1/stream' ),
				'rest_lang'                => FE_Search_AI_Multilingual::get_current_language_slug(),
				'rest_nonce'               => wp_create_nonce( 'wp_rest' ),
				'nonce'                    => wp_create_nonce( 'fe_search_ai_ajax_nonce' ),
				'animation_speed'          => (int) $animation_speed,
				'is_pro_active'            => class_exists( '\\FESearchAI\\Pro\\Admin\\FE_Search_AI_Pro_Settings' ),
				'is_license_active'        => $is_license_active,
				'ip_limit_count'           => (int) $ip_limit_count,
				'send_mode'                => $send_mode,
				'privacy'                  => $privacy_config,
				'rate_limit_message'       => $rate_limit_message,
				'analytics_status_message' => __( 'Conversation content from this browser is currently being recorded for conversation analytics (personal information is masked).', 'fe-search-ai' ),
			]
		);

		$this->enqueue_search_mode_assets();
	}

	/**
	 * Loads the AI search mode script when the feature is enabled.
	 *
	 * The script enhances standard WordPress search forms with an AI mode
	 * toggle and renders hybrid search results plus the streamed answer
	 * without a page reload.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	private function enqueue_search_mode_assets() {
		$search_form_options = $this->options['display']['search_form'] ?? [];
		if ( ! is_array( $search_form_options ) || empty( $search_form_options['enable'] ) ) {
			return;
		}

		$use_unminified = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG && ! defined( 'FE_SEARCH_AI_FORCE_MINIFY' );
		$search_js      = $use_unminified ? 'assets/js/frontend-search.js' : 'assets/js/frontend-search.min.js';

		wp_enqueue_script(
			'fe-search-ai-frontend-search',
			plugin_dir_url( FE_SEARCH_AI_PLUGIN_FILE ) . $search_js,
			[ 'wp-i18n', 'fe-search-ai-marked', 'fe-search-ai-dompurify' ],
			FE_SEARCH_AI_VERSION,
			true
		);

		wp_localize_script(
			'fe-search-ai-frontend-search',
			'fe_search_ai_search_obj',
			[
				'rest_url'    => rest_url( 'fe-search-ai/v1/stream' ),
				'rest_lang'   => FE_Search_AI_Multilingual::get_current_language_slug(),
				'rest_nonce'  => wp_create_nonce( 'wp_rest' ),
				'auto_detect' => ! empty( $search_form_options['inject_standard'] ),
				'default_on'  => ! empty( $search_form_options['default_on'] ),
				'labels'      => [
					'ai_mode'      => __( 'AI Mode', 'fe-search-ai' ),
					'searching'    => __( 'Searching…', 'fe-search-ai' ),
					'answer'       => __( 'AI Answer', 'fe-search-ai' ),
					'generating'   => __( 'Generating answer…', 'fe-search-ai' ),
					'no_results'   => __( 'No results found.', 'fe-search-ai' ),
					'error'        => __( 'An error occurred. Please try again later.', 'fe-search-ai' ),
					'result_label' => __( 'Search Results', 'fe-search-ai' ),
				],
			]
		);
	}

	/**
	 * Computes all derived chat UI colors (CSS variables) from the base colors.
	 *
	 * This method encapsulates the color math used to generate the gradient
	 * endpoints, input background, user bubble background, and border color.
	 *
	 * @param string $key_color        Sanitized HEX key color.
	 * @param string $background_color Sanitized HEX background color.
	 * @param string $text_color       Sanitized HEX text color.
	 * @param bool   $use_gradient     Whether gradients are enabled.
	 * @return array{
	 *     border: string,
	 *     input_bg: string,
	 *     user_bubble: string,
	 *     bg_top: string,
	 *     bg_bottom: string,
	 *     accent_top: string,
	 *     accent_bottom: string
	 * }
	 */
	private function compute_chat_colors( string $key_color, string $background_color, string $text_color, bool $use_gradient ): array {
		$border_color = $this->generate_border_color_from_background( $background_color );

		// Convert HEX colors to RGB arrays so we can perform numeric adjustments
		// (lighten/darken, mix accent color, and build gradient endpoints).
		$bg_rgb     = $this->hex_to_rgb( $background_color );
		$accent_rgb = $this->hex_to_rgb( $key_color );
		if ( ! $bg_rgb ) {
			$bg_rgb = [ 240, 240, 240 ];
		}
		if ( ! $accent_rgb ) {
			$accent_rgb = [ 0, 115, 170 ];
		}
		list( $bg_r, $bg_g, $bg_b )             = $bg_rgb;
		list( $accent_r, $accent_g, $accent_b ) = $accent_rgb;

		// Calculate the input field background color by shifting the background
		// lightness away from the mid-point: lighter on dark backgrounds and
		// darker on light backgrounds. This keeps the input distinguishable
		// from the chat window for any user-specified background color.
		$input_bg_lightness_shift                     = 0.1;
		list( $input_bg_h, $input_bg_s, $input_bg_l ) = $this->rgb_to_hsl( $bg_r, $bg_g, $bg_b );
		$input_bg_l                                   = ( $input_bg_l > 0.5 )
			? max( 0.0, $input_bg_l - $input_bg_lightness_shift )
			: min( 1.0, $input_bg_l + $input_bg_lightness_shift );
		list( $input_bg_r, $input_bg_g, $input_bg_b ) = $this->hsl_to_rgb( $input_bg_h, $input_bg_s, $input_bg_l );
		$input_bg_hex_sanitized                       = sanitize_hex_color( sprintf( '#%02x%02x%02x', $input_bg_r, $input_bg_g, $input_bg_b ) );
		$input_bg_hex                                 = ! empty( $input_bg_hex_sanitized ) ? $input_bg_hex_sanitized : $background_color;

		// The user chat bubble shares the input field background color.
		$user_bubble_hex = $input_bg_hex;

		$bg_factor_light     = 0.1;
		$bg_factor_dark      = 0.05;
		$accent_factor_light = 0.05;
		$accent_factor_dark  = 0.05;

		$bg_top_r = (int) round( $bg_r * ( 1 - $bg_factor_dark ) );
		$bg_top_g = (int) round( $bg_g * ( 1 - $bg_factor_dark ) );
		$bg_top_b = (int) round( $bg_b * ( 1 - $bg_factor_dark ) );

		// Calculate the bright side of the background color by slightly rotating the hue of the original background color and mixing in 15% white.
		list( $h, $s, $l )       = $this->rgb_to_hsl( $bg_r, $bg_g, $bg_b );
		$h                       = fmod( ( $h + 3.0 ), 360.0 );
		list( $h_r, $h_g, $h_b ) = $this->hsl_to_rgb( $h, $s, $l );
		$bg_bot_r                = (int) round( $h_r + ( 255 - $h_r ) * $bg_factor_light );
		$bg_bot_g                = (int) round( $h_g + ( 255 - $h_g ) * $bg_factor_light );
		$bg_bot_b                = (int) round( $h_b + ( 255 - $h_b ) * $bg_factor_light );

		// Dark side of the accent (bottom-left): slightly rotate the accent hue and darken it.
		list( $ah, $as, $al )          = $this->rgb_to_hsl( $accent_r, $accent_g, $accent_b );
		$ah                            = fmod( ( $ah + 3.0 ), 360.0 );
		list( $a_h_r, $a_h_g, $a_h_b ) = $this->hsl_to_rgb( $ah, $as, $al );
		$accent_top_r                  = (int) round( $a_h_r * ( 1 - $accent_factor_dark ) );
		$accent_top_g                  = (int) round( $a_h_g * ( 1 - $accent_factor_dark ) );
		$accent_top_b                  = (int) round( $a_h_b * ( 1 - $accent_factor_dark ) );

		// Bright side of the accent (top-right): slightly mix white into the original accent color to brighten it.
		$accent_bot_r = (int) round( $accent_r + ( 255 - $accent_r ) * $accent_factor_light );
		$accent_bot_g = (int) round( $accent_g + ( 255 - $accent_g ) * $accent_factor_light );
		$accent_bot_b = (int) round( $accent_b + ( 255 - $accent_b ) * $accent_factor_light );

		$bg_top_hex_sanitized        = sanitize_hex_color( sprintf( '#%02x%02x%02x', $bg_top_r, $bg_top_g, $bg_top_b ) );
		$bg_top_hex                  = ! empty( $bg_top_hex_sanitized ) ? $bg_top_hex_sanitized : $background_color;
		$bg_bottom_hex_sanitized     = sanitize_hex_color( sprintf( '#%02x%02x%02x', $bg_bot_r, $bg_bot_g, $bg_bot_b ) );
		$bg_bottom_hex               = ! empty( $bg_bottom_hex_sanitized ) ? $bg_bottom_hex_sanitized : $background_color;
		$accent_top_hex_sanitized    = sanitize_hex_color( sprintf( '#%02x%02x%02x', $accent_top_r, $accent_top_g, $accent_top_b ) );
		$accent_top_hex              = ! empty( $accent_top_hex_sanitized ) ? $accent_top_hex_sanitized : $key_color;
		$accent_bottom_hex_sanitized = sanitize_hex_color( sprintf( '#%02x%02x%02x', $accent_bot_r, $accent_bot_g, $accent_bot_b ) );
		$accent_bottom_hex           = ! empty( $accent_bottom_hex_sanitized ) ? $accent_bottom_hex_sanitized : $key_color;

		if ( ! $use_gradient ) {
			$bg_top_hex        = $background_color;
			$bg_bottom_hex     = $background_color;
			$accent_top_hex    = $key_color;
			$accent_bottom_hex = $key_color;
		}

		return [
			'border'        => $border_color,
			'input_bg'      => $input_bg_hex,
			'user_bubble'   => $user_bubble_hex,
			'bg_top'        => $bg_top_hex,
			'bg_bottom'     => $bg_bottom_hex,
			'accent_top'    => $accent_top_hex,
			'accent_bottom' => $accent_bottom_hex,
		];
	}

	/**
	 * Computes the CSS values used to paint the accent surfaces (floating
	 * chat bubble and send button).
	 *
	 * Returns either a solid color or a linear-gradient value for the
	 * background, plus the matching background size, animation shorthand, and
	 * a readable foreground color for text/icons rendered on the accent.
	 *
	 * @param string $key_color  Sanitized HEX key color.
	 * @param bool   $gradient   Whether to render the accent as a gradient.
	 * @param string $grad_start Sanitized HEX gradient start color.
	 * @param string $grad_end   Sanitized HEX gradient end color.
	 * @param int    $angle      Gradient angle in degrees (0-360).
	 * @param bool   $animation  Whether the accent should animate.
	 * @return array{
	 *     accent_bg: string,
	 *     accent_bg_size: string,
	 *     bubble_animation: string,
	 *     button_animation: string,
	 *     on_accent: string
	 * }
	 */
	private function compute_bubble_accent_styles( string $key_color, bool $gradient, string $grad_start, string $grad_end, int $angle, bool $animation ): array {
		$bg_size = '100% 100%';

		if ( $gradient ) {
			if ( $animation ) {
				// Loop the gradient back to the start color so the background
				// position animation sweeps smoothly.
				$accent_bg = sprintf( 'linear-gradient(%1$ddeg, %2$s 0%%, %3$s 50%%, %2$s 100%%)', $angle, $grad_start, $grad_end );
				$bg_size   = '400% 400%';
			} else {
				$accent_bg = sprintf( 'linear-gradient(%1$ddeg, %2$s, %3$s)', $angle, $grad_start, $grad_end );
			}
			$lum_base = ( $this->color_luminance( $grad_start ) + $this->color_luminance( $grad_end ) ) / 2;
		} else {
			$accent_bg = $key_color;
			$lum_base  = $this->color_luminance( $key_color );
		}

		// Pick a readable foreground color for text/icons drawn on the accent.
		$on_accent = ( $lum_base < 0.55 ) ? '#ffffff' : '#1a1a1a';

		$bubble_animation_value = 'none';
		$button_animation_value = 'none';
		if ( $animation ) {
			$bubble_animation_value = 'shimmer 6s ease-in-out infinite alternate, pulse 4s ease-in-out infinite, opacity 3s linear infinite alternate';
			$button_animation_value = 'shimmer 6s ease-in-out infinite alternate';
		}

		return [
			'accent_bg'        => $accent_bg,
			'accent_bg_size'   => $bg_size,
			'bubble_animation' => $bubble_animation_value,
			'button_animation' => $button_animation_value,
			'on_accent'        => $on_accent,
		];
	}

	/**
	 * Computes the simple weighted luminance (0-1) of a HEX color.
	 *
	 * @param string $hex Sanitized HEX color (#rrggbb).
	 * @return float Luminance between 0.0 and 1.0 (0.5 for invalid colors).
	 */
	private function color_luminance( string $hex ): float {
		$rgb = $this->hex_to_rgb( $hex );
		if ( ! $rgb ) {
			return 0.5;
		}

		return ( 0.2126 * $rgb[0] + 0.7152 * $rgb[1] + 0.0722 * $rgb[2] ) / 255;
	}

	/**
	 * Automatically generates a border color from the background color.
	 * Returns a slightly lighter color for dark backgrounds and a slightly darker
	 * color for light backgrounds.
	 *
	 * @param string $background_hex Sanitized HEX color (#rrggbb).
	 * @return string HEX color (#rrggbb).
	 */
	private function generate_border_color_from_background( $background_hex ) {
		$rgb = $this->hex_to_rgb( $background_hex );
		if ( ! $rgb ) {
			return '#cccccc';
		}

		list( $r, $g, $b ) = $rgb;
		$r_n               = $r / 255;
		$g_n               = $g / 255;
		$b_n               = $b / 255;

		$luminance = 0.2126 * $r_n + 0.7152 * $g_n + 0.0722 * $b_n;
		$factor    = 0.2;

		if ( $luminance < 0.5 ) {
			$r_mix = (int) round( $r + ( 255 - $r ) * $factor );
			$g_mix = (int) round( $g + ( 255 - $g ) * $factor );
			$b_mix = (int) round( $b + ( 255 - $b ) * $factor );
		} else {
			$r_mix = (int) round( $r * ( 1 - $factor ) );
			$g_mix = (int) round( $g * ( 1 - $factor ) );
			$b_mix = (int) round( $b * ( 1 - $factor ) );
		}

		$hex = sprintf( '#%02x%02x%02x', $r_mix, $g_mix, $b_mix );
		$hex = sanitize_hex_color( $hex );
		if ( ! $hex ) {
			$hex = '#cccccc';
		}

		return $hex;
	}

	/**
	 * Converts a HEX color (#rgb / #rrggbb) to an RGB array [r, g, b].
	 * Returns null for invalid values.
	 *
	 * @param string $hex HEX color.
	 * @return array<int,int>|null
	 */
	private function hex_to_rgb( $hex ) {
		$hex = trim( (string) $hex );
		if ( 0 === strpos( $hex, '#' ) ) {
			$hex = substr( $hex, 1 );
		}

		if ( 3 === strlen( $hex ) ) {
			$r = hexdec( str_repeat( $hex[0], 2 ) );
			$g = hexdec( str_repeat( $hex[1], 2 ) );
			$b = hexdec( str_repeat( $hex[2], 2 ) );
		} elseif ( 6 === strlen( $hex ) ) {
			$r = hexdec( substr( $hex, 0, 2 ) );
			$g = hexdec( substr( $hex, 2, 2 ) );
			$b = hexdec( substr( $hex, 4, 2 ) );
		} else {
			return null;
		}

		return [ $r, $g, $b ];
	}

	/**
	 * Converts RGB (0-255) to HSL (H:0-360, S:0-1, L:0-1).
	 *
	 * @param int $r Red.
	 * @param int $g Green.
	 * @param int $b Blue.
	 * @return array{0:float,1:float,2:float} [H, S, L]
	 */
	private function rgb_to_hsl( $r, $g, $b ) {
		$r_n = $r / 255;
		$g_n = $g / 255;
		$b_n = $b / 255;

		$max = max( $r_n, $g_n, $b_n );
		$min = min( $r_n, $g_n, $b_n );
		$h   = 0.0;
		$l   = ( $max + $min ) / 2;

		if ( $max === $min ) {
			$s = 0.0;
		} else {
			$delta = $max - $min;
			$s     = ( $l > 0.5 ) ? ( $delta / ( 2 - $max - $min ) ) : ( $delta / ( $max + $min ) );

			if ( $max === $r_n ) {
				$h = ( ( $g_n - $b_n ) / $delta ) + ( $g_n < $b_n ? 6 : 0 );
			} elseif ( $max === $g_n ) {
				$h = ( ( $b_n - $r_n ) / $delta ) + 2;
			} else {
				$h = ( ( $r_n - $g_n ) / $delta ) + 4;
			}
			$h *= 60;
		}

		return [ $h, $s, $l ];
	}

	/**
	 * Converts HSL (H:0-360, S:0-1, L:0-1) to RGB (0-255).
	 *
	 * @param float $h Hue.
	 * @param float $s Saturation.
	 * @param float $l Lightness.
	 * @return array{0:int,1:int,2:int} [R, G, B]
	 */
	private function hsl_to_rgb( $h, $s, $l ) {
		$h = fmod( (float) $h, 360.0 );
		if ( $h < 0 ) {
			$h += 360.0;
		}
		$h /= 360.0;

		if ( 0.0 === $s ) {
			$value = (int) round( $l * 255 );
			$r     = $value;
			$g     = $value;
			$b     = $value;
			return [ $r, $g, $b ];
		}

		$q = ( $l < 0.5 ) ? ( $l * ( 1 + $s ) ) : ( $l + $s - $l * $s );
		$p = 2 * $l - $q;

		$h_k = [ $h + 1 / 3, $h, $h - 1 / 3 ];
		$rgb = [];
		foreach ( $h_k as $hk ) {
			if ( $hk < 0 ) {
				++$hk;
			} elseif ( $hk > 1 ) {
				--$hk;
			}

			if ( $hk < 1 / 6 ) {
				$val = $p + ( $q - $p ) * 6 * $hk;
			} elseif ( $hk < 1 / 2 ) {
				$val = $q;
			} elseif ( $hk < 2 / 3 ) {
				$val = $p + ( $q - $p ) * ( 2 / 3 - $hk ) * 6;
			} else {
				$val = $p;
			}
			$rgb[] = (int) round( $val * 255 );
		}

		return [ $rgb[0], $rgb[1], $rgb[2] ];
	}
}
