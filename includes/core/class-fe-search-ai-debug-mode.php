<?php
/**
 * Debug Mode lifecycle helpers.
 *
 * @package    fe-search-ai
 * @subpackage Core
 */

namespace FESearchAI\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Controls automatic expiration for Debug Mode.
 *
 * @since 1.5.0
 */
class FE_Search_AI_Debug_Mode {

	/**
	 * Registers the expiration check.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public static function register() {
		add_action( 'init', [ self::class, 'maybe_expire' ], 5 );
	}

	/**
	 * Returns whether Debug Mode is currently active and unexpired.
	 *
	 * @since 1.5.0
	 * @param array $settings Plugin settings.
	 * @return bool Whether Debug Mode is active.
	 */
	public static function is_enabled( array $settings ) {
		$advanced = isset( $settings['advanced'] ) && is_array( $settings['advanced'] ) ? $settings['advanced'] : [];
		if ( empty( $advanced['debug_mode'] ) ) {
			return false;
		}

		$enabled_at = isset( $advanced['debug_mode_enabled_at'] ) ? absint( $advanced['debug_mode_enabled_at'] ) : 0;
		if ( $enabled_at <= 0 ) {
			return true;
		}
		return ( $enabled_at + self::expiration_seconds() ) > time();
	}

	/**
	 * Disables Debug Mode after its configured lifetime.
	 *
	 * Legacy settings do not have an activation timestamp. Those are stamped
	 * once so the automatic lifetime starts at upgrade time rather than
	 * disabling troubleshooting settings without warning.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public static function maybe_expire() {
		$options  = get_option( 'fe_search_ai_settings', [] );
		$advanced = isset( $options['advanced'] ) && is_array( $options['advanced'] ) ? $options['advanced'] : [];
		if ( empty( $advanced['debug_mode'] ) ) {
			return;
		}

		$enabled_at = isset( $advanced['debug_mode_enabled_at'] ) ? absint( $advanced['debug_mode_enabled_at'] ) : 0;
		if ( $enabled_at <= 0 ) {
			$options['advanced']['debug_mode_enabled_at'] = time();
			update_option( 'fe_search_ai_settings', $options );
			return;
		}

		if ( ( $enabled_at + self::expiration_seconds() ) > time() ) {
			return;
		}

		\FESearchAI\Core\FE_Search_AI_Logger::audit(
			'Debug Mode expired automatically',
			[
				'event'      => 'debug_mode_expired',
				'enabled_at' => gmdate( 'c', $enabled_at ),
				'expired_at' => gmdate( 'c' ),
			]
		);
		$options['advanced']['debug_mode'] = false;
		unset( $options['advanced']['debug_mode_enabled_at'] );
		update_option( 'fe_search_ai_settings', $options );
	}

	/**
	 * Returns the Debug Mode lifetime in seconds.
	 *
	 * @since 1.5.0
	 * @return int Lifetime in seconds.
	 */
	public static function expiration_seconds() {
		return max( HOUR_IN_SECONDS, (int) apply_filters( 'fe_search_ai_debug_mode_expiration_seconds', DAY_IN_SECONDS ) );
	}
}
