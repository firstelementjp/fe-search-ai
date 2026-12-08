<?php
/**
 * Plugin Name: FE Search AI
 * Plugin URI:  https://github.com/firstelementjp/fe-search-ai
 * Description: AI-powered search for WordPress.
 * Version:     1.5.0
 * Author:      FirstElement K.K., Daijiro Miyazawa
 * Author URI:  https://www.firstelement.co.jp/
 * License:     GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: fe-search-ai
 * Domain Path: /languages/
 *
 * @package fe-search-ai
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FE_SEARCH_AI_VERSION', '1.5.0' );
define( 'FE_SEARCH_AI_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'FE_SEARCH_AI_PLUGIN_FILE', __FILE__ );
define( 'FE_SEARCH_AI_PRO_URL', 'https://www.firstelement.co.jp/en/products/fe-search-ai-plugin/' );

/**
 *  Custom Autoloader
 */
spl_autoload_register(
	function ( $class_name ) {
		$prefix = 'FESearchAI\\';
		$len    = strlen( $prefix );
		if ( strncmp( $prefix, $class_name, $len ) !== 0 ) {
			return;
		}

		$base_dir       = FE_SEARCH_AI_PLUGIN_DIR . 'includes/';
		$relative_class = substr( $class_name, $len );

		$psr4_file = $base_dir . str_replace( '\\', '/', $relative_class ) . '.php';
		if ( file_exists( $psr4_file ) ) {
			require_once $psr4_file;
			return;
		}

		$parts            = explode( '\\', $relative_class );
		$short_class_name = array_pop( $parts );
		$wp_file_name     = 'class-' . str_replace( '_', '-', strtolower( $short_class_name ) ) . '.php';

		$wp_file_path = $base_dir . strtolower( implode( '/', $parts ) );
		if ( ! empty( $parts ) ) {
			$wp_file_path .= '/';
		}
		$wp_file_path .= $wp_file_name;

		if ( file_exists( $wp_file_path ) ) {
			require_once $wp_file_path;
			return;
		}
	}
);

if ( file_exists( FE_SEARCH_AI_PLUGIN_DIR . 'vendor/autoload.php' ) ) {
	require_once FE_SEARCH_AI_PLUGIN_DIR . 'vendor/autoload.php';
}

register_activation_hook( FE_SEARCH_AI_PLUGIN_FILE, [ 'FESearchAI\Core\FE_Search_AI_Activator', 'activate' ] );
register_deactivation_hook( FE_SEARCH_AI_PLUGIN_FILE, [ 'FESearchAI\Core\FE_Search_AI_Activator', 'deactivate' ] );

add_action(
	'plugins_loaded',
	static function () {
		\FESearchAI\Core\FE_Search_AI_Activator::check_db_version();
		$assets_handler = new FESearchAI\Core\FE_Search_AI_Assets();
		$sync_handler   = new FESearchAI\Ajax\FE_Search_AI_Sync_Handler();

		\FESearchAI\Core\FE_Search_AI_Capabilities::register();
		\FESearchAI\Core\FE_Search_AI_Debug_Mode::register();
		\FESearchAI\Core\FE_Search_AI_Cohere_Reranker::register();
		\FESearchAI\Core\FE_Search_AI_Contextual_Retrieval::register();
		\FESearchAI\Core\FE_Search_AI_Retrieval_Trace_Recorder::register();
		\FESearchAI\Core\FE_Search_AI_Multilingual::register();

		if ( apply_filters( 'fe_search_ai_enable_github_updates', true ) ) {
			$github_update_checker = new FESearchAI\Update\FE_Search_AI_GitHub_Update_Checker();
			$github_update_checker->register_hooks();
		}

		add_filter(
			'fe_search_ai_get_sync_handler_instance',
			function () use ( $sync_handler ) {
				return $sync_handler;
			}
		);

		new FESearchAI\Admin\FE_Search_AI_Admin();
		new FESearchAI\Admin\FE_Search_AI_License_Settings();
		if ( is_admin() ) {
			\FESearchAI\Admin\FE_Search_AI_Privacy_Policy::register();
		}
		new FESearchAI\Frontend\FE_Search_AI_Chat_UI( $assets_handler );
		new FESearchAI\Ajax\FE_Search_AI_Chat_Handler( $sync_handler );

		// To integrate real-time synchronization with batch synchronization
		$GLOBALS['fe_search_ai_sync_hooks'] = new FESearchAI\Core\FE_Search_AI_Sync_Hooks( $sync_handler );
	}
);

add_action(
	'fe_search_ai_daily_log_rotation_event',
	static function () {
		\FESearchAI\Core\FE_Search_AI_Logger::rotate_logs();
		\FESearchAI\Core\FE_Search_AI_Retrieval_Trace_Recorder::rotate();
	}
);

/**
 * Feeds the `advanced.log_retention_days` setting into the system log rotation.
 *
 * Registered at priority 5 so that site code hooked at the default priority 10
 * can still override the configured value.
 *
 * @since 1.2.0
 * @param int $days Default retention period in days.
 * @return int Retention period in days.
 */
add_filter(
	'fe_search_ai_log_retention_days',
	static function ( $days ) {
		$options = get_option( 'fe_search_ai_settings', [] );
		return isset( $options['advanced']['log_retention_days'] ) ? max( 1, (int) $options['advanced']['log_retention_days'] ) : $days;
	},
	5
);

/**
 * Shortens the DNS/connect phase timeout for requests to external AI API hosts.
 *
 * Requests does not expose a connect timeout through wp_remote_post(); it falls back to its
 * 10-second default and then retries on a second transport, which can stall a
 * chat turn for ~15s on DNS or connectivity issues. Failing fast lets the
 * retrieval pipeline fall back to keyword-only results sooner. Custom endpoints
 * (e.g. Qdrant, OpenAI-compatible providers) can be added via the hosts filter.
 *
 * @since 1.4.2
 *
 * @param resource $handle      cURL handle for the request.
 * @param array    $parsed_args HTTP request arguments.
 * @param string   $url         Request URL.
 */
add_action(
	'http_api_curl',
	static function ( $handle, $parsed_args, $url ) {
		$ai_hosts = apply_filters(
			'fe_search_ai_fast_fail_hosts',
			[
				'api.openai.com',
				'api.anthropic.com',
				'generativelanguage.googleapis.com',
				'api.cohere.com',
				'api.cohere.ai',
			]
		);

		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || ! in_array( strtolower( $host ), array_map( 'strtolower', (array) $ai_hosts ), true ) ) {
			return;
		}

		$connect_timeout_ms = (int) apply_filters( 'fe_search_ai_http_connect_timeout_ms', 5000 );
		if ( $connect_timeout_ms > 0 ) {
			curl_setopt( $handle, CURLOPT_CONNECTTIMEOUT_MS, $connect_timeout_ms );
		}
	},
	10,
	3
);

/**
 * Template Tag for displaying the AI Search interface.
 *
 * This function provides a simple template tag that can be used in themes
 * to display the AI search interface. It outputs the fe-search-ai shortcode.
 *
 * @since 0.9.0
 * @return void Outputs the AI search interface HTML
 */
function fe_search_ai() {
	echo do_shortcode( '[fe-search-ai]' );
}
