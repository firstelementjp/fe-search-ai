<?php
/**
 * Security-related administrator notices.
 *
 * @package    fe-search-ai
 * @subpackage Admin
 * @since 1.5.1
 * @author     FirstElement K.K. <info@firstelement.co.jp>
 * @license    GPL-2.0-or-later
 */

namespace FESearchAI\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders targeted security notices for administrators.
 *
 * @since 1.5.1
 */
class FE_Search_AI_Security_Notices {

	/**
	 * Dismissal option for the Qdrant Cloud December 2026 incident notice.
	 *
	 * @since 1.5.1
	 * @var string
	 */
	const QDRANT_CLOUD_NOTICE_DISMISSED_OPTION = 'fe_search_ai_qdrant_cloud_dec2026_notice_dismissed';

	/**
	 * AJAX action used to dismiss the Qdrant Cloud incident notice.
	 *
	 * @since 1.5.1
	 * @var string
	 */
	const QDRANT_CLOUD_NOTICE_AJAX_ACTION = 'fe_search_ai_dismiss_qdrant_cloud_security_notice';

	/**
	 * Nonce action used to dismiss the Qdrant Cloud incident notice.
	 *
	 * @since 1.5.1
	 * @var string
	 */
	const QDRANT_CLOUD_NOTICE_NONCE_ACTION = 'fe_search_ai_dismiss_qdrant_cloud_security_notice';

	/**
	 * Constructor.
	 *
	 * @since 1.5.1
	 */
	public function __construct() {
		add_action( 'admin_notices', [ $this, 'maybe_render_qdrant_cloud_notice' ] );
		add_action( 'wp_ajax_' . self::QDRANT_CLOUD_NOTICE_AJAX_ACTION, [ $this, 'ajax_dismiss_qdrant_cloud_notice' ] );
	}

	/**
	 * Determines whether an endpoint appears to belong to Qdrant Cloud.
	 *
	 * @since 1.5.1
	 * @param string $endpoint Qdrant endpoint URL.
	 * @return bool Whether the endpoint host is qdrant.io or a subdomain.
	 */
	public static function is_qdrant_cloud_endpoint( $endpoint ) {
		if ( ! is_string( $endpoint ) || '' === trim( $endpoint ) ) {
			return false;
		}

		$host = wp_parse_url( trim( $endpoint ), PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}

		$host = strtolower( rtrim( $host, '.' ) );
		return 'qdrant.io' === $host || '.qdrant.io' === substr( $host, -10 );
	}

	/**
	 * Determines whether the Qdrant Cloud incident notice should be displayed.
	 *
	 * The notice is intentionally limited to administrators with a configured
	 * Qdrant API key and an endpoint on qdrant.io.
	 *
	 * @since 1.5.1
	 * @return bool Whether the notice should be displayed.
	 */
	public function should_display_qdrant_cloud_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		if ( get_option( self::QDRANT_CLOUD_NOTICE_DISMISSED_OPTION ) ) {
			return false;
		}

		$settings      = get_option( 'fe_search_ai_settings', [] );
		$vector_config = is_array( $settings ) && isset( $settings['vector'] ) && is_array( $settings['vector'] ) ? $settings['vector'] : [];
		$qdrant_config = isset( $vector_config['qdrant'] ) && is_array( $vector_config['qdrant'] ) ? $vector_config['qdrant'] : [];
		$endpoint      = isset( $qdrant_config['endpoint'] ) ? (string) $qdrant_config['endpoint'] : '';
		$api_key       = isset( $qdrant_config['api_key'] ) ? (string) $qdrant_config['api_key'] : '';

		if ( '' === trim( $endpoint ) || '' === trim( $api_key ) ) {
			return false;
		}

		return self::is_qdrant_cloud_endpoint( $endpoint );
	}

	/**
	 * Handles dismissal of the Qdrant Cloud incident notice.
	 *
	 * @since 1.5.1
	 * @return void
	 */
	public function ajax_dismiss_qdrant_cloud_notice() {
		check_ajax_referer( self::QDRANT_CLOUD_NOTICE_NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => 'Insufficient permissions.' ], 403 );
		}

		update_option( self::QDRANT_CLOUD_NOTICE_DISMISSED_OPTION, time(), false );
		wp_send_json_success();
	}

	/**
	 * Renders the Qdrant Cloud incident notice when applicable.
	 *
	 * @since 1.5.1
	 * @return void
	 */
	public function maybe_render_qdrant_cloud_notice() {
		if ( ! $this->should_display_qdrant_cloud_notice() ) {
			return;
		}

		$settings_url = admin_url( 'admin.php?page=fe-search-ai#tab_sync' );
		$advisory_url = 'https://qdrant.tech/security/incidents/qdrant-cloud-december-2026/';
		$ajax_url     = admin_url( 'admin-ajax.php' );
		$nonce        = wp_create_nonce( self::QDRANT_CLOUD_NOTICE_NONCE_ACTION );
		?>
		<div class="notice notice-warning is-dismissible fe-search-ai-qdrant-cloud-security-notice" data-ajax-url="<?php echo esc_url( $ajax_url ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>">
			<p>
				<strong><?php esc_html_e( 'FE Search AI security notice:', 'fe-search-ai' ); ?></strong>
				<?php esc_html_e( 'Qdrant has reported unauthorized access to parts of the Qdrant Cloud infrastructure and recommends rotating API keys as a precaution. This is not a vulnerability in FE Search AI itself.', 'fe-search-ai' ); ?>
			</p>
			<p><?php esc_html_e( 'This site appears to be configured to use Qdrant Cloud. Rotate the database API key in this order:', 'fe-search-ai' ); ?></p>
			<ol style="margin-left: 1.5em;">
				<li><?php esc_html_e( 'Create a new database API key in Qdrant Cloud.', 'fe-search-ai' ); ?></li>
				<li><?php esc_html_e( 'Update the Qdrant API Key setting in FE Search AI and verify search and synchronization.', 'fe-search-ai' ); ?></li>
				<li><?php esc_html_e( 'Revoke the old database API key in Qdrant Cloud.', 'fe-search-ai' ); ?></li>
			</ol>
			<p><?php esc_html_e( 'Also rotate Qdrant Cloud management API keys and review the other actions recommended by Qdrant.', 'fe-search-ai' ); ?></p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Open FE Search AI settings', 'fe-search-ai' ); ?></a>
				<a class="button button-secondary" href="<?php echo esc_url( $advisory_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Read the Qdrant advisory', 'fe-search-ai' ); ?></a>
			</p>
		</div>
		<script>
			(function () {
				var notice = document.querySelector('.fe-search-ai-qdrant-cloud-security-notice');
				if (!notice) {
					return;
				}

				document.addEventListener('click', function (event) {
					if (!event.target || !event.target.closest) {
						return;
					}

					var dismissButton = event.target.closest('.notice-dismiss');
					if (!dismissButton || !notice.contains(dismissButton)) {
						return;
					}

					try {
						var body = new URLSearchParams();
						body.append('action', '<?php echo esc_js( self::QDRANT_CLOUD_NOTICE_AJAX_ACTION ); ?>');
						body.append('nonce', notice.getAttribute('data-nonce') || '');
						fetch(notice.getAttribute('data-ajax-url'), {
							method: 'POST',
							credentials: 'same-origin',
							headers: {
								'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
							},
							body: body.toString()
						}).catch(function () {
							// The notice will be shown again on the next page load if saving fails.
						});
					} catch (error) {
						// The notice will be shown again on the next page load if saving fails.
					}
				});
			})();
		</script>
		<?php
	}
}
