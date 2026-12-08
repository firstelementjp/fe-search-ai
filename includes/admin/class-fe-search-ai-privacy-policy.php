<?php
/**
 * Suggested WordPress Privacy Policy content for FE Search AI.
 *
 * @package    fe-search-ai
 * @subpackage Admin
 */

namespace FESearchAI\Admin;

use FESearchAI\Core\FE_Search_AI_Privacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers suggested privacy policy text describing the plugin's data flow.
 *
 * @since 1.2.0
 */
class FE_Search_AI_Privacy_Policy {

	/**
	 * Register the admin_init hook that adds the policy content.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_init', [ __CLASS__, 'add_policy_content' ] );
	}

	/**
	 * Builds and registers the suggested privacy policy content.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public static function add_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$settings     = get_option( 'fe_search_ai_settings', [] );
		$pro_settings = get_option( 'fe_search_ai_pro_settings', [] );
		$settings     = is_array( $settings ) ? $settings : [];
		$pro_settings = is_array( $pro_settings ) ? $pro_settings : [];

		$recipients         = FE_Search_AI_Privacy::get_active_recipients( $settings, $pro_settings );
		$config             = FE_Search_AI_Privacy::get_frontend_config( $settings, $pro_settings );
		$receiving_labels   = [];
		$nonreceiving_labels = [];
		foreach ( $recipients as $recipient ) {
			$label = isset( $recipient['label'] ) ? (string) $recipient['label'] : '';
			if ( '' === $label ) {
				continue;
			}
			if ( ! empty( $recipient['user_content'] ) ) {
				$receiving_labels[] = $label;
			} else {
				$nonreceiving_labels[] = $label;
			}
		}

		$content  = '<h2>' . __( 'AI Search and Chat', 'fe-search-ai' ) . '</h2>';
		$content .= '<p>' . sprintf(
			/* translators: %s: comma-separated list of external service names */
			__( 'This site uses FE Search AI to answer visitor questions. When you use the chat, your question and recent conversation history in the current browser session are sent to the following external services to generate a response: %s.', 'fe-search-ai' ),
			esc_html( implode( ', ', $receiving_labels ) )
		) . '</p>';
		$content .= '<p>' . sprintf(
			/* translators: %s: comma-separated list of external service names */
			__( 'Other external services used by this feature that do not receive your input: %s.', 'fe-search-ai' ),
			esc_html( ! empty( $nonreceiving_labels ) ? implode( ', ', $nonreceiving_labels ) : __( 'none', 'fe-search-ai' ) )
		) . '</p>';

		$content .= '<h3>' . __( 'What we store', 'fe-search-ai' ) . '</h3>';
		$content .= '<p>' . __( 'By default this site does not store your questions or the AI\'s answers on its server. Your conversation history is kept in your browser\'s session storage and is cleared when you close the tab or use the clear-history option.', 'fe-search-ai' ) . '</p>';

		if ( ! empty( $config['metrics_enabled'] ) ) {
			$metrics_retention_days = isset( $config['metrics_retention_days'] ) ? (int) $config['metrics_retention_days'] : 90;
			$content               .= '<p>' . sprintf(
				/* translators: %d: number of days */
				__( 'To monitor and improve answer quality, this site stores content-free operational metrics such as message lengths, whether relevant content was found, thumbs feedback, timestamps, and the configured AI provider. These metrics do not include question or answer text and are deleted after %d days.', 'fe-search-ai' ),
				$metrics_retention_days
			) . '</p>';
		}

		if ( ! empty( $config['analytics_available'] ) ) {
			$retention_days = isset( $config['conversation_log_retention_days'] ) ? (int) $config['conversation_log_retention_days'] : 7;
			$analytics_mode = isset( $config['analytics_mode'] ) ? (string) $config['analytics_mode'] : 'opt_in';
			if ( 'opt_out' === $analytics_mode ) {
				$template = __( 'For conversation analytics, question and answer text is stored after pattern-based personal-data masking unless you opt out, so the site operator can review unanswered questions, incorrect answers, referenced pages, and visitor ratings to improve FAQs, site content, search quality, and answer quality. Site operators may review these conversations. They are deleted after %d days. You can change this preference at any time from the chat privacy menu.', 'fe-search-ai' );
			} elseif ( 'notice' === $analytics_mode ) {
				$template = __( 'For conversation analytics, question and answer text is stored after pattern-based personal-data masking so the site operator can review unanswered questions, incorrect answers, referenced pages, and visitor ratings to improve FAQs, site content, search quality, and answer quality. Site operators may review these conversations. They are deleted after %d days.', 'fe-search-ai' );
			} else {
				$template = __( 'If you opt in to conversation analytics, question and answer text is stored after pattern-based personal-data masking so the site operator can review unanswered questions, incorrect answers, referenced pages, and visitor ratings to improve FAQs, site content, search quality, and answer quality. Site operators may review these conversations. They are deleted after %d days. You can change or withdraw this optional consent at any time from the chat privacy menu.', 'fe-search-ai' );
			}
			$content .= '<p>' . sprintf(
				/* translators: %d: number of days */
				$template,
				$retention_days
			) . '</p>';
		}

		if ( ! empty( $config['enable_consent'] ) && 'anonymize_linked_text' === ( $config['withdrawal_data_handling'] ?? '' ) ) {
			$content .= '<p>' . __( 'If you withdraw privacy consent, question, answer, and rewritten-query text stored in conversation logs linked to that consent is removed and the consent link is deleted. Automated withdrawal can only remove rows linked to a consent record; unlinked rows remain subject to their normal retention period. Content-free operational metrics do not contain message text and may be retained for their own disclosed period.', 'fe-search-ai' ) . '</p>';
		}

		$content .= '<p>' . __( 'Automatic masking targets patterns such as email addresses, phone numbers, and Japanese postal codes, but it may not remove names, addresses, or information about other people. Please do not enter personal information or third-party information in the chat.', 'fe-search-ai' ) . '</p>';

		$content .= '<h3>' . __( 'Rate limiting', 'fe-search-ai' ) . '</h3>';
		$content .= '<p>' . __( 'To prevent abuse we keep a short-lived (1 hour) counter keyed by a keyed hash of your IP address. The IP address itself is not stored.', 'fe-search-ai' ) . '</p>';
		$content .= '<p><em>' . __( 'Review each service provider\'s privacy policy and data retention terms. Retention on the providers\' side is governed by your contract with them (for example, zero-data-retention arrangements).', 'fe-search-ai' ) . '</em></p>';

		wp_add_privacy_policy_content( 'FE Search AI', wp_kses_post( $content ) );
	}
}
