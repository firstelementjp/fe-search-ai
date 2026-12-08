<?php
/**
 * Capability helpers for FE Search AI administrative surfaces.
 *
 * @package    fe-search-ai
 * @subpackage Core
 */

namespace FESearchAI\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides granular administrator capabilities for settings and log access.
 *
 * @since 1.5.0
 */
class FE_Search_AI_Capabilities {

	/**
	 * Capability registration schema version.
	 *
	 * @since 1.5.0
	 * @var string
	 */
	private const CAPABILITY_SCHEMA_VERSION = '2';

	/**
	 * Registers capability synchronization.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public static function register() {
		add_action( 'init', [ self::class, 'maybe_add_default_capabilities' ], 1 );
	}

	/**
	 * Adds default capabilities to the administrator role once per site.
	 *
	 * The capabilities remain removable by site owners through normal role
	 * management. The one-shot option only prevents repeated writes; removing a
	 * capability later is not overwritten by routine schema migrations.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public static function maybe_add_default_capabilities() {
		if ( ! function_exists( 'get_role' ) ) {
			return;
		}
		$stored_version = get_option( 'fe_search_ai_capability_schema_version' );
		if ( self::CAPABILITY_SCHEMA_VERSION === $stored_version ) {
			return;
		}

		$capabilities = self::default_capability_names();
		if ( '1' === $stored_version ) {
			// Version 2 adds only the evaluation workflow capability so capabilities
			// intentionally removed by a site owner are not granted again.
			$capabilities = [ 'fe_search_ai_manage_evaluations' ];
		}

		$role = get_role( 'administrator' );
		if ( $role ) {
			foreach ( $capabilities as $capability ) {
				$role->add_cap( $capability );
			}
		}
		update_option( 'fe_search_ai_capability_schema_version', self::CAPABILITY_SCHEMA_VERSION, false );
	}

	/**
	 * Returns the most appropriate capability for exposing the top-level menu.
	 *
	 * WordPress supports only one capability for a top-level menu. Users who
	 * can view logs but cannot manage settings still need access to the menu
	 * so report/log submenus remain visible.
	 *
	 * @since 1.5.0
	 * @return string Capability name.
	 */
	public static function admin_menu_capability() {
		if ( ! current_user_can( self::manage_settings() ) && current_user_can( self::view_logs() ) ) {
			return self::view_logs();
		}
		return self::manage_settings();
	}

	/**
	 * Returns the capability required to change plugin settings.
	 *
	 * @since 1.5.0
	 * @return string Capability name.
	 */
	public static function manage_settings() {
		return (string) apply_filters( 'fe_search_ai_manage_settings_capability', 'fe_search_ai_manage_settings' );
	}

	/**
	 * Returns the capability required to view operational logs and reports.
	 *
	 * @since 1.5.0
	 * @return string Capability name.
	 */
	public static function view_logs() {
		return (string) apply_filters( 'fe_search_ai_view_logs_capability', 'fe_search_ai_view_logs' );
	}

	/**
	 * Returns the capability required to view stored conversation text.
	 *
	 * @since 1.5.0
	 * @return string Capability name.
	 */
	public static function view_conversation_content() {
		return (string) apply_filters( 'fe_search_ai_view_conversation_content_capability', 'fe_search_ai_view_conversation_content' );
	}

	/**
	 * Returns the capability required to edit evaluation workflow state.
	 *
	 * @since 1.5.0
	 * @return string Capability name.
	 */
	public static function manage_evaluations() {
		return (string) apply_filters( 'fe_search_ai_manage_evaluations_capability', 'fe_search_ai_manage_evaluations' );
	}

	/**
	 * Returns the capability required to export logs.
	 *
	 * @since 1.5.0
	 * @return string Capability name.
	 */
	public static function export_logs() {
		return (string) apply_filters( 'fe_search_ai_export_logs_capability', 'fe_search_ai_export_logs' );
	}

	/**
	 * Returns the default capabilities granted to administrators.
	 *
	 * @since 1.5.0
	 * @return string[] Capability names.
	 */
	private static function default_capability_names() {
		return [
			'fe_search_ai_manage_settings',
			'fe_search_ai_view_logs',
			'fe_search_ai_view_conversation_content',
			'fe_search_ai_export_logs',
			'fe_search_ai_manage_evaluations',
		];
	}
}
